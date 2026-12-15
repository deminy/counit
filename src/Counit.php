<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\IncompleteTest;
use PHPUnit\Framework\SkippedTest;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

/**
 * This class allows unit tests to run in parallel (using counit + Swoole) or in blocking mode (default behavior).
 */
class Counit
{
    /**
     * Sum of all assertion counts actually credited to tests via addToAssertionCount() in create():
     * the $count values applied for manual-approach tests, plus the single credit
     * TestCase::invokeTestMethod() requests for every automatic-approach test. (A requested credit is
     * declined -- and therefore not ledgered here -- for a test that declares it performs no
     * assertions; see creditCaller().) These credits stand in for assertions that will only run later
     * inside a coroutine -- but those assertions ALSO increment PHPUnit's static assertion counter
     * when they eventually run, so they either get harvested into whatever test happens to be current
     * at that moment (double-counting them) or, after the last test, never get harvested at all.
     * CounitExtension uses this ledger together with the counter residue left after draining all
     * coroutines to correct the run's reported assertion total to exactly what a blocking (non-Swoole)
     * run would have reported.
     */
    public static int $creditedAssertionCount = 0;

    /**
     * Failures/errors thrown by a coroutine *after* create() already returned to its caller --
     * meaning the caller (and, for tests, PHPUnit itself) already moved on assuming success.
     * Coroutine::create() only returns once the coroutine finishes OR yields (e.g. on sleep()/IO
     * -- that's what lets other coroutines run concurrently in the meantime); if the callable
     * throws only after such a yield, nothing is left to observe it synchronously, and Swoole does
     * not propagate an uncaught Throwable out of a coroutine to its caller -- it becomes a fatal
     * error that kills the whole process instead. Catching it here and queuing it avoids the
     * crash; the `counit` script checks this once every coroutine has drained and fails the whole
     * run if it's non-empty, instead of letting a false "pass" stand uncorrected.
     *
     * @var array<string, \Throwable>
     */
    public static array $deferredFailures = [];

    /**
     * Like $deferredFailures, but for a markTestSkipped()/markTestIncomplete() call that happened
     * only after the test's coroutine had already yielded: PHPUnit reported the test as passed at
     * that first yield, and its status cannot be changed afterwards. Unlike a real late failure,
     * this must not fail the run -- blocking PHPUnit exits 0 for skipped/incomplete tests -- so
     * the `counit` script only prints these as a notice, without touching the exit code.
     *
     * @var array<string, \Throwable>
     */
    public static array $deferredSkips = [];

    /**
     * IDs of the tests whose failed assert() statement was counted; see
     * countFailedAssertStatement().
     *
     * @var array<string, true>
     */
    private static array $failedAssertStatements = [];

    /**
     * Cleanup callbacks registered via defer(), keyed by the ID of the coroutine they were
     * registered in (-1 when not inside a coroutine, e.g. in blocking mode). Each stack is drained
     * -- in reverse registration order -- by create(), right after the wrapped callable finishes.
     *
     * @var array<int, list<callable>>
     */
    private static array $deferred = [];

    /**
     * The test each coroutine started by create() or createAndJoin() runs for, where one is
     * known, for the message of an exit(); see testOfExit().
     *
     * @var array<int, TestCase>
     */
    private static array $testOfCoroutine = [];

    /**
     * Per test (keyed by the test's event ID): the assertion count PHPUnit reported for it in its
     * `Test\Finished` event -- i.e. the number that entered the run's reported total. Populated by
     * the subscriber CounitExtension registers, and only under Swoole.
     *
     * @var array<string, int>
     */
    private static array $emittedAssertionCounts = [];

    /**
     * Per test (keyed the same way): the test's final assertion count, read inside its coroutine
     * once everything that can still count assertions on the test object -- the body, cleanup
     * hooks, deferred callbacks -- has run. Where this exceeds the emitted count, the difference
     * was counted directly on the test object *after* PHPUnit had already reported the test (an
     * addToAssertionCount() call made after a sleep/IO yield, e.g. from the body's tail or from a
     * relocated tearDown()). Such counts bypass PHPUnit's static assertion counter, so the
     * end-of-run residue correction cannot see them; CounitExtension adds the difference back.
     *
     * @var array<string, int>
     */
    private static array $finalAssertionCounts = [];

    /**
     * Per test (keyed the same way): the assertion credit actually applied to it by
     * creditCaller(). Used by JunitXmlCorrector to subtract the credit from the per-testcase
     * `assertions` attributes in the JUnit XML report, which -- unlike the run summary -- has no
     * end-of-run total correction of its own.
     *
     * @var array<string, int>
     */
    private static array $appliedCredits = [];

    /**
     * Per test ID: whether the test declared -- through #[DoesNotPerformAssertions] or
     * expectNotToPerformAssertions() -- that it performs no assertions. Recorded once its
     * coroutine has finished, so a declaration made anywhere inside the body counts. PHPUnit
     * exempts such tests from the "did not perform any assertions" check (and flags them through
     * the mirror check instead); see UselessTests.
     *
     * @var array<string, true>
     */
    private static array $declaresNoAssertions = [];

    /**
     * Per test ID: the hrtime(true) stamp taken at the test's Test\PreparationStarted event (on
     * the main coroutine, before setUp()). Together with the coroutine-finish stamp this yields
     * the test's real wall-clock duration -- what a blocking run would have measured -- where
     * PHPUnit's own telemetry only ever sees time-to-first-yield for a non-joined test. See
     * recordTestDuration().
     *
     * @var array<string, int>
     */
    private static array $testStartTimes = [];

    /**
     * Per test ID: the test's event value object and measured wall-clock duration in seconds,
     * recorded when its coroutine truly finishes (body, relocated hooks and deferred cleanups
     * included). The maximum wins: a test may wrap several coroutines (manual approach), and the
     * last one to finish defines the test's real end. Consumed by JunitXmlCorrector (the `time`
     * attributes) and HistoryCorrector (the test-run history's `times` map). Approximate under
     * concurrency -- a coroutine also waits for its turn on the scheduler while others run -- but
     * of blocking's magnitude, never the 0.001-for-a-1s-test garbage the raw telemetry records.
     *
     * @var array<string, array{test: \PHPUnit\Event\Code\Test, seconds: float}>
     */
    private static array $testDurations = [];

    /**
     * The caller of a create()/createAndJoin() call that is repeated inside a scheduler of its
     * own (see Helper::timeLimitedRun()), where the repeated call's own caller is counit's.
     */
    private static ?object $callerInOwnScheduler = null;

