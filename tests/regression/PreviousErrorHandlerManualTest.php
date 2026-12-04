<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;

/**
 * The manual-approach counterpart of PreviousErrorHandlerTest: the handler setUpBeforeClass()
 * registered receives what a body triggers after its first yield, whether counit waits for the
 * body or not. `Tests: 3, Assertions: 3, Warnings: 2.` as of PHPUnit 13.2,
 * `OK (3 tests, 3 assertions)` before, with and without Swoole. Run by the compatibility
 * workflow.
 *
 * @internal
 * @coversNothing
 */
class PreviousErrorHandlerManualTest extends TestCase
{
    /**
     * @var array<string, int> message => the error reporting level the handler observed
     */
    public static array $seen = [];

    public static function setUpBeforeClass(): void
    {
        set_error_handler(static function (int $number, string $message): bool {
            PreviousErrorHandlerManualTest::$seen[$message] = error_reporting();

            return true;
        });
    }

    public static function tearDownAfterClass(): void
    {
        restore_error_handler();
    }

    public function testAfterAYield(): void
    {
        Counit::create(function (): void {
            Counit::sleep(2);
            trigger_error('after', E_USER_WARNING);

            self::assertSame(E_ALL, self::$seen['after'] ?? null);
        }, 1);
    }

    public function testJoinedBody(): void
    {
        Counit::createAndJoin(function (): void {
            Counit::sleep(1);
            trigger_error('joined, after', E_USER_WARNING);

            self::assertSame(E_ALL, self::$seen['joined, after'] ?? null);
        });
    }

    #[WithoutErrorHandler]
    public function testWithoutPhpunitsErrorHandler(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            trigger_error('without error handler, after', E_USER_WARNING);

            self::assertSame(E_ALL, self::$seen['without error handler, after'] ?? null);
        }, 1);
    }
}
