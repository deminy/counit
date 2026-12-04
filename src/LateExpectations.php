<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Event\Test\DeprecationTriggered;
use PHPUnit\Event\Test\DeprecationTriggeredSubscriber;
use PHPUnit\Framework\TestCase as BaseTestCase;
use PHPUnit\Runner\DeprecationCollector\Facade as DeprecationCollector;
use PHPUnit\Runner\Extension\Facade as ExtensionFacade;
use Swoole\Coroutine;

/**
 * Verification of an expectation a test registers only after its first yield.
 *
 * PHPUnit verifies an expectation -- expectException() and friends, expectOutputString() and
 * expectOutputRegex(), expectUserDeprecationMessage() and its ...Matches() variant,
 * expectErrorLog() -- when the test method returns: under counit, at the body's first yield. One
 * registered before that yield makes Counit::create() join the body, and PHPUnit verifies it
 * natively. One registered after it does not exist yet when PHPUnit looks, so PHPUnit verified
 * nothing and nobody did later: a test whose expected exception never came, whose output differed
 * or whose deprecation was never triggered passed, and an expected exception that did come was
 * reported as the test's error. The usual way to write such a test puts it there: fetch a fixture
 * over the network, then expectException(), then make the call that must throw.
 *
 * The test cannot be joined for it -- the decision is long past -- but nothing has to wait either:
 * when the body ends, the test object holds the expectation, and the verification is PHPUnit's
 * own code (see ExceptionExpectations, DiagnosticExpectations and OutputExpectations for how it is
 * reached). It runs inside the test's coroutine, in PHPUnit's order: after the test method --
 * which for counit includes the Counit::defer() cleanups -- the error log, the exception and the
 * deprecations (bodyFinished()), then the mocks (see MockExpectations), then the output
 * (outputDue()), and only then the after-test hooks. What tearDown() prints or expects takes no
 * part, as under PHPUnit (see testFinished() for the manual approach, where PHPUnit runs
 * tearDown() at the first yield). A met expectation leaves the test passed, with the
 * assertions PHPUnit counts for it; an unmet one is a failure like any other the body reaches
 * after a yield, and is reported that way (see LateFailures).
 *
 * Only a coroutine that is still running when Counit::create() returns is watched, by its ID; a
 * joined body, one that never yields, and a nested create() call that finishes inside the body
 * are PHPUnit's to verify, and nothing happens here for them.
 * A test that wraps its body in several create() calls (manual approach) is verified once: by
 * the coroutine an expected exception ends, or else by the last one to finish. When one of those
 * calls is joined while the test has an expectation, the test method returns to PHPUnit only
 * after that body, and PHPUnit verifies the test itself: the coroutines still in flight are then
 * left alone (see joined()), or the expectation would be verified twice -- and fail the second
 * time, against a coroutine that was never meant to meet it.
 *
 * PHPUnit collects deprecations per test and empties its collector whenever another test starts,
 * so the deprecations of a watched test are collected here: what PHPUnit's collector holds at the
 * first yield (the test's own, so far), and from then on the test's own
 * `Test\DeprecationTriggered` events.
 *
 * What remains: before PHPUnit 13.3 a late expectErrorLog() cannot be verified at all (see
 * DiagnosticExpectations::verifyErrorLog()); as of 13.3 it counts an error_log() call of any
 * test in flight, whose line it also swallows, as a joined test's expectation does. In the
 * manual approach a Throwable of the body is verified before the Counit::defer() cleanups run,
 * and what a cleanup throws after it is still reported, where PHPUnit lets the body's win.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class LateExpectations
{
    /**
     * Per ID of a watched test: its coroutines PHPUnit no longer waits for (by coroutine ID),
     * whether its body has been verified, whether PHPUnit verifies it after all (see joined()),
     * whether it failed, the output of its finished coroutines, how much of a coroutine's output
     * precedes the point where PHPUnit compares it (by coroutine ID), whether the comparison has
     * been made, and the messages of the deprecations it has triggered.
     *
     * @var array<string, array{test: BaseTestCase, coroutines: array<int, true>, verified: bool, native: bool, failed: bool, output: string, marks: array<int, int>, compared: bool, deprecations: list<string>}>
     */
    private static array $watched = [];

    public static function register(ExtensionFacade $facade): void
    {
        $facade->registerSubscriber(new class implements DeprecationTriggeredSubscriber {
            #[\Override]
            public function notify(DeprecationTriggered $event): void
            {
                LateExpectations::deprecationTriggered($event->test()->id(), $event->message());
            }
        });
    }

    /**
     * @internal called by the subscriber register() adds
     */
    public static function deprecationTriggered(string $testId, string $message): void
    {
        if (isset(self::$watched[$testId])) {
            self::$watched[$testId]['deprecations'][] = $message;
        }
    }

    /**
     * Called by Counit::create() when it returns to PHPUnit while the coroutine it started for
     * the test is still running.
     */
    public static function watch(BaseTestCase $test, int $coroutineId): void
    {
        $id = $test->valueObjectForEvents()->id();

        self::$watched[$id] ??= ['test' => $test, 'coroutines' => [], 'verified' => false, 'native' => false, 'failed' => false, 'output' => '', 'marks' => [], 'compared' => false, 'deprecations' => self::deprecationsSoFar()];
        self::$watched[$id]['coroutines'][$coroutineId] = true;
    }

    /**
     * Called by Counit::create() when it joins a coroutine of the test. If the test has an
     * expectation by now, PHPUnit verifies it when the test method returns -- after the joined
     * body -- and so the test's coroutines that are still in flight must not verify it again.
     * Not when the join is made inside one of those coroutines (a nested create() call): the
     * test method has returned long ago, and PHPUnit sees nothing of it.
     */
    public static function joined(BaseTestCase $test): void
    {
        if (self::$watched === []) {
            return;
        }

        $id = $test->valueObjectForEvents()->id();

        if (!isset(self::$watched[$id]) || self::$watched[$id]['verified']) {
            return;
        }

        if (!ExceptionExpectations::isRegisteredFor($test) && !DiagnosticExpectations::isRegisteredFor($test) && !$test->expectsOutput()) {
            return;
        }

        for ($cid = self::coroutineId(); $cid > 0; $cid = self::parentCoroutineId($cid)) {
            if (isset(self::$watched[$id]['coroutines'][$cid])) {
                return;
            }
        }

        self::$watched[$id]['verified'] = true;
        self::$watched[$id]['native']   = true;
        // PHPUnit ends the capture itself, when the test method returns.
    }

    /**
     * Called when PHPUnit has finished with a test -- for one that is watched, at its first
     * yield, after the after-test hooks PHPUnit ran itself. An expectation the test has by then
     * was not registered by the body, which has not run since: it comes from the test method
     * after its create() call, or from tearDown(). PHPUnit has verified the first natively and
     * never verifies the second, so nothing is verified here for such a test.
     */
    public static function testFinished(string $testId): void
    {
        $state = self::$watched[$testId] ?? null;

        if ($state === null || $state['verified']) {
            return;
        }

        $test = $state['test'];

        if (ExceptionExpectations::isRegisteredFor($test) || DiagnosticExpectations::isRegisteredFor($test) || $test->expectsOutput()) {
            self::$watched[$testId]['verified'] = true;
            self::$watched[$testId]['native']   = true;
            DiagnosticExpectations::stopErrorLogCapture($test);
        }
    }

    /**
     * The body of a test has ended, by returning or by throwing: what PHPUnit's runTest() and
     * verifyTest() do with that. Called inside the test's coroutine, by Counit::create() and --
     * ahead of the after-test hooks, where PHPUnit has it -- by TestCase::invokeTestMethod().
     * Unchanged in a coroutine that is not watched -- PHPUnit waits for it, and verifies what it
     * ends with -- and for a test that has been verified already.
     *
     * @return \Throwable|null what the body is to be taken to have ended with: null for a body
     *                         that met its expectations (an expected exception included), the
     *                         verification's failure for one that did not, and the given
     *                         Throwable when no expectation is concerned with it
     */
    public static function bodyFinished(BaseTestCase $test, ?\Throwable $thrown): ?\Throwable
    {
        if (self::$watched === []) {
            return $thrown;
        }

        $id = $test->valueObjectForEvents()->id();

        if (!isset(self::$watched[$id]['coroutines'][self::coroutineId()]) || self::$watched[$id]['verified']) {
            return $thrown;
        }

        if ($thrown !== null) {
            self::$watched[$id]['verified'] = true;
            DiagnosticExpectations::stopErrorLogCapture($test);

            if (!ExceptionExpectations::shouldBeVerifiedFor($test, $thrown)) {
                return $thrown;
            }

            // PHPUnit verifies the deprecations (not the error log) of a test whose expected
            // exception came, as it does for one that returned.
            try {
                ExceptionExpectations::verify($test, $thrown);
                DiagnosticExpectations::verifyDeprecations($test, self::$watched[$id]['deprecations']);
            } catch (\Throwable $failure) {
                return $failure;
            }

            return null;
        }

        // Another coroutine of the test is still running, and may yet throw what is expected.
        if (count(self::$watched[$id]['coroutines']) > 1) {
            return null;
        }

        self::$watched[$id]['verified'] = true;

        try {
            try {
                DiagnosticExpectations::verifyErrorLog($test);
            } finally {
                DiagnosticExpectations::stopErrorLogCapture($test);
            }

            ExceptionExpectations::assertWasRaised($test);
            DiagnosticExpectations::verifyDeprecations($test, self::$watched[$id]['deprecations']);
        } catch (\Throwable $failure) {
            return $failure;
        }

        return null;
    }

    /**
     * The point where PHPUnit compares a test's output with what it expects: after the mocks are
     * verified and before the after-test hooks, so neither what a hook prints nor what it expects
     * takes part. Called inside the test's coroutine, by TestCase::invokeTestMethod() there and
     * by Counit::create() for the manual approach; the first call per coroutine counts. While
     * another coroutine of the test is in flight the comparison waits for the last one (see
     * coroutineFinished()), with this coroutine's output up to here.
     *
     * @param bool $failed whether the body, a cleanup or a verification before this one failed;
     *                     PHPUnit compares the output of a successful test only
     *
     * @return \Throwable|null the comparison's failure, if any
     */
    public static function outputDue(BaseTestCase $test, bool $failed): ?\Throwable
    {
        if (self::$watched === []) {
            return null;
        }

        $id          = $test->valueObjectForEvents()->id();
        $coroutineId = self::coroutineId();

        if (!isset(self::$watched[$id]['coroutines'][$coroutineId]) || isset(self::$watched[$id]['marks'][$coroutineId])) {
            return null;
        }

        $output = OutputCapture::contentsOfCoroutine();

        self::$watched[$id]['marks'][$coroutineId] = strlen($output);
        self::$watched[$id]['failed']              = self::$watched[$id]['failed'] || $failed;

        $state = self::$watched[$id];

        if (count($state['coroutines']) > 1 || $state['native'] || $state['compared']) {
            return null;
        }

        self::$watched[$id]['compared'] = true;

        if ($state['failed'] || !$state['verified']) {
            return null;
        }

        try {
            OutputExpectations::verifyLate($test, $state['output'] . $output);
        } catch (\Throwable $failure) {
            self::$watched[$id]['failed'] = true;

            return $failure;
        }

        return null;
    }

    /**
     * A coroutine of a watched test has finished, after-test hooks and cleanups included. Its
     * output is kept for the comparison, which is made here when it waited for this coroutine
     * (see outputDue()). Called by Counit::create() inside that coroutine.
     *
     * @param string $output what the coroutine printed
     * @param bool $failed whether the coroutine ended with a Throwable of any kind; PHPUnit
     *                     compares the output of a successful test only
     *
     * @return array{0: bool, 1: ?\Throwable} whether the output is expected, and so not to be
     *                                        printed, and the comparison's failure, if any
     */
    public static function coroutineFinished(BaseTestCase $test, string $output, bool $failed): array
    {
        if (self::$watched === []) {
            return [false, null];
        }

        $id = $test->valueObjectForEvents()->id();

        $state       = self::$watched[$id] ?? null;
        $coroutineId = self::coroutineId();

        if ($state === null || !isset($state['coroutines'][$coroutineId])) {
            return [false, null];
        }

        unset($state['coroutines'][$coroutineId]);
        $state['failed'] = $state['failed'] || $failed;
        $state['output'] .= isset($state['marks'][$coroutineId]) ? substr($output, 0, $state['marks'][$coroutineId]) : $output;

        if ($state['coroutines'] !== []) {
            self::$watched[$id] = $state;

            // Not printed when the test expects output by now; compared when its last coroutine
            // has finished.
            return [!$state['native'] && $test->expectsOutput(), null];
        }

        unset(self::$watched[$id]);

        // PHPUnit has compared the output itself, with what it had; the rest is printed, as it
        // was before.
        if ($state['native']) {
            return [false, null];
        }

        // PHPUnit compares the output of a successful test only, and prints the output of no
        // test that expects some. A body that ended without ever reaching bodyFinished() cannot
        // be told apart from one that failed.
        if ($state['failed'] || !$state['verified'] || $state['compared']) {
            return [$test->expectsOutput(), null];
        }

        try {
            return [OutputExpectations::verifyLate($test, $state['output']), null];
        } catch (\Throwable $failure) {
            return [true, $failure];
        }
    }

    /**
     * The deprecations PHPUnit has collected for the test that is running: at a test's first
     * yield, the ones it triggered before it. PHPUnit's collector is internal; without it, a
     * deprecation triggered before the first yield does not count for an expectation registered
     * after it, and a notice says so.
     *
     * @return list<string>
     */
    private static function deprecationsSoFar(): array
    {
        try {
            if (method_exists(DeprecationCollector::class, 'deprecations')) { // @phpstan-ignore function.alreadyNarrowedType
                $deprecations = DeprecationCollector::deprecations();

                if (is_array($deprecations)) { // @phpstan-ignore function.alreadyNarrowedType
                    return array_values(array_filter($deprecations, is_string(...)));
                }
            }
        } catch (\Throwable) {
            // Falls through to the notice.
        }

        Helper::notice('deprecation-collector', 'could not read PHPUnit\'s deprecation collector (PHPUnit\'s internals have changed); a deprecation triggered before a test\'s first yield does not count for an expectUserDeprecationMessage() call made after it.');

        return [];
    }

    private static function parentCoroutineId(int $coroutineId): int
    {
        $pcid = Coroutine::getPcid($coroutineId);

        return is_int($pcid) ? $pcid : -1;
    }

    private static function coroutineId(): int
    {
        // The is_int() check exists for PHPStan only: swoole/ide-helper types getCid() as mixed.
        $cid = extension_loaded('swoole') ? Coroutine::getCid() : -1;

        return is_int($cid) ? $cid : -1;
    }
}
