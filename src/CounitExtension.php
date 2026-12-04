<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Exception as PHPUnitException;
use PHPUnit\Framework\ExceptionWrapper;
use PHPUnit\Framework\TestResult;
use PHPUnit\Framework\Warning;
use PHPUnit\Runner\AfterLastTestHook;
use PHPUnit\Runner\BeforeFirstTestHook;
use PHPUnit\Runner\BeforeTestHook;
use Swoole\Coroutine;

/**
 * Register this extension in your phpunit.xml / phpunit.xml.dist:
 *
 *     <extensions>
 *         <extension class="Deminy\Counit\CounitExtension"/>
 *     </extensions>
 *
 * (PHPUnit 10 removed the test-hook interfaces this class implements, so the 1.x line registers it
 * as <bootstrap class="..."/> instead; the two forms are not interchangeable.)
 *
 * It is what waits for every coroutine to drain before PHPUnit's summary is taken, so it is what
 * makes the run's reported time, its assertion totals, and the replay of late
 * failure/skip/incomplete/risky verdicts correct. Unregistered, PHPUnit prints its summary while
 * tests are still sleeping: the reported time can understate the truth by orders of magnitude, and
 * assertion totals are neither correct nor consistent between a full run and the same tests run in
 * isolation. See docs/compatibility.md, whose every guarantee assumes this extension is registered.
 */
class CounitExtension implements AfterLastTestHook, BeforeFirstTestHook, BeforeTestHook
{
    /**
     * Whether this extension's first hook has run -- i.e. whether it is registered in the run's
     * configuration. PHPUnit calls the BeforeFirstTestHook of every registered extension before
     * the first test, and no configuration shape can register the extension without it, so the
     * flag is the exact answer to "are counit's corrections in play?".
     *
     * @var bool
     */
    private static $registered = false;

    /**
     * @var bool
     */
    private static $noticeIssued = false;

    /**
     * Announces -- once, to STDERR -- that this extension is NOT registered, so none of the
     * corrections below are in play: nothing waits for the tests' coroutines, and PHPUnit prints
     * its summary while tests are still sleeping. The failure mode is otherwise entirely silent,
     * and the numbers it produces look plausible: the reported time can understate the truth by
     * orders of magnitude, and assertion totals are neither correct nor consistent between a full
     * run and the same tests run in isolation (see docs/compatibility.md, whose every guarantee
     * assumes registration).
     *
     * Called from Counit::create()/createAndJoin() rather than from the runner script: the script
     * hands control to PHPUnit and only gets it back after the run, and a suite that never creates
     * a coroutine has nothing to correct in the first place -- so this is both the earliest and the
     * narrowest seam. It still precedes every number the omission invalidates.
     *
     * Silenced by COUNIT_SILENCE_TEARDOWN_NOTICE=1, like the other counit notices, for a project
     * that deliberately runs without it. The message quotes this line's registration element; the
     * 1.x line quotes <bootstrap class="..."/> instead, since PHPUnit 10 removed the hook
     * interfaces this class implements.
     */
    public static function warnIfUnregistered(): void
    {
        if (self::$registered || self::$noticeIssued) {
            return;
        }
        self::$noticeIssued = true;

        if (getenv('COUNIT_SILENCE_TEARDOWN_NOTICE') !== false) {
            return;
        }

        fwrite(
            STDERR,
            sprintf(
                'counit notice: PHPUnit extension %s is not registered, so nothing waits for the tests\' coroutines: the reported time and assertion totals will be wrong, and a failure/skip a test reaches after its first yield cannot be reported natively. Register it in your phpunit.xml: <extensions><extension class="%s"/></extensions>. Set COUNIT_SILENCE_TEARDOWN_NOTICE=1 to silence this notice.%s',
                self::class,
                self::class,
                PHP_EOL
            )
        );
    }

    /**
     * {@inheritDoc}
     */
    public function executeBeforeFirstTest(): void
    {
        self::$registered = true;

        Helper::hideFramesFromStackTraces(true);

        // Segment accounting (see Attribution) relies on cooperative scheduling: a coroutine only
        // ever switches at a yield. Swoole's preemptive scheduler breaks that premise, so
        // attribution stays off under it and the JUnit per-testcase correction falls back to the
        // credit/late arithmetic in Counit::correctedAssertionCountFor().
        Attribution::$enabled = Helper::isCoroutineFriendly()
            && !filter_var((string) ini_get('swoole.enable_preemptive_scheduler'), FILTER_VALIDATE_BOOLEAN);

        if (Helper::isCoroutineFriendly()) {
            // Convert diagnostics a test triggers after its first yield; see Diagnostics.
            Diagnostics::initialize();
        }
    }