    /**
     * To run test cases asynchronously when running unit tests using counit (and with the Swoole extension enabled).
     * If the Swoole extension is not enabled, or counit is not in use, the test cases will be executed in the same way
     * as under PHPUnit.
     *
     * @param int $count an optional parameter to suppress warning message "This test did not perform any assertions",
     *                   and to make the counters match. The credit is a request: it is declined for a test that
     *                   declares -- through #[DoesNotPerformAssertions] or expectNotToPerformAssertions() -- that it
     *                   performs no assertions, since PHPUnit would otherwise report the credited test as risky --
     *                   and it is not applied at all when the coroutine is joined for any reason (see the join
     *                   condition below), since PHPUnit then reads the real, final count.
     * @param callable|null $onJoin counit-internal: invoked -- on the calling coroutine, before the wrapped callable
     *                              can resume -- when the coroutine is about to be joined for any of the reasons
     *                              listed at the join condition below (an exception or output expectation, a
     *                              verifiable mock, a global-state backup, a customized post-condition phase, or a
     *                              run-level switch).
     *                              TestCase::invokeTestMethod() uses it to hand the after-test hooks back to
     *                              PHPUnit for that test.
     * @return int return 0 if not running inside a coroutine, or when the coroutine was joined (run to completion
     *             before returning) for any of the reasons listed at the join condition below; otherwise, return
     *             the coroutine ID
     * @throws Exception when the coroutine could not be created
     */
    public static function create(callable $callable, int $count = 0, ?callable $onJoin = null): int
    {
        // Also here, not only in CounitExtension::bootstrap(): the child process of a
        // process-isolated test does not bootstrap the extension.
        Helper::hideFramesFromStackTraces();

        $trace                      = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        $caller                     = self::$callerInOwnScheduler ?? ($trace[1]['object'] ?? null);
        self::$callerInOwnScheduler = null;

        // Validation comes first, with and without Swoole: a misuse fails in both modes, and
        // before a coroutine is created.
        if ($count > 0 && !$caller instanceof TestCase) {
            throw new Exception(sprintf('Method "%s" should be called directly in a test method of a %s object.', __METHOD__, TestCase::class));
        }

        // A time-limited run: PHPUnit runs outside the scheduler; see Helper::timeLimitedRun().
        if (Helper::$schedulerPerTest && !Helper::isCoroutineFriendly()) {
            return Helper::inOwnScheduler(static function () use ($caller, $callable, $count, $onJoin): int {
                self::$callerInOwnScheduler = $caller;

                return self::create($callable, $count, $onJoin);
            });
        }

        if (Helper::isCoroutineFriendly()) {
            // The first coroutine of the run is the point where an unregistered CounitExtension
            // starts costing correctness; warn once. See CounitExtension::warnIfUnregistered().
            CounitExtension::warnIfUnregistered();

            $description = $caller instanceof TestCase
                ? sprintf('%s::%s', $caller::class, $caller->nameWithDataSet())
                : sprintf('%s() call', __METHOD__);

            $caught           = null;
            $alreadyReturned  = false;
            $finished         = false;
            $joining          = false;
            $thrown           = null;
            $capturedOutput   = '';
            $outputLevelDelta = 0;
            $done             = new Coroutine\Channel(1);
            // The event value object is stashed for LateSkips rather than re-derived later from
            // its ID: ID-string matching silently misses data-provider tests.
            $testValueObject = $caller instanceof TestCase ? $caller->valueObjectForEvents() : null;
            $testId          = $testValueObject?->id();

            // As of Swoole 6.3 every coroutine has its own error_reporting() level and a new one no
            // longer starts with its creator's. The body must see the creator's level, as it does
            // in blocking mode: PHPUnit masks the level while a test runs, to keep PHP quiet about
            // a diagnostic its own handler has recorded -- without it PHP prints the diagnostic raw.
            // A no-op on older Swoole releases, where the level is shared.
            $errorReporting = error_reporting();

            // The coroutine's outermost frame carries the test, for PHPUnit to find it on the
            // call stack; see Diagnostics::onStackOf().
            $test = $caller instanceof TestCase ? $caller : Diagnostics::testOnCallStack();

            // The test the coroutine's assertions, covered lines and handlers are counted for:
            // that test as well when a helper object, a static closure or a callable of another
            // object makes this call for it -- provided the test found on the call stack is the
            // one this coroutine runs for; see Attribution::runningHere(). Everything else
            // below stays with the direct caller: a coroutine such a call starts is not joined,
            // credited or verified for the test.
            $owner   = $caller instanceof TestCase ? $caller : Attribution::runningHere($test);
            $ownerId = $testId ?? $owner?->valueObjectForEvents()->id();

            $exitingTest = self::testOfExit($caller);

            $id = Coroutine::create(Diagnostics::onStackOf($test, function () use ($callable, $caller, $test, $testId, $owner, $ownerId, $testValueObject, $done, &$caught, &$alreadyReturned, &$finished, &$joining, &$thrown, &$capturedOutput, &$outputLevelDelta, $description, $errorReporting, $exitingTest): void {
                error_reporting($errorReporting);
                if ($exitingTest !== null) {
                    self::$testOfCoroutine[self::currentCoroutineId()] = $exitingTest;
                }
                Attribution::coroutineStarted($ownerId);
                Coverage::remember($owner);
                Diagnostics::coroutineStarted($test);
                HandlerIsolation::sliceStarted();
                $obHandle  = OutputCapture::start();
                $bodyThrew = false;

                try {
                    try {
                        Helper::abortable($callable);
                    } catch (\Throwable $e) {
                        // An expectation the body registered after its first yield decides what
                        // its Throwable means; see LateExpectations. A no-op for a body PHPUnit
                        // still waits for: PHPUnit verifies that one.
                        $e = $caller instanceof TestCase ? LateExpectations::bodyFinished($caller, $e) : $e;
                        if ($e !== null) {
                            throw $e;
                        }
                    }
                } catch (\Throwable $e) {
                    // The process is ending, and this coroutine was taken out of the call it
                    // waited in for that: it is parked. See Helper::endProcess().
                    Helper::parkIfEnding();

                    // A second SIGINT ends the run right here; see Signals.
                    Signals::honorExit($e);

                    $bodyThrew = true;

                    // An exit() of the test itself, after PHPUnit stopped waiting for it: no
                    // caller is left to honor it; see honorTestExit().
                    if ($alreadyReturned && !$joining) { // @phpstan-ignore booleanAnd.leftAlwaysFalse, booleanNot.alwaysTrue
                        self::honorTestExit($e);
                    }

                    // PHPStan sees only the value $alreadyReturned holds when the closure is
                    // created; it is flipped to true (by reference) below, before a coroutine
                    // that yielded resumes and can reach this catch block.
                    if ($alreadyReturned) { // @phpstan-ignore if.alwaysFalse
                        if ($joining) { // @phpstan-ignore if.alwaysFalse
                            // The caller is waiting for this coroutine (see the join below): hand
                            // the Throwable over instead of deferring it, so it reaches PHPUnit
                            // synchronously and its native handling applies.
                            $thrown = $e;
                        } else {
                            self::deferBodyThrowable($caller, $testValueObject, $description, $e);
                        }
                    } else {
                        $caught = $e;
                    }
                } finally {
                    // Also for a body that caught what it was aborted with and returned.
                    Helper::parkIfEnding();

                    $cleanupThrew = false;

                    try {
                        try {
                            Helper::abortable(static fn () => self::runDeferred(self::currentCoroutineId()));
                        } catch (\Throwable $e) {
                            // Blocking mode runs the cleanups inside the test method, so what one
                            // of them throws after a body that returned is what the test method
                            // threw: an expectation registered after the first yield decides
                            // what it means, as for the body's own Throwable above.
                            if (!$bodyThrew && $caller instanceof TestCase) {
                                $e = LateExpectations::bodyFinished($caller, $e);
                            }
                            if ($e !== null) {
                                throw $e;
                            }
                        }
                    } catch (\Throwable $e) {
                        // An exit() in a cleanup, see honorTestExit(): honored here, or handed
                        // to the caller that still waits -- ahead of what the body threw, as the
                        // exit() comes after it in blocking mode.
                        if ($e instanceof \Swoole\ExitException) {
                            if (!$alreadyReturned) { // @phpstan-ignore booleanNot.alwaysTrue
                                $caught = $e;
                            } elseif ($joining) { // @phpstan-ignore elseif.alwaysFalse
                                $thrown = $e;
                            } else {
                                self::honorTestExit($e);
                            }
                        }

                        $cleanupThrew = true;

                        // A failing cleanup must not mask a failing body: it is only surfaced as
                        // the test's own error when the body succeeded synchronously; after a
                        // yield it is queued under its own key, so both failures get reported.
                        if ($alreadyReturned) { // @phpstan-ignore if.alwaysFalse
                            // Classified like a body throwable: blocking PHPUnit turns a skip
                            // signalled from a cleanup into a skipped test with exit code 0, so
                            // it must not be filed as a failure that forces exit code 1.
                            if (($e instanceof SkippedTest) || ($e instanceof IncompleteTest)) {
                                $key                       = self::uniqueDeferredKey($description . ' (deferred cleanup)', self::$deferredSkips);
                                self::$deferredSkips[$key] = $e;
                                LateSkips::markDeferred($testValueObject, $key, $e);
                            } else {
                                $registeredFailure = self::isRegisteredFailure($caller, $e);
                                $failed            = $registeredFailure || $e instanceof \AssertionError || $e instanceof AssertionFailedError;
                                if (!$failed) {
                                    $e = self::transformLateError($caller, $e);
                                }
                                $key                          = self::uniqueDeferredKey($description . ' (deferred cleanup)', self::$deferredFailures);
                                self::$deferredFailures[$key] = $e;
                                MockExpectations::countViolationAtCallTime($caller, $e);
                                LateFailures::markDeferred($testValueObject, $key, $e, $registeredFailure, !$failed);
                                self::countFailedAssertStatement($caller, $e);
                            }
                            self::markAbortedAfterReport($testId);
                        } elseif ($caught === null) {
                            $caught = $e;
                        }
                    }

                    // Whether the test expects the output of this coroutine, which is then not
                    // printed; see LateExpectations.
                    $outputExpected = false;

                    // A verdict PHPUnit no longer waits for never reaches the test's
                    // onNotSuccessfulTest(); see NotSuccessfulHook.
                    if ($alreadyReturned && !$joining && $caller instanceof TestCase) { // @phpstan-ignore booleanAnd.leftAlwaysFalse, booleanAnd.alwaysFalse, booleanNot.alwaysTrue
                        // The mocks of a test that is not joined are verified once the last of
                        // its coroutines has finished; see MockExpectations. That is after the
                        // cleanups above, which blocking mode runs inside the test method, so
                        // before PHPUnit verifies: a cleanup can still satisfy or violate an
                        // expectation. Not after a body or a cleanup that threw, as in blocking
                        // mode. A no-op for an automatic-approach test, which has verified them
                        // before its after-test hooks (see TestCase::invokeTestMethod()). A
                        // failed verification is reported as the body's own failure.
                        // The expectations a body that returned has registered since its first
                        // yield come first, as under PHPUnit: the error log, the exception that
                        // never came, the deprecations. After the cleanups, like the mocks, and
                        // to no effect when a Throwable has been verified above. See
                        // LateExpectations.
                        if (!$bodyThrew && !$cleanupThrew) {
                            $unmet = LateExpectations::bodyFinished($caller, null);
                            if ($unmet !== null) {
                                $bodyThrew = true;
                                self::deferBodyThrowable($caller, $testValueObject, $description, $unmet);
                            }
                        }

                        if (!$bodyThrew && !$cleanupThrew) {
                            try {
                                MockExpectations::verifyDeferred($caller);
                            } catch (\Throwable $e) {
                                $bodyThrew = true;
                                self::deferBodyThrowable($caller, $testValueObject, $description, $e);
                            }
                        }

                        // PHPUnit compares a test's output with an expectation when the test
                        // method has returned and its mocks are verified; for an expectation
                        // registered after the first yield that is now (an automatic-approach
                        // test has done so before its after-test hooks). Not for a test that
                        // failed, as under PHPUnit. When the comparison had to wait for another
                        // coroutine of the test, the last one to finish makes it. See
                        // LateExpectations.
                        $unmet = LateExpectations::outputDue($caller, $bodyThrew || $cleanupThrew);
                        if ($unmet !== null) {
                            $bodyThrew = true;
                            self::deferBodyThrowable($caller, $testValueObject, $description, $unmet);
                        }

                        [$outputExpected, $unmet] = LateExpectations::coroutineFinished($caller, OutputCapture::contents($obHandle), $bodyThrew || $cleanupThrew);
                        if ($unmet !== null) {
                            $bodyThrew = true;
                            self::deferBodyThrowable($caller, $testValueObject, $description, $unmet);
                        }

                        MockExpectations::coroutineFinished($caller, $bodyThrew || $cleanupThrew);
                        NotSuccessfulHook::invoke($caller);
                    }

                    // Recorded last, once everything that can still count assertions on the test
                    // object -- the body, cleanup hooks, deferred callbacks -- has run; see
                    // $finalAssertionCounts.
                    if ($caller instanceof TestCase) {
                        self::recordFinalAssertionCount($caller);
                    }

                    if ($testValueObject !== null) {
                        self::recordTestDuration($testValueObject->id(), $testValueObject);
                    }

                    [$capturedOutput, $outputLevelDelta] = OutputCapture::stop($obHandle);

                    // Swoole gives every coroutine its own output-buffer stack, so PHPUnit's
                    // buffer -- opened on the runner coroutine at the top of runBare() -- is
                    // invisible here and the body's output would go straight to STDOUT. It is
                    // captured above instead and handed back to the calling coroutine, which
                    // replays it inside PHPUnit's buffer. That only works while the caller is
                    // still there: either it has not returned from create() yet, or it is
                    // waiting on the join. Otherwise PHPUnit already stopped the buffer and the
                    // output can only go where it went before this fix -- straight to the
                    // terminal, just in one batch instead of interleaved.
                    if ($alreadyReturned && !$joining) { // @phpstan-ignore booleanAnd.leftAlwaysFalse, booleanNot.alwaysTrue
                        if (!$outputExpected) { // @phpstan-ignore booleanNot.alwaysTrue
                            OutputCapture::printLate($capturedOutput);
                            OutputCapture::recordLate($testValueObject, $capturedOutput);
                        }
                        $capturedOutput = '';
                    }

                    $finished = true;

                    // Whatever this coroutine still holds on the handler stacks is its leak;
                    // recorded here -- while the ownership state is still intact -- for the
                    // end-of-run verdict emit. See HandlerIsolation.
                    HandlerIsolation::coroutineFinished($ownerId);
                    Attribution::coroutineFinished();
                    Diagnostics::coroutineFinished();
                    unset(self::$testOfCoroutine[self::currentCoroutineId()]);
                    $done->push(true);
                }
            }));

            // The coroutine ended the process before its first yield: this one leaves too.
            Helper::leaveSchedulerIfEnding();
            $alreadyReturned = true;

            // A body that yielded where counit cannot observe it left its error/exception
            // handlers on the shared stacks; see HandlerIsolation.
            HandlerIsolation::adopt($id);

            // Nothing ran: without this the test would be credited and pass, or be joined forever.
            if (!is_int($id)) {
                throw Exception::coroutineNotCreated();
            }

            // The calling coroutine is running again (the child finished or yielded): re-claim
            // the assertion counter for whichever test it is running.
            Attribution::resumed(true);

            if ($caught !== null) {
                // The body threw before ever yielding; whatever it echoed first is already
                // captured and belongs inside PHPUnit's buffer, exactly as in blocking mode,
                // before the Throwable reaches PHPUnit's handling.
                echo $capturedOutput;
                $capturedOutput = '';

                self::honorTestExit($caught);

                throw $caught;
            }

            // The credit is applied only now, after the coroutine spawned: the test body has run up
            // to its first yield (or to completion), so the does-not-perform-assertions declaration
            // is fully resolved at this point -- whether made through the attribute (read by
            // PHPUnit's runBare() before the test method is invoked), a call in setUp(), or an
            // expectNotToPerformAssertions() call at the top of the test body itself. It also means
            // a callable that threw synchronously above is never credited, which matches blocking
            // mode: PHPUnit does not count assertions a test never got to perform.
            // A test with a registered exception expectation cannot be allowed to merely start
            // here: PHPUnit verifies the expectation in runTest(), right after invokeTestMethod()
            // returns -- so with the body still in flight it sees no Throwable and fails the test
            // with "exception ... is thrown", while the real Throwable arrives later and can only
            // be deferred. Joining the coroutine puts the Throwable back where PHPUnit expects it.
            // The check happens here rather than before the spawn on purpose: expectException()
            // is called inside the body, so the expectation only exists once the body has run to
            // its first yield. No assertion credit is applied on this path -- the expectation
            // verification counts its own assertions natively, before PHPUnit reads the count.
            // A test that expects a user deprecation or an error_log() call
            // (expectUserDeprecationMessage(), expectErrorLog()) joins for the same reason:
            // PHPUnit verifies both right after invokeTestMethod() returns, so only a finished
            // body can have triggered what is expected. See DiagnosticExpectations.
            // A run with --enforce-time-limit active joins EVERY create() call -- test bodies and
            // nested calls alike: PHPUnit times a limited test by wrapping runBare() in a
            // pcntl_alarm() guard, so the body must have truly finished before runBare() returns,
            // and no other coroutine may be in flight while a test's alarm is armed (the SIGALRM
            // is delivered to whichever coroutine resumes first). The run is serialized for the
            // duration; failures land synchronously in PHPUnit's native handling, exactly as in
            // blocking mode, and no assertion credit is needed -- PHPUnit reads the real, final
            // count. See TimeLimit.
            // A manual-approach test PHPUnit brackets with a global-state snapshot
            // (#[BackupGlobals], #[BackupStaticProperties], the equivalent configuration, or
            // #[WithEnvironmentVariable]) is joined for the same body-must-truly-finish reason:
            // the restore fires when runBare() returns and must follow the real body. The
            // matching pre-snapshot drain lives in CounitExtension; see GlobalState. As on the
            // other join paths no assertion credit is applied (this branch returns before
            // creditCaller()) -- the joined body's real assertions are counted natively before
            // PHPUnit reads them, so a backed-up test performing no assertions stays risky,
            // exactly as in blocking mode.
            // A manual-approach test whose class customizes PHPUnit's post-condition phase (an
            // overridden assertPostConditions(), or a #[PostCondition] method) joins for the
            // same reason: runBare() invokes those hooks right after runTest() returns, and a
            // throwing hook must fail/error the test natively -- which it only can when the body
            // has truly finished. Again no credit is applied. See PostConditions.
            // A test with a registered output expectation (expectOutputString()/
            // expectOutputRegex(), or output already retrieved for an assertion -- the public
            // expectsOutput() covers both, no reflection needed) joins so its captured output
            // can be replayed into PHPUnit's still-open buffer below, where runBare() verifies
            // it natively right after the body: match, mismatch and never-printed all report as
            // in blocking mode. Declared inside the body like an exception expectation, so it
            // too is only checkable here. And while --disallow-test-output is active, EVERY
            // create() call joins: the unexpected-output risky check reads the test's output
            // right after runBare(), so only a joined-and-replayed body can satisfy it. The run
            // serializes for the duration; see OutputExpectations.
            // A test that has registered a mock carrying an invocation-count rule
            // (->expects(...)) joins for the same body-must-truly-finish reason: runBare()
            // verifies every registered mock right after runTest() returns, and that
            // verification is not read-only -- a mock whose expectation is already satisfied at
            // the first yield passes verification and is then STRIPPED (its invocation mocker is
            // unset), so a post-yield never()/exceeded-count violation was silently allowed,
            // while a not-yet-satisfied expectation failed prematurely ("was never invoked").
            // Joining lets PHPUnit verify the truly finished body and classify natively in both
            // directions; a violation mid-body throws at call time into the joined body, exactly
            // as in blocking mode. Mocks without a count rule (stubs, parameter-rule-only mocks)
            // are skipped -- and not stripped -- by PHPUnit's verification itself, so they do
            // not join. Mocks are registered inside setUp()/the body, so this too is only
            // checkable here; as on the other join paths no assertion credit is applied -- the
            // verification counts its one assertion per mock natively. See MockExpectations.
            // A test PHPUnit repeats or retries (#[Repeat]/#[Retry], --repeat/--retry) joins as
            // well: PHPUnit reads each repetition's verdict the moment runBare() returns, to
            // decide about the next one. See VerdictSequencing.
            if (TimeLimit::enforcedForRun()
                || OutputExpectations::disallowedForRun()
                || CoverageContribution::requiredForRun()
                || VerdictSequencing::activeForRun()
                || ($caller instanceof TestCase
                    && (ExceptionExpectations::isRegisteredFor($caller)
                        || DiagnosticExpectations::isRegisteredFor($caller)
                        || $caller->expectsOutput()
                        || VerdictSequencing::iteratesTest($caller)
                        || GlobalState::isBackedUp($caller::class, $caller->name())
                        || PostConditions::isCustomizedFor($caller::class)
                        || MockExpectations::isVerifiableFor($caller)))) {
                if ($onJoin !== null) {
                    $onJoin();
                }

                // PHPUnit verifies the test's expectations after this body; its coroutines that
                // are still in flight must not do so again. See LateExpectations.
                if ($caller instanceof TestCase) {
                    LateExpectations::joined($caller);
                }

                $joining = true;
                // What the body leaves on the handler stacks is PHPUnit's to judge, after the
                // rest of this test; see HandlerIsolation::joining().
                HandlerIsolation::joining($id);
                Attribution::suspended();
                Signals::join($done, $id, $thrown);
                Attribution::resumed();
                HandlerIsolation::handBack($id);

                // The joined body has fully run: replay its captured output into PHPUnit's
                // still-open buffer -- the whole point of the output-expectation join -- and
                // reproduce any buffer-level mismatch the body caused, so PHPUnit's own stop()
                // detects and reports it natively.
                echo $capturedOutput;
                $capturedOutput = '';
                OutputCapture::replayLevelMismatch($outputLevelDelta);

                // Set by reference from inside the coroutine, which PHPStan cannot see.
                if ($thrown !== null) {
                    self::honorTestExit($thrown);

                    throw $thrown;
                }

                return 0;
            }

            // PHPUnit verifies the test's mocks next, while the body is still in flight: they are
            // taken out of its sight, and verified when the body has finished.
            if (!$finished && $caller instanceof TestCase) {
                MockExpectations::deferVerification($caller);
            }

            // The body ran to completion without ever yielding: its output was captured but not
            // yet emitted, and the caller is still inside PHPUnit's output buffer -- exactly
            // where blocking PHPUnit puts it.
            if ($capturedOutput !== '') {
                echo $capturedOutput;
                $capturedOutput = '';
            }

            // A body that ran to completion without ever yielding needs no credit either:
            // PHPUnit is about to read the test's real, final count, exactly as in blocking
            // mode -- so a test that genuinely performed no assertions is flagged risky
            // natively, at the right moment, and one that did assert is not inflated. Flipped
            // by reference from inside the coroutine.
            if (!$finished) {
                self::creditCaller($caller, $count);

                // PHPUnit is about to verify the expectations the body has registered so far;
                // one it registers from here on is verified when the body ends.
                if ($caller instanceof TestCase) {
                    LateExpectations::watch($caller, $id);
                }

                // PHPUnit is about to close the test's coverage window; what the body has run
                // so far is appended with the rest of it, at the end of the run. See Coverage.
                Coverage::deferred($testId);
            }

            return $id;
        }

        self::runWithDeferred($callable);

        return 0;
    }

