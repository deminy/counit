<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for SIGINT (handled by PHPUnit as of 13.2: no further test is started and the
 * run ends with its summary). Under plain PHPUnit the signal also ends the sleep() the running
 * test is in. Under counit PHPUnit's handler used to run only when a coroutine resumed, and every
 * test in flight then finished its sleep: the run below went on for 20 seconds. Each suspended
 * coroutine's sleep is now ended once (see Signals). Run by the compatibility workflow, which
 * sends SIGINT two seconds into the third test and asserts the summary and how long the run
 * took: with `--stop-on-error` (every test joined, the fourth test never started, as in blocking
 * mode) and without (all four tests were started before the signal).
 *
 * @internal
 * @coversNothing
 */
class InterruptTest extends TestCase
{
    public function testOne(): void
    {
        sleep(1);
        self::assertTrue(true);
    }

    public function testTwoFailsAfterYield(): void
    {
        sleep(1);
        self::fail('late failure before the interrupt');
    }

    public function testThreeIsInterrupted(): void
    {
        // The workflow waits for this line, so that the signal arrives during the sleep below
        // however long PHP took to start.
        fwrite(STDERR, 'the third test is running' . PHP_EOL);
        sleep(20);
        self::assertTrue(true);
    }

    public function testFour(): void
    {
        sleep(1);
        self::assertTrue(true);
    }
}