    /**
     * {@inheritDoc}
     *
     * Runs from the run's first test onwards, before setUp() and before anything else of that
     * test's class can execute -- which is when the sleep()/usleep() shims for its namespace have
     * to be in place. PHPUnit hands hooks the test's description ("Class::method"), and that is
     * all installShims() needs. (This hook, unlike counit's own TestListener, is registered by
     * PHPUnit before the run starts, so no test is missed.)
     */
    public function executeBeforeTest(string $test): void
    {
        $separator = strpos($test, '::');
        if ($separator !== false) {
            Attribution::installShims(substr($test, 0, $separator));
        }
    }

    /**
     * {@inheritDoc}
     */
    public function executeAfterLastTest(): void
    {
        if (Helper::isCoroutineFriendly()) {
            // Everything in PHPUnit's static assertion counter at this point was already harvested
            // into the last test: the counter is read at the end of each test but only reset at the
            // start of the next one, and no test coroutine can have run in between -- PHPUnit's own
            // bookkeeping between tests (progress output, result cache) only performs STDIO/file
            // calls, which are deliberately excluded from the coroutine hooks (see
            // Helper::coroutineHookFlags()), so control never leaves the main coroutine there.
            // Reset the counter so that, after the drain below, it holds exactly the assertions
            // that ran too late for PHPUnit to see.
            Assert::resetCount();
            Attribution::counterReset();

            // When the only coroutine left is the one created in script /counit, it means all the tests are finally
            // done, and it's time to hand it over to PHPUnit to take care of the rest part.
            // The drain is the main coroutine's longest yield of the run and the one most
            // post-yield test code runs in; it does not go through Attribution's observation
            // points, so counit's converting handler is put on the stack for it here. For the
            // same reason the drain runs outside every per-test code-coverage window, so a
            // coverage window of its own is opened around it -- without one, every post-yield
            // line silently vanishes from the aggregate report. See Coverage.
            Diagnostics::suspended();
            Coverage::startDrainWindow();
            while (Coroutine::stats()['coroutine_num'] > 1) { // @phpstan-ignore offsetAccess.nonOffsetAccessible
                Coroutine::sleep(0.2);
            }
            Coverage::stopDrainWindow();
            Diagnostics::resumed();

            // Correct the run's reported assertion total. PHPUnit attributes assertions to tests
            // through a per-test window over a static counter, so under counit every real assertion
            // ends up in exactly one of two places: harvested into whatever test's window happened
            // to be open when it ran (already part of the reported total, possibly double-counting
            // an up-front credit), or -- having run after the last window closed -- in the counter
            // residue drained above. Therefore:
            //     true total = reported total - up-front credits + residue + late instance counts
            // which holds for both the automatic and the manual approach. The last term covers the
            // assertions PHPUnit counts on the test object instead of through the static counter --
            // mock/prophecy verification and the exception-expectation checks -- which run inside
            // the test's coroutine, after PHPUnit read that test's count; see
            // AssertionCountListener.
            // The JUnit XML report needs its own correction: its per-testcase `assertions`
            // attributes were read from the test objects as PHPUnit reported them, so they carry
            // the up-front credits (inflating every automatic-approach test's count, even in
            // fully synchronous suites), miss the assertions counted on the test object after its
            // report, and hold whatever the test's counting window happened to catch. The logger
            // buffers the report and only writes it from flush(), which TestResult::flushListeners()
            // triggers after this hook has run.
            // Replay the skip/incomplete verdicts PHPUnit could not reach on its own: a
            // markTestSkipped()/markTestIncomplete() call made after the test's first yield is
            // thrown mid-body -- nothing is registered up front for a join decision to detect --
            // and lands in Counit::$deferredSkips after PHPUnit already reported the test as
            // passed. Handing each stashed Throwable to the public TestResult::addError() here,
            // after the drain and before the printer reads the result, classifies it natively
            // (PHPUnit 8/9 route SkippedTest/IncompleteTest to their skipped/incomplete records
            // in addError()): the Skipped:/Incomplete: summary counts, the listings and -- via
            // the script's exit-code alignment -- the --fail-on-skipped/--fail-on-incomplete
            // exit codes (PHPUnit 9) match a blocking run exactly, with no test-count
            // compensation needed. A successfully replayed entry leaves $deferredSkips, so the
            // script's notice only reports what could not be recorded; the recorded per-test
            // status stays "passed" (the run already moved past it), and the printer appends a
            // late S/I progress character -- both documented. Runs before the useless-test pass
            // below so the listener verdicts re-mark the replayed tests as aborted.
            // Replay the failure/error verdicts the same way: a body (or in-coroutine hook)
            // Throwable that arrived only after the test's first yield lands in
            // Counit::$deferredFailures, and used to surface only in the `counit` script's
            // STDERR block with a forced exit code 1 while PHPUnit itself reported OK. Handing
            // it to the public addFailure()/addError() here -- blocking PHPUnit's own
            // classification: an AssertionFailedError fails the test, anything else errors it
            // -- makes the FAILURES!/ERRORS! summary counts, the listings and (via the script's
            // alignment) the native exit codes 1/2 match a blocking run exactly; a PHPUnit
            // warning goes to addWarning(), as TestResult::run() classifies it. A successfully
            // replayed entry leaves $deferredFailures, so the script's block only reports what
            // could not be recorded -- and only that fallback still forces exit code 1.
            //
            // Both kinds are replayed in ONE pass, in the order their tests started -- the order
            // blocking PHPUnit reports them in -- rather than in the order their coroutines
            // happened to finish: the trailing progress characters and each listing section
            // then read as in a blocking run. (A verdict PHPUnit reached natively, before a
            // yield, is already recorded and still precedes them in its section.) A late error
            // that is not a PHPUnit exception is wrapped the way TestResult::run() wraps it, so
            // that its listing has PHPUnit's format -- class, message and the filtered trace --
            // instead of PHP's raw string form with the full stack; see lateError().
            $this->replayLateVerdicts();

            // Emit the "did not perform any assertions" verdicts (and their mirror) PHPUnit
            // could not reach on its own, now that every coroutine has drained and the per-test
            // tallies are final. This hook runs before the result printer writes its footer, so
            // a RiskyTestError handed to TestResult::addFailure() here still enters the risky
            // list, the summary's Risky count, and -- through the `counit` script's exit-code
            // alignment -- the --fail-on-risky exit code.
            UselessTests::emitDeferred();

            // The result cache's defects are already exact (the replays above notify its
            // listener adapter, and it persists only after this hook); its times still hold
            // time-to-first-yield, so they are overwritten with the measured wall-clock
            // durations before that persist. See HistoryCorrector.
            HistoryCorrector::correct();

            JunitXmlCorrector::correct();

            $this->correctAssertionCount(
                Assert::getCount()
                - Counit::$creditedAssertionCount
                + AssertionCountListener::lostAssertionCount()
                + Attribution::relocatedCount()
            );
        }
    }