    /**
     * Registers a cleanup callback to run right after the current test body finishes -- pass or
     * fail -- instead of in tearDown(), which PHPUnit invokes as soon as the test body first
     * yields on a sleep/IO call (possibly while the body is still running). Deferred callbacks run
     * in reverse registration order, inside the coroutine (or at the same point in blocking mode).
     * They only apply within a create() call: for the automatic approach that is the whole test
     * method; for the manual approach, call defer() inside the callable passed to create(). A
     * callback registered outside any create() call is never executed.
     *
     * A Throwable thrown by a deferred callback after the test body has yielded is reported at the
     * end of the run and forces exit code 1, like any other deferred failure. When the test body
     * itself threw, the body's Throwable takes precedence. See also TestCase::tearDownCoroutine()
     * for the automatic approach's structured equivalent.
     */
    public static function defer(callable $cleanup): void
    {
        self::$deferred[self::currentCoroutineId()][] = $cleanup;
    }

    /**
     * Remembers the assertion count PHPUnit just reported for a test; called by the Test\Finished
     * subscriber CounitExtension registers under Swoole.
     */
    public static function recordEmittedAssertionCount(string $testId, int $count): void
    {
        self::$emittedAssertionCounts[$testId] = $count;
    }

    /**
     * The assertion count a test's JUnit XML `assertions` attribute should carry, or null when
     * the attribute must be left exactly as PHPUnit wrote it.
     *
     * With segment accounting available (see Attribution), the number is what the test itself
     * performed: the static-counter segments attributed to it at counit's observation points,
     * plus the assertions counted directly on the test object (the emitted count minus the
     * up-front credit and the harvested counter window, plus the post-report instance counts) --
     * the credit never enters either term. Exact whenever every yield of the test is observable
     * (sleep()/usleep() in a namespaced test class, Counit::sleep()); an unobserved yield (hooked
     * network IO, a fully-qualified \sleep() call, a test class in the global namespace) leaves
     * an undercount, never an overcount. When segment accounting is unavailable (Swoole's
     * preemptive scheduler), this falls back to `emitted - credit + late`, which is exact for
     * tests that never yield.
     *
     * Null is returned when no Test\Finished event was observed for the test (it was skipped or
     * failed before it was prepared -- PHPUnit only emits the event for prepared tests), or --
     * under segment accounting -- when counit never ran a coroutine for it (a process-isolated
     * test, or a test that never went through create()) and attributed no assertion to another
     * test while it ran: in both cases nothing of the test's own ran after PHPUnit counted it,
     * and nothing foreign was counted into it, so PHPUnit's number is already the right one.
     * (A test without a coroutine that waits on the coroutine PHPUnit runs on gets the
     * assertions other tests' coroutines perform meanwhile counted into its window; those are
     * taken off again.)
     */
    public static function correctedAssertionCountFor(string $testId): ?int
    {
        $emitted = self::$emittedAssertionCounts[$testId] ?? null;
        if ($emitted === null) {
            return null;
        }

        $credit = self::$appliedCredits[$testId] ?? 0;
        $late   = max(0, (self::$finalAssertionCounts[$testId] ?? 0) - $emitted);

        if (Attribution::$enabled) {
            if (!Attribution::observedCoroutineFor($testId)) {
                // Nothing of the test's own ran late, but it may have waited on the coroutine
                // PHPUnit runs on while other tests' coroutines performed assertions: those
                // were counted into its window, and are reported for their own tests.
                $foreign = Attribution::foreignFor($testId);

                return $foreign > 0 ? max(0, $emitted - $foreign) : null;
            }

            $instanceOnly = max(0, $emitted - $credit - Attribution::harvestedFor($testId)) + $late;

            return max(0, Attribution::ownFor($testId) + $instanceOnly);
        }

        return max(0, $emitted - $credit + $late);
    }

