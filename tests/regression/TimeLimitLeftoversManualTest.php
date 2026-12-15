<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\CoroutineGroup;
use Deminy\Counit\Counit;
use Deminy\Counit\Exception;
use PHPUnit\Framework\TestCase;

/**
 * The manual-approach counterpart of TimeLimitLeftoversTest, with CoroutineGroup called in the
 * test method, outside any coroutine.
 *
 * @internal
 * @coversNothing
 */
class TimeLimitLeftoversManualTest extends TestCase
{
    public function testOutput(): void
    {
        $this->expectOutputString('hello');
        Counit::create(static function (): void {
            usleep(1000);
            echo 'hello';
        });
    }

    public function testGroupTimeout(): void
    {
        if (!extension_loaded('swoole')) {
            // Without Swoole the bound is not enforced; see CoroutineGroup::runWithTimeout().
            self::assertTrue(true);

            return;
        }

        $this->expectException(Exception::class);
        CoroutineGroup::runWithTimeout(0.2, static function (): void {
            Counit::sleep(3);
            fwrite(STDERR, 'a timed-out group member resumed' . PHP_EOL);
        });
    }
}
