<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Event\Code\Test;
use PHPUnit\Framework\IncompleteTest;
use PHPUnit\Framework\TestStatus\TestStatus;

/**
 * Re-persists PHPUnit's test-run history (PHPUnit 13; the result cache on PHPUnit 12.5) after
 * the drain and the late emits, and replaces its recorded per-test times with the real
 * wall-clock durations.
 *
 * PHPUnit persists the history file when the root test suite finishes -- which is BEFORE the
 * runner's ExecutionFinished event, hence before counit's drain and before every late-emitted
 * verdict. Under Swoole that file was corrupted three ways: a test failing only after its first
 * yield emitted Passed, whose handler REMOVES the test's defect entry -- actively erasing a
 * defect a previous (e.g. blocking) run had recorded, exactly the information
 * `--order-by=defects` exists to use; the late Failed/Errored/Skipped/ConsideredRisky verdicts
 * never reached the file at all; and every recorded time was time-to-first-yield (0.001s for a
 * 1s test), feeding `--order-by=duration` and duration-based CI sharding noise.
 *
 * The fix leans on PHPUnit doing most of the work itself: the history handler subscribes to the
 * same dispatcher the late emits go through, so by the time HistoryCorrector runs, the IN-MEMORY
 * history already carries the late verdicts -- all that is missing is a second persist(), which
 * is safe by design (the writer merges under an exclusive lock and tracks changed entries). The
 * times are overwritten from Counit's measured durations first (except, on the PHPUnit releases
 * that do not time a skipped test, for the tests that were skipped: those get back the duration
 * an earlier run recorded, which PHPUnit replaced with the time to the first yield when the skip
 * came after it -- see rememberDuration()), and the
 * prune-vs-plain persist choice mirrors the handler's own flag. A late skip or incomplete of a
 * test whose risky verdict was withdrawn (see SurplusRiskyVerdicts) is recorded as such, and the
 * entry of a passed test whose risky verdict was withdrawn is taken out.
 * Everything is reached through
 * the same dispatcher-subscriber walk JunitXmlCorrector uses and fails soft: on any shape
 * mismatch the file simply stays as PHPUnit wrote it.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class HistoryCorrector
{
    /**
     * Test ID => the duration an earlier run recorded for the test. Null once it is known that
     * nothing needs remembering (no history, or a PHPUnit release that times skipped tests).
     *
     * @var array<string, float>|null
     */
    private static ?array $earlierDurations = [];

    /**
     * What seam() found, kept for the next call.
     *
     * @var array{object, mixed, callable}|null
     */
    private static ?array $seam = null;

    /**
     * Remembers the duration the history holds for a test that is about to run; call before the
     * test is prepared.
     *
     * The test-run history handler leaves a skipped test's duration alone, so that the one an
     * earlier run measured is kept. A test that is skipped after its first yield looked finished
     * and not skipped at that yield, and PHPUnit recorded the time to it (0 seconds) over the
     * earlier duration; correct() puts the remembered one back. Without an earlier duration the
     * 0-second entry stays where a blocking run writes none, which reads the same: PHPUnit takes
     * a missing duration for 0.
     */
    public static function rememberDuration(Test $test): void
    {
        if (self::$earlierDurations === null) {
            return;
        }

        try {
            $seam = self::seam();
            if ($seam === null || !(new \ReflectionObject($seam[0]))->hasProperty('testWasSkipped')) {
                self::$earlierDurations = null;

                return;
            }

            $time = [$seam[1], 'time'];
            if (!is_callable($time)) {
                throw new \UnexpectedValueException('The test-run history cannot be read.');
            }

            $earlier = $time($seam[2]($test));
            if (is_float($earlier) && $earlier > 0.0) {
                self::$earlierDurations[$test->id()] = $earlier;
            }
        } catch (\Throwable) {
            self::$earlierDurations = null;
            self::announceUncorrectedHistory();
        }
    }

    /**
     * Re-persists the run's history with the late verdicts and measured durations; call from
     * ExecutionFinished, after the drain and after every late emit.
     */
    public static function correct(): void
    {
        try {
            $seam = self::seam();
            if ($seam === null) {
                return; // No history/result cache configured for this run.
            }
            [$handler, $store, $idFactory] = $seam;

            $setTime = [$store, 'setTime'];
            $persist = [$store, 'persist'];
            if (!is_object($store) || !is_callable($setTime) || !is_callable($persist)) {
                self::announceUncorrectedHistory();

                return;
            }

            // Whether PHPUnit records a duration for a skipped test depends on its version: the
            // result cache (PHPUnit 12.5, and 13 before the test-run history) records it like
            // any other; the test-run history handler deliberately does not (its
            // `testWasSkipped` guard: a skipped test keeps the duration an earlier run
            // measured), so counit's measurement must not be recorded there either. The guard
            // is detected by that property, and a skipped test -- before or after its first
            // yield -- by the status PHPUnit recorded for it (the replayed Test\Skipped events
            // have reached the store by now). An incomplete test is timed on every version.
            // A test that was skipped or went incomplete after its first yield, and that PHPUnit
            // had found risky at that yield for a check it exempts such a test from (see
            // SurplusRiskyVerdicts): the test-run history handler keeps the "more important"
            // status of a test, so the replayed skip did not displace the withdrawn risky
            // verdict. (The result cache records the last status, the skip.) Record the status
            // the test really got, straight in the store; first, because a skipped test's
            // duration depends on it below.
            $setStatus = [$store, 'setStatus'];
            $getStatus = [$store, 'status'];
            foreach (LateSkips::forReport() as $deferred) {
                if (!SurplusRiskyVerdicts::clearedOfRiskyVerdicts($deferred['test']->id())) {
                    continue;
                }
                if (!is_callable($setStatus) || !is_callable($getStatus)) {
                    self::announceUncorrectedHistory();

                    break;
                }

                $id       = $idFactory($deferred['test']);
                $recorded = $getStatus($id);
                if ($recorded instanceof TestStatus && $recorded->isRisky()) {
                    $setStatus($id, $deferred['throwable'] instanceof IncompleteTest
                        ? TestStatus::incomplete($deferred['throwable']->getMessage())
                        : TestStatus::skipped($deferred['throwable']->getMessage()));
                }
            }

            // A test that passed, and that PHPUnit had found risky for assertions other tests
            // performed inside its counting window (see UselessTests::disprovenVerdicts()): no
            // late verdict replaces the withdrawn one, so the entry is taken out. The test-run
            // history has a method for that; the result cache (PHPUnit 12.5, and 13 before the
            // history) ignores a passed status and has none, so its list is edited.
            foreach (UselessTests::disprovenTests() as $test) {
                if (!SurplusRiskyVerdicts::clearedOfRiskyVerdicts($test->id())) {
                    continue;
                }
                if (!is_callable($getStatus)) {
                    self::announceUncorrectedHistory();

                    break;
                }

                $id       = $idFactory($test);
                $recorded = $getStatus($id);
                if (!$recorded instanceof TestStatus || !$recorded->isRisky()) {
                    continue; // A late verdict of more weight took the entry over.
                }

                $remove = [$store, 'remove'];
                if (is_callable($remove)) {
                    $remove($id);

                    continue;
                }

                $defects = new \ReflectionProperty($store, 'defects');
                $list    = $defects->getValue($store);
                if (!is_array($list)) {
                    self::announceUncorrectedHistory();

                    break;
                }
                unset($list[$id->asString()]);
                $defects->setValue($store, $list);
            }

            $reflection = new \ReflectionObject($handler);
            $status     = $reflection->hasProperty('testWasSkipped') ? [$store, 'status'] : null;

            foreach (Counit::measuredDurations() as $duration) {
                $id = $idFactory($duration['test']);
                if (is_callable($status)) {
                    $recorded = $status($id);
                    if ($recorded instanceof TestStatus && $recorded->isSkipped()) {
                        $earlier = self::$earlierDurations[$duration['test']->id()] ?? null;
                        if ($earlier !== null) {
                            $setTime($id, $earlier);
                        }

                        continue;
                    }
                }

                $setTime($id, round($duration['seconds'], 3));
            }

            // PHPUnit 13 prunes on persist when the run executed every test; mirror its choice.
            $persistAndPrune = [$store, 'persistAndPrune'];
            if ($reflection->hasProperty('pruneOnPersist')
                && (new \ReflectionProperty($handler, 'pruneOnPersist'))->getValue($handler) === true
                && is_callable($persistAndPrune)) {
                $persistAndPrune();
            } else {
                $persist();
            }
        } catch (\Throwable) {
            // PHPUnit's internals have changed; leave the file as PHPUnit wrote it.
            self::announceUncorrectedHistory();
        }
    }

    /**
     * PHPUnit's history handler, its store and the factory of the store's test IDs; null when
     * the run has no history. Throws when PHPUnit's internals are not as expected.
     *
     * @return array{object, mixed, callable}|null
     */
    private static function seam(): ?array
    {
        if (self::$seam !== null) {
            return self::$seam;
        }

        // PHPUnit 13 spells it "test run history"; PHPUnit 12.5 "result cache". Same shape:
        // an abstract subscriber holding the handler, which holds the store. Class names as
        // strings, since each version ships only its own set.
        $subscriberClass = 'PHPUnit\Runner\TestRunHistory\Subscriber';
        $storeProperty   = 'testRunHistory';
        $idClass         = 'PHPUnit\Runner\TestRunHistory\TestRunHistoryId';
        if (!class_exists($subscriberClass)) {
            $subscriberClass = 'PHPUnit\Runner\ResultCache\Subscriber';
            $storeProperty   = 'cache';
            $idClass         = 'PHPUnit\Runner\ResultCache\ResultCacheId';
        }
        if (!class_exists($subscriberClass) || !class_exists($idClass)) {
            return null;
        }

        $idFactory = [$idClass, 'fromTest'];
        // PHPStan resolves the installed PHPUnit's class pair and calls this check
        // redundant; it guards the other version's pair, which this vendor tree cannot see.
        if (!is_callable($idFactory)) { // @phpstan-ignore function.alreadyNarrowedType
            return null;
        }

        foreach (JunitXmlCorrector::registeredSubscribers() as $subscriber) {
            if ($subscriber instanceof $subscriberClass) {
                $handler = (new \ReflectionProperty($subscriberClass, 'handler'))->getValue($subscriber);
                if (!is_object($handler)) {
                    return null;
                }

                return self::$seam = [$handler, (new \ReflectionProperty($handler, $storeProperty))->getValue($handler), $idFactory];
            }
        }

        return null;
    }

    private static function announceUncorrectedHistory(): void
    {
        Helper::notice('test-run-history', 'could not correct PHPUnit\'s test-run history / result cache (PHPUnit\'s internals have changed); it may record tests that failed after their first yield as passed, and short durations.');
    }
}