    /**
     * The assertions that were counted directly on a test object after PHPUnit had already
     * reported that test -- and therefore never entered the run's reported total. Only meaningful
     * once every test coroutine has finished; see CounitExtension.
     */
    public static function lateAssertionCount(): int
    {
        $late = 0;

        foreach (self::$finalAssertionCounts as $testId => $finalCount) {
            $emitted = self::$emittedAssertionCounts[$testId] ?? null;
            if ($emitted === null) {
                continue;
            }

            // A final count at or below the emitted one only means the coroutine finished before
            // PHPUnit reported the test -- e.g. a body that never yielded, whose harvested window
            // and credit were applied afterwards. Nothing ran late then.
            if ($finalCount > $emitted) {
                $late += $finalCount - $emitted;
            }
        }

        return $late;
    }

    /**
     * Delays the program execution for the given number of seconds. It works asynchronously when possible, otherwise
     * it works the same as PHP function sleep().
     */
    public static function sleep(int $seconds): void
    {
        if (Helper::isCoroutineFriendly()) {
            Attribution::suspended();

            // The sleep throws when the coroutine is aborted (see Signals).
            try {
                Coroutine::sleep($seconds);
            } finally {
                Attribution::resumed();
            }
        } else {
            \sleep($seconds);
        }
    }

