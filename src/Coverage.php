<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Event\TestSuite\TestSuite;
use PHPUnit\Framework\TestCase as PhpunitTestCase;
use PHPUnit\Runner\CodeCoverage as CodeCoverageFacade;
use PHPUnit\TextUI\Configuration\Configuration;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;
use SebastianBergmann\CodeCoverage\Test\Target\TargetCollection;
use SebastianBergmann\CodeCoverage\UnintentionallyCoveredCodeException;
use Swoole\Coroutine;

/**
 * Code coverage under the coroutine runner: the lines a test executes are handed to PHPUnit's
 * coverage library for THAT test, whenever its coroutine ran them.
 *
 * PHPUnit brackets each test with CodeCoverage::start()/stop() and filters what the driver
 * collected in between with the test's own coverage targets (#[CoversClass], #[CoversNothing],
 * ...) and verdict. Under counit that window closes at the body's first yield, and the driver
 * cannot tell which coroutine executed a line. Left alone, the lines a test runs after its first
 * yield are not collected at all (they run in the end-of-run drain, outside every window), or
 * are collected in the window of whichever test happens to wait on a join then -- and filtered
 * with that test's targets.
 *
 * The fix slices the driver's data at the observation points Attribution already has (a test
 * coroutine starts, ends, sleeps through a shim or Counit::sleep(); the runner returns from
 * Coroutine::create(), suspends for a join or resumes): the data is taken out of the driver
 * whenever the owner of the running code changes, and kept per test. Once every coroutine has
 * drained and the late verdicts are known, each test's lines are appended with its own targets
 * and its final verdict, as PHPUnit's TestRunner does at the end of a blocking test. In detail:
 *
 * - Nothing is sliced unless it can matter: the run checks coverage per test (--strict-coverage,
 *   requireCoverageMetadata) or a test of the loaded suite declares coverage metadata; that is
 *   decided before the first test runs. A slice
 *   costs about as much as PHPUnit's own stop() for a test (measured with pcov on 15,200
 *   executable lines: 0.6 to 0.75 ms per yielding test, appends included), which a suite
 *   without coverage metadata does not have to pay: its aggregate report is exact from
 *   PHPUnit's windows and counit's own alone.
 * - While no other test is in flight nothing is sliced either: a synchronous test, and every
 *   test of a run counit serializes, is collected and appended by PHPUnit alone.
 * - A test that yields and is not joined is taken out of PHPUnit's hands when create() returns
 *   (deferred()): PHPUnit's own stop() then appends nothing for it, and the test's lines from
 *   before and after the yield are appended together at the end of the run. That is what makes
 *   the verdict-dependent rules exact: a test that is skipped, incomplete or risky after its
 *   yield contributes nothing, and one that fails late keeps what it covered.
 * - While the runner is suspended outside every PHPUnit window (the end-of-run drain, the
 *   barrier in front of a #[Retry] test, a class-level hook that sleeps) counit opens a window
 *   of its own, under the synthetic test id "counit-drain".
 * - With --strict-coverage, php-code-coverage refuses a test's lines when they include code the
 *   test lists neither as covered nor as used. For a deferred test that happens in
 *   appendDeferred(), which then reports PHPUnit's risky verdict for it.
 *
 * Residuals, by construction:
 *
 * - A yield counit cannot observe (hooked network or database IO, a fully-qualified \sleep(), a
 *   test class in the global namespace; see Attribution) is followed by a resume it cannot
 *   observe either: the test then runs while the owner declared last is another test, or
 *   nobody. So a segment is filed under its owner only when every other coroutine was provably
 *   idle at its end -- suspended at an observation point, or ended (see
 *   Attribution::mayHaveRunBesides(); a coroutine that ran in the segment and is idle again
 *   has ended the segment itself). Any other segment is appended under "counit-drain",
 *   filtered with the coverage targets of its owner and of every test that may have run in it:
 *   never fewer lines than PHPUnit reports, and exactly PHPUnit's when those tests share
 *   their targets or declare none. In effect, while one test waits for IO the lines the
 *   other tests run are filtered with its targets as well. Per-test data is exact only for
 *   such exclusive segments, and the --strict-coverage verdict is not reached for the others
 *   (it would accuse the wrong test).
 * - A class-level hook that waits on such an unobservable yield still runs the tests in flight
 *   outside every window. Collecting between tests regardless was rejected: it would report the
 *   lines the hooks themselves run, which PHPUnit does not collect.
 * - In a suite without coverage metadata (see above) a test that is skipped or goes incomplete
 *   after its first yield still contributes the lines it ran, and per-test data is not
 *   attributed.
 * - Branch and path coverage (Xdebug) keep the older scheme, one unfiltered window around the
 *   end-of-run drain: their data cannot be merged per test with public API.
 * - A #[CoversFile]-like target outside <source>, which PHPUnit 13.4 ignores with a warning, is
 *   not ignored for a deferred test.
 *
 * Rejected: a decorating coverage driver (php-code-coverage keeps its driver in a readonly
 * property), a join of every test with coverage metadata (it serializes exactly the suites that
 * declare targets), and a barrier in front of joined tests (not needed: the slices keep the
 * foreign lines out of the joined test's window).
 *
 * Everything is fail-soft: without coverage nothing happens at all; when PHPUnit's internals do
 * not allow the slicing, the older single drain window is used and a notice says so.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class Coverage
{
    /** The synthetic test id of the window counit opens itself, and of lines without an owner. */
    private const DRAIN_ID = 'counit-drain';

    private const STRICT_MESSAGE = 'This test executed code that is not listed as code to be covered or used:';

    /** Messages of the risky verdicts for which TestRunner does not append a test's coverage. */
    private const RISKY_WITHOUT_COVERAGE = [
        SurplusRiskyVerdicts::COVERAGE_TARGET_MESSAGE,
        UselessTests::MESSAGE,
        'This test was aborted after ',
    ];

    private const MODE_SLICES = 1;

    private const MODE_DRAIN_WINDOW = 2;

    /** Null while PHPUnit collects no code coverage (it sets coverage up after bootstrap()). */
    private static ?int $mode = null;

    private static bool $strict = false;

    private static bool $targeting = true;

    /**
     * Lines are attributed to the test that executed them. Off unless it can matter: the run
     * checks coverage per test (--strict-coverage, requireCoverageMetadata), or a test of the
     * loaded suite declares coverage metadata (see inspect()). A suite without any is collected
     * as it always was, in PHPUnit's windows and counit's own, at no extra cost.
     */
    private static bool $attributing = false;

    /** The legacy drain window (MODE_DRAIN_WINDOW) is open. */
    private static bool $drainWindowOpen = false;

    /** A window counit opened itself, while the runner is suspended outside PHPUnit's windows. */
    private static bool $ownWindow = false;

    /**
     * A test's coroutine is in its first stretch: its creator is still inside
     * Coroutine::create() and gets control back the moment the coroutine yields or ends, so
     * nothing has to be sliced there. It is what keeps a test that never yields, in a run where
     * other tests are in flight, entirely in PHPUnit's hands.
     */
    private static bool $firstStretch = false;

    /** Owner (test id) of the lines the driver has collected since the last slice. */
    private static ?string $label = null;

    /**
     * The tests in flight when the current segment lost its owner.
     *
     * @var list<string>
     */
    private static array $inFlight = [];

    /**
     * Per test id: the executed lines taken out of the driver for the test, file => line => 1.
     *
     * @var array<string, array<string, array<int, int>>>
     */
    private static array $lines = [];

    /**
     * Executed lines without an owner, keyed by the in-flight set they were collected under.
     *
     * @var array<string, array{owners: list<string>, lines: array<string, array<int, int>>}>
     */
    private static array $unowned = [];

    /**
     * @var array<string, PhpunitTestCase>
     */
    private static array $tests = [];

    /**
     * Per test id: the size PHPUnit started the test's coverage window with.
     *
     * @var array<string, mixed>
     */
    private static array $sizes = [];

    /**
     * Per test id: why TestRunner would not append the test's coverage (a skip, an incomplete,
     * or the message of a risky verdict).
     *
     * @var array<string, array<string, true>>
     */
    private static array $unappended = [];

    /**
     * @var array<string, true>
     */
    private static array $failed = [];

    /**
     * @var array<string, true>
     */
    private static array $errored = [];

    private static ?\ReflectionProperty $currentId = null;

    private static ?\ReflectionProperty $currentSize = null;

    /**
     * Called from CounitExtension::bootstrap().
     */
    public static function initialize(Configuration $configuration): void
    {
        self::$strict      = $configuration->strictCoverage();
        self::$attributing = self::$strict || $configuration->requireCoverageMetadata();
        // PHPUnit 13.4 and later.
        self::$targeting = !(method_exists($configuration, 'disableCoverageTargeting') && $configuration->disableCoverageTargeting()); // @phpstan-ignore function.alreadyNarrowedType
    }

    /**
     * A coroutine has started for the test (call right after Attribution::coroutineStarted()):
     * its lines may have to be appended by counit.
     */
    public static function remember(mixed $test): void
    {
        // Without attribution nothing is filtered per test, and no test has to be kept.
        if (!self::$attributing || !$test instanceof PhpunitTestCase || (self::$mode !== self::MODE_SLICES && !self::slices())) {
            return;
        }

        self::$tests[$test->valueObjectForEvents()->id()] ??= $test;
        self::$firstStretch                                 = true;
    }

    /**
     * Called with the loaded suite, before the first test runs: lines are attributed per test
     * when any test declares coverage metadata (a Covers... or Uses... attribute). Deciding it
     * here, not when the first such test starts, makes a run sliced from its first test or not
     * at all, whatever the order of execution.
     */
    public static function inspect(TestSuite $testSuite): void
    {
        if (self::$attributing) {
            return;
        }

        try {
            foreach ($testSuite->tests() as $test) {
                if (!$test instanceof TestMethod) {
                    continue;
                }

                foreach ($test->metadata() as $metadata) {
                    $name = substr((string) strrchr($metadata::class, '\\'), 1);
                    if (str_starts_with($name, 'Covers') || str_starts_with($name, 'Uses')) {
                        self::$attributing = true;

                        return;
                    }
                }
            }
        } catch (\Throwable) {
            // Not knowing costs time only: attribute.
            self::$attributing = true;
        }
    }

    /**
     * Observation point (see Attribution::switchTo()): from here on the running code belongs to
     * $next, or to nobody in particular.
     */
    public static function observed(?string $next): void
    {
        if (!self::$attributing || (self::$mode !== self::MODE_SLICES && !self::slices())) {
            return;
        }

        if ($next !== null) {
            self::$firstStretch = false;
        } elseif (self::$firstStretch) {
            // The coroutine yields or ends before its creator has returned from
            // Coroutine::create(): the creator runs next, for the same test.
            return;
        }

        if ($next === self::$label) {
            return;
        }

        try {
            if (!self::collecting()) {
                self::$label = $next;

                return;
            }

            if ($next === null) {
                // The owner stops running. While nothing but its own coroutines is in flight,
                // whatever runs next inside this window is still its own.
                if (self::$label !== null && self::quiet(self::$label)) {
                    return;
                }

                self::cut(true);
                self::$label    = null;
                self::$inFlight = Attribution::ownersInFlight();

                return;
            }

            // A segment without an owner is adopted on the runner's coroutine (PHPUnit opened
            // the window for this very test, and runnerResumed() has cut what ran while the
            // runner waited); in a test's coroutine it is what ran since somebody yielded.
            if (self::$label !== null || !Attribution::onRunner()) {
                self::cut(true);
            }
            self::$label = $next;
        } catch (\Throwable) {
            self::giveUp();
        }
    }

    /**
     * The runner's coroutine is about to yield (a join, a barrier, a class-level hook's sleep,
     * the end-of-run drain): outside PHPUnit's windows the tests in flight get one of counit's.
     */
    public static function runnerSuspended(): void
    {
        if (self::$mode !== self::MODE_SLICES && !self::slices()) {
            return;
        }

        try {
            $inFlight = Attribution::ownersInFlight();

            if (self::collecting()) {
                if (self::$label === null) {
                    self::$inFlight = $inFlight;
                }

                return;
            }

            // Nothing to wait for: no test in flight, and no coroutine a test left behind.
            if ($inFlight === [] && Coroutine::stats()['coroutine_num'] <= 1) { // @phpstan-ignore offsetAccess.nonOffsetAccessible
                return;
            }

            self::codeCoverage()->start(self::DRAIN_ID);
            self::$ownWindow = true;
            self::$label     = null;
            self::$inFlight  = $inFlight;
        } catch (\Throwable) {
            self::giveUp();
        }
    }

    /**
     * The runner's coroutine runs again: what was collected while it waited is nobody's in
     * particular, and counit's own window ends.
     */
    public static function runnerResumed(): void
    {
        if (self::$mode !== self::MODE_SLICES) {
            return;
        }

        self::$firstStretch = false;

        try {
            if (self::$ownWindow) {
                self::$ownWindow = false;
                self::cut(false);
                self::$label = null;
            } elseif (self::$attributing && self::$label === null && self::collecting()) {
                self::cut(true);
            }
        } catch (\Throwable) {
            self::giveUp();
        }
    }

    /**
     * A test's coroutine has ended. When its last stretch had no owner (it was resumed at a
     * point counit cannot observe), the segment is closed here, so that the next one is
     * filtered without this test's coverage targets.
     */
    public static function coroutineFinished(): void
    {
        if (!self::$attributing || self::$mode !== self::MODE_SLICES || self::$label !== null) {
            return;
        }

        try {
            if (self::collecting()) {
                self::cut(true);
                self::$inFlight = Attribution::ownersInFlight();
            }
        } catch (\Throwable) {
            self::giveUp();
        }
    }

    /**
     * Counit::create() returns to PHPUnit while the test's body is still in flight: take what
     * the test has run so far out of the window PHPUnit is about to close.
     */
    public static function deferred(?string $testId): void
    {
        if (!self::$attributing || self::$mode !== self::MODE_SLICES || $testId === null || self::$label !== $testId) {
            return;
        }

        try {
            if (self::collecting()) {
                self::cut(true);
            }
        } catch (\Throwable) {
            self::giveUp();
        }
    }

    /**
     * Called from the Test\Skipped and Test\MarkedIncomplete subscribers.
     */
    public static function markUnappended(string $testId): void
    {
        self::$unappended[$testId][''] = true;
    }

    /**
     * Called from the Test\Failed subscriber.
     */
    public static function markFailed(string $testId): void
    {
        self::$failed[$testId] = true;
    }

    /**
     * Called from the Test\Errored subscriber.
     */
    public static function markErrored(string $testId): void
    {
        self::$failed[$testId]  = true;
        self::$errored[$testId] = true;
    }

    /**
     * Called from the Test\ConsideredRisky subscriber.
     */
    public static function markFlagged(string $testId, string $message): void
    {
        foreach ([...self::RISKY_WITHOUT_COVERAGE, self::STRICT_MESSAGE] as $prefix) {
            if (str_starts_with($message, $prefix)) {
                self::$unappended[$testId][$prefix] = true;
            }
        }
    }

    /**
     * Opens the coverage window of the end-of-run drain (and of the #[Retry] barrier). Call on
     * the runner's coroutine, right before it waits.
     */
    public static function startDrainWindow(): void
    {
        if (self::$mode === self::MODE_SLICES || self::slices()) {
            self::runnerSuspended();

            return;
        }

        if (self::$mode !== self::MODE_DRAIN_WINDOW) {
            return;
        }

        // The older scheme: one window around the drain, appended unfiltered. No-op unless at
        // least one test coroutine is still pending.
        try {
            if (Coroutine::stats()['coroutine_num'] <= 1) { // @phpstan-ignore offsetAccess.nonOffsetAccessible
                return;
            }

            self::codeCoverage()->start(self::DRAIN_ID);
            self::$drainWindowOpen = true;
        } catch (\Throwable) {
            self::announceUnderReportedCoverage();
        }
    }

    /**
     * Closes the window startDrainWindow() opened, if any.
     */
    public static function stopDrainWindow(): void
    {
        if (self::$mode === self::MODE_SLICES) {
            self::runnerResumed();

            return;
        }

        if (!self::$drainWindowOpen) {
            return;
        }

        self::$drainWindowOpen = false;

        try {
            self::codeCoverage()->stop();
        } catch (\Throwable) {
            self::announceUnderReportedCoverage();
        }
    }

    /**
     * Appends the lines counit took out of the driver, each test's with its own coverage
     * targets and final verdict. Call from ExecutionFinished once the late verdicts have been
     * emitted, and before SurplusRiskyVerdicts::withdraw(): a --strict-coverage verdict is
     * emitted from here, so the call belongs between LateProgress::begin() and end().
     */
    public static function appendDeferred(): void
    {
        if (self::$lines === [] && self::$unowned === []) {
            return;
        }

        [$lines, $unowned] = [self::$lines, self::$unowned];
        self::$lines       = self::$unowned = [];

        try {
            $coverage = self::codeCoverage();

            foreach ($lines as $testId => $executed) {
                $test = self::$tests[$testId] ?? null;
                if ($test === null) {
                    // Not a test PHPUnit runs: nothing to filter with.
                    $unowned[''] ??= ['owners' => [], 'lines' => []];
                    self::merge($unowned['']['lines'], $executed);

                    continue;
                }

                if (!self::appends($testId)) {
                    continue;
                }

                try {
                    [$covers, $uses] = self::targetsFor($test);
                    // Covers nothing, or names a target that does not exist (PHPUnit has
                    // warned about it, and appends nothing either).
                    if ($covers === false || $coverage->validate($covers)->isFailure() || $coverage->validate($uses)->isFailure()) {
                        continue;
                    }

                    self::append(
                        $coverage,
                        $executed,
                        $testId,
                        self::status(isset(self::$failed[$testId]) ? 'failure' : 'success'),
                        $covers,
                        $uses,
                        Counit::durationFor($testId) ?? 0.0,
                        self::$sizes[$testId] ?? null
                    );
                } catch (UnintentionallyCoveredCodeException $e) {
                    $valueObject = $test->valueObjectForEvents();
                    EventFacade::emitter()->testConsideredRisky($valueObject, self::STRICT_MESSAGE . PHP_EOL . $e->getMessage());
                    LateProgress::note($valueObject);
                } catch (\Throwable) {
                    // The test's targets cannot be read: its lines are reported unfiltered.
                    self::announceUnfilteredCoverage();
                    $unowned[''] ??= ['owners' => [], 'lines' => []];
                    self::merge($unowned['']['lines'], $executed);
                }
            }

            if ($unowned === []) {
                return;
            }

            // Lines without an owner are filtered, not checked.
            $coverage->disableCheckForUnintentionallyCoveredCode();

            try {
                foreach ($unowned as $segment) {
                    $covers = self::unionOfTargets($segment['owners']);
                    if ($covers !== false) {
                        self::append($coverage, $segment['lines'], self::DRAIN_ID, null, $covers, TargetCollection::fromArray([]), 0.0, null);
                    }
                }
            } finally {
                if (self::$strict) {
                    $coverage->enableCheckForUnintentionallyCoveredCode();
                }
            }
        } catch (\Throwable) {
            self::announceUnderReportedCoverage();
        }
    }

    /**
     * Whether the slicing scheme is in use; decides it at the first call PHPUnit's coverage
     * setup can be read at (the first test, or the drain of a run without one).
     */
    private static function slices(): bool
    {
        if (self::$mode !== null) {
            return self::$mode === self::MODE_SLICES;
        }

        try {
            // Not remembered: PHPUnit sets code coverage up after the extensions' bootstrap(),
            // and an early caller (a data provider that sleeps) must not switch this off.
            $facade = CodeCoverageFacade::instance();
            if (!$facade->isActive()) {
                return false;
            }

            self::$mode = self::MODE_DRAIN_WINDOW;

            // Without segment accounting (Swoole's preemptive scheduler) nobody owns anything.
            if (!Attribution::$enabled) {
                return false;
            }

            // Branch and path data cannot be merged per test; see the class docblock.
            $coverage = $facade->codeCoverage();
            // The facade's two methods exist as of PHPUnit 13.4.
            if (method_exists($facade, 'collectsBranchCoverage') // @phpstan-ignore function.alreadyNarrowedType
                ? ($facade->collectsBranchCoverage() || $facade->collectsPathCoverage())
                : $coverage->collectsBranchAndPathCoverage()) {
                return false;
            }
        } catch (\Throwable) {
            self::announceUnderReportedCoverage();

            return false;
        }

        try {
            $currentId   = new \ReflectionProperty(CodeCoverage::class, 'currentId');
            $currentSize = new \ReflectionProperty(CodeCoverage::class, 'currentSize');
            // The remaining internals appendDeferred() needs: without them a test's lines
            // could be taken, but not given back.
            if (!method_exists(RawCodeCoverageData::class, 'fromLineCoverage') && !method_exists(RawCodeCoverageData::class, 'fromXdebugWithoutPathCoverage')) { // @phpstan-ignore function.alreadyNarrowedType, function.impossibleType
                throw new \LogicException();
            }
            Helper::coverageMetadataApi()->coversTargets(self::class, 'slices');
            Helper::coverageMetadataApi()->usesTargets(self::class, 'slices');
        } catch (\Throwable) {
            self::announceUnfilteredCoverage();

            return false;
        }

        self::$currentId   = $currentId;
        self::$currentSize = $currentSize;
        self::$mode        = self::MODE_SLICES;

        return true;
    }

    /**
     * Whether the driver is collecting: PHPUnit's window, or counit's own.
     */
    private static function collecting(): bool
    {
        return self::$currentId?->getValue(self::codeCoverage()) !== null;
    }

    /**
     * Whether nothing but coroutines of the given test is in flight.
     */
    private static function quiet(string $testId): bool
    {
        $inFlight = Attribution::ownersInFlight();

        return $inFlight === [] || $inFlight === [$testId];
    }

    /**
     * Takes what the driver collected since the last slice and files it under its owner.
     * php-code-coverage's stop() without append is the one public way to empty the driver: it
     * registers the files and their executable lines, and returns the data unfiltered by any
     * coverage target.
     */
    private static function cut(bool $restart): void
    {
        $coverage = self::codeCoverage();
        $id       = self::$currentId?->getValue($coverage);
        $size     = self::$currentSize?->getValue($coverage);

        if (!is_string($id) || $id === '') {
            return;
        }

        $data = $coverage->stop(false);

        if ($restart) {
            $coverage->start($id, $size); // @phpstan-ignore argument.type
        }

        if (self::$label === $id) {
            self::$sizes[$id] = $size;
        }

        $executed = [];
        foreach ($data->lineCoverage() as $file => $lines) {
            foreach ($lines as $line => $status) {
                if ($status >= 1) {
                    $executed[$file][$line] = 1;
                }
            }
        }

        if ($executed === []) {
            return;
        }

        // The segment is its owner's alone only when no other coroutine can have run in it:
        // one that was resumed at a point counit cannot observe runs under whatever owner was
        // declared last. See Attribution::mayHaveRunBesides(). Without attribution nothing is
        // filtered per test, and nothing is asked (or registered with the event loop).
        $others = self::$attributing ? Attribution::mayHaveRunBesides(self::$label) : [];

        if (self::$label !== null && $others === []) {
            self::$lines[self::$label] ??= [];
            self::merge(self::$lines[self::$label], $executed);

            return;
        }

        $owners = array_values(array_unique([...(self::$label !== null ? [self::$label] : self::$inFlight), ...$others]));
        sort($owners);

        $key                   = implode("\n", $owners);
        self::$unowned[$key] ??= ['owners' => $owners, 'lines' => []];
        self::merge(self::$unowned[$key]['lines'], $executed);
    }

    /**
     * @param array<string, array<int, int>> $into
     * @param array<string, array<int, int>> $executed
     */
    private static function merge(array &$into, array $executed): void
    {
        foreach ($executed as $file => $lines) {
            $into[$file] = ($into[$file] ?? []) + $lines;
        }
    }

    /**
     * Mirrors TestRunner's "$append": no coverage for a skipped, incomplete or risky test.
     */
    private static function appends(string $testId): bool
    {
        // TestRunner takes a test without assertions for a risky one before it looks at the
        // coverage, unless the test failed; it only reports that verdict for a test that did
        // not error. So an errored test without assertions has no coverage either.
        if (isset(self::$errored[$testId]) && UselessTests::performedNoAssertions($testId)) {
            return false;
        }

        foreach (array_keys(self::$unappended[$testId] ?? []) as $reason) {
            // A risky verdict of the first yield that the test's late verdict exempts it from
            // does not count; see SurplusRiskyVerdicts.
            if ($reason === '' || $reason === self::STRICT_MESSAGE || !SurplusRiskyVerdicts::withdraws($testId, $reason)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The test's coverage targets as TestRunner computes them: what it covers (false: nothing)
     * and what it uses.
     *
     * @return array{false|TargetCollection, TargetCollection}
     */
    private static function targetsFor(PhpunitTestCase $test): array
    {
        if (!self::$targeting) {
            return [TargetCollection::fromArray([]), TargetCollection::fromArray([])];
        }

        $api = Helper::coverageMetadataApi();
        if (!$api->shouldCodeCoverageBeCollectedFor($test)) {
            return [false, TargetCollection::fromArray([])];
        }

        return [$api->coversTargets($test::class, $test->name()), $api->usesTargets($test::class, $test->name())];
    }

    /**
     * What the given tests cover between them: the filter for lines one of them executed.
     * False: nothing. An empty collection: everything.
     *
     * @param list<string> $testIds
     */
    private static function unionOfTargets(array $testIds): false|TargetCollection
    {
        $targets = [];
        $any     = false;

        foreach ($testIds as $testId) {
            $test = self::$tests[$testId] ?? null;
            if ($test === null) {
                return TargetCollection::fromArray([]);
            }

            // A test that covers nothing, or whose targets are invalid (PHPUnit warns and does
            // not append its coverage), contributes nothing.
            [$covers, $uses] = self::targetsFor($test);
            if ($covers === false || self::codeCoverage()->validate($covers)->isFailure() || self::codeCoverage()->validate($uses)->isFailure()) {
                continue;
            }

            if ($covers->isEmpty()) {
                return TargetCollection::fromArray([]);
            }

            $any = true;
            foreach ($covers as $target) {
                $targets[] = $target;
            }
        }

        if ($testIds === []) {
            return TargetCollection::fromArray([]);
        }

        return $any ? TargetCollection::fromArray($targets) : false;
    }

    /**
     * @param array<string, array<int, int>> $executed
     * @param \SebastianBergmann\CodeCoverage\Test\TestStatus|null $status see status()
     */
    private static function append(CodeCoverage $coverage, array $executed, string $id, mixed $status, TargetCollection $covers, TargetCollection $uses, float $time, mixed $size): void
    {
        // Renamed in php-code-coverage 14.
        $data = method_exists(RawCodeCoverageData::class, 'fromLineCoverage') // @phpstan-ignore function.alreadyNarrowedType
            ? RawCodeCoverageData::fromLineCoverage($executed)
            : RawCodeCoverageData::fromXdebugWithoutPathCoverage($executed); // @phpstan-ignore staticMethod.notFound

        // append() takes the size from the window that is open: a parameter for it exists only
        // as of php-code-coverage 14.
        self::$currentSize?->setValue($coverage, $size);

        if ($id === '') {
            return;
        }

        try {
            $coverage->append($data, $id, true, $status, $covers, $uses, $time);
        } finally {
            self::$currentSize?->setValue($coverage, null);
        }
    }

    /**
     * php-code-coverage's status object for a test: an enum case as of version 14, an object
     * before. Null (unknown) when neither shape is there.
     *
     * @return \SebastianBergmann\CodeCoverage\Test\TestStatus|null
     */
    private static function status(string $name): mixed
    {
        $enum = 'SebastianBergmann\CodeCoverage\Test\TestStatus';
        if (enum_exists($enum)) {
            return constant($enum . '::' . ucfirst($name)); // @phpstan-ignore return.type
        }

        $class = 'SebastianBergmann\CodeCoverage\Test\TestStatus\TestStatus';

        return method_exists($class, $name) ? $class::{$name}() : null; // @phpstan-ignore function.impossibleType
    }

    private static function codeCoverage(): CodeCoverage
    {
        return CodeCoverageFacade::instance()->codeCoverage();
    }

    /**
     * PHPUnit's internals stopped cooperating in the middle of a run: stop slicing, keep what
     * was taken (appendDeferred() still tries to give it back), and say so.
     */
    private static function giveUp(): void
    {
        self::$mode      = self::MODE_DRAIN_WINDOW;
        self::$ownWindow = false;
        self::announceUnderReportedCoverage();
    }

    private static function announceUnfilteredCoverage(): void
    {
        Helper::notice('coverage-slices', 'could not attribute code coverage to the test that executed a line (PHPUnit\'s internals have changed); the lines tests execute after their first yield are reported without the tests\' coverage targets applied.');
    }

    private static function announceUnderReportedCoverage(): void
    {
        Helper::notice('coverage', 'could not collect code coverage for test code that ran after its test\'s first yield (PHPUnit\'s internals have changed); the coverage report under-reports it.');
    }
}
