<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Event\Code\NoTestCaseObjectOnCallStackException;
use PHPUnit\Event\Code\Test;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use PHPUnit\Metadata\Parser\Registry as MetadataRegistry;
use PHPUnit\Runner\ErrorHandler;
use Swoole\Coroutine;

use const E_USER_ERROR;

/**
 * Conversion of diagnostics (deprecations/warnings/notices) triggered after a test's first yield.
 *
 * PHPUnit turns a diagnostic into one of its own issue events from a converting error handler
 * that TestRunner::run() enables right before runBare() and disables right after it returns --
 * under counit, the test body's first yield. Everything a non-joined test triggers from there on
 * reached PHP's default handler instead: printed raw, never counted in
 * Deprecations:/Warnings:/Notices:, invisible to --display-*, to the baseline, to
 * #[IgnoreDeprecations] and to --fail-on-deprecation and friends.
 *
 * The fix is one counit-owned error handler that covers exactly the windows PHPUnit's own cannot,
 * and it does not decide anything itself: what it receives is handed to PHPUnit's own handler
 * object. ErrorHandler::__invoke() is what PHPUnit calls in blocking mode as well, so every
 * downstream decision stays PHPUnit's own and exact -- the test the issue is attributed to
 * (resolved from the call stack, which inside a coroutine is that test's own stack),
 * @-suppression, the baseline, #[IgnoreDeprecations], the deprecation filters, the issue-trigger
 * classification, and the events that feed the counts, the listings and the exit code. Nothing is
 * deferred, nothing is re-implemented, and a diagnostic PHPUnit's own handler already saw is
 * never seen by this one.
 *
 * WHEN the handler is registered is the whole design, and it follows from one invariant: a
 * suspended test coroutine can only resume while the MAIN coroutine is inside a yield, and counit
 * owns every yield the main coroutine performs (Attribution::suspended()/resumed() bracket all of
 * them -- the sleep()/usleep() shims, Counit::sleep(), the join waits, the global-state barrier --
 * plus the end-of-run drain loop in CounitExtension). Registering there, and only there, means:
 *
 *  - post-yield code always runs with counit's handler on top, whichever coroutine it belongs to;
 *  - PHPUnit's own machinery -- ErrorHandler::enable(), the per-test handler-stack snapshot and
 *    its restore, ErrorHandler::disable() -- always runs with the stack exactly as it would be
 *    without counit, because the main coroutine is running, not suspended, at those points.
 *
 * The second point is not a nicety. PHPUnit 12.5's ErrorHandler::enable() bails out when ANY
 * handler is already registered
 *
 *     $oldErrorHandler = set_error_handler($this);
 *     if ($oldErrorHandler !== null) { restore_error_handler(); return; }
 *
 * so a counit handler that is permanently on the stack silently disables PHPUnit's converting
 * handler for the whole run on that line (verified: a deprecation triggered by a data provider
 * vanishes from the summary). And a handler pushed for the duration of each test coroutine's
 * slices cannot be popped reliably: a coroutine resumed at a point counit cannot observe (hooked
 * network/DB IO, a fully-qualified \sleep(), a class in the global namespace) is left holding it,
 * and the pop then takes PHPUnit's handler off the stack instead -- verified too: counit's own
 * curl/MySQL/Redis sample suites went from clean to twelve risky handler verdicts.
 *
 * THE HANDLER BELOW PHPUnit's. An error handler registered before a test is prepared -- in a
 * bootstrap script, an extension, an auto_prepend_file, setUpBeforeClass() -- sits below
 * PHPUnit's on the stack, and what PHPUnit does with it depends on the release:
 *
 *  - as of PHPUnit 13.2.0, ErrorHandler::enable() remembers it and __invoke() forwards every
 *    error to it before recording the issue, with the error reporting level PHPUnit masked put
 *    back for the call (forwardToPreviousErrorHandler()). After a test's first yield that state
 *    is gone (disable() cleared it) or belongs to the test the runner has moved on to, so the
 *    handler was not called, or another class's was. counit's handler therefore lends PHPUnit's
 *    object the two values it held for the test whose coroutine raised the error -- read when
 *    the coroutine starts, while PHPUnit's handler is enabled for exactly that test -- for the
 *    length of the call, and PHPUnit forwards by itself: order, error reporting level, the
 *    re-entrance guard and an exception the handler throws all stay PHPUnit's own (13.2.0 to
 *    13.2.3 do not put the level back for the call, later releases do);
 *  - before that (12.5, 13.0, 13.1), enable() backs out when any handler is registered, and so
 *    does it on every release for a #[WithoutErrorHandler] test: the registered handler is
 *    PHP's active one and receives the test's errors itself, nothing is recorded. counit's
 *    handler then calls that handler instead of PHPUnit's.
 *
 * Which of the two applies is read off the stack, not off the version: testPreparing() looks at
 * the top of the stack when PHPUnit announces a test (after enable(), before setUp()), and it is
 * either PHPUnit's handler object, somebody else's handler, or nothing.
 *
 * A test marked #[WithoutErrorHandler] is never converted, mirroring
 * TestRunner::shouldErrorHandlerBeUsed(); its post-yield diagnostics are handed back to PHP,
 * which also shields it from whichever converting handler happens to be registered for the test
 * the runner is currently on.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class Diagnostics
{
    /**
     * The levels handed to PHPUnit's handler. For everything but E_USER_ERROR that records one of
     * PHPUnit's issue events; for E_USER_ERROR the handler THROWS ("E_USER_ERROR was triggered"),
     * exactly as in blocking mode -- at the trigger site inside the coroutine, so the body aborts
     * into counit's deferred-failure machinery, whose replayed Test\Errored (see LateFailures)
     * then errors the test with blocking's exact summary and exit code 2. Without this, a
     * post-yield E_USER_ERROR reached PHP's default handler and KILLED the whole run with exit
     * code 255.
     */
    public const int LEVELS = \E_DEPRECATED | \E_USER_DEPRECATED | \E_NOTICE | \E_USER_NOTICE | \E_WARNING | \E_USER_WARNING | \E_USER_ERROR;

    /**
     * What PHPUnit's handler leaves of the error reporting level while it is enabled
     * (ErrorHandler::UNHANDLEABLE_LEVELS, private there; unchanged from 12.5 to 13.5).
     */
    private const int PHPUNIT_MASKED_LEVELS = \E_ERROR | \E_PARSE | \E_CORE_ERROR | \E_CORE_WARNING | \E_COMPILE_ERROR | \E_COMPILE_WARNING;

    private const int OFF = 0;

    private const int CONVERT = 1;

    private const int PASS_THROUGH = 2;

    public static bool $enabled = false;

    /**
     * Coroutine ID => what counit's handler does for diagnostics raised in that coroutine. Only
     * coroutines counit spawned for a test body have an entry; everything else (the main
     * coroutine above all) is OFF.
     *
     * @var array<int, self::OFF|self::CONVERT|self::PASS_THROUGH>
     */
    private static array $mode = [];

    /**
     * Coroutine ID => the test whose body the coroutine runs.
     *
     * @var array<int, Test>
     */
    private static array $test = [];

    /**
     * Coroutine ID => what stood below the test's own handlers when its body started; see "THE
     * HANDLER BELOW PHPUnit's" above. Either 'direct', the handler that was PHP's active one
     * because PHPUnit's was not enabled for the test and the error reporting level the body
     * started with, or 'state', the previous handler and the original error reporting level
     * PHPUnit's handler object held for the test. No entry: not known, the diagnostic is treated
     * as before this existed.
     *
     * @var array<int, array{direct: array{callable, int}}|array{state: array{mixed, mixed}}>
     */
    private static array $below = [];

    /**
     * The ID of the test PHPUnit announced last and the handler on top of the stack at that
     * moment (null: none); null when that could not be looked at.
     *
     * @var array{string, mixed}|null
     */
    private static ?array $prepared = null;

    /**
     * What PHPUnit's handler object held when counit lent it a test's values, while any are
     * lent; see lendForwardingState().
     *
     * @var array{mixed, mixed}|null
     */
    private static ?array $runnerState = null;

    /** The number of calls of PHPUnit's handler in progress with lent values. */
    private static int $lends = 0;

    /** Counts the times the coroutine PHPUnit runs on took the lent values back itself. */
    private static int $lendGeneration = 0;

    /** Whether the installed PHPUnit forwards errors to the handler registered before its own. */
    private static ?bool $phpunitForwards = null;

    /** The coroutine that pushed counit's handler, while it is on the shared stack. */
    private static ?int $pushedBy = null;

    /**
     * The coroutine PHPUnit runs on: the one the extension is bootstrapped on. Only its yields
     * put counit's handler on the stack; see suspended().
     */
    private static int $runner = -1;

    /** The registered handler; see handler(). */
    private static ?\Closure $handler = null;

    public static function initialize(): void
    {
        self::$enabled = true;
        self::$runner  = self::cid();
    }

    /**
     * PHPUnit announces a test (Test\PreparationStarted): its own handler is enabled by now, if
     * it is going to be, and setUp() has not run yet, so the top of the stack tells which
     * handler the test's errors go to. A set/restore pair is PHP's only way to look at it. While
     * the coroutine PHPUnit runs on is suspended the top is counit's own handler (the event of
     * a #[Retry] attempt is delivered late): nothing is learned then.
     */
    public static function testPreparing(string $testId): void
    {
        if (!self::$enabled) {
            return;
        }

        if (self::$pushedBy !== null) {
            self::$prepared = null;

            return;
        }

        $top = set_error_handler(static fn (): bool => false);
        restore_error_handler();

        self::$prepared = [$testId, $top];
    }

    /**
     * A test-body coroutine starts; remember how its diagnostics are to be treated. Called from
     * Counit::create()/createAndJoin() next to the Attribution hook. Nothing is registered here:
     * while this coroutine runs for the first time, PHPUnit's own handler is enabled and does the
     * work.
     */
    public static function coroutineStarted(?object $caller): void
    {
        if (!self::$enabled) {
            return;
        }

        $cid = self::cid();
        if ($cid <= 0) {
            return;
        }

        if (!$caller instanceof PHPUnitTestCase) {
            self::$mode[$cid] = self::OFF;

            return;
        }

        self::$mode[$cid] = self::withoutErrorHandler($caller) ? self::PASS_THROUGH : self::CONVERT;
        self::$test[$cid] = $caller->valueObjectForEvents();

        $parent = Coroutine::getPcid();
        if (is_int($parent) && isset(self::$mode[$parent])) {
            // Started by a test's coroutine, possibly after that one's first yield: same test,
            // same handlers below it, and PHPUnit's state may be another test's by now.
            if (isset(self::$below[$parent])) {
                self::$below[$cid] = self::$below[$parent];
            }

            return;
        }

        if (self::$prepared === null || self::$prepared[0] !== self::$test[$cid]->id()) {
            return;
        }

        $top = self::$prepared[1];
        if ($top instanceof ErrorHandler) {
            $state = self::phpunitForwards() ? self::forwardingState() : null;
            if ($state !== null) {
                self::$below[$cid] = ['state' => $state];
            }
        } elseif (is_callable($top)) {
            self::$below[$cid] = ['direct' => [$top, error_reporting()]];
        }
    }

    public static function coroutineFinished(): void
    {
        if (!self::$enabled) {
            return;
        }

        unset(self::$mode[self::cid()], self::$test[self::cid()], self::$below[self::cid()]);
    }

    /**
     * The closure a coroutine of counit's starts with, bound to the test it runs for.
     *
     * PHPUnit finds "the current test" by walking the call stack for a frame whose object is a
     * TestCase (PHPUnit\Util\Test::currentTestCase()): its error handler does, for every
     * deprecation, warning and notice, and so do a mock's parameter rule (with()), the
     * closure-comparison warning and a PHPUnit deprecation triggered without a test. A coroutine
     * has a call stack of its own, which starts at the closure counit hands to Swoole -- a frame
     * without an object. PHPUnit then found a test only where the callable itself is a closure
     * created in a test method; for any other callable (a first-class callable, a callable string
     * or array, an invokable object, a static closure, a closure of another object) it threw
     * NoTestCaseObjectOnCallStackException: the test errored for a diagnostic triggered before
     * the first yield, and the diagnostic was dropped for one triggered after it.
     *
     * Bound to the test, counit's own frame is the one PHPUnit finds, whatever the callable is.
     * Only the frame's object changes: the closure keeps its scope, the callable is called as
     * before with its own $this, and no frame is added to a stack trace. Nothing of PHPUnit's is
     * reflected or re-implemented.
     *
     * Not covered: a coroutine a test starts itself (go(), Swoole\Coroutine::create()) with a
     * callable that is not a closure created in a test method. counit owns no frame of it.
     */
    public static function onStackOf(?PHPUnitTestCase $test, \Closure $coroutine): \Closure
    {
        return $test === null ? $coroutine : (\Closure::bind($coroutine, $test) ?? $coroutine);
    }

    /**
     * The test PHPUnit would find on the current call stack. For a coroutine started where no
     * test object is the caller -- a nested Counit::create() in a static context, a
     * CoroutineGroup -- this is the test whose coroutine starts it.
     */
    public static function testOnCallStack(): ?PHPUnitTestCase
    {
        foreach (debug_backtrace(\DEBUG_BACKTRACE_PROVIDE_OBJECT | \DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['object'] ?? null) instanceof PHPUnitTestCase) {
                return $frame['object'];
            }
        }

        return null;
    }

    /**
     * The coroutine PHPUnit runs on is about to yield, so test coroutines are about to run with
     * no converting handler of PHPUnit's on the stack: put counit's there. Called from
     * Attribution::suspended() and around the end-of-run drain loop.
     */
    public static function suspended(): void
    {
        if (!self::$enabled || self::$pushedBy !== null) {
            return;
        }

        $cid = self::cid();
        if ($cid <= 0 || $cid !== self::$runner) {
            // Another coroutine yielding. A test coroutine does so inside the main coroutine's
            // own suspension: counit's handler is already on the stack, and it must stay there
            // until the main coroutine resumes. A coroutine a test started itself (go()) may
            // do so while the main coroutine runs, where a push would put counit's handler into
            // the running test's window (PHPUnit reports it as a handler the test left behind)
            // and the matching pop would take it away in the middle of a later suspension.
            return;
        }

        self::$pushedBy = $cid;

        set_error_handler(self::handler(), self::LEVELS);

        // On top of it: the handlers of the tests that yielded where counit cannot observe it.
        HandlerIsolation::runnerSuspended();
    }

    /**
     * A CoroutineGroup is about to wait for its members. On the coroutine PHPUnit runs on (a
     * manual-approach test that runs the group in the test method itself) that is a yield of the
     * runner like any other: the coroutines of OTHER tests resume during it. Left alone, their
     * diagnostics went to the handler PHPUnit enabled for the test that runs the group -- the
     * progress marker of that test took them (a `W` for a test that triggered nothing, a `.`
     * for the one that did), a #[WithoutErrorHandler] test's diagnostics were converted, and
     * with the group's own test marked #[WithoutErrorHandler] there was no handler at all and
     * the other tests' diagnostics were lost. The members' own diagnostics are handed to the
     * same PHPUnit handler as before, through counit's.
     *
     * Not when the test that runs the group has a handler of its own on top of the stack: the
     * members run on its behalf and their errors are that handler's, as in blocking mode, and
     * counit's handler on top would take them away. The other tests' diagnostics then go to
     * that handler too, as before. The same holds for a handler registered before PHPUnit's on
     * a release that backs out for it (see the class docblock).
     */
    public static function awaitingMembers(): void
    {
        if (!self::$enabled || self::$pushedBy !== null || self::cid() <= 0 || self::cid() !== self::$runner) {
            return;
        }

        $top = set_error_handler(static fn (): bool => false);
        restore_error_handler();

        if ($top === null || $top instanceof ErrorHandler) {
            self::suspended();
        }
    }

    /** The coroutine PHPUnit runs on has been resumed: hand the stack back untouched. */
    public static function resumed(): void
    {
        if (!self::$enabled || self::$pushedBy === null || self::$pushedBy !== self::cid()) {
            return;
        }

        self::$pushedBy = null;

        // PHPUnit goes on: its handler object must hold its own values again, also when a
        // handler it forwarded to is still waiting on something.
        if (self::$lends > 0 && self::$runnerState !== null) {
            self::setForwardingState(self::$runnerState);
        }
        self::$runnerState = null;
        self::$lends       = 0;
        self::$lendGeneration++;

        // First whatever tests have left above counit's handler; see HandlerIsolation.
        HandlerIsolation::runnerResuming();

        restore_error_handler();
    }

    /**
     * A stand-in for the handlers HandlerIsolation keeps for coroutines that yielded where
     * counit cannot observe it: it hands an error or an uncaught exception to the handler kept
     * for the running coroutine and, when there is none, treats an error as counit's converting
     * handler does. The error variant is bound to PHPUnit's ErrorHandler class for the reason
     * given at handler(). $slot is held by the closure alone, so that it is freed -- and says
     * so, see HandlerSlot -- the moment the closure is popped off its stack.
     */
    public static function standInHandler(HandlerSlot $slot): \Closure
    {
        if ($slot->kind === 'exception') {
            return static function (\Throwable $throwable) use ($slot): void {
                $own = HandlerIsolation::heldHandler($slot->kind);
                if ($own === null) {
                    throw $throwable;
                }

                $own($throwable);
            };
        }

        $converting = self::handler();

        return \Closure::bind(
            static function (int $errorNumber, string $errorString, string $errorFile = '', int $errorLine = 0) use ($slot, $converting): mixed {
                $own = HandlerIsolation::heldHandler($slot->kind);
                if ($own !== null) {
                    return $own($errorNumber, $errorString, $errorFile, $errorLine);
                }

                return ($errorNumber & Diagnostics::LEVELS) !== 0 && $converting($errorNumber, $errorString, $errorFile, $errorLine);
            },
            null,
            ErrorHandler::class
        );
    }

    public static function testOfCurrentCoroutine(): ?Test
    {
        return self::$test[self::cid()] ?? null;
    }

    /**
     * Hands an error to the handler that was PHP's active one for the running coroutine's test
     * because PHPUnit's was not enabled for it. Null when there is no such handler, otherwise
     * what it returned.
     *
     * Before Swoole 6.3 the error reporting level is the process's, not the coroutine's, and
     * PHPUnit masks it down to PHPUNIT_MASKED_LEVELS while its handler is enabled for the test
     * the runner is on -- another test than this one, which never ran under that mask. A handler
     * that starts with `if (!(error_reporting() & $errorNumber))`, as most do, would drop the
     * error, so the level this test's body started with is put back for the call, as PHPUnit
     * does for the handler it forwards to. A level that is anything else (the @ operator's,
     * one the test set) is the test's own and stays.
     */
    public static function callActiveHandlerOfCurrentCoroutine(int $errorNumber, string $errorString, string $errorFile, int $errorLine): ?bool
    {
        $active = self::$below[self::cid()]['direct'] ?? null;
        if ($active === null) {
            return null;
        }

        [$handler, $level] = $active;
        $current           = error_reporting();
        if ($current === $level || $current !== ($level & self::PHPUNIT_MASKED_LEVELS)) {
            return (bool) $handler($errorNumber, $errorString, $errorFile, $errorLine);
        }

        error_reporting($level);

        try {
            return (bool) $handler($errorNumber, $errorString, $errorFile, $errorLine);
        } finally {
            error_reporting($current);
        }
    }

    /**
     * Gives PHPUnit's handler object the previous handler and the original error reporting
     * level it held for the running coroutine's test, for one call of that object. What it
     * holds instead is the runner's, and it gets it back when the last such call returns
     * (takeBackForwardingState(), from a finally) or when the coroutine PHPUnit runs on resumes
     * (resumed()), whichever is first: PHPUnit never runs with lent values. The latter matters
     * for a handler that waits on IO, during which PHPUnit goes on. Returns a token for
     * takeBackForwardingState(); null when nothing was lent.
     */
    public static function lendForwardingState(): ?int
    {
        $lent = self::$below[self::cid()]['state'] ?? null;
        if ($lent === null || self::$pushedBy === null) {
            return null;
        }

        if (self::$lends === 0) {
            self::$runnerState = self::forwardingState();
            if (self::$runnerState === null) {
                return null;
            }
        }

        if (!self::setForwardingState($lent)) {
            return null;
        }

        self::$lends++;

        return self::$lendGeneration;
    }

    public static function takeBackForwardingState(?int $token): void
    {
        if ($token !== self::$lendGeneration || self::$lends === 0) {
            return;
        }

        if (--self::$lends === 0 && self::$runnerState !== null) {
            self::setForwardingState(self::$runnerState);
            self::$runnerState = null;
        }
    }

    public static function convertsCurrentCoroutine(): bool
    {
        return (self::$mode[self::cid()] ?? self::OFF) === self::CONVERT;
    }

    /**
     * The handler counit registers. It is a closure BOUND TO PHPUnit's ErrorHandler class on
     * purpose, and it calls ErrorHandler::__invoke() directly rather than through a helper:
     * ErrorHandler::errorStackTrace() drops the leading frames whose class is its own before the
     * issue-trigger resolver looks at the trace, so any frame of counit's sitting between the
     * triggering call and __invoke() would be taken for the code that triggered the deprecation.
     * A userland deprecation would then be classified as coming from counit instead of from the
     * test -- measured: --fail-on-self-deprecation stops matching where blocking mode matches.
     * Borrowing the class makes counit's frame disappear together with PHPUnit's own.
     */
    private static function handler(): \Closure
    {
        return self::$handler ??= \Closure::bind(
            static function (int $errorNumber, string $errorString, string $errorFile = '', int $errorLine = 0): bool {
                // PHPUnit's handler was not enabled for this test, and another one was PHP's
                // active handler: it is this test's still.
                $handled = Diagnostics::callActiveHandlerOfCurrentCoroutine($errorNumber, $errorString, $errorFile, $errorLine);
                if ($handled !== null) {
                    return $handled;
                }

                if (!Diagnostics::convertsCurrentCoroutine()) {
                    // Not a test coroutine of counit's, or a #[WithoutErrorHandler] test: leave
                    // the diagnostic to PHP, exactly as counit did before this class existed.
                    return false;
                }

                // The progress marker belongs to the test that triggered the diagnostic, not to
                // the one PHPUnit happens to be running; see LateProgress.
                $test     = Diagnostics::testOfCurrentCoroutine();
                $setAside = LateProgress::setAside($test);
                // PHPUnit forwards the error to the handler registered before its own, as of
                // 13.2: the one of this test, not of the test the runner is on.
                $swap = Diagnostics::lendForwardingState();

                try {
                    ErrorHandler::instance()($errorNumber, $errorString, $errorFile, $errorLine);
                } catch (NoTestCaseObjectOnCallStackException) {
                    // Nothing on the call stack to attribute the issue to; same fallback.
                    return false;
                } finally {
                    Diagnostics::takeBackForwardingState($swap);
                    LateProgress::attribute($test, $setAside);
                }

                // PHPUnit's handler returns false and relies on the error reporting level it
                // masked while enabled to keep PHP quiet. After the first yield that mask is
                // gone, so counit reports the diagnostic as handled instead -- same visible
                // result as blocking mode.
                return true;
            },
            null,
            ErrorHandler::class
        );
    }

    /**
     * PHPUnit 13.2.0 made ErrorHandler chain the handler registered before its own (issue
     * #5873); the releases before it, 12.5 included, back out of enable() instead.
     */
    private static function phpunitForwards(): bool
    {
        return self::$phpunitForwards ??= Helper::phpunitIncludes(['13.2' => '13.2.0']);
    }

    /**
     * The previous handler and the original error reporting level PHPUnit's handler object
     * holds: private properties, set by enable() and cleared by disable(). Null, with a notice,
     * when they cannot be read.
     *
     * @return array{mixed, mixed}|null
     */
    private static function forwardingState(): ?array
    {
        try {
            $handler = ErrorHandler::instance();

            return [
                (new \ReflectionProperty(ErrorHandler::class, 'previousErrorHandler'))->getValue($handler),
                (new \ReflectionProperty(ErrorHandler::class, 'originalErrorReportingLevel'))->getValue($handler),
            ];
        } catch (\Throwable) {
            self::forwardingUnavailable();

            return null;
        }
    }

    /**
     * @param array{mixed, mixed} $state
     */
    private static function setForwardingState(array $state): bool
    {
        try {
            $handler = ErrorHandler::instance();

            (new \ReflectionProperty(ErrorHandler::class, 'previousErrorHandler'))->setValue($handler, $state[0]);
            (new \ReflectionProperty(ErrorHandler::class, 'originalErrorReportingLevel'))->setValue($handler, $state[1]);

            return true;
        } catch (\Throwable) {
            self::forwardingUnavailable();

            return false;
        }
    }

    private static function forwardingUnavailable(): void
    {
        Helper::notice('previous-error-handler', 'could not reach the error handler PHPUnit forwards errors to (PHPUnit\'s internals have changed); an error handler registered before a test (in a bootstrap script, an extension or setUpBeforeClass()) may not be called for what the test triggers after its first yield.');
    }

    private static function withoutErrorHandler(PHPUnitTestCase $test): bool
    {
        try {
            return MetadataRegistry::parser()->forMethod($test::class, $test->name())->isWithoutErrorHandler()->isNotEmpty();
        } catch (\Throwable) {
            Helper::notice('without-error-handler', 'could not read a test\'s #[WithoutErrorHandler] attribute (PHPUnit\'s internals have changed); diagnostics such a test triggers after its first yield are handled by PHPUnit\'s error handler.');

            return false;
        }
    }

    private static function cid(): int
    {
        // The is_int() check exists for PHPStan only: swoole/ide-helper types getCid() as mixed.
        $cid = Coroutine::getCid();

        return is_int($cid) ? $cid : -1;
    }
}