    /**
     * Runs the callable in its own coroutine and waits for it to finish, returning its return
     * value and rethrowing whatever it threw -- i.e. the caller observes exactly what a blocking
     * run would, while the main coroutine still yields for the duration, so every test coroutine
     * already in flight keeps making progress.
     *
     * This is what a test other tests #[Depends] on needs: PHPUnit records a producer's return
     * value and verdict into PassedTests at the end of runBare(), which under create() happens at
     * the body's first yield -- too early for either to be real. Joining here moves both back to
     * where PHPUnit expects them, at the cost of that one test's own concurrency (its dependents
     * could not have overlapped with it anyway). No assertion credit is involved: the body has
     * fully run by the time PHPUnit reads the test's count, exactly as in blocking mode.
     * TestCase::invokeTestMethod() routes every automatic-approach test through this join while
     * --enforce-time-limit is active, for the same body-must-truly-finish reason; see TimeLimit.
     *
     * @throws \Throwable whatever the callable threw
     * @throws Exception when the coroutine could not be created
     */
    public static function createAndJoin(callable $callable): mixed
    {
        $trace                      = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        $caller                     = self::$callerInOwnScheduler ?? ($trace[1]['object'] ?? null);
        self::$callerInOwnScheduler = null;

        // See create().
        if (Helper::$schedulerPerTest && !Helper::isCoroutineFriendly()) {
            return Helper::inOwnScheduler(static function () use ($caller, $callable): mixed {
                self::$callerInOwnScheduler = $caller;

                return self::createAndJoin($callable);
            });
        }

        if (!Helper::isCoroutineFriendly()) {
            return self::runWithDeferred($callable);
        }

        // See create(): the same warn-once, for a run whose first coroutine is a joined one.
        CounitExtension::warnIfUnregistered();
        $testId = $caller instanceof TestCase ? $caller->valueObjectForEvents()->id() : null;

        $done             = new Coroutine\Channel(1);
        $result           = null;
        $thrown           = null;
        $capturedOutput   = '';
        $outputLevelDelta = 0;

        // The body starts with its creator's error_reporting() level; see create().
        $errorReporting = error_reporting();

        // See create(): the frame that carries the test.
        $test = $caller instanceof TestCase ? $caller : Diagnostics::testOnCallStack();
        // See create(): the test the assertions, covered lines and handlers are counted for.
        $owner   = $caller instanceof TestCase ? $caller : Attribution::runningHere($test);
        $ownerId = $testId ?? $owner?->valueObjectForEvents()->id();

        $exitingTest = self::testOfExit($caller);

        $id = Coroutine::create(Diagnostics::onStackOf($test, function () use ($callable, $caller, $test, $owner, $ownerId, $done, &$result, &$thrown, &$capturedOutput, &$outputLevelDelta, $errorReporting, $exitingTest): void {
            error_reporting($errorReporting);
            if ($exitingTest !== null) {
                self::$testOfCoroutine[self::currentCoroutineId()] = $exitingTest;
            }
            Attribution::coroutineStarted($ownerId);
            Coverage::remember($owner);
            Diagnostics::coroutineStarted($test);
            HandlerIsolation::sliceStarted();
            $obHandle = OutputCapture::start();

            try {
                $result = Helper::abortable($callable);
            } catch (\Throwable $e) {
                // The process is ending; see create().
                Helper::parkIfEnding();
                Signals::honorExit($e);
                $thrown = $e;
            } finally {
                // See create(). The push below would resume PHPUnit, which waits for this
                // coroutine and would go on with the next test.
                Helper::parkIfEnding();

                try {
                    Helper::abortable(static fn () => self::runDeferred(self::currentCoroutineId()));
                } catch (\Throwable $e) {
                    // A failing cleanup must not mask a failing body -- but an exit() in one
                    // ends the process whatever the body did; see honorTestExit().
                    if ($thrown === null || $e instanceof \Swoole\ExitException) {
                        $thrown = $e;
                    }
                }

                if ($caller instanceof TestCase) {
                    self::recordFinalAssertionCount($caller);
                }

                [$capturedOutput, $outputLevelDelta] = OutputCapture::stop($obHandle);

                // See create() -- same leak recording for the joined path.
                HandlerIsolation::coroutineFinished($ownerId);
                Attribution::coroutineFinished();
                Diagnostics::coroutineFinished();
                unset(self::$testOfCoroutine[self::currentCoroutineId()]);
                $done->push(true);
            }
        }));

        // See create(): the handlers of a body that yielded where counit cannot observe it.
        HandlerIsolation::adopt($id);

        // See create(): nothing ran, and the join below would never end.
        if (!is_int($id)) {
            throw Exception::coroutineNotCreated();
        }

        // Back on the calling coroutine: it is running again because the child finished or
        // yielded. Re-claim the assertion counter, then hand it over for the wait.
        Attribution::resumed(true);
        // See create(): what the joined body leaves on the handler stacks is handed back.
        HandlerIsolation::joining($id);
        Attribution::suspended();
        Signals::join($done, $id, $thrown);
        Attribution::resumed();
        HandlerIsolation::handBack($id);

        // Replay the body's output inside PHPUnit's still-open output buffer, and reproduce any
        // buffer-level mismatch the body caused; see create() for the whole story.
        echo $capturedOutput;
        OutputCapture::replayLevelMismatch($outputLevelDelta);

        if ($thrown !== null) {
            self::honorTestExit($thrown);

            throw $thrown;
        }

        return $result;
    }

