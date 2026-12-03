<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Event\Code\Test;
use PHPUnit\Event\Test\ConsideredRisky;
use PHPUnit\Event\Test\ConsideredRiskySubscriber;
use PHPUnit\Event\Test\DeprecationTriggered;
use PHPUnit\Event\Test\DeprecationTriggeredSubscriber;
use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\ErroredSubscriber;
use PHPUnit\Event\Test\Failed;
use PHPUnit\Event\Test\FailedSubscriber;
use PHPUnit\Event\Test\MarkedIncomplete;
use PHPUnit\Event\Test\MarkedIncompleteSubscriber;
use PHPUnit\Event\Test\NoticeTriggered;
use PHPUnit\Event\Test\NoticeTriggeredSubscriber;
use PHPUnit\Event\Test\PhpDeprecationTriggered;
use PHPUnit\Event\Test\PhpDeprecationTriggeredSubscriber;
use PHPUnit\Event\Test\PhpNoticeTriggered;
use PHPUnit\Event\Test\PhpNoticeTriggeredSubscriber;
use PHPUnit\Event\Test\PhpunitDeprecationTriggered;
use PHPUnit\Event\Test\PhpunitDeprecationTriggeredSubscriber;
use PHPUnit\Event\Test\PhpunitErrorTriggered;
use PHPUnit\Event\Test\PhpunitErrorTriggeredSubscriber;
use PHPUnit\Event\Test\PhpunitWarningTriggered;
use PHPUnit\Event\Test\PhpunitWarningTriggeredSubscriber;
use PHPUnit\Event\Test\PhpWarningTriggered;
use PHPUnit\Event\Test\PhpWarningTriggeredSubscriber;
use PHPUnit\Event\Test\Skipped;
use PHPUnit\Event\Test\SkippedSubscriber;
use PHPUnit\Event\Test\WarningTriggered;
use PHPUnit\Event\Test\WarningTriggeredSubscriber;
use PHPUnit\Framework\TestStatus\TestStatus;
use PHPUnit\Logging\TestDox\Subscriber as TestDoxSubscriber;
use PHPUnit\Logging\TestDox\TestResult as TestDoxResult;
use PHPUnit\Logging\TestDox\TestResultCollector;
use PHPUnit\Runner\Extension\Facade as ExtensionFacade;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Makes the TestDox result (`--testdox`, `--testdox-summary`, `--testdox-html`, `--testdox-text`)
 * carry what PHPUnit learns about a test only after the test's row was recorded.
 *
 * PHPUnit's TestDox collector records one row per test when the test finishes -- under counit, at
 * the body's first yield, when the test still looks passed. A verdict replayed after the drain
 * (see LateFailures, LateSkips, UselessTests, HandlerIsolation) reaches the collector outside any
 * prepared test: a failure or a risky verdict only changes its "current status", which nothing
 * records anymore, so the row keeps its check mark; an error (and, on newer PHPUnit releases, a
 * skip or an incomplete) is taken for a test that never started and gets a SECOND row next to the
 * passed one. A deprecation, notice or warning triggered while the coroutines drain is lost the
 * same way as a failure. The summary, the listings and the exit code were exact; the TestDox
 * output was not.
 *
 * The correction lets the collector do its own work on the right row. From the drain on, counit's
 * subscribers -- registered at bootstrap, so they are notified before the collector's -- put the
 * collector into the state it had while that test ran: its `status` and `throwable` are loaded
 * from the row the test already has, and its `prepared` flag is set, so the collector's own
 * handler applies its own rules (the issue filter, TestStatus::isMoreImportantThan()) and adds no
 * row. When an event of another test arrives, and once at the end, the resulting status is
 * written back over the row, in place: the rows keep their order, which matters for the data sets
 * of one test method (they share a line number, PHPUnit's sort key).
 *
 * Nothing is mirrored from PHPUnit except the row's constructor. On any shape mismatch the
 * collector is left alone -- the pre-existing output -- and a notice says so.
 *
 * Rejected: computing the rows' statuses in counit (it would duplicate the collector's mapping of
 * events to statuses and its issue filter), and removing a row to let the collector record it
 * again (a re-recorded row moves to the end of its class, reordering data sets).
 *
 * Residual: a diagnostic that a test triggers after its first yield while ANOTHER test is being
 * joined (not during the drain) still updates the joined test's status, as it always did. Routing
 * it would need the collector's state swapped around every event of the run, not just the late
 * ones.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class TestDoxCorrector
{
    private static bool $configured = false;

    /**
     * The TestDox collector while late verdicts are replayed, null otherwise.
     */
    private static ?TestResultCollector $collector = null;

    /**
     * Test ID => position of the test's row in the collector's `tests` property.
     *
     * @var array<string, array{string, int}>
     */
    private static array $rows = [];

    /**
     * The row the collector's current status belongs to: its position and its test's ID.
     *
     * @var array{string, int, string}|null
     */
    private static ?array $current = null;

    /**
     * Registers the subscribers that route a replayed verdict to its test's row; call from the
     * extension's bootstrap(). The configuration only tells whether a missing collector is worth
     * a notice: PHPUnit creates one for exactly these three settings.
     */
    public static function register(Configuration $configuration, ExtensionFacade $facade): void
    {
        self::$configured = $configuration->outputIsTestDox() || $configuration->hasLogfileTestdoxHtml() || $configuration->hasLogfileTestdoxText();

        $facade->registerSubscribers(
            new class implements FailedSubscriber {
                #[\Override]
                public function notify(Failed $event): void
                {
                    TestDoxCorrector::route($event->test());
                }
            },
            new class implements ErroredSubscriber {
                #[\Override]
                public function notify(Errored $event): void
                {
                    TestDoxCorrector::route($event->test());
                }
            },
            new class implements SkippedSubscriber {
                #[\Override]
                public function notify(Skipped $event): void
                {
                    TestDoxCorrector::route($event->test());
                }
            },
            new class implements MarkedIncompleteSubscriber {
                #[\Override]
                public function notify(MarkedIncomplete $event): void
                {
                    TestDoxCorrector::route($event->test());
                }
            },
            new class implements ConsideredRiskySubscriber {
                #[\Override]
                public function notify(ConsideredRisky $event): void
                {
                    TestDoxCorrector::route($event->test());
                }
            },
            new class implements DeprecationTriggeredSubscriber {
                #[\Override]
                public function notify(DeprecationTriggered $event): void
                {
                    TestDoxCorrector::route($event->test());
                }
            },
            new class implements NoticeTriggeredSubscriber {
                #[\Override]
                public function notify(NoticeTriggered $event): void
                {
                    TestDoxCorrector::route($event->test());
                }
            },
            new class implements WarningTriggeredSubscriber {
                #[\Override]
                public function notify(WarningTriggered $event): void
                {
                    TestDoxCorrector::route($event->test());
                }
            },
            new class implements PhpDeprecationTriggeredSubscriber {
                #[\Override]
                public function notify(PhpDeprecationTriggered $event): void
                {
                    TestDoxCorrector::route($event->test());
                }
            },
            new class implements PhpNoticeTriggeredSubscriber {
                #[\Override]
                public function notify(PhpNoticeTriggered $event): void
                {
                    TestDoxCorrector::route($event->test());
                }
            },
            new class implements PhpWarningTriggeredSubscriber {
                #[\Override]
                public function notify(PhpWarningTriggered $event): void
                {
                    TestDoxCorrector::route($event->test());
                }
            },
            new class implements PhpunitDeprecationTriggeredSubscriber {
                #[\Override]
                public function notify(PhpunitDeprecationTriggered $event): void
                {
                    TestDoxCorrector::route($event->test());
                }
            },
            new class implements PhpunitErrorTriggeredSubscriber {
                #[\Override]
                public function notify(PhpunitErrorTriggered $event): void
                {
                    TestDoxCorrector::route($event->test());
                }
            },
            new class implements PhpunitWarningTriggeredSubscriber {
                #[\Override]
                public function notify(PhpunitWarningTriggered $event): void
                {
                    TestDoxCorrector::route($event->test());
                }
            },
        );
    }

    /**
     * Starts routing; call right before the end-of-run drain. From here on no test is prepared
     * anymore, so every test event belongs to a test that already has its row.
     */
    public static function begin(): void
    {
        try {
            $collector = null;
            foreach (JunitXmlCorrector::registeredSubscribers() as $subscriber) {
                if ($subscriber instanceof TestDoxSubscriber) {
                    $collector = (new \ReflectionProperty(TestDoxSubscriber::class, 'collector'))->getValue($subscriber);

                    break;
                }
            }
            if (!$collector instanceof TestResultCollector) {
                if (self::$configured) {
                    self::announceUncorrectedOutput();
                }

                return; // No TestDox output in this run.
            }

            $rows = [];
            foreach (self::tests($collector) as $key => $results) {
                foreach ($results as $index => $result) {
                    $rows[$result->test()->id()] = [$key, $index];
                }
            }

            // Whatever status the collector holds now belongs to no test: it is what a
            // diagnostic triggered between two tests left behind.
            self::setState($collector, null, null, false);

            self::$rows      = $rows;
            self::$collector = $collector;
        } catch (\Throwable) {
            self::announceUncorrectedOutput();
        }
    }

    /**
     * Prepares the collector for an event of $test; called by the subscribers above, ahead of
     * the collector's own. No-op outside begin()/finish().
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function route(Test $test): void
    {
        $collector = self::$collector;
        if ($collector === null || (self::$current !== null && self::$current[2] === $test->id())) {
            return;
        }

        try {
            self::writeBack($collector);

            if (!isset(self::$rows[$test->id()])) {
                return; // No row to correct: the collector records the verdict as it always did.
            }

            [$key, $index] = self::$rows[$test->id()];
            $result        = self::tests($collector)[$key][$index];

            $status    = $result->status();
            $throwable = $result->throwable();

            // A row recorded as risky at the test's first yield for a verdict PHPUnit would not
            // have reached had it known the test's outcome (see SurplusRiskyVerdicts) starts
            // over as passed: a skip or an incomplete does not outrank "risky" in the collector.
            if ($status->isRisky() && SurplusRiskyVerdicts::leavesNoVerdictFor($test->id())) {
                $status    = TestStatus::success();
                $throwable = null;
            }

            self::setState($collector, $status, $throwable, true);
            self::$current = [$key, $index, $test->id()];
        } catch (\Throwable) {
            self::abandon();
        }
    }

    /**
     * Stops routing; call after the last late verdict was replayed.
     */
    public static function finish(): void
    {
        $collector = self::$collector;
        if ($collector === null) {
            return;
        }

        try {
            self::writeBack($collector);
        } catch (\Throwable) {
            self::abandon();
        }

        self::$collector = null;
        self::$rows      = [];
    }

    /**
     * Writes the status the collector reached for the current row back over that row, and
     * returns the collector to its state between tests.
     */
    private static function writeBack(TestResultCollector $collector): void
    {
        if (self::$current === null) {
            return;
        }

        [$key, $index] = self::$current;
        self::$current = null;

        $status    = (new \ReflectionProperty(TestResultCollector::class, 'status'))->getValue($collector);
        $throwable = (new \ReflectionProperty(TestResultCollector::class, 'throwable'))->getValue($collector);
        self::setState($collector, null, null, false);

        $tests = self::tests($collector);
        if ($status instanceof TestStatus && ($throwable === null || $throwable instanceof \PHPUnit\Event\Code\Throwable)) {
            $tests[$key][$index] = new TestDoxResult($tests[$key][$index]->test(), $status, $throwable);
            (new \ReflectionProperty(TestResultCollector::class, 'tests'))->setValue($collector, $tests);
        }
    }

    /**
     * The collector's rows, per class key, validated.
     *
     * @return array<string, array<int, TestDoxResult>>
     */
    private static function tests(TestResultCollector $collector): array
    {
        $tests = (new \ReflectionProperty(TestResultCollector::class, 'tests'))->getValue($collector);
        if (!is_array($tests)) {
            throw new \UnexpectedValueException('Unexpected shape of the TestDox result collector.');
        }

        $rows = [];
        foreach ($tests as $key => $results) {
            if (!is_array($results)) {
                throw new \UnexpectedValueException('Unexpected shape of the TestDox result collector.');
            }

            $rows[(string) $key] = [];
            foreach ($results as $index => $result) {
                if (!is_int($index) || !$result instanceof TestDoxResult) {
                    throw new \UnexpectedValueException('Unexpected shape of the TestDox result collector.');
                }

                $rows[(string) $key][$index] = $result;
            }
        }

        return $rows;
    }

    private static function setState(TestResultCollector $collector, mixed $status, mixed $throwable, bool $prepared): void
    {
        (new \ReflectionProperty(TestResultCollector::class, 'status'))->setValue($collector, $status);
        (new \ReflectionProperty(TestResultCollector::class, 'throwable'))->setValue($collector, $throwable);
        (new \ReflectionProperty(TestResultCollector::class, 'prepared'))->setValue($collector, $prepared);
    }

    /**
     * Gives up mid-way: the collector goes back to recording late verdicts on its own.
     */
    private static function abandon(): void
    {
        $collector       = self::$collector;
        self::$collector = null;
        self::$current   = null;
        self::$rows      = [];

        try {
            if ($collector !== null) {
                self::setState($collector, null, null, false);
            }
        } catch (\Throwable) {
            // Nothing left to restore.
        }

        self::announceUncorrectedOutput();
    }

    private static function announceUncorrectedOutput(): void
    {
        Helper::notice('testdox', 'could not correct the TestDox output (PHPUnit\'s internals have changed); a test that failed, errored or was skipped after its first yield can show as passed there, or be listed twice.');
    }
}
