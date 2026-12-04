<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Event\Code\Test;
use PHPUnit\Event\Facade as EventFacade;
use Swoole\Coroutine;

/**
 * Per-coroutine error/exception handler stacks, plus the deferred half of PHPUnit's "did not
 * remove its own error/exception handlers" risky checks.
 *
 * Swoole saves and restores the output-buffer stack per coroutine (PHPContext::output_ptr, see
 * OutputCapture) but NOT EG(user_error_handler)/EG(user_exception_handler) or their stacks --
 * verified in swoole-src 4.8 and 6.0 and empirically: a handler pushed inside a coroutine is
 * visible everywhere, immediately, and survives its coroutine's death. PHPUnit snapshots both
 * stacks at the top of runBare() and compares/restores them at its bottom -- under counit, the
 * test body's first yield -- unconditionally, for every test. That used to break four ways: a
 * legal handler spanning a yield was stripped mid-body AND falsely flagged (its own later
 * restore_*() then popped PHPUnit's handler), a handler registered after the first yield leaked
 * unreported into the rest of the run (where it could swallow other tests' diagnostics), and a
 * bystander whose window covered someone else's leak was blamed for it.
 *
 * This class supplies the isolation Swoole does not: at every observation point counit controls,
 * the handlers the running coroutine pushed during its slice are lifted off the shared stack
 * (sliceEnded()) and put back when it resumes (sliceStarted()). Between two of counit's
 * observation points on one coroutine nothing else can run -- Swoole is cooperative -- so
 * everything above the slice's starting depth is provably that coroutine's own. A suspended
 * test's handler is therefore simply not on the stack while other tests run (no swallowed
 * diagnostics, no misattribution, nothing for PHPUnit's per-test snapshot to trip over), and a
 * test's own handler survives its own yields. What a coroutine still holds when it finishes is
 * its leak: the verdict -- PHPUnit's exact wording -- is emitted at the end of the run through a
 * real Test\ConsideredRisky event (the UselessTests late-emit seam), deduplicated against
 * verdicts PHPUnit reached itself. No join, no serialization.
 *
 * The stacks are read with the same public-API walk PHPUnit itself uses (set_*_handler() returns
 * the previous handler; pop; repeat to the bottom; re-push everything) -- no reflection into
 * anything.
 *
 * Two guards, both indispensable:
 *  - a coroutine that NEVER yielded is left completely alone: PHPUnit reads the stacks after its
 *    body already finished, exactly as in blocking mode, and reaches the verdict itself --
 *    natively, at the right moment (the same principle as the never-yielded credit decline).
 *  - a coroutine resumed at a point counit cannot observe (hooked network/DB IO, a
 *    fully-qualified \sleep(), a test class in the global namespace) has a stale slice base, so
 *    a stack delta measured across that gap is not provably its own
 *    (Attribution::sliceIsTrustworthy()). Such a coroutine is no longer tracked slice by slice.
 *
 * The second guard used to mean "left to PHPUnit's check at the first yield", and that check is
 * wrong for the most common shape there is: a helper that sets a handler, does its IO and
 * restores the handler. The handler was on the shared stack at the first yield, so PHPUnit
 * reported the test and removed the handler; the warning it was there for went unhandled and
 * the helper's restore call popped somebody else's handler. What can still be proven for such a
 * coroutine is handled by the coroutine PHPUnit runs on, see adopt(): the handlers it holds at
 * its first yield are its own, it can only resume while that coroutine waits, and a restore
 * call can be seen after all -- PHP frees the handler it pops, and a stand-in says so
 * (HandlerSlot). What remains unknown is a handler registered after such a resume: it stays on
 * the shared stack while its owner may still remove it, is kept away from PHPUnit and from the
 * tests PHPUnit starts (runnerResuming()), and is reported only when a single coroutine can
 * have registered it. Where a leak is not proven the answer is silence, never an accusation.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class HandlerIsolation
{
    public const ERROR_LEAK    = 'Test code or tested code did not remove its own error handlers';

    public const ERROR_FOREIGN = 'Test code or tested code removed error handlers other than its own';

    public const EXC_LEAK      = 'Test code or tested code did not remove its own exception handlers';

    public const EXC_FOREIGN   = 'Test code or tested code removed exception handlers other than its own';

    public static bool $enabled = false;

    /**
     * Per coroutine ID: handlers the coroutine pushed and has not popped, lifted off the shared
     * stack while it is suspended.
     *
     * @var array<int, array{error: list<callable>, exception: list<callable>}>
     */
    private static array $mine = [];

    /**
     * Per coroutine ID: the shared stacks' depths at the start of the current slice.
     *
     * @var array<int, array{error: int, exception: int}>
     */
    private static array $sliceStart = [];

    /**
     * Coroutine ID => how many handlers the coroutine had above its slice's base when it began
     * to wait for the members of a CoroutineGroup; see groupWaitStarting().
     *
     * @var array<int, array{error: int, exception: int}>
     */
    private static array $aboveBase = [];

    /**
     * Per coroutine ID: whether the coroutine popped below its own contribution during a slice.
     *
     * @var array<int, array{error: bool, exception: bool}>
     */
    private static array $foreign = [];

    /**
     * Coroutine IDs that have suspended at least once; see the never-yielded guard above.
     *
     * @var array<int, true>
     */
    private static array $yielded = [];

    /**
     * Coroutine IDs whose handler bookkeeping can no longer be trusted; see the trust guard
     * above.
     *
     * @var array<int, true>
     */
    private static array $untrusted = [];

    /**
     * Per coroutine ID: the handlers of a coroutine that yielded where counit cannot observe it,
     * taken off the shared stacks by the coroutine PHPUnit runs on; see adopt().
     *
     * @var array<int, array{error: list<callable>, exception: list<callable>}>
     */
    private static array $held = [];

    /**
     * Handlers found on the shared stacks when the coroutine PHPUnit runs on resumed, pushed by
     * a coroutine that cannot be told (it ran after a resume counit could not observe).
     *
     * @var array{error: list<callable>, exception: list<callable>}
     */
    private static array $orphans = ['error' => [], 'exception' => []];

    /**
     * The shared stacks' depths below everything runnerSuspended() pushed, while the coroutine
     * PHPUnit runs on is suspended; null while it runs.
     *
     * @var array{error: int, exception: int}|null
     */
    private static ?array $runnerBase = null;

    /**
     * The stand-ins runnerSuspended() pushed for the handlers in $held.
     *
     * @var \WeakMap<\Closure, true>|null
     */
    private static ?\WeakMap $standIns = null;

    /** Set while counit itself takes stand-ins off a stack; see standInReleased(). */
    private static bool $releasing = false;

    /**
     * Counts the observations that put the bookkeeping of $held in doubt: a handler of unknown
     * owner that has left a shared stack (popped by its owner, or by a coroutine that meant the
     * stand-in for its own), or a stand-in popped by a coroutine nothing was kept for.
     */
    private static int $doubts = 0;

    /**
     * The handlers of unknown owner seen on the shared stacks at the last look.
     *
     * @var array{error: list<callable>, exception: list<callable>}
     */
    private static array $unknown = ['error' => [], 'exception' => []];

    /**
     * Handlers of unknown owner that were on the shared stacks when a coroutine finished that
     * could not be told to have registered them: it may have, so a coroutine that finishes later
     * is not their only possible owner. They are never reported.
     *
     * @var array{error: list<callable>, exception: list<callable>}
     */
    private static array $ownerless = ['error' => [], 'exception' => []];

    /** Whether runnerSuspended() put handlers of unknown owner back for the current wait. */
    private static bool $orphansPutBack = false;

    /**
     * Per coroutine ID in $held: the value of $doubts when its handlers were adopted.
     *
     * @var array<int, int>
     */
    private static array $doubtsAtAdoption = [];

    /**
     * Coroutine IDs of the test coroutines that are suspended somewhere counit cannot observe,
     * or running: the only ones that can own a handler of unknown owner.
     *
     * @var array<int, true>
     */
    private static array $unobserved = [];

    /**
     * The shared stacks' depths when PHPUnit started to prepare the test it is running
     * (Test\PreparationStarted, emitted right before PHPUnit takes its own snapshot of the
     * stacks); null between tests. See testPreparing().
     *
     * @var array{error: int, exception: int}|null
     */
    private static ?array $prepared = null;

    /** The ID of the coroutine PHPUnit runs on, as of the first test it prepares. */
    private static int $runner = -1;

    /**
     * The depths the next coroutine to start takes for the base of its first slice instead of
     * the current ones; see bodyOwnsPreparationHandlers().
     *
     * @var array{error: int, exception: int}|null
     */
    private static ?array $inherited = null;

    /**
     * Coroutine IDs whose creator waits for them to finish; see joining().
     *
     * @var array<int, true>
     */
    private static array $joined = [];

    /**
     * Per coroutine ID in $joined: the handlers it still held when it finished, for handBack().
     *
     * @var array<int, array{error: list<callable>, exception: list<callable>}>
     */
    private static array $left = [];

    /**
     * Verdicts PHPUnit already emitted itself, so the deferred pass never repeats one.
     *
     * @var array<string, array<string, true>>
     */
    private static array $alreadyFlagged = [];

    /**
     * @var array<string, list<non-empty-string>> test ID => verdicts to emit at the end of the run
     */
    private static array $verdicts = [];

    /**
     * @var array<string, Test>
     */
    private static array $tests = [];

    /**
     * Remembers a finished test's event-facade Test object; the deferred pass needs it to emit
     * the verdict. Called from the Test\Finished subscriber.
     */
    public static function record(Test $test): void
    {
        self::$tests[$test->id()] = $test;
        self::$prepared           = null;
    }

    /**
     * PHPUnit starts to prepare a test: what the shared stacks hold now is what its snapshot is
     * about to record, and everything pushed from here on is the test's own -- by setUp() and
     * the other before-test hooks on the coroutine PHPUnit runs on, by the body in its own.
     * Called from the Test\PreparationStarted subscriber.
     */
    public static function testPreparing(): void
    {
        if (!self::$enabled) {
            return;
        }

        self::$inherited = null;
        self::$runner    = self::cid();
        self::$prepared  = self::$runnerBase !== null ? null : [
            'error'     => count(self::readErrorHandlers()),
            'exception' => count(self::readExceptionHandlers()),
        ];
    }

    /**
     * The coroutine about to be created runs the body of an automatic-approach test, and its
     * relocated tearDown()/#[After] hooks after it: a handler setUp() registered -- on the
     * coroutine PHPUnit runs on -- is the body's from here on, exactly as one the body registers
     * itself. Without this it stayed on the shared stack as nobody's: PHPUnit found it there at
     * the body's first yield, reported the test and removed it, the body went on without it,
     * and the restore call in tearDown() popped PHPUnit's handler. Called from
     * TestCase::invokeTestMethod(), right before the body's coroutine is created; the new
     * coroutine's first sliceStarted() takes the depths.
     */
    public static function bodyOwnsPreparationHandlers(): void
    {
        self::$inherited = self::$enabled ? self::$prepared : null;
    }

    /**
     * The creator of the coroutine is about to wait for it to finish. What the coroutine still
     * holds then is not reported by counit: the creator goes on in the same test, so the
     * handlers go back on the shared stack (handBack()), where the rest of the test -- a
     * tearDown() PHPUnit invokes itself, for a joined automatic-approach test -- can still
     * remove them and PHPUnit's own check, which is still to come, judges what is left.
     */
    public static function joining(mixed $cid): void
    {
        if (!self::$enabled || !is_int($cid) || $cid <= 0) {
            return;
        }

        self::$joined[$cid] = true;

        // A manual-approach test: the handlers setUp() and the test method registered are on
        // the shared stack as the property of the coroutine PHPUnit runs on, below the
        // converting handler counit is about to put there for the wait, so the body would go
        // on without them. That coroutine does nothing until the body has finished: they are
        // the body's for the wait. (The body of an automatic-approach test has them already.)
        $me = self::cid();
        if (self::$prepared === null || self::$runnerBase !== null || $me !== self::$runner) {
            return;
        }

        // Suspended where counit observes it, or adopted; otherwise it has finished.
        $observed = isset(self::$mine[$cid]) && !isset(self::$untrusted[$cid]);
        if (!$observed && !isset(self::$untrusted[$cid])) {
            return;
        }

        $error = array_slice(self::readErrorHandlers(), self::$prepared['error']);
        foreach ($error as $ignored) {
            restore_error_handler();
        }

        $exception = array_slice(self::readExceptionHandlers(), self::$prepared['exception']);
        foreach ($exception as $ignored) {
            restore_exception_handler();
        }

        if ($error === [] && $exception === []) {
            return;
        }

        if ($observed) {
            self::$mine[$cid] = [
                'error'     => array_merge($error, self::$mine[$cid]['error']),
                'exception' => array_merge($exception, self::$mine[$cid]['exception']),
            ];

            return;
        }

        self::$held[$cid] = [
            'error'     => array_merge($error, self::$held[$cid]['error'] ?? []),
            'exception' => array_merge($exception, self::$held[$cid]['exception'] ?? []),
        ];
        self::$doubtsAtAdoption[$cid] ??= self::$doubts;
    }

    /**
     * The creator's wait is over and it runs again: put back what the joined coroutine left.
     */
    public static function handBack(mixed $cid): void
    {
        if (!is_int($cid)) {
            return;
        }

        $left = self::$left[$cid] ?? null;
        unset(self::$joined[$cid], self::$left[$cid]);

        foreach ($left['error'] ?? [] as $handler) {
            set_error_handler($handler);
        }

        foreach ($left['exception'] ?? [] as $handler) {
            set_exception_handler($handler);
        }
    }

    /**
     * One of PHPUnit's own handler verdicts (a never-yielded or joined test), so the deferred
     * pass does not repeat it. Called from the Test\ConsideredRisky subscriber.
     */
    public static function markFlagged(string $testId, string $message): void
    {
        if (in_array($message, [self::ERROR_LEAK, self::ERROR_FOREIGN, self::EXC_LEAK, self::EXC_FOREIGN], true)) {
            self::$alreadyFlagged[$testId][$message] = true;
        }
    }

    /**
     * A test coroutine starts, or resumes at an observation point: put back whatever it had
     * pushed before it yielded, and record the shared stacks' base depths for the new slice.
     */
    public static function sliceStarted(): void
    {
        if (!self::$enabled) {
            return;
        }

        // Meant for the first slice of the coroutine created next, which is this one.
        $inherited       = self::$inherited;
        self::$inherited = null;

        $cid = self::cid();
        if ($cid <= 0 || isset(self::$untrusted[$cid])) {
            return;
        }

        if (!Attribution::sliceIsTrustworthy()) {
            self::distrust($cid);

            return;
        }

        foreach (self::$mine[$cid]['error'] ?? [] as $handler) {
            set_error_handler($handler);
        }

        foreach (self::$mine[$cid]['exception'] ?? [] as $handler) {
            set_exception_handler($handler);
        }

        self::$sliceStart[$cid] = [
            'error'     => count(self::readErrorHandlers()) - count(self::$mine[$cid]['error'] ?? []),
            'exception' => count(self::readExceptionHandlers()) - count(self::$mine[$cid]['exception'] ?? []),
        ];

        // What setUp() registered for this test is the body's own; see
        // bodyOwnsPreparationHandlers().
        if ($inherited !== null) {
            self::$sliceStart[$cid] = [
                'error'     => min(self::$sliceStart[$cid]['error'], $inherited['error']),
                'exception' => min(self::$sliceStart[$cid]['exception'], $inherited['exception']),
            ];
        }

        // They are on the shared stacks again, and the coroutine may pop them: nothing is lifted
        // on its behalf until its next sliceEnded(). Until then it may also yield and resume
        // without counit seeing it.
        unset(self::$mine[$cid]);
        self::$unobserved[$cid] = true;
    }

    /**
     * Back on the creating coroutine, right after Coroutine::create() returned: the new
     * coroutine has finished, or it has yielded. When it yielded where counit cannot observe it
     * (hooked network/DB IO, a fully-qualified \sleep()), its handlers are still on the shared
     * stacks, where PHPUnit is about to find them, report the test and remove them -- for the
     * common "set a handler, do the IO, restore the handler" shape, a false verdict and a
     * handler that is gone when the IO fails. Nothing else has run since the coroutine started,
     * so everything above its starting depths is provably its own: the coroutine PHPUnit runs
     * on lifts it here, on the coroutine's behalf.
     *
     * Such a coroutine cannot be given its handlers back when it resumes, because nothing sees
     * it resume. But it can only resume while the coroutine PHPUnit runs on is suspended, so
     * that one puts a stand-in on the stack for every handler kept here (runnerSuspended()) and
     * takes them off when it resumes (runnerResuming()). The stand-ins are interchangeable:
     * each hands an error to the handler kept for the coroutine it is raised in, or to counit's
     * converting handler when there is none, so no coroutine sees another's handler however
     * many wait at once. A coroutine that restores "its" handler pops whichever stand-in is on
     * top; the stand-in's release says which coroutine did it (standInReleased()), and that
     * coroutine's kept handler is dropped. What is still kept when a coroutine finishes is its
     * leak.
     */
    public static function adopt(mixed $cid): void
    {
        // Not taken when the coroutine could not be created.
        self::$inherited = null;

        // Only for a coroutine the one PHPUnit runs on created: a nested one can resume while
        // its creator runs, where no stand-in is on the stack.
        if (!self::$enabled || !is_int($cid) || self::$runnerBase !== null) {
            return;
        }

        // No starting depths: finished, or never trusted. Yielded: it lifted its own handlers.
        if (!isset(self::$sliceStart[$cid]) || isset(self::$yielded[$cid]) || isset(self::$untrusted[$cid])) {
            return;
        }

        $base = self::$sliceStart[$cid];
        // Its next resume cannot be observed either.
        self::distrust($cid);

        $error = self::readErrorHandlers();
        for ($i = count($error); $i > $base['error']; $i--) {
            restore_error_handler();
        }

        $exception = self::readExceptionHandlers();
        for ($i = count($exception); $i > $base['exception']; $i--) {
            restore_exception_handler();
        }

        if (count($error) > $base['error'] || count($exception) > $base['exception']) {
            self::$held[$cid] = [
                'error'     => array_slice($error, $base['error']),
                'exception' => array_slice($exception, $base['exception']),
            ];
            self::$doubtsAtAdoption[$cid] = self::$doubts;
        }
    }

    /**
     * A test's coroutine is about to wait for the members of a CoroutineGroup. Its handlers stay
     * on the shared stacks for the members to use, so the slice does not end -- but the wait is
     * a yield all the same, and the stacks below the test's handlers change during it: counit's
     * converting handler and PHPUnit's own come and go with the coroutine PHPUnit runs on (two
     * handlers deep while PHPUnit waits inside a test, one during the end-of-run drain). The
     * slice's base depth was then compared with another stack than it was taken from: a test
     * that waited for a group from another test's join into the drain was reported for
     * "removed error handlers other than its own". groupWaitEnded() takes the base again,
     * keeping the number of handlers the coroutine had above it.
     *
     * What a member removes from below the test's own handlers during the wait is not seen
     * any more: no verdict rather than a false one.
     */
    public static function groupWaitStarting(): void
    {
        $cid = self::cid();
        if (!self::$enabled || $cid <= 0 || isset(self::$untrusted[$cid]) || !isset(self::$sliceStart[$cid])) {
            return;
        }

        self::$aboveBase[$cid] = [
            'error'     => max(0, count(self::readErrorHandlers()) - self::$sliceStart[$cid]['error']),
            'exception' => max(0, count(self::readExceptionHandlers()) - self::$sliceStart[$cid]['exception']),
        ];
    }

    public static function groupWaitEnded(): void
    {
        $cid   = self::cid();
        $above = self::$aboveBase[$cid] ?? null;
        unset(self::$aboveBase[$cid]);

        if (!self::$enabled || $above === null || isset(self::$untrusted[$cid]) || !isset(self::$sliceStart[$cid])) {
            return;
        }

        self::$sliceStart[$cid] = [
            'error'     => max(0, count(self::readErrorHandlers()) - $above['error']),
            'exception' => max(0, count(self::readExceptionHandlers()) - $above['exception']),
        ];
    }

    /**
     * The coroutine PHPUnit runs on is about to yield, and counit's converting handler is on
     * the stack (see Diagnostics::suspended(), the caller): put what tests registered after a
     * resume counit could not observe back on top of it, and one stand-in for every handler
     * kept for a coroutine. See adopt().
     */
    public static function runnerSuspended(): void
    {
        if (!self::$enabled) {
            return;
        }

        self::$runnerBase = ['error' => count(self::readErrorHandlers()), 'exception' => count(self::readExceptionHandlers())];

        foreach (self::$orphans['error'] as $handler) {
            set_error_handler($handler);
        }

        foreach (self::$orphans['exception'] as $handler) {
            set_exception_handler($handler);
        }

        self::$orphansPutBack = self::$orphans !== ['error' => [], 'exception' => []];
        self::$unknown        = self::$orphans;
        self::$orphans        = ['error' => [], 'exception' => []];

        foreach (self::$held as $handlers) {
            foreach ($handlers['error'] as $ignored) {
                set_error_handler(self::standIn('error'));
            }

            foreach ($handlers['exception'] as $ignored) {
                set_exception_handler(self::standIn('exception'));
            }
        }
    }

    /**
     * The coroutine PHPUnit runs on has been resumed, and Diagnostics::resumed(), the caller, is
     * about to pop counit's converting handler: lift everything above it first. Every coroutine
     * whose yields counit observes has lifted its own handlers, so what is left are the
     * stand-ins, and handlers registered after a resume counit could not observe, whose owner
     * cannot be told. PHPUnit and the tests it starts next see neither; the latter are put back
     * the next time this coroutine yields.
     */
    public static function runnerResuming(): void
    {
        if (self::$runnerBase === null) {
            return;
        }

        self::lookForUnknownHandlers('error', false);
        self::lookForUnknownHandlers('exception', false);

        $base             = self::$runnerBase;
        self::$runnerBase = null;
        self::$releasing  = true;

        try {
            $error = array_slice(self::readErrorHandlers(), $base['error']);
            foreach ($error as $ignored) {
                restore_error_handler();
            }

            $exception = array_slice(self::readExceptionHandlers(), $base['exception']);
            foreach ($exception as $ignored) {
                restore_exception_handler();
            }

            self::$orphans = [
                'error'     => array_values(array_filter($error, static fn (callable $handler): bool => !self::isStandIn($handler))),
                'exception' => array_values(array_filter($exception, static fn (callable $handler): bool => !self::isStandIn($handler))),
            ];
            unset($error, $exception, $ignored);
        } finally {
            self::$releasing = false;
        }

        if (self::$orphans !== ['error' => [], 'exception' => []]) {
            // No test coroutine is left that could have registered them and could still remove
            // them: a leak of a test that has finished. It cannot be reported (several
            // coroutines may have run unobserved), but it ends here, as it does when PHPUnit
            // removes a leaked handler after its test.
            if (self::$unobserved === []) {
                self::$orphans = ['error' => [], 'exception' => []];
            }
        }

        if (self::$orphans === ['error' => [], 'exception' => []]) {
            self::$ownerless = ['error' => [], 'exception' => []];
        }
    }

    /**
     * The handler kept for the running coroutine, if any: what a stand-in hands an error or an
     * uncaught exception to.
     *
     * @param 'error'|'exception' $kind
     */
    public static function heldHandler(string $kind): ?callable
    {
        $handlers = self::$held[self::cid()][$kind] ?? [];

        return $handlers === [] ? null : $handlers[count($handlers) - 1];
    }

    /**
     * A stand-in left a stack and was freed (HandlerSlot::__destruct()). Unless counit took it
     * off itself, the running coroutine has restored the previous handler: the one kept for it
     * is gone, as the coroutine intended.
     *
     * @param 'error'|'exception' $kind
     */
    public static function standInReleased(string $kind): void
    {
        if (self::$releasing) {
            return;
        }

        $cid  = self::cid();
        $kept = self::$held[$cid][$kind] ?? [];
        if ($kept === []) {
            // Popped by a coroutine nothing is kept for: it meant a handler of its own, which
            // is not where it expected it.
            self::$doubts++;

            return;
        }

        array_pop($kept);
        self::$held[$cid][$kind] = $kept;
    }

    /**
     * The coroutine is about to yield (or has finished): lift its own handlers -- everything
     * above the slice's base depth -- off the shared stack, so PHPUnit's snapshot/restore and
     * every other coroutine see only the baseline. A depth below the base records the
     * "removed ... other than its own" verdict.
     */
    public static function sliceEnded(): void
    {
        if (!self::$enabled) {
            return;
        }

        $cid = self::cid();
        if ($cid <= 0 || isset(self::$untrusted[$cid]) || !isset(self::$sliceStart[$cid])) {
            return;
        }

        if (!Attribution::sliceIsTrustworthy()) {
            self::distrust($cid);

            return;
        }

        self::$yielded[$cid] = true;
        // From here to its sliceStarted() the coroutine cannot run without counit seeing it.
        unset(self::$unobserved[$cid]);

        $base = self::$sliceStart[$cid];

        $error = self::readErrorHandlers();
        if (count($error) > $base['error']) {
            self::$mine[$cid]['error'] = array_slice($error, $base['error']);

            for ($i = count($error); $i > $base['error']; $i--) {
                restore_error_handler();
            }
        } elseif (count($error) < $base['error']) {
            self::$mine[$cid]['error']    = [];
            self::$foreign[$cid]['error'] = true;
        } else {
            self::$mine[$cid]['error'] = [];
        }

        $exception = self::readExceptionHandlers();
        if (count($exception) > $base['exception']) {
            self::$mine[$cid]['exception'] = array_slice($exception, $base['exception']);

            for ($i = count($exception); $i > $base['exception']; $i--) {
                restore_exception_handler();
            }
        } elseif (count($exception) < $base['exception']) {
            self::$mine[$cid]['exception']    = [];
            self::$foreign[$cid]['exception'] = true;
        } else {
            self::$mine[$cid]['exception'] = [];
        }
    }

    /**
     * The coroutine has finished for good: whatever it still holds is its leak. The verdicts are
     * recorded for the end-of-run emit and the coroutine's bookkeeping is dropped.
     */
    public static function coroutineFinished(?string $testId): void
    {
        if (!self::$enabled) {
            return;
        }

        $cid = self::cid();
        if ($cid <= 0) {
            return;
        }

        unset(self::$unobserved[$cid]);

        if (isset(self::$untrusted[$cid])) {
            $messages     = [];
            $attributable = self::$unobserved === [] && !self::$orphansPutBack;
            // A handler of unknown owner on a shared stack was registered after a resume counit
            // could not observe. It is this coroutine's leak when no other one can have done
            // that; otherwise it stays, for its owner to remove. "No other one" includes those
            // that have finished: a handler that was there when one of them ended, unattributed,
            // may be that one's leak, and blaming this coroutine for it would accuse a bystander.
            $leaked = [];
            foreach (['error', 'exception'] as $kind) {
                $found = self::lookForUnknownHandlers($kind, $attributable);

                if ($attributable) {
                    $leaked[$kind] = array_values(array_filter($found, static fn (callable $handler): bool => !in_array($handler, self::$ownerless[$kind], true)));
                } else {
                    $leaked[$kind]          = [];
                    self::$ownerless[$kind] = $found;
                }
            }

            // What is still kept for the coroutine it never removed: its leak. The stand-ins
            // go with it. Silence where that is not proven: the coroutine may have popped a
            // handler of unknown owner where it meant its own.
            $left = ['error' => [], 'exception' => []];
            if (isset(self::$held[$cid])) {
                $proven = self::$doubts === self::$doubtsAtAdoption[$cid];

                foreach (['error' => self::ERROR_LEAK, 'exception' => self::EXC_LEAK] as $kind => $message) {
                    if (self::$held[$cid][$kind] !== []) {
                        self::removeStandIns($kind, count(self::$held[$cid][$kind]));

                        if ($proven) {
                            $messages[] = $message;
                        }

                        // Handed back to a creator that waits even where it is not proven: its
                        // own handlers are among them.
                        $left[$kind] = self::$held[$cid][$kind];
                    }
                }
            }

            foreach (['error' => self::ERROR_LEAK, 'exception' => self::EXC_LEAK] as $kind => $message) {
                if ($leaked[$kind] !== []) {
                    $messages[]  = $message;
                    $left[$kind] = array_merge($left[$kind], $leaked[$kind]);
                }
            }

            // A joined coroutine's leak is handed back to its creator instead; see joining().
            if (isset(self::$joined[$cid])) {
                self::$left[$cid] = $left;
                $messages         = [];
            }

            if ($testId !== null && $messages !== []) {
                self::$verdicts[$testId] = array_merge(self::$verdicts[$testId] ?? [], array_values(array_unique($messages)));
            }

            unset(self::$doubtsAtAdoption[$cid], self::$held[$cid], self::$untrusted[$cid], self::$mine[$cid], self::$sliceStart[$cid], self::$foreign[$cid], self::$yielded[$cid]);

            return;
        }

        // Never yielded: leave both stacks exactly as the body left them and let PHPUnit's own
        // snapshot/restore reach the verdict, natively and in the right place.
        if (!isset(self::$yielded[$cid])) {
            unset(self::$mine[$cid], self::$sliceStart[$cid], self::$foreign[$cid]);

            return;
        }

        self::sliceEnded();

        // A joined coroutine's leak is handed back to its creator instead; see joining().
        if (isset(self::$joined[$cid])) {
            self::$left[$cid] = ['error' => self::$mine[$cid]['error'] ?? [], 'exception' => self::$mine[$cid]['exception'] ?? []];
            unset(self::$mine[$cid]);
        }

        if ($testId !== null) {
            $messages = [];

            if ((self::$mine[$cid]['error'] ?? []) !== []) {
                $messages[] = self::ERROR_LEAK;
            }

            if (self::$foreign[$cid]['error'] ?? false) {
                $messages[] = self::ERROR_FOREIGN;
            }

            if ((self::$mine[$cid]['exception'] ?? []) !== []) {
                $messages[] = self::EXC_LEAK;
            }

            if (self::$foreign[$cid]['exception'] ?? false) {
                $messages[] = self::EXC_FOREIGN;
            }

            if ($messages !== []) {
                self::$verdicts[$testId] = array_merge(self::$verdicts[$testId] ?? [], $messages);
            }
        }

        unset(self::$mine[$cid], self::$sliceStart[$cid], self::$foreign[$cid], self::$yielded[$cid]);
    }

    /**
     * Emits the recorded verdicts through PHPUnit's own risky event -- honored by the risky
     * listing, the summary's Risky count and the --fail-on-risky exit code, because the result
     * collector is only read after the extension's ExecutionFinished subscriber returns. Called
     * from CounitExtension, after the drain.
     */
    public static function emitDeferred(): void
    {
        foreach (self::$verdicts as $testId => $messages) {
            $test = self::$tests[$testId] ?? null;

            if ($test === null) {
                continue;
            }

            foreach (array_unique($messages) as $message) {
                if (isset(self::$alreadyFlagged[$testId][$message])) {
                    continue;
                }

                EventFacade::emitter()->testConsideredRisky($test, $message);
            }

            LateProgress::note($test);
        }

        self::$verdicts = [];
    }

    /**
     * @return list<callable>
     */
    private static function readErrorHandlers(): array
    {
        $stack = [];

        while (true) {
            $previous = set_error_handler(static fn (): bool => false);
            restore_error_handler();

            if ($previous === null) {
                break;
            }

            $stack[] = $previous;
            restore_error_handler();
        }

        $stack = array_reverse($stack);

        foreach ($stack as $handler) {
            if (is_callable($handler)) { // @phpstan-ignore function.alreadyNarrowedType
                set_error_handler($handler);
            }
        }

        return $stack;
    }

    /**
     * @return list<callable>
     */
    private static function readExceptionHandlers(): array
    {
        $stack = [];

        while (true) {
            $previous = set_exception_handler(static function (\Throwable $t): void {});
            restore_exception_handler();

            if ($previous === null) {
                break;
            }

            $stack[] = $previous;
            restore_exception_handler();
        }

        $stack = array_reverse($stack);

        foreach ($stack as $handler) {
            if (is_callable($handler)) { // @phpstan-ignore function.alreadyNarrowedType
                set_exception_handler($handler);
            }
        }

        return $stack;
    }

    /**
     * @param 'error'|'exception' $kind
     */
    private static function standIn(string $kind): \Closure
    {
        $standIn = Diagnostics::standInHandler(new HandlerSlot($kind));

        self::$standIns ??= new \WeakMap();
        self::$standIns[$standIn] = true;

        return $standIn;
    }

    private static function isStandIn(mixed $handler): bool
    {
        return $handler instanceof \Closure && isset(self::$standIns[$handler]);
    }

    /**
     * Takes $count stand-ins off a shared stack, leaving everything else in place.
     *
     * @param 'error'|'exception' $kind
     */
    private static function removeStandIns(string $kind, int $count): void
    {
        self::rebuild($kind, static function (callable $handler) use (&$count): bool {
            if ($count === 0 || !self::isStandIn($handler)) {
                return true;
            }

            $count--;

            return false;
        });
    }

    /**
     * Looks at a shared stack for handlers that are not stand-ins, above what the coroutine
     * PHPUnit runs on left there. One that was there at the last look and is gone puts what is
     * kept for every coroutine in doubt. With $remove, those found are taken off.
     *
     * @param 'error'|'exception' $kind
     * @return list<callable> those found
     */
    private static function lookForUnknownHandlers(string $kind, bool $remove): array
    {
        if (self::$runnerBase === null) {
            return [];
        }

        $found = [];

        self::rebuild($kind, static function (callable $handler) use (&$found, $remove): bool {
            if (self::isStandIn($handler)) {
                return true;
            }

            $found[] = $handler;

            return !$remove;
        });

        foreach (self::$unknown[$kind] as $handler) {
            if (!in_array($handler, $found, true)) {
                self::$doubts++;

                break;
            }
        }

        self::$unknown[$kind] = $remove ? [] : $found;

        return $found;
    }

    /**
     * Rewrites the part of a shared stack above what the coroutine PHPUnit runs on left there,
     * keeping the handlers $keep accepts. A no-op while that coroutine runs.
     *
     * @param 'error'|'exception' $kind
     * @param callable(callable): bool $keep
     */
    private static function rebuild(string $kind, callable $keep): void
    {
        if (self::$runnerBase === null) {
            return;
        }

        $above = array_slice($kind === 'error' ? self::readErrorHandlers() : self::readExceptionHandlers(), self::$runnerBase[$kind]);
        $kept  = array_values(array_filter($above, $keep));

        if (count($kept) === count($above)) {
            return;
        }

        self::$releasing = true;

        try {
            for ($i = count($above); $i > 0; $i--) {
                $kind === 'error' ? restore_error_handler() : restore_exception_handler();
            }

            foreach ($kept as $handler) {
                $kind === 'error' ? set_error_handler($handler) : set_exception_handler($handler);
            }

            unset($above, $kept, $handler);
        } finally {
            self::$releasing = false;
        }
    }

    /**
     * Stops tracking this coroutine. Nothing is lifted on its behalf at this point (a running
     * coroutine has its handlers on the shared stacks), so there is nothing to put back.
     */
    private static function distrust(int $cid): void
    {
        self::$untrusted[$cid] = true;

        unset(self::$mine[$cid], self::$sliceStart[$cid], self::$foreign[$cid]);
    }

    private static function cid(): int
    {
        // The is_int() check exists for PHPStan only: swoole/ide-helper types getCid() as mixed.
        $cid = Coroutine::getCid();

        return is_int($cid) ? $cid : -1;
    }
}
