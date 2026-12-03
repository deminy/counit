<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Framework\TestCase as PhpunitTestCase;

/**
 * Calls a test's onNotSuccessfulTest() override for a verdict reached only after the test's
 * first yield.
 *
 * PHPUnit calls the hook at the very end of a test's lifecycle, with the Throwable that made the
 * test fail, error, skip or go incomplete (not for an exception of a registered failure type).
 * Under counit the lifecycle ends at the body's first yield, when the test still looks passed,
 * and a later Throwable is reported through LateFailures/LateSkips -- so the hook, which projects
 * use to dump logs or take a screenshot of the failure, used to be skipped for exactly those
 * tests. It is called here instead: inside the test's coroutine, once the body, the relocated
 * after-test hooks and the deferred cleanups have run -- the position it has in blocking mode --
 * with the first Throwable recorded for the test, which is the one PHPUnit would have passed.
 *
 * The hook is declared `never`: it has to throw, and by default rethrows what it was given.
 * PHPUnit has emitted the test's verdict before calling it, so what the hook throws changes
 * nothing that is reported; it is discarded here as well.
 *
 * Nothing is called for a test that does not override the hook, for a test PHPUnit already
 * reported as not successful itself (it called the hook then), or twice for one test. One thing
 * differs from blocking mode: PHPUnit recorded the test as passed at its first yield, so the
 * hook reads that from status().
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class NotSuccessfulHook
{
    /**
     * Per test ID: the first Throwable reported late for the test; null for an exception of a
     * registered failure type, which PHPUnit does not pass to the hook.
     *
     * @var array<string, ?\Throwable>
     */
    private static array $throwables = [];

    /**
     * @var array<string, true>
     */
    private static array $invoked = [];

    /**
     * Called by LateFailures/LateSkips for every verdict they record; the first one wins.
     */
    public static function record(string $testId, ?\Throwable $throwable): void
    {
        if (!array_key_exists($testId, self::$throwables)) {
            self::$throwables[$testId] = $throwable;
        }
    }

    /**
     * Called by Counit::create() when a coroutine PHPUnit no longer waits for has finished.
     */
    public static function invoke(PhpunitTestCase $test): void
    {
        if (self::$throwables === []) {
            return;
        }

        $testId    = $test->valueObjectForEvents()->id();
        $throwable = self::$throwables[$testId] ?? null;
        if ($throwable === null || isset(self::$invoked[$testId])) {
            return;
        }
        self::$invoked[$testId] = true;

        $hook = new \ReflectionMethod($test, 'onNotSuccessfulTest');
        if ($hook->getDeclaringClass()->getName() === PhpunitTestCase::class) {
            return;
        }

        try {
            $status = $test->status();
            if (!$status->isSuccess() && !$status->isUnknown()) {
                return; // PHPUnit reported this test itself, and called the hook.
            }
        } catch (\Throwable) {
            Helper::notice('not-successful-hook', 'could not read a test\'s status (PHPUnit\'s internals have changed); onNotSuccessfulTest() may be called a second time for a test that fails both before and after its first yield.');
        }

        try {
            $hook->invoke($test, $throwable);
        } catch (\Throwable) {
            // The hook never returns; PHPUnit does not report what it throws either.
        }
    }
}
