<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Event\Test\ConsideredRisky;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\TestRunner\TestResult\Facade as TestResultFacade;

/**
 * Withdraws the risky verdicts PHPUnit reached at a test's first yield for a test that blocking
 * PHPUnit exempts from them, because of a verdict the test only reached afterwards.
 *
 * TestRunner::run() makes two of its risky checks conditional on the test's outcome, right after
 * the test's lifecycle returns -- under counit, the body's first yield, when the test still looks
 * passed:
 *
 * - "This test does not define a code coverage target but is expected to do so"
 *   (requireCoverageMetadata) is skipped for a test that failed, errored, skipped, went
 *   incomplete or was found risky for performing no assertions;
 * - "This test did not perform any assertions" is skipped for a test that errored, skipped or
 *   went incomplete, and as of PHPUnit 12.5.43 / 13.4.6 for one that failed (earlier releases
 *   flag a failed test whose count is zero, and do not treat an exception of a registered
 *   failure type as a failure in either check). Only a manual-approach test that requests no
 *   assertion credit can be flagged at its first yield; the automatic approach is credited,
 *   and decided by UselessTests at the end of the run.
 *
 * A third verdict is withdrawn for another reason: "This test is not expected to perform
 * assertions but performed N assertions", when all N were performed by other tests while
 * PHPUnit's coroutine waited inside the test's counting window (see UselessTests).
 *
 * A test that reaches such an outcome only after its first yield was therefore flagged although
 * blocking mode exempts it: a surplus risky test in the summary and the listing, and a run that
 * `--fail-on-risky` fails for a test that was merely skipped.
 *
 * The verdict cannot be prevented (nothing at the first yield tells what the body will do), and
 * a join would cost every test without a coverage target its concurrency -- in a run that turns
 * the setting on without `--fail-on-risky`, that can be most of the suite. It is corrected
 * instead: once every coroutine has drained and the late verdicts are replayed, the surplus
 * events are taken out of the result collector, which the summary, the risky listing and the
 * exit code are only read from afterwards. What cannot be taken back is what consumed the event
 * when it was emitted: the test's `R` progress marker and the TeamCity and Open Test Reporting
 * output. (The test's TestDox row is put right by TestDoxCorrector, and the test-run history,
 * which keeps the risky verdict of a test that was skipped or went incomplete as the more
 * important one, by HistoryCorrector.)
 *
 * The collector has no public mutator, hence the reflection; it is only attempted when there is
 * a verdict to withdraw, and announced once when PHPUnit's internals no longer allow it.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class SurplusRiskyVerdicts
{
    public const COVERAGE_TARGET_MESSAGE = 'This test does not define a code coverage target but is expected to do so';

    /**
     * Per test ID: which of the two verdicts PHPUnit emitted for the test.
     *
     * @var array<string, array<string, true>>
     */
    private static array $flagged = [];

    /**
     * Per test ID: the number of risky verdicts PHPUnit has recorded for the test, whatever
     * their message.
     *
     * @var array<string, int>
     */
    private static array $verdicts = [];

    /**
     * IDs of the tests left without any risky verdict by withdraw().
     *
     * @var array<string, true>
     */
    private static array $cleared = [];

    /**
     * Whether withdraw() took back every risky verdict PHPUnit had reached for the test: what
     * recorded the test as risky meanwhile (the test-run history) can then record the verdict
     * the test really got. See HistoryCorrector.
     */
    public static function clearedOfRiskyVerdicts(string $testId): bool
    {
        return isset(self::$cleared[$testId]);
    }

    /**
     * Called from the Test\ConsideredRisky subscriber.
     */
    public static function markFlagged(string $testId, string $message): void
    {
        self::$verdicts[$testId] = (self::$verdicts[$testId] ?? 0) + 1;

        if ($message === self::COVERAGE_TARGET_MESSAGE || $message === UselessTests::MESSAGE || str_starts_with($message, UselessTests::UNEXPECTED_MESSAGE_PREFIX)) {
            self::$flagged[$testId][$message] = true;
        }
    }

    /**
     * Call from ExecutionFinished, after every late verdict has been emitted.
     */
    public static function withdraw(): void
    {
        $surplus = self::surplus();
        if ($surplus === []) {
            return;
        }

        self::removeFromResult($surplus);
    }

    /**
     * Whether every risky verdict recorded for the test so far is one withdraw() takes back, so
     * that the test is not risky after all. TestDoxCorrector asks before it replays a late
     * verdict onto the test's row: the row was recorded as risky at the first yield, and a skip
     * or an incomplete does not outrank that status as it does a passed one.
     */
    public static function leavesNoVerdictFor(string $testId): bool
    {
        if (!isset(self::$flagged[$testId])) {
            return false;
        }

        return count(self::surplus()[$testId] ?? []) === (self::$verdicts[$testId] ?? 0);
    }

    /**
     * Whether withdraw() takes (or took) back the test's risky verdict with the given message.
     * Coverage asks before it appends a test's lines: a withdrawn verdict does not cost the
     * test its coverage.
     */
    public static function withdraws(string $testId, string $message): bool
    {
        return isset(self::surplus()[$testId][$message]);
    }

    /**
     * Per test ID: the messages to withdraw.
     *
     * @return array<string, array<string, true>>
     */
    private static function surplus(): array
    {
        if (self::$flagged === []) {
            return [];
        }

        $surplus = [];
        $exempt  = static function (string $testId, string $message) use (&$surplus): void {
            if (isset(self::$flagged[$testId][$message])) {
                $surplus[$testId][$message] = true;
            }
        };

        foreach (LateSkips::forReport() as $deferred) {
            $exempt($deferred['test']->id(), self::COVERAGE_TARGET_MESSAGE);
            $exempt($deferred['test']->id(), UselessTests::MESSAGE);
        }
        foreach (LateFailures::forReport() as $deferred) {
            $testId = $deferred['test']->id();

            // Before PHPUnit 12.5.43 / 13.4.6 neither check treats an exception of a registered
            // failure type as a failure: such a test keeps its coverage-target verdict there.
            $registeredFailure = $deferred['failure']
                && !($deferred['throwable'] instanceof \AssertionError || $deferred['throwable'] instanceof AssertionFailedError);
            if (!$registeredFailure || UselessTests::failedTestsAreExempt()) {
                $exempt($testId, self::COVERAGE_TARGET_MESSAGE);
            }

            // The same releases do not exempt a failed test from the "no assertions" check
            // either; they decide it from the count, and a failing assertion (fail() included)
            // counts as one performed. So does counit there, when it can prove the count (see
            // Counit::correctedAssertionCountFor(); an unprovable count keeps the verdict).
            if (!$deferred['failure'] || UselessTests::failedTestsAreExempt() || (Counit::correctedAssertionCountFor($testId) ?? 0) > 0) {
                $exempt($testId, UselessTests::MESSAGE);
            }
        }
        foreach (UselessTests::lateVerdicts() as $testId) {
            $exempt($testId, self::COVERAGE_TARGET_MESSAGE);
        }
        // Not an exemption: a verdict PHPUnit reached for assertions other tests performed
        // while its coroutine waited inside this test's counting window. See UselessTests.
        foreach (UselessTests::disprovenVerdicts() as $testId => $message) {
            $exempt($testId, $message);
        }

        return $surplus;
    }

    /**
     * @param array<string, array<string, true>> $surplus
     */
    private static function removeFromResult(array $surplus): void
    {
        try {
            $collector = (new \ReflectionProperty(TestResultFacade::class, 'collector'))->getValue();
            if (!is_object($collector)) {
                throw new \LogicException();
            }

            $property = new \ReflectionProperty($collector, 'testConsideredRiskyEvents');
            $events   = $property->getValue($collector);
            if (!is_array($events)) {
                throw new \LogicException();
            }

            $cleared = [];
            foreach ($surplus as $testId => $messages) {
                if (!is_array($events[$testId] ?? null)) {
                    throw new \LogicException();
                }

                $events[$testId] = array_values(array_filter(
                    $events[$testId],
                    static fn (mixed $event): bool => !($event instanceof ConsideredRisky && isset($messages[$event->message()]))
                ));
                if ($events[$testId] === []) {
                    unset($events[$testId]);
                    $cleared[$testId] = true;
                }
            }

            $property->setValue($collector, $events);
            self::$cleared = $cleared;
        } catch (\Throwable) {
            Helper::notice('surplus-risky-verdicts', sprintf('could not withdraw a risky verdict PHPUnit reached at the first yield of %d test(s) that failed, errored, skipped or were found risky only afterwards (PHPUnit\'s internals have changed); they are reported as risky in addition.', count($surplus)));
        }
    }
}