    /**
     * Whether the test declared -- at any point up to its coroutine's end -- that it performs no
     * assertions; see $declaresNoAssertions.
     */
    public static function declaresNoAssertionsFor(string $testId): bool
    {
        return isset(self::$declaresNoAssertions[$testId]);
    }

    /**
     * Sorts verdicts that are reported after the end of the run into the order their tests were
     * started in -- the order a blocking run reports them in. They were recorded when each
     * coroutine finished, which depends on how long the tests wait, and on the timer for tests
     * that wake up together. A test without a start stamp keeps its place after the others.
     *
     * @template T of array{test: \PHPUnit\Event\Code\Test, ...}
     * @param array<array-key, T> $verdicts
     * @return array<array-key, T>
     */
    public static function inStartOrder(array $verdicts): array
    {
        uasort($verdicts, static fn (array $a, array $b): int => (self::$testStartTimes[$a['test']->id()] ?? PHP_INT_MAX) <=> (self::$testStartTimes[$b['test']->id()] ?? PHP_INT_MAX));

        return $verdicts;
    }

    /**
     * Stamps the start of a test's wall-clock window. Called from CounitExtension's
     * Test\PreparationStarted subscriber -- before setUp(), the same point PHPUnit's own
     * per-test telemetry effectively starts from.
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function recordTestStarting(string $testId): void
    {
        self::$testStartTimes[$testId] = (int) hrtime(true);
    }

    /**
     * The test's measured wall-clock duration in seconds, or null when none was recorded.
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function durationFor(string $testId): ?float
    {
        return isset(self::$testDurations[$testId]) ? self::$testDurations[$testId]['seconds'] : null;
    }

    /**
     * Every measured duration, keyed by test ID; see $testDurations.
     *
     * @return array<string, array{test: \PHPUnit\Event\Code\Test, seconds: float}>
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function measuredDurations(): array
    {
        return self::$testDurations;
    }

    /**
     * A failed assert() statement counts as one assertion: PHPUnit's TestRunner adds it when the
     * AssertionError leaves the test. One that is thrown after the first yield never gets
     * there, so it is counted here, on the test object -- which makes it a late instance count
     * (see lateAssertionCount()) in the run's total and in the test's JUnit number. Once per
     * test: of a body and a cleanup that both fail this way, blocking PHPUnit sees one error.
     * Also called for an after-test hook that fails this way after the body has yielded; see
     * TestCase::invokeRelocatedAfterTestHooks(), which defers that failure itself.
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function countFailedAssertStatement(?object $caller, \Throwable $e): void
    {
        if (!$e instanceof \AssertionError || !$caller instanceof TestCase) {
            return;
        }

        $testId = $caller->valueObjectForEvents()->id();
        if (isset(self::$failedAssertStatements[$testId])) {
            return;
        }
        self::$failedAssertStatements[$testId] = true;

        $caller->addToAssertionCount(1);
    }

    /**
     * Returns $description, made unique against the given deferred map. The description is built
     * from the test's class, method and data-set names, which is not unique across a whole run:
     * under --repeat (or --retry), the same test method runs several times under the same
     * description, and a second deferred verdict used to silently overwrite the first -- one
     * repetition's failure simply vanished from the end-of-run report.
     *
     * @param array<string, \Throwable> $map
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function uniqueDeferredKey(string $description, array $map): string
    {
        $key = $description;
        for ($i = 2; isset($map[$key]); $i++) {
            $key = sprintf('%s (%d)', $description, $i);
        }

        return $key;
    }

    /**
     * Runs the callable directly and returns what it returns; cleanups it registered via defer()
     * run right after it, in reverse registration order. This is blocking mode's create() and
     * createAndJoin(), and the scope TestCase::invokeTestMethod() puts around the test body in
     * both modes, so that an automatic-approach test's cleanups run at the same point with and
     * without Swoole: after the body and tearDownCoroutine(), before tearDown(). What a cleanup
     * throws is thrown from here like a Throwable of the callable itself, unless the callable
     * threw: its Throwable takes precedence. Nested calls can share one (non-)coroutine ID, so
     * the caller's pending cleanups are set aside first.
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     *
     * @throws \Throwable whatever the callable threw, or else what a cleanup threw
     */
    public static function runWithDeferred(callable $callable): mixed
    {
        $cid            = self::currentCoroutineId();
        $parentDeferred = self::$deferred[$cid] ?? [];
        unset(self::$deferred[$cid]);
        $bodyThrew = false;

        try {
            return $callable();
        } catch (\Throwable $e) {
            $bodyThrew = true;

            throw $e;
        } finally {
            try {
                self::runDeferred($cid);
            } catch (\Throwable $e) {
                // The body's Throwable takes precedence, the same way PHPUnit itself prioritizes
                // a test failure over a subsequent tearDown() error.
                if (!$bodyThrew) {
                    throw $e;
                }
            } finally {
                if ($parentDeferred !== []) {
                    self::$deferred[$cid] = $parentDeferred;
                }
            }
        }
    }

