<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for the threshold form of the --stop-on-* options (PHPUnit 13.2+):
 * --stop-on-failure=2 stops the run after the second failure. Both failures happen after a yield,
 * so the run only stops there when every test is joined (see VerdictSequencing); without the join
 * all five tests run. Two tests fail on purpose. Run by the compatibility workflow, which asserts
 * the same output with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class StopOnThresholdTest extends TestCase
{
    public function testFirstFailsAfterYield(): void
    {
        self::assertTrue(true);
        sleep(1);
        self::fail('first deliberate failure after the yield');
    }

    public function testPasses(): void
    {
        sleep(1);
        self::assertTrue(true);
    }

    public function testSecondFailsAfterYield(): void
    {
        self::assertTrue(true);
        sleep(1);
        self::fail('second deliberate failure after the yield');
    }

    public function testNeverReached(): void
    {
        self::assertTrue(true);
        sleep(1);
    }

    public function testNeverReachedEither(): void
    {
        self::assertTrue(true);
        sleep(1);
    }
}