    /**
     * Hand the verdicts that only became known after a test's first yield to PHPUnit, in the
     * order their tests started. A replayed entry leaves Counit::$deferredSkips /
     * $deferredFailures, so the `counit` script only reports what could not be recorded.
     */
    private function replayLateVerdicts(): void
    {
        $result = Counit::$testResult;
        if ($result instanceof TestResult) {
            $rank    = array_flip(array_keys(AssertionCountListener::recordedTests()));
            $entries = [];
            foreach (Counit::$deferredSkips as $description => $throwable) {
                if (isset(Counit::$deferredSkipTests[$description])) {
                    $entries[] = [true, $description, Counit::$deferredSkipTests[$description], $throwable];
                }
            }
            foreach (Counit::$deferredFailures as $description => $throwable) {
                if (isset(Counit::$deferredFailureTests[$description])) {
                    $entries[] = [false, $description, Counit::$deferredFailureTests[$description], $throwable];
                }
            }

            // A stable sort by start position: usort() is not stable before PHP 8.0, so the
            // position in the unsorted list breaks ties (several verdicts of one test: its
            // skips first, then in completion order), and a test PHPUnit never recorded sorts
            // last.
            $order = [];
            foreach ($entries as $index => $entry) {
                $key           = spl_object_id($entry[2]);
                $order[$index] = [isset($rank[$key]) ? $rank[$key] : PHP_INT_MAX, $index];
            }
            asort($order);

            foreach (array_keys($order) as $index) {
                [$isSkip, $description, $test, $throwable] = $entries[$index];

                try {
                    if ($isSkip) {
                        // PHPUnit 8/9 route SkippedTest/IncompleteTest to their own records.
                        $result->addError($test, $throwable, 0.0);
                        unset(Counit::$deferredSkips[$description]);

                        continue;
                    }

                    if ($throwable instanceof Warning) {
                        // A PHPUnit warning (addWarning(), a deprecated assertion or
                        // expectation method, ...) is thrown by runBare() itself, at its very
                        // end -- for a test that yielded, after the first yield.
                        // TestResult::run() catches that class ahead of everything else and
                        // records a warning: exit code 0, not the error (exit code 2)
                        // addError() would make of it.
                        $result->addWarning($test, $throwable, 0.0);
                    } elseif ($throwable instanceof AssertionFailedError) {
                        $result->addFailure($test, $throwable, 0.0);
                    } else {
                        $result->addError($test, self::lateError($throwable), 0.0);
                    }
                    unset(Counit::$deferredFailures[$description]);
                } catch (\Throwable $t) {
                    // Left in its list: the script's block or notice reports it instead.
                }
            }
        }

        Counit::$deferredSkipTests    = [];
        Counit::$deferredFailureTests = [];
    }

