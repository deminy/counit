<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Event\Code\ClassMethod;
use PHPUnit\Event\Code\ThrowableBuilder;
use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\IncompleteTest;
use PHPUnit\Framework\SkippedTest;
use PHPUnit\Framework\SkippedWithMessageException;
use PHPUnit\Framework\TestCase as BaseTestCase;
use PHPUnit\Runner\HookMethod;
use PHPUnit\Runner\HookMethodCollection;
use Swoole\Constant;
use Swoole\Coroutine;

/**
 * The automatic approach's base class: extend it instead of PHPUnit\Framework\TestCase and your
 * time/IO-bound tests run concurrently under the counit runner, with no other code changes.
 *
 * @coversNothing
 */
class TestCase extends BaseTestCase
{
    /**
     * A method name no test class declares. Pointing a class's "after" hook collection at it makes
     * PHPUnit's own hook invoker skip the whole after-test phase (its skip rule drops any name the
     * class does not declare), which is what allows the relocated hooks to run inside the test's
     * coroutine instead. See takeOverAfterTestHooks().
     */
    private const AFTER_HOOKS_SUPPRESSED = '__counitAfterTestHooksRunInsideTheCoroutine';

    /**
     * The generations of PHPUnit's rules for a Throwable thrown by an after-test hook (tearDown()
     * and #[After] methods), which invokeRelocatedAfterTestHooks() must mirror; see
     * afterTestHookRules(). In every generation PHPUnit stops calling the remaining hooks at the
     * first hook that fails or errors.
     *
     * Original rules: a skip does not stop the remaining hooks (a later hook's Throwable replaces
     * it), and a skip or an incomplete counts as a test failure.
     */
    private const AFTER_HOOK_RULES_ORIGINAL = 1;

    /**
     * As of PHPUnit 12.5.40 / 13.4.3: a skip also stops the remaining hooks; it still counts as a
     * test failure.
     */
    private const AFTER_HOOK_RULES_SKIP_STOPS = 2;

    /**
     * As of PHPUnit 12.5.43 / 13.4.6: a skip or an incomplete stops the remaining hooks and is
     * reported as such; a failed PHP assert() counts as a failure; and a hook's outcome counts only
     * when the test body passed (or, for a failure or an error, when the body skipped the test).
     */
    private const AFTER_HOOK_RULES_OUTCOME_AWARE = 3;

    /**
     * @var array<string, mixed>
     */
    protected static array $coroutineOptions = [];

    /**
     * Cached result of afterTestHookRules().
     */
    private static ?int $afterTestHookRules = null;

    /**
     * Cached result of markingInAfterTestHookIsDeprecated().
     */
    private static ?bool $markingInAfterTestHookIsDeprecated = null;

    /**
     * Per concrete test class: the after-test hook methods (tearDown() and #[After] methods, in
     * PHPUnit's invocation order) that counit took over from PHPUnit and runs inside the test's
     * coroutine instead. An empty list means there was nothing to take over -- or the takeover
     * failed, in which case PHPUnit's own (too early) invocation was left fully intact.
     *
     * @var array<class-string, list<non-empty-string>>
     */
    private static array $relocatedAfterHooks = [];

    /**
     * Per concrete test class whose after-test hooks were successfully taken over: the cached
     * hook collection object, its original private method list, and whether PHPUnit's own
     * invocation is currently suppressed. Kept so the suppression can be flipped per test: a
     * joined #[Depends] producer hands the hooks back to PHPUnit for its own run (see
     * setAfterTestHookSuppression()), and the next test of the class re-suppresses them.
     *
     * @var array<class-string, array{collection: HookMethodCollection, original: mixed, suppressed: bool}>
     */
    private static array $takenOverAfterHookState = [];

