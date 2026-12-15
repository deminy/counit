<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * A time-limited run gives each test body a coroutine scheduler of its own (see
 * Helper::timeLimitedRun()). Run by the compatibility workflow with --enforce-time-limit: the
 * body's output still reaches PHPUnit, and a coroutine or a timer the test leaves behind neither
 * holds the run up nor runs later. See TimeLimitLeftoversManualTest for the manual approach.
 *
 * @internal
 * @coversNothing
 */
class TimeLimitLeftoversTest extends TestCase
{
    public function testOutput(): void
    {
        $this->expectOutputString('hello');
        usleep(1000);
        echo 'hello';
    }

    public function testLeavesCoroutineBehind(): void
    {
        if (extension_loaded('swoole')) {
            go(static function (): void {
                \Swoole\Coroutine::sleep(3);
                fwrite(STDERR, 'a leftover coroutine resumed' . PHP_EOL);
            });
        }
        self::assertTrue(true);
    }

    public function testLeavesTimerBehind(): void
    {
        if (extension_loaded('swoole')) {
            \Swoole\Timer::tick(100, static function (): void {
                fwrite(STDERR, 'a leftover timer ticked' . PHP_EOL);
            });
        }
        usleep(1000);
        self::assertTrue(true);
    }
}