    /**
     * TestResult::run() never hands a foreign Throwable to addError() as it is: it wraps it in
     * an ExceptionWrapper, whose string form is what the result printer lists ("Class: message"
     * and PHPUnit's filtered trace). An unwrapped one is listed as PHP renders it -- message,
     * file and line in one row and the complete stack trace. PHPUnit's own exceptions are passed
     * through, as there. Should the wrapper be unusable, the Throwable is reported unwrapped:
     * the verdict matters more than the format of its listing.
     */
    private static function lateError(\Throwable $throwable): \Throwable
    {
        if ($throwable instanceof PHPUnitException) {
            return $throwable;
        }

        try {
            return new ExceptionWrapper($throwable);
        } catch (\Throwable $t) {
            return $throwable;
        }
    }

    /**
     * Add $delta to the assertion total PHPUnit is about to report.
     *
     * This hook runs before the result printer prints its footer, so adjusting the printer here
     * makes the reported total match a blocking (non-Swoole) run exactly. Unlike the per-test
     * counts, that total lives in the printer alone -- TestResult does not track it -- and the
     * printer keeps it in a property with no public mutator, hence the reflection. The printer is
     * reached through the TestResult it was registered on as a listener, since this hook is handed
     * nothing of its own; the property is looked up by name rather than by printer class so that
     * both PHPUnit 8's ResultPrinter and PHPUnit 9's DefaultResultPrinter (and subclasses of it,
     * such as CliTestDoxPrinter) are covered. If PHPUnit's internals change, the correction is
     * skipped rather than breaking the run.
     */
    private function correctAssertionCount(int $delta): void
    {
        if (($delta === 0) || !(Counit::$testResult instanceof TestResult)) {
            return;
        }

        try {
            $listeners = new \ReflectionProperty(TestResult::class, 'listeners');
            if (PHP_VERSION_ID < 80100) {
                // A no-op since PHP 8.1 (and deprecated since 8.5), but required on the PHP 7.2
                // through 8.0 part of this branch's supported range.
                $listeners->setAccessible(true);
            }
            $value = $listeners->getValue(Counit::$testResult);

            if (!is_array($value)) {
                self::announceUncorrectedAssertionCount($delta);

                return;
            }

            // PHPUnit's own result printer (DefaultResultPrinter on PHPUnit 9, the ResultPrinter
            // class on 8) prints the total, so only a missing counter on it means changed
            // internals. A custom --printer that does not extend it prints no total to correct.
            $stockPrinter     = class_exists('PHPUnit\TextUI\DefaultResultPrinter') ? 'PHPUnit\TextUI\DefaultResultPrinter' : 'PHPUnit\TextUI\ResultPrinter';
            $stockPrinterSeen = false;
            $corrected        = false;
            foreach ($value as $listener) {
                if (!is_object($listener)) {
                    continue;
                }
                if ($listener instanceof $stockPrinter) {
                    $stockPrinterSeen = true;
                }

                $reflection = new \ReflectionObject($listener);
                if (!$reflection->hasProperty('numAssertions')) {
                    continue;
                }

                $property = $reflection->getProperty('numAssertions');
                if (PHP_VERSION_ID < 80100) {
                    // Same as above: only needed on PHP < 8.1.
                    $property->setAccessible(true);
                }
                $total = $property->getValue($listener);

                if (is_int($total)) {
                    $property->setValue($listener, max(0, $total + $delta));
                    $corrected = true;
                }
            }

            if (!$corrected && $stockPrinterSeen) {
                self::announceUncorrectedAssertionCount($delta);
            }
        } catch (\ReflectionException $e) {
            // PHPUnit's internals have changed; leave the (approximate) total as is.
            self::announceUncorrectedAssertionCount($delta);
        }
    }

    private static function announceUncorrectedAssertionCount(int $delta): void
    {
        Helper::notice('assertion-total', sprintf('could not correct the assertion total in PHPUnit\'s summary (no result printer with a numAssertions counter was found, or PHPUnit\'s internals have changed); the reported total is off by %d.', -$delta));
    }
}
