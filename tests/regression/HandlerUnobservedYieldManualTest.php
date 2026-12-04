<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * The manual-approach counterpart of HandlerUnobservedYieldTest: a Counit::create() body that
 * holds an error handler across a yield counit cannot observe. Only testLeaksItsHandler() is
 * risky, with and without Swoole. Run by the compatibility workflow.
 *
 * @internal
 * @coversNothing
 */
class HandlerUnobservedYieldManualTest extends TestCase
{
    /**
     * @var list<string>
     */
    public static array $caught = [];

    public function testRemovesItsHandlerAfterTheYield(): void
    {
        Counit::create(function (): void {
            self::$caught = [];
            set_error_handler(static function (int $number, string $message): bool {
                HandlerUnobservedYieldManualTest::$caught[] = $message;

                return true;
            });
            \usleep(300000);
            trigger_error('mine', E_USER_WARNING);
            restore_error_handler();

            self::assertSame(['mine'], self::$caught);
        }, 1);
    }

    public function testLeaksItsHandler(): void
    {
        Counit::create(function (): void {
            set_error_handler(static fn (): bool => true);
            \usleep(200000);

            self::assertTrue(true);
        }, 1);
    }
}