    /**
     * Files what a callable that is not joined threw after its first yield -- or what the deferred
     * mock verification that follows it threw -- for the end-of-run reports: a skip or an
     * incomplete with LateSkips, anything else with LateFailures.
     */
    private static function deferBodyThrowable(?object $caller, ?\PHPUnit\Event\Code\Test $testValueObject, string $description, \Throwable $e): void
    {
        $testId = $testValueObject?->id();

        if (($e instanceof SkippedTest) || ($e instanceof IncompleteTest)) {
            $key                       = self::uniqueDeferredKey($description, self::$deferredSkips);
            self::$deferredSkips[$key] = $e;
            LateSkips::markDeferred($testValueObject, $key, $e);
            self::markAbortedAfterReport($testId);

            return;
        }

        $registeredFailure = self::isRegisteredFailure($caller, $e);
        $failed            = $registeredFailure || $e instanceof \AssertionError || $e instanceof AssertionFailedError;
        if (!$failed) {
            $e = self::transformLateError($caller, $e);
        }
        $key                          = self::uniqueDeferredKey($description, self::$deferredFailures);
        self::$deferredFailures[$key] = $e;
        MockExpectations::countViolationAtCallTime($caller, $e);
        LateFailures::markDeferred($testValueObject, $key, $e, $registeredFailure, !$failed);
        self::countFailedAssertStatement($caller, $e);
        // An error exempts the test from the "no assertions" check; a failure only as of PHPUnit
        // 12.5.43 / 13.4.6 (see UselessTests::markFailed()).
        if ($failed) {
            if ($testId !== null) {
                UselessTests::markFailed($testId);
            }
        } else {
            self::markAbortedAfterReport($testId);
        }
    }

    /**
     * Whether $throwable is of a type the test registered as a failure (registerFailureType()):
     * PHPUnit then reports the test as failed rather than errored, also without an assertion. The
     * registry is private to PHPUnit's TestCase; if it cannot be read, a notice says so and the
     * Throwable is classified as an error.
     */
    private static function isRegisteredFailure(mixed $caller, \Throwable $throwable): bool
    {
        if (!$caller instanceof TestCase) {
            return false;
        }

        try {
            $failureTypes = (new \ReflectionProperty(TestCase::class, 'failureTypes'))->getValue($caller);
        } catch (\Throwable) {
            $failureTypes = null;
        }

        if (!is_array($failureTypes)) {
            Helper::notice('registered-failure-types', 'could not read a test\'s registered failure types (PHPUnit\'s internals have changed); an exception of a registered failure type thrown after the test\'s first yield is reported as an error instead of a failure.');

            return false;
        }

        foreach (array_keys($failureTypes) as $failureType) {
            if (is_string($failureType) && $throwable instanceof $failureType) {
                return true;
            }
        }

        return false;
    }

    /**
     * Passes an error thrown after the test's first yield through the test's transformException()
     * override, as PHPUnit does for an error that reaches it from the test method: the listing,
     * the reports and onNotSuccessfulTest() then show the transformed exception in both modes.
     * PHPUnit does not transform a skip, an incomplete, an assertion failure or an exception of a
     * registered failure type, so the callers do not pass those. transformException() is a
     * template method of PHPUnit's public API; a test class that does not override it is left
     * alone, and when the override itself throws, the original error is kept.
     */
    private static function transformLateError(mixed $caller, \Throwable $error): \Throwable
    {
        if (!$caller instanceof TestCase) {
            return $error;
        }

        try {
            $method = new \ReflectionMethod($caller, 'transformException');
            if ($method->getDeclaringClass()->getName() === TestCase::class) {
                return $error;
            }

            $transformed = $method->invoke($caller, $error);
        } catch (\Throwable) {
            return $error;
        }

        return $transformed instanceof \Throwable ? $transformed : $error;
    }

    /**
     * Records the test's duration as of now; see $testDurations. The maximum wins.
     */
    private static function recordTestDuration(string $testId, \PHPUnit\Event\Code\Test $test): void
    {
        if (!isset(self::$testStartTimes[$testId])) {
            return;
        }

        $seconds = ((int) hrtime(true) - self::$testStartTimes[$testId]) / 1_000_000_000;

        if (!isset(self::$testDurations[$testId]) || self::$testDurations[$testId]['seconds'] < $seconds) {
            self::$testDurations[$testId] = ['test' => $test, 'seconds' => $seconds];
        }
    }

