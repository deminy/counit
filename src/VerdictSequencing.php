<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Event\TestSuite\Started as TestSuiteStarted;
use PHPUnit\Event\TestSuite\StartedSubscriber as TestSuiteStartedSubscriber;
use PHPUnit\Event\TestSuite\TestSuite;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase as PhpunitTestCase;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * The join switch for PHPUnit's verdict-sequencing features. Per run: the --stop-on-* family
 * (defect/error/failure/warning/risky/deprecation/notice/skipped/incomplete, threshold forms
 * included), on PHPUnit 13.3+ --repeat/--retry, and on PHPUnit 13.4+ --timeout (a time limit for
 * the whole run). Per test: the #[Repeat] and #[Retry] attributes (PHPUnit 13.3+), which ask for
 * the same repetition/retry sequencing for one test method only.
 *
 * All of these make PHPUnit decide something BETWEEN tests from the verdicts it has so far:
 * whether to start the next test at all (TestSuite::run() consults shouldStop() before each
 * one), whether to run another repetition (--repeat stops a test's repetitions at its first
 * failure), whether to retry (--retry re-attempts until the first success), or whether the
 * run's time limit is exceeded (--timeout checks its deadline as each test finishes, and arms an
 * alarm for the remaining time while a test runs). Under counit a
 * post-yield verdict only exists once the whole test loop has finished, so every one of these
 * silently degenerated: --stop-on-failure reacted to pre-yield failures only, --repeat ran
 * every repetition, --retry never retried the flaky post-yield tests it exists for, and --timeout
 * never fired (the alarm was disarmed at each test's first yield, and the rest of the bodies ran
 * in the end-of-run drain, where nothing checks the deadline). There
 * is no partial fix -- by the time a deferred verdict exists there is nothing left to stop --
 * so while any of these options is active, EVERY test is joined at its first yield (the
 * TimeLimit/OutputExpectations switch shape): each verdict is native and final before the next
 * scheduling decision, giving the options their exact blocking semantics at the price of the
 * run's concurrency (one STDERR notice announces this).
 *
 * Deliberately per run: the flags say "sequence my verdicts", which is inherently serial. This
 * is NOT the rejected --fail-on-risky join (that flag only affects the exit code, correct
 * without joining, and is common in CI where a silent serialization would hurt) -- the
 * --stop-on-*, --repeat, --retry and --timeout options are explicit requests for sequenced
 * behavior that is otherwise silently wrong.
 *
 * #[Repeat]/#[Retry] put the same request on a single test method, so only that method's
 * repetitions/attempts are joined (iteratesTest()), silently, like every other per-test join;
 * the rest of the run keeps its concurrency. Without the join the attributes degenerated exactly
 * like the options -- and the run's assertion total was wrong too, since a repetition PHPUnit
 * would have skipped ran its assertions. The repetitions of DIFFERENT tests cannot overlap
 * either way: PHPUnit runs one test's repetitions in a loop on its own call stack, so the only
 * way to let the next test start is to return from the current repetition -- which is the very
 * moment PHPUnit reads its verdict. (Only a test's LAST repetition/attempt sequences nothing;
 * leaving that one unjoined was considered and rejected: a 1/N gain for a rule that depends on
 * how PHPUnit's loops consume the last verdict.)
 *
 * A retried test needs a barrier on top of the join (registerRetryBarrier()): PHPUnit collects
 * the events of each attempt instead of dispatching them, and DISCARDS the collection of an
 * attempt it retries. While a joined attempt waits, the tests still in flight go on, and
 * whatever they do in that window belongs to the attempt as far as PHPUnit can tell: their
 * assertions are harvested into the attempt's count, their deprecations, warnings and notices
 * are events of the collection -- all gone with a failed attempt (measured: a run lost two of
 * eight assertions, and a deprecation, a warning and a notice at once). So every in-flight
 * coroutine is drained before a retried test's first attempt; nothing new starts until its last
 * attempt is over, and the attempts have the run to themselves, as in blocking mode. The price
 * is the overlap between the retried test and the tests still in flight when it starts. A
 * repeated test needs no barrier: PHPUnit dispatches its repetitions' events as they happen.
 * Neither do the options: with every test joined, nothing is in flight.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class VerdictSequencing
{
    private static bool $active = false;

    private static bool $noticeIssued = false;

    /**
     * Whether the installed PHPUnit can repeat/retry single tests (13.3+); resolved on first use.
     */
    private static ?bool $iterationSupported = null;

    /**
     * The assertions performed during the retry barrier's drains; see drainBeforeRetriedTest().
     */
    private static int $drainedAssertionCount = 0;

    /**
     * Remembers whether any verdict-sequencing option is active for this run; called from
     * CounitExtension::bootstrap() with the same Configuration instance PHPUnit's runner reads.
     * Before this runs, activeForRun() reports false -- degrading to counit's pre-existing
     * (non-joining) behavior, never breaking a run whose extension did not bootstrap.
     */
    public static function initialize(Configuration $configuration): void
    {
        try {
            // PHPUnit 13.2.0 gave each option a threshold form (--stop-on-failure=3) and an
            // accessor for it (stopOnFailureThreshold(): 0 when the option is off). The boolean
            // accessors (stopOnFailure()) are all PHPUnit 12.5 to 13.1 have; they are deprecated
            // as of 13.5 and removed in PHPUnit 14.
            $suffix = Helper::phpunitIncludes(['13.2' => '13.2.0']) ? 'Threshold' : '';
            $active = false;
            foreach (['Defect', 'Error', 'Failure', 'Warning', 'Risky', 'Deprecation', 'Notice', 'Skipped', 'Incomplete'] as $kind) {
                $setting = $configuration->{'stopOn' . $kind . $suffix}();
                if ($setting === true || (is_int($setting) && $setting > 0)) {
                    $active = true;

                    break;
                }
            }

            // --repeat/--retry exist only as of PHPUnit 13 (both default to 1); the
            // method_exists() guards cover the 12.5 line, which the analyzed vendor tree
            // cannot see.
            if (!$active && method_exists($configuration, 'repeat') && (int) $configuration->repeat() > 1) { // @phpstan-ignore function.alreadyNarrowedType
                $active = true;
            }
            if (!$active && method_exists($configuration, 'retry') && (int) $configuration->retry() > 1) { // @phpstan-ignore function.alreadyNarrowedType
                $active = true;
            }
            // --timeout exists only as of PHPUnit 13.4.
            if (!$active && method_exists($configuration, 'hasTimeout') && $configuration->hasTimeout() === true) { // @phpstan-ignore function.alreadyNarrowedType
                $active = true;
            }

            self::$active = $active;
        } catch (\Throwable) {
            self::$active = false;
            Helper::notice('verdict-sequencing', 'could not read the --stop-on-*, --repeat, --retry and --timeout settings (PHPUnit\'s internals have changed); if any of them is set, it may not react to tests that finish after their first yield.');
        }
    }

    /**
     * Whether tests must be joined at their first yield because PHPUnit sequences verdicts in
     * this run.
     */
    public static function activeForRun(): bool
    {
        return self::$active;
    }

    /**
     * Whether PHPUnit runs this test as one repetition of a repeated test or one attempt of a
     * retried one -- through #[Repeat]/#[Retry] or --repeat/--retry -- and so reads its verdict,
     * the moment it returns, to decide about the next repetition or attempt: such a test must be
     * joined at its first yield. PHPUnit stamps the decision on the test object (after resolving
     * attribute-over-option precedence and the method's eligibility), so this asks the object
     * rather than re-deriving it from metadata.
     *
     * Both accessors are PHPUnit internals: before 13.3 they do not exist and nothing is
     * repeated or retried; from 13.3 on, a failure to read them degrades to the non-joining
     * behavior with a notice.
     */
    public static function iteratesTest(PhpunitTestCase $test): bool
    {
        self::$iterationSupported ??= Helper::phpunitIncludes(['13.3' => '13.3.0']);
        if (!self::$iterationSupported) {
            return false;
        }

        try {
            return $test->totalRepetitions() > 1 || $test->maxAttempts() > 1;
        } catch (\Throwable) {
            Helper::notice('verdict-sequencing-iteration', 'could not read whether a test is repeated or retried (PHPUnit\'s internals have changed); #[Repeat] and #[Retry] may not react to tests that finish after their first yield.');

            return false;
        }
    }

    /**
     * Registers the barrier a retried test needs on top of the join (see the class docblock);
     * called from CounitExtension::bootstrap() under Swoole. The seam is the TestSuite\Started
     * event of the suite PHPUnit wraps a retried test (each data set of one) in: the last event
     * dispatched before the collecting starts. Test\PreparationStarted, where the global-state
     * barrier drains, is already part of the collection.
     */
    public static function registerRetryBarrier(Facade $facade): void
    {
        // Nothing is retried before PHPUnit 13.3.
        if (!(self::$iterationSupported ??= Helper::phpunitIncludes(['13.3' => '13.3.0']))) {
            return;
        }

        $facade->registerSubscriber(new class implements TestSuiteStartedSubscriber {
            #[\Override]
            public function notify(TestSuiteStarted $event): void
            {
                VerdictSequencing::drainBeforeRetriedTest($event->testSuite());
            }
        });
    }

    /**
     * Waits for every in-flight coroutine if the starting suite is the one of a retried test.
     *
     * This runs between two tests: what the draining coroutines assert lands in PHPUnit's
     * assertion counter after the previous test's count was taken and before the counter is
     * reset for the next one, where it would be wiped. It is counted here instead and added to
     * the end-of-run correction of the total (drainedAssertionCount()); the per-test counts of
     * the JUnit report come from Attribution, which the wait's bracket keeps informed, and the
     * same bracket arms the handler that converts the diagnostics triggered meanwhile (see
     * Diagnostics). No code-coverage window is open between two tests either, so the drain gets
     * the one the end-of-run drain has (see Coverage); without it the lines the draining tests
     * execute vanish from the aggregate report.
     *
     * @internal called by the subscriber registerRetryBarrier() registers
     */
    public static function drainBeforeRetriedTest(TestSuite $testSuite): void
    {
        try {
            $retried = $testSuite->isForRetriedTestMethod();
        } catch (\Throwable) {
            Helper::notice('verdict-sequencing-retry-barrier', 'could not tell whether a test is retried (PHPUnit\'s internals have changed); what other tests assert or trigger while a #[Retry] test\'s failed attempt runs may be missing from the results.');

            return;
        }

        if (!$retried || !Helper::isCoroutineFriendly()) {
            return;
        }

        Coverage::startDrainWindow();
        $before = Assert::getCount();
        Attribution::awaitInFlightCoroutines();
        self::$drainedAssertionCount += Assert::getCount() - $before;
        Coverage::stopDrainWindow();
    }

    /**
     * The assertions performed during the retry barrier's drains, which no per-test window of
     * PHPUnit's saw; a term of the end-of-run correction in CounitExtension.
     */
    public static function drainedAssertionCount(): int
    {
        return self::$drainedAssertionCount;
    }

    /**
     * Announces -- once, to STDERR (excluded from the coroutine hooks, so it cannot yield) --
     * that the run is serialized; called from CounitExtension::bootstrap() when running under
     * Swoole with a verdict-sequencing option active. Silenced by
     * COUNIT_SILENCE_TEARDOWN_NOTICE=1, like the other counit notices.
     */
    public static function announceSerializedRun(): void
    {
        if (self::$noticeIssued || getenv('COUNIT_SILENCE_TEARDOWN_NOTICE') !== false) {
            self::$noticeIssued = true;

            return;
        }
        self::$noticeIssued = true;

        fwrite(STDERR, 'counit notice: a verdict-sequencing option (--stop-on-*, --repeat, --retry or --timeout) is active, so every test is joined at its first yield to make each verdict final before PHPUnit\'s next scheduling decision -- the run is serialized (exact blocking semantics, no concurrency). Set COUNIT_SILENCE_TEARDOWN_NOTICE=1 to silence this notice.' . PHP_EOL);
    }
}