    /**
     * Whether the most recently prepared test reached invokeTestMethod(). Cleared at each test's
     * PreparationStarted event (see CounitExtension), set again when the body is invoked; a test
     * still false when its verdict is emitted was aborted during preparation -- setUp() or another
     * before-test hook threw or skipped -- and needs its after-test hooks handed back to PHPUnit
     * (see handleAbortedTestPreparation()). Tests run sequentially through runBare() on the main
     * coroutine, so one flag suffices; true initially and after every handling, so verdict events
     * that never had a preparation (e.g. a test skipped over a failed dependency) are ignored.
     */
    private static bool $currentTestBodyInvoked = true;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (Helper::isCoroutineFriendly()) {
            static::$coroutineOptions = Coroutine::getOptions() ?? [];
            // Swoole only honors hook flags configured before the coroutine scheduler starts (the
            // `counit` script sets the authoritative value; see Helper::coroutineHookFlags()), so
            // this call is a no-op on current Swoole versions -- it is kept so the intended flags
            // are stated wherever coroutine options are touched, should that behavior change.
            Coroutine::set([Constant::OPTION_HOOK_FLAGS => Helper::coroutineHookFlags()]);
        }
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        if (Helper::isCoroutineFriendly() && static::$coroutineOptions !== []) {
            Coroutine::set(static::$coroutineOptions);
        }
        parent::tearDownAfterClass();
    }

    /**
     * Clears the body-invoked marker at the start of each test's preparation phase; see
     * $currentTestBodyInvoked.
     *
     * @internal called by CounitExtension at the Test\PreparationStarted event; not part of
     *           counit's public API
     */
    public static function markTestPreparationStarted(): void
    {
        self::$currentTestBodyInvoked = false;
    }

    /**
     * Reacts to a test's verdict (errored/failed/skipped/incomplete) being emitted while its body
     * never reached invokeTestMethod(): the test was aborted during preparation -- setUp() or
     * another before-test hook threw or skipped. Such a test never started a coroutine, so the
     * relocated replay of its taken-over after-test hooks would never run; instead, the class's
     * original hook list is restored here. runBare() emits the verdict BEFORE its native
     * after-test hook phase, so PHPUnit then runs the real hooks itself -- synchronously, with
     * its exact blocking semantics: tearDown() still runs, a Throwable it raises is swallowed
     * when the test already errored, and turns a test its setUp() merely skipped into an error.
     * The class's next test re-suppresses the hooks through the lazy takeover path.
     *
     * @internal called by CounitExtension at the Test\Errored/Failed/Skipped/MarkedIncomplete
     *           events; not part of counit's public API
     *
     * @param class-string $className
     */
    public static function handleAbortedTestPreparation(string $className): void
    {
        if (self::$currentTestBodyInvoked || !isset(self::$takenOverAfterHookState[$className])) {
            return;
        }

        // The same aborted test can emit a second verdict event (a restored tearDown() throwing
        // after a setUp() skip re-errors the test); handle only the first.
        self::$currentTestBodyInvoked = true;

        // Cannot realistically fail (see setAfterTestHookSuppression()); if it ever does, this
        // one test loses its after-test hooks -- degrading to the pre-restore behavior, never
        // running anything twice.
        self::setAfterTestHookSuppression(false, $className);
    }

    /**
     * Puts the after-test hook takeover back into a clean, consistent state after PHPUnit
     * restored a #[BackupStaticProperties] snapshot. counit's classes are user-defined and not on
     * PHPUnit's exclude list, so such a snapshot captures $takenOverAfterHookState and
     * $relocatedAfterHooks -- and the restore replaces them with serialize()/unserialize()
     * CLONES: the 'collection' entries no longer refer to the HookMethodCollection objects
     * PHPUnit's own HookMethods cache holds (those, being PHPUnit-namespaced, are excluded from
     * the snapshot and keep whatever method list was last written to them). Left alone, the next
     * suppression flip would act on the dead clones while the real collections keep their stale
     * lists -- concretely: after a joined backed-up test (whose join hands the hooks back to the
     * native invocation), tearDown() would run twice for every later test of the class, once
     * natively and once through the relocated replay.
     *
     * The repair: point every taken-over class's REAL collection (re-fetched through PHPUnit's
     * cache) back at its original method list, then forget all takeover state, so each class's
     * next test re-derives the takeover from scratch through the lazy path. Idempotent, and
     * correct regardless of whether the restored state predates or postdates the takeover of any
     * given class (a first-of-class backed-up test leaves no entry at all -- its join already
     * restored the native invocation, which is exactly the state the lazy path expects).
     *
     * @internal called by CounitExtension at the Test\Finished event of a test that backed up
     *           static properties; not part of counit's public API
     */
    public static function repairAfterStaticRestore(): void
    {
        foreach (self::$takenOverAfterHookState as $className => $state) {
            // Always true (only TestCase subclasses ever register state); narrows the key for
            // PHPUnit's class-string<TestCase> parameter type.
            if (!is_subclass_of($className, BaseTestCase::class)) {
                continue;
            }

            try {
                $collection = Helper::hookMethods($className)['after'];
                (new \ReflectionProperty(HookMethodCollection::class, 'hookMethods'))->setValue($collection, $state['original']);
            } catch (\Throwable) {
                // Leave that class alone: its next takeover attempt self-checks and degrades
                // loudly (see takeOverAfterTestHooks()) rather than silently double-running or
                // dropping hooks.
            }
        }

        self::$takenOverAfterHookState = [];
        self::$relocatedAfterHooks     = [];
    }

    /**
     * {@inheritDoc}
     *
     * PHPUnit 10+ made TestCase::runBare() final, so the per-test coroutine wrapping is now
     * applied through invokeTestMethod() (added in PHPUnit 13), the sanctioned hook for
     * customizing test method invocation. This wraps the test method itself; setUp() runs outside
     * the coroutine, while the after-test hooks -- tearDown() and #[After] methods -- are taken
     * over from PHPUnit and run inside the coroutine, right after the test body (see
     * takeOverAfterTestHooks()). See Counit::create() for how a Throwable thrown by the wrapped
     * test method -- whether synchronously or after a sleep()/IO yield -- is handled without
     * crashing the process or letting a real failure silently pass as "OK".
     *
     * @param array<mixed> $testArguments
     */
    #[\Override]
    protected function invokeTestMethod(string $methodName, array $testArguments): mixed
    {
        // Reaching this method means the test survived its whole preparation phase (setUp() and
        // the other before-test hooks); see handleAbortedTestPreparation() for the tests that
        // do not.
        self::$currentTestBodyInvoked = true;

        // Also here, not only in CounitExtension::bootstrap(): the child process of a
        // process-isolated test does not bootstrap the extension, and runs the body blocking.
        Helper::hideFramesFromStackTraces();

        // A time-limited run: PHPUnit runs outside the scheduler; see Helper::timeLimitedRun().
        if (Helper::$schedulerPerTest && !Helper::isCoroutineFriendly()) {
            return Helper::inOwnScheduler(fn (): mixed => $this->invokeTestMethod($methodName, $testArguments));
        }

        if (Helper::isCoroutineFriendly()) {
            // Deliberately lazy: runBare() (final) captured the per-class hook *collection
            // objects* before the test started, so mutating a collection here still affects the
            // ones it holds -- and doing it here, rather than in setUpBeforeClass(), keeps the
            // takeover independent of consumers remembering to call parent::setUpBeforeClass().
            self::takeOverAfterTestHooks();

            // The second argument requests one assertion credit for this test. That suppresses
            // the "This test did not perform any assertions" warning (the test's real assertions
            // usually run after PHPUnit has already read its count; see Counit::create()) without
            // using expectNotToPerformAssertions(), which would instead flag the test as risky
            // whenever one of its assertions happens to run early. Counit::create() declines the
            // credit for a test that declares -- through #[DoesNotPerformAssertions] or
            // expectNotToPerformAssertions() -- that it performs no assertions, so such tests are
            // not falsely reported as risky. Applied credits are subtracted again from the run's
            // total by CounitExtension's end-of-run correction.
            // A test something #[Depends] on cannot be allowed to merely start here: PHPUnit
            // records its return value and its verdict into PassedTests at the end of runBare()
            // -- which, with the body still in flight, would be null and "passed" -- and resolves
            // the dependent's input from there in TestCase::run(), before any counit seam. So a
            // producer's coroutine is joined before returning: its dependents see the real value,
            // and a producer that only fails after a yield skips them exactly as in blocking mode.
            // It costs that one test its own concurrency; every other test still overlaps with it,
            // including while it waits.
            // A run with --enforce-time-limit active takes the same join, for EVERY test: PHPUnit
            // times a limited test by wrapping runBare() in a pcntl_alarm() guard, so the body
            // must have truly finished before this method returns for the measured window -- and
            // the alarm's SIGALRM, which is delivered to whichever coroutine resumes first -- to
            // be correct. The run is serialized for the duration; see TimeLimit.
            // A test PHPUnit brackets with a global-state snapshot (#[BackupGlobals],
            // #[BackupStaticProperties], the equivalent configuration, or
            // #[WithEnvironmentVariable]) is joined too, so the restore -- issued by runBare()
            // right before it returns -- follows the real body and the natively-run after-test
            // hooks. The other half of that support, draining all in-flight coroutines BEFORE
            // the snapshot, lives in CounitExtension's PreparationStarted subscriber; see
            // GlobalState for the whole design.
            // A test class that customizes PHPUnit's post-condition phase -- an overridden
            // assertPostConditions(), or any #[PostCondition] method -- has every one of its
            // tests joined as well: runBare() invokes those hooks right after this method
            // returns, so without the join they would inspect the test while its body is still
            // in flight, and a throwing hook could not fail the test natively. See
            // PostConditions.
            // A run with --disallow-test-output active joins every test too: the
            // unexpected-output risky check reads the test's captured output right after
            // runBare(), and only a joined body's output can be replayed into PHPUnit's buffer
            // in time (Swoole gives each coroutine its own output-buffer stack -- see
            // OutputCapture). The run serializes for the duration; see OutputExpectations.
            // A run with a verdict-sequencing option active (--stop-on-*, --repeat, --retry)
            // joins every test as well: PHPUnit decides between tests from the verdicts it has
            // so far, and only a joined test's verdict is final before that decision. The run
            // serializes for the duration; see VerdictSequencing. A test carrying #[Repeat] or
            // #[Retry] takes the same join for its own repetitions/attempts only.
            if (DependencyMap::isProducer(static::class, $this->name())
                || TimeLimit::enforcedForRun()
                || OutputExpectations::disallowedForRun()
                || CoverageContribution::requiredForRun()
                || VerdictSequencing::activeForRun()
                || VerdictSequencing::iteratesTest($this)
                || GlobalState::isBackedUp(static::class, $this->name())
                || PostConditions::isCustomizedFor(static::class)) {
                // The body will have fully run before this method returns, so PHPUnit's own
                // after-test hook timing is correct again for this one test: hand the hooks back
                // to the native invocation, which also restores its exact error semantics -- a
                // throwing tearDown() errors the test natively, instead of being reported after
                // the end-of-run drain as the relocated replay must. The next test of the class
                // re-suppresses the hooks through the lazy takeover path above; should the
                // restore itself ever fail, the replay is used, exactly as for non-joined tests.
                $restored = self::setAfterTestHookSuppression(false, static::class);

                // See below: the handlers setUp() registered are the body's.
                HandlerIsolation::bodyOwnsPreparationHandlers();

                return Counit::createAndJoin(function () use ($methodName, $testArguments, $restored): mixed {
                    $bodyThrowable = null;

                    try {
                        return $this->invokeTestMethodWithCleanups($methodName, $testArguments);
                    } catch (\Throwable $t) {
                        $bodyThrowable = $t;

                        throw $t;
                    } finally {
                        if (!$restored) {
                            $this->invokeRelocatedAfterTestHooks($bodyThrowable);
                        }
                    }
                });
            }

            // Set by the join callback below when this test turns out to carry an exception
            // expectation: its body then runs to completion inside invokeTestMethod(), so
            // PHPUnit's own after-test hook timing is correct again and the hooks are handed back
            // to the native invocation -- exactly as for a joined #[Depends] producer.
            $useNativeAfterHooks = false;

            // Flipped once Counit::create() returns -- i.e. once the body first yielded. A body
            // that finishes before its first yield runs entirely inside create(), so when its
            // after-test hooks are due, runBare() has not regained control yet and its own hook
            // invocation still lies ahead: the hooks are handed back to it then (see below).
            $createReturned = false;

            // An error or exception handler setUp() registered is on the shared stack, put
            // there by the coroutine PHPUnit runs on, and tearDown() -- which removes it -- runs
            // in the body's coroutine: it is handed to the body. See HandlerIsolation.
            HandlerIsolation::bodyOwnsPreparationHandlers();

            // Whether the body's coroutine was started at all; see the finally block below.
            $bodyStarted = false;

            try {
                Counit::create(function () use ($methodName, $testArguments, &$useNativeAfterHooks, &$createReturned, &$bodyStarted): void {
                    $bodyStarted = true;

                    // How the body ended decides, under PHPUnit's newest rules, whether an after-test
                    // hook's Throwable counts at all; see invokeRelocatedAfterTestHooks().
                    $bodyThrowable = null;

                    try {
                        // The test method, tearDownCoroutine() and the Counit::defer() cleanups run
                        // inside the coroutine, strictly after one another -- pass or fail. A
                        // Throwable thrown there before the first yield errors the test
                        // synchronously; after a yield it is reported once the run has drained
                        // (see LateFailures).
                        try {
                            $this->invokeTestMethodWithCleanups($methodName, $testArguments);
                        } catch (\Throwable $t) {
                            // An expectation the body registered after its first yield is verified
                            // here, where PHPUnit verifies one -- after the body and its cleanups,
                            // ahead of the after-test hooks, which see a body that passed when its
                            // expected exception came. A no-op for a body PHPUnit still waits for:
                            // PHPUnit verifies that one. See LateExpectations.
                            $t = LateExpectations::bodyFinished($this, $t);
                            if ($t !== null) {
                                throw $t;
                            }
                        }

                        $unmet = LateExpectations::bodyFinished($this, null);
                        if ($unmet !== null) {
                            throw $unmet;
                        }

                        // PHPUnit verifies a test's mocks between its test method -- which, under
                        // counit, includes tearDownCoroutine() and the Counit::defer() cleanups -- and
                        // its after-test hooks; so does the verification counit deferred at the first
                        // yield. Not for a joined test, whose mocks PHPUnit verifies itself. See
                        // MockExpectations.
                        if ($createReturned && !$useNativeAfterHooks) { // @phpstan-ignore booleanAnd.leftAlwaysFalse
                            MockExpectations::verifyDeferred($this);

                            // Then PHPUnit compares the output with an expectation, still ahead of
                            // the after-test hooks; see LateExpectations.
                            $unmet = LateExpectations::outputDue($this, false);
                            if ($unmet !== null) {
                                throw $unmet;
                            }
                        }
                    } catch (\Throwable $t) {
                        $bodyThrowable = $t;

                        throw $t;
                    } finally {
                        // The relocated tearDown()/#[After] hooks run last, even when the body, a
                        // cleanup or tearDownCoroutine() threw -- the same guarantee PHPUnit itself
                        // gives -- unlike PHPUnit's own hook invocation, which runBare() (final)
                        // issues on the main coroutine as soon as this callable first yields.
                        // Skipped when the hooks were handed back to PHPUnit for this test (see
                        // $useNativeAfterHooks), so they can never run twice.
                        // Flipped by reference from the join callback below, before this
                        // coroutine can resume.
                        // A body that never yielded is handed back too: PHPUnit's own hook
                        // invocation is still to come and has the correct timing, so it runs the
                        // hooks once, with its exact rules -- an expected exception counts as a
                        // passing body there, and a joined test cannot run them a second time.
                        if (!$useNativeAfterHooks && !$createReturned) { // @phpstan-ignore booleanNot.alwaysTrue
                            $useNativeAfterHooks = self::setAfterTestHookSuppression(false, static::class);
                        }
                        if (!$useNativeAfterHooks) {
                            $this->invokeRelocatedAfterTestHooks($bodyThrowable);
                        }
                    }
                }, 1, function () use (&$useNativeAfterHooks): void {
                    $useNativeAfterHooks = self::setAfterTestHookSuppression(false, static::class);
                });
            } finally {
                // The coroutine could not be created (Counit::create() throws): the replay
                // above never runs, so the after-test hooks are handed back to PHPUnit.
                if (!$bodyStarted) {
                    self::setAfterTestHookSuppression(false, static::class);
                }
            }
            $createReturned = true;

            return null;
        }

        // Blocking mode: the same body scope, so tearDownCoroutine() and the Counit::defer()
        // cleanups behave identically in both modes, including in the non-coroutine child
        // process of a process-isolated test.
        return $this->invokeTestMethodWithCleanups($methodName, $testArguments);
    }

    /**
     * Per-test cleanup hook that is guaranteed to observe a finished test body. Override this
     * instead of tearDown() for cleanup that touches state the test body still needs after a
     * sleep()/IO yield (e.g. closing a database connection, or truncating tables the body still
     * reads): under counit, PHPUnit invokes tearDown() as soon as the test body first yields --
     * possibly while the body is still running -- while this method runs inside the test's
     * coroutine, strictly after the body, in both coroutine and blocking mode. See also
     * Counit::defer() for the manual approach's equivalent.
     */
    protected function tearDownCoroutine(): void
    {
    }

    /**
     * The test body as counit runs it in every mode: the test method, then tearDownCoroutine(),
     * then the cleanups the body registered with Counit::defer() -- all before tearDown() and
     * #[After] methods, whoever invokes those. What tearDownCoroutine() or a cleanup throws
     * counts as thrown by the test method, unless the method threw itself.
     *
     * @param array<mixed> $testArguments
     */
    private function invokeTestMethodWithCleanups(string $methodName, array $testArguments): mixed
    {
        return Counit::runWithDeferred(function () use ($methodName, $testArguments): mixed {
            try {
                return parent::invokeTestMethod($methodName, $testArguments);
            } finally {
                $this->tearDownCoroutine();
            }
        });
    }

    /**
     * Takes the class's after-test hooks -- tearDown() and #[After] methods -- over from PHPUnit,
     * so they can run inside the test's coroutine right after the test body, instead of at the
     * body's first yield (runBare() is final and invokes them inline; there is no sanctioned seam
     * for the after-test phase, so this reaches into PHPUnit internals -- see the class constant).
     *
     * PHPUnit caches per-class hook *collection objects* (HookMethods keeps a static cache) and
     * runBare() captures those objects before the test runs, so replacing a collection's private
     * method list here still affects the collection runBare() already holds. The list is pointed
     * at a method name nothing declares, which PHPUnit's own skip rule then drops -- turning its
     * after-test phase into a no-op -- while the real hook names, resolved with the same skip rule
     * PHPUnit applies, are remembered for invokeRelocatedAfterTestHooks(). On any failure (e.g. a
     * future PHPUnit rename of these internals), everything is left untouched and the degradation
     * is announced loudly instead of silently reverting to mid-test hook execution.
     */
    private static function takeOverAfterTestHooks(): void
    {
        if (isset(self::$relocatedAfterHooks[static::class])) {
            // A joined #[Depends] producer hands the hooks back to PHPUnit for its own run;
            // re-suppress them for this test (a no-op when they are already suppressed). Should
            // the re-suppression ever fail, the class degrades to the failed-takeover mode --
            // hooks run natively (early), exactly once, with the loud notice -- rather than
            // risking PHPUnit's native invocation AND the relocated replay both running.
            if (!self::setAfterTestHookSuppression(true, static::class)) {
                $hooks                                    = self::$relocatedAfterHooks[static::class];
                self::$relocatedAfterHooks[static::class] = [];
                unset(self::$takenOverAfterHookState[static::class]);
                self::warnAfterTestHookTakeoverFailed($hooks);
            }

            return;
        }
        self::$relocatedAfterHooks[static::class] = [];

        try {
            $collection = Helper::hookMethods(static::class)['after'];
            $reflector  = new \ReflectionClass(static::class);
            $names      = [];

            foreach ($collection->methodNamesSortedByPriority() as $name) {
                // Same skip rule as PHPUnit's own hook invoker.
                if (!$reflector->hasMethod($name) || $reflector->getMethod($name)->getDeclaringClass()->getName() === BaseTestCase::class) {
                    continue;
                }
                $names[] = $name;
            }

            if ($names === []) {
                return; // Nothing to relocate: PHPUnit's machinery stays completely untouched.
            }

            $property = new \ReflectionProperty(HookMethodCollection::class, 'hookMethods');
            $original = $property->getValue($collection);
            $property->setValue($collection, [new HookMethod(self::AFTER_HOOKS_SUPPRESSED, 0)]);

            // Self-check that the suppression actually took effect; restore and degrade loudly
            // otherwise, so the hooks are never invoked twice nor dropped entirely.
            if ($collection->methodNamesSortedByPriority() !== [self::AFTER_HOOKS_SUPPRESSED]) {
                $property->setValue($collection, $original);
                self::warnAfterTestHookTakeoverFailed($names);

                return;
            }

            self::$relocatedAfterHooks[static::class]      = $names;
            self::$takenOverAfterHookState[static::class]  = [
                'collection' => $collection,
                'original'   => $original,
                'suppressed' => true,
            ];
        } catch (\Throwable) {
            self::warnAfterTestHookTakeoverFailed([]);
        }
    }

    /**
     * Suppresses or restores PHPUnit's own invocation of the class's taken-over after-test hooks,
     * by pointing the cached hook collection back at its original method list (or at the poison
     * name again). A joined #[Depends] producer restores the native invocation for its own run:
     * its body is fully finished inside invokeTestMethod(), so PHPUnit's hook timing is correct
     * again there, along with its exact error handling -- a throwing tearDown() errors the test,
     * just as in blocking mode. Returns whether the collection is now in the requested state
     * (true also when there is nothing to flip, because no hooks were taken over for the class).
     * The class is an explicit parameter because handleAbortedTestPreparation() flips the state
     * of a class it only knows by name, from outside any late-static-binding context.
     *
     * @param class-string $className
     */
    private static function setAfterTestHookSuppression(bool $suppressed, string $className): bool
    {
        $state = self::$takenOverAfterHookState[$className] ?? null;
        if ($state === null || $state['suppressed'] === $suppressed) {
            return true;
        }

        try {
            // No post-write self-check here, unlike the takeover itself: the takeover already
            // verified that suppressing THIS collection through THIS property works, and a plain
            // property write on a verified collection cannot half-succeed.
            (new \ReflectionProperty(HookMethodCollection::class, 'hookMethods'))->setValue(
                $state['collection'],
                $suppressed ? [new HookMethod(self::AFTER_HOOKS_SUPPRESSED, 0)] : $state['original']
            );
            self::$takenOverAfterHookState[$className]['suppressed'] = $suppressed;

            return true;
        } catch (\Throwable) {
            // The takeover self-check passed for this collection, so this cannot realistically
            // fail; if it ever does, the caller falls back to the relocated replay.
            return false;
        }
    }

    /**
     * Invokes the after-test hooks taken over from PHPUnit, mirroring its own invocation exactly:
     * same order, same events (afterTestMethodCalled/Failed/Errored/Finished), same
     * stop-at-first-failing-hook rule, same outcome -- under whichever generation of these rules
     * the installed PHPUnit applies (see afterTestHookRules()). The one deliberate difference: a
     * Throwable from a hook is never rethrown into the test-body path -- PHPUnit would match it
     * against the test's expectException() expectation there (letting a test falsely pass on an
     * exception its tearDown() threw) -- so the outcome is reported late instead: as a skip or an
     * incomplete through LateSkips, as a failure or an error through LateFailures.
     *
     * $bodyThrowable is what the test body (or tearDownCoroutine()) threw, null when it passed.
     */
    private function invokeRelocatedAfterTestHooks(?\Throwable $bodyThrowable = null): void
    {
        $methods = self::$relocatedAfterHooks[static::class] ?? [];
        if ($methods === []) {
            return;
        }

        $rules          = self::afterTestHookRules();
        $emitter        = EventFacade::emitter();
        $eventTest      = $this->valueObjectForEvents();
        $reflector      = new \ReflectionClass(static::class);
        $methodsInvoked = [];
        $thrown         = null;

        foreach ($methods as $methodName) {
            $methodInvoked = new ClassMethod(static::class, $methodName);
            $hookMethod    = $reflector->getMethod($methodName);
            $failure       = null;

            try {
                if ($hookMethod->isStatic()) {
                    $hookMethod->invoke(null);
                } else {
                    $hookMethod->invoke($this);
                }
            } catch (\Throwable $t) {
                $failure = $t;
            }

            $emitter->afterTestMethodCalled($eventTest, $methodInvoked);
            $methodsInvoked[] = $methodInvoked;

            if ($failure === null) {
                continue;
            }

            $thrown = $failure;

            // As of PHPUnit 13.5, marking a test skipped or incomplete from an after-test hook is
            // deprecated: its own hook invocation reports that right after the call.
            if (($failure instanceof SkippedTest || $failure instanceof IncompleteTest) && self::markingInAfterTestHookIsDeprecated()) {
                $emitter->testTriggeredPhpunitDeprecation(
                    $eventTest,
                    sprintf(
                        'Calling %s() in after-test method %s::%s() is deprecated and will no longer be possible in PHPUnit 14.',
                        $failure instanceof IncompleteTest ? 'markTestIncomplete' : 'markTestSkipped',
                        static::class,
                        $methodName,
                    ),
                );
            }

            // A skip never emits a failed-hook event; as of the outcome-aware rules, neither does
            // an incomplete (before, IncompleteTestError is just another AssertionFailedError).
            if ($failure instanceof SkippedTest
                || ($rules === self::AFTER_HOOK_RULES_OUTCOME_AWARE && $failure instanceof IncompleteTest)) {
                if ($rules === self::AFTER_HOOK_RULES_ORIGINAL && $failure instanceof SkippedTest) {
                    continue; // The original rules keep calling the remaining hooks after a skip.
                }

                break;
            }

            $failed = $failure instanceof AssertionFailedError
                || ($rules === self::AFTER_HOOK_RULES_OUTCOME_AWARE && $failure instanceof \AssertionError);
            if ($failed) {
                $emitter->afterTestMethodFailed($eventTest, $methodInvoked, ThrowableBuilder::from($failure));
            } else {
                $emitter->afterTestMethodErrored($eventTest, $methodInvoked, ThrowableBuilder::from($failure));
            }

            break; // PHPUnit stops at the first failing after-test hook.
        }

        // Unlike PHPUnit's own loop, this one appends to $methodsInvoked on every iteration (the
        // skip rule was already applied at takeover time), so the list is never empty here.
        $emitter->afterTestMethodFinished($eventTest, ...$methodsInvoked);

        if ($thrown === null) {
            return;
        }

        $description      = sprintf('%s::%s (after-test hooks)', static::class, $this->nameWithDataSet());
        $skipOrIncomplete = ($thrown instanceof SkippedTest) || ($thrown instanceof IncompleteTest);

        if ($rules === self::AFTER_HOOK_RULES_OUTCOME_AWARE) {
            // Mirrors TestCase::tearDownTest() as of PHPUnit 12.5.43 / 13.4.6: a hook's outcome
            // counts only for a test whose body passed -- a failure or an error also for a test
            // whose body skipped it -- and a skip or an incomplete is reported as such.
            $bodyPassed  = $bodyThrowable === null;
            $bodySkipped = $bodyThrowable instanceof SkippedWithMessageException;
            if (!$bodyPassed && ($skipOrIncomplete || !$bodySkipped)) {
                return;
            }

            if ($skipOrIncomplete) {
                $key = Counit::uniqueDeferredKey($description, Counit::$deferredSkips);

                Counit::$deferredSkips[$key] = $thrown;
                LateSkips::markDeferred($eventTest, $key, $thrown);

                return;
            }
        }

        // Before the outcome-aware rules, PHPUnit's tearDown phase fails the test for every
        // assertion-level hook Throwable -- a skip or an incomplete included, both being
        // AssertionFailedErrors there -- also when the body already failed (PHPUnit then counts
        // the test twice; this test's own verdict was emitted at the body's first yield), while
        // any other Throwable errors the test only when the body passed or skipped the test.
        if ($rules !== self::AFTER_HOOK_RULES_OUTCOME_AWARE
            && !($thrown instanceof AssertionFailedError || $thrown instanceof \AssertionError)
            && $bodyThrowable !== null
            && !($bodyThrowable instanceof SkippedWithMessageException)) {
            return;
        }

        $key = Counit::uniqueDeferredKey($description, Counit::$deferredFailures);

        Counit::$deferredFailures[$key] = $thrown;
        LateFailures::markDeferred($eventTest, $key, $thrown);
        Counit::countFailedAssertStatement($this, $thrown);
    }

    /**
     * Which generation of PHPUnit's after-test hook rules the installed PHPUnit applies (see the
     * AFTER_HOOK_RULES_* constants). PHPUnit changed them in patch releases of its maintained
     * lines -- 12.5.40 / 13.4.3 and again 12.5.43 / 13.4.6 -- and every later line ships the newest
     * rules; lines no longer maintained by then (13.0 to 13.3) keep the original ones.
     */
    private static function afterTestHookRules(): int
    {
        return self::$afterTestHookRules ??= match (true) {
            Helper::phpunitIncludes(['12.5' => '12.5.43', '13.4' => '13.4.6'])  => self::AFTER_HOOK_RULES_OUTCOME_AWARE,
            Helper::phpunitIncludes(['12.5' => '12.5.40', '13.4' => '13.4.3'])  => self::AFTER_HOOK_RULES_SKIP_STOPS,
            default                                                             => self::AFTER_HOOK_RULES_ORIGINAL,
        };
    }

    /**
     * Whether PHPUnit deprecates marking a test skipped or incomplete from an after-test hook (as
     * of 13.5), so the replay must emit the same PHPUnit deprecation PHPUnit's own invocation does.
     */
    private static function markingInAfterTestHookIsDeprecated(): bool
    {
        return self::$markingInAfterTestHookIsDeprecated ??= Helper::phpunitIncludes(['13.5' => '13.5.0']);
    }

    /**
     * Announces -- once per class, through Helper::notice() -- that the after-test hooks could not
     * be taken over from PHPUnit, meaning tearDown() and #[After] methods will run as soon as a
     * test body first yields, possibly while the body is still running.
     *
     * @param list<non-empty-string> $hooks
     */
    private static function warnAfterTestHookTakeoverFailed(array $hooks): void
    {
        Helper::notice('after-test-hooks:' . static::class, sprintf(
            'could not take over the after-test hooks of %s%s; PHPUnit will run them as soon as a test body first yields -- possibly while the body is still running. Move order-sensitive per-test cleanup into tearDownCoroutine() or Counit::defer().',
            static::class,
            $hooks === [] ? '' : sprintf(' (%s)', implode(', ', $hooks)),
        ));
    }
}
