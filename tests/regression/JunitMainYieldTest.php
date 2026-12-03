<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * Regression guard for the JUnit report's per-testcase assertion count of a test that runs
 * without a coroutine of its own and waits (a hooked usleep(), a child process it polls, network
 * IO) on the coroutine PHPUnit runs on. While it waits, the coroutines of earlier tests run, and
 * the assertions they perform are counted into the waiting test's window: PHPUnit reports them
 * for the waiting test, and counit reports them for the tests that performed them -- twice in
 * the report (the run's total was right). counit now takes the assertions it attributed to other
 * tests off the waiting test's count. Run by the compatibility workflow, asserting the same
 * per-testcase counts with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class JunitMainYieldTest extends TestCase
{
    public function testAssertsTwiceAfterYield(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            self::assertTrue(true);
            self::assertTrue(true);
        }, 1);
    }

    public function testWaitsWithoutCoroutine(): void
    {
        self::assertTrue(true);
        // Fully qualified: under Swoole this yields the coroutine PHPUnit runs on, long enough
        // for the test above to finish in this test's window.
        \usleep(1_500_000);
        self::assertTrue(true);
        self::assertTrue(true);
    }
}
