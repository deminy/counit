<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * Manual-approach counterpart of TestExitTest: the exit() is called inside Counit::create().
 * Further cases of COUNIT_TEST_EXIT_IN, each after a yield: "joined" calls it in a test counit
 * waits for (it expects an exception); "nested" in a coroutine the body starts from a static
 * closure.
 *
 * @internal
 * @coversNothing
 */
class TestExitManualTest extends TestCase
{
    public function testSleepsMeanwhile(): void
    {
        Counit::create(static function (): void {
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
    }

    public function testExits(): void
    {
        $in = getenv('COUNIT_TEST_EXIT_IN');

        if ($in === 'joined') {
            $this->expectException(\LogicException::class);
        }

        Counit::create(static function () use ($in): void {
            self::assertTrue(true);

            $with = getenv('COUNIT_TEST_EXIT_WITH');
            $exit = static function () use ($with): void {
                exit(is_numeric($with) ? (int) $with : 'a message instead of a status');
            };

            if ($in === 'body') {
                $exit();
            }

            Counit::sleep(1);

            if ($in === 'nested') {
                Counit::create(static function () use ($exit): void {
                    Counit::sleep(1);
                    $exit();
                });
                Counit::sleep(2);

                return;
            }

            $exit();
        }, 1);
    }

    public function testNeverReported(): void
    {
        Counit::create(static function (): void {
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
    }
}