    /**
     * Credits the calling test with $count assertions up front, unless it declared -- through
     * #[DoesNotPerformAssertions] or expectNotToPerformAssertions() -- that it performs none, in
     * which case PHPUnit would report the credited test as risky ("This test is not expected to
     * perform assertions but performed 1 assertion"). Kept as a separate method on purpose: inlining
     * the check into create() trips PHPStan level 9 (the caller was already type-checked before the
     * coroutine spawned, making an inline instanceof provably redundant), while a fresh scope keeps
     * the guard self-contained.
     */
    private static function creditCaller(?object $caller, int $count): void
    {
        if ($count > 0 && $caller instanceof TestCase && !$caller->doesNotPerformAssertions()) {
            $caller->addToAssertionCount($count);
            self::$creditedAssertionCount += $count;

            $testId                        = $caller->valueObjectForEvents()->id();
            self::$appliedCredits[$testId] = (self::$appliedCredits[$testId] ?? 0) + $count;
        }
    }

    /**
     * A test whose body errored, skipped or went incomplete only after PHPUnit had already
     * reported it (see $deferredFailures/$deferredSkips). Blocking PHPUnit exempts errored,
     * skipped and incomplete tests from the "did not perform any assertions" check, so the
     * deferred pass must exempt them too; see UselessTests.
     */
    private static function markAbortedAfterReport(?string $testId): void
    {
        if ($testId !== null) {
            UselessTests::markAborted($testId);
        }
    }

    /**
     * Records a test's assertion count as read inside its coroutine after everything has run. The
     * maximum wins: a test may wrap several coroutines (manual approach), and the instance counter
     * only ever grows within a test's lifecycle, so the highest reading is the latest one.
     */
    private static function recordFinalAssertionCount(TestCase $test): void
    {
        $testId = $test->valueObjectForEvents()->id();
        $count  = $test->numberOfAssertionsPerformed();

        if ($test->doesNotPerformAssertions()) {
            self::$declaresNoAssertions[$testId] = true;
        }

        if ($count > (self::$finalAssertionCounts[$testId] ?? -1)) {
            self::$finalAssertionCounts[$testId] = $count;
        }
    }

    /**
     * The ID of the coroutine the current code runs in, or -1 when not inside a coroutine (which
     * includes blocking mode without the Swoole extension loaded at all).
     */
    private static function currentCoroutineId(): int
    {
        if (!extension_loaded('swoole')) {
            return -1;
        }

        // The is_int() check exists for PHPStan only: swoole/ide-helper types getCid() as mixed.
        $cid = Coroutine::getCid();

        return is_int($cid) ? $cid : -1;
    }

    /**
     * Ends the process for an exit() a test called in its body or in a Counit::defer() cleanup,
     * as the call does in blocking mode: there the run stops at once, PHPUnit's shutdown function
     * prints "Fatal error: Premature end of PHP process when running <test>." and sets the exit
     * code. Swoole turns the exit() into a Swoole\ExitException at the call site; left alone,
     * PHPUnit reported it as an error of that test and the run went on to print a summary.
     *
     * Called where the exception leaves the wrapper: on the calling coroutine while that one
     * still waits for the body (before its first yield, or joined) -- its output buffer is
     * flushed as exit() flushes it -- and on the body's own coroutine afterwards. PHPUnit has
     * reset its message by then, or set the one of a later test, so it is set again, for the
     * test the coroutine runs for (see testOfExit()). ShutdownHandler is a PHPUnit internal; if
     * it cannot be used a notice says so and the exception is left to go the way it went
     * before -- ending the process without the message would end it with the status of the
     * exit(), which is 0 for a run that died half-way wherever the test passes a message or 0.
     *
     * Differences that are left: the tests that started meanwhile have printed their progress
     * markers (and their lines in a TeamCity or event log); the exception unwinds the test
     * first, so its finally blocks and, before its first yield or when it is joined, its
     * Counit::defer() cleanups run, which exit() skips; and a coroutine that is started outside
     * any test method and its coroutines has no test to name -- the process ends with the
     * status of the exit(), without the message.
     *
     * Not covered: an exit() outside the wrapper -- in setUp(), in tearDown() and the other
     * after-test hooks (in the automatic approach the hook replay catches it), in a class-level
     * hook, a data provider or a bootstrap script -- which PHPUnit reports as an error there.
     * (PHPUnit's releases differ for the hooks: before 13.4 the message covers the test method
     * only, and the process ends silently with the status of the exit().)
     */
    private static function honorTestExit(\Throwable $thrown): void
    {
        if (!$thrown instanceof \Swoole\ExitException) {
            return;
        }

        $test = self::testOfExit(null);

        if ($test !== null) {
            try {
                \PHPUnit\Runner\ShutdownHandler::setMessage(sprintf('Fatal error: Premature end of PHP process when running %s.', $test->toString()));
            } catch (\Throwable) {
                Helper::notice('test-exit', 'could not register the message PHPUnit prints when a test calls exit() (PHPUnit\'s internals have changed); such a test is reported with a Swoole\ExitException error instead, and the run goes on.');

                return;
            }
        }

        Helper::endProcess($thrown->getStatus());
    }

    /**
     * The test an exit() is attributed to: the one whose method called create() or
     * createAndJoin(), or else the one the calling coroutine (or the nearest of its ancestors
     * that counit started) runs for -- a coroutine a test's coroutine starts from a static
     * closure or a helper has no test object of its own. Null on the coroutine PHPUnit runs
     * on: there the message PHPUnit registered is in place.
     */
    private static function testOfExit(mixed $caller): ?TestCase
    {
        if ($caller instanceof TestCase) {
            return $caller;
        }

        // The ancestors are few; the bound is for a parent ID Swoole reuses.
        $cid = Coroutine::getCid();
        for ($depth = 0; $depth < 64 && is_int($cid) && $cid > 0; $depth++) {
            if (isset(self::$testOfCoroutine[$cid])) {
                return self::$testOfCoroutine[$cid];
            }
            $cid = Coroutine::getPcid($cid);
        }

        return null;
    }

    /**
     * Runs (and forgets) the cleanup callbacks registered under the given coroutine ID, in reverse
     * registration order. Every callback runs even when an earlier one throws -- skipping the rest
     * would leak the resources they were meant to release -- and the first Throwable is rethrown
     * afterwards so the failure still surfaces. A cleanup that a cleanup registers runs as well,
     * once those registered before it have run: left behind, it would be dropped in one place and
     * run with an enclosing call's cleanups in another, depending on the mode.
     */
    private static function runDeferred(int $cid): void
    {
        $firstFailure = null;

        while (($stack = self::$deferred[$cid] ?? []) !== []) {
            unset(self::$deferred[$cid]);

            foreach (array_reverse($stack) as $cleanup) {
                try {
                    $cleanup();
                } catch (\Throwable $e) {
                    // The process is ending, and a cleanup was taken out of a request for
                    // that; see Helper::endProcess().
                    Helper::parkIfEnding();

                    if ($firstFailure === null) {
                        $firstFailure = $e;
                    }
                }
            }
        }

        if ($firstFailure !== null) {
            throw $firstFailure;
        }
    }
}
