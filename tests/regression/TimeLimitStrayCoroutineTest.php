<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Run by the compatibility workflow with --enforce-time-limit --default-time-limit=1: the first
 * test's limit is exceeded while a coroutine it started itself runs PHP code, so the alarm goes
 * off there, where no catch block of counit's is around. The test is still reported as aborted,
 * as under PHPUnit, instead of an uncaught exception ending the process. See
 * Helper::inOwnScheduler().
 *
 * @internal
 * @coversNothing
 */
class TimeLimitStrayCoroutineTest extends TestCase
{
    public function testLimitExceededInOwnCoroutine(): void
    {
        if (extension_loaded('swoole')) {
            go(static function (): void {
                while (true) { // @phpstan-ignore while.alwaysTrue
                    \Swoole\Coroutine::sleep(0.001);
                    for ($i = 0; $i < 20000; $i++) {
                    }
                }
            });
        }
        sleep(3);
        self::assertTrue(true);
    }

    public function testAfter(): void
    {
        self::assertTrue(true);
    }
}
