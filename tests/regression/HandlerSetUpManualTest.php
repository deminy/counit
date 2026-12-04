<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * The manual-approach counterpart of HandlerSetUpTest, for the bodies counit waits for: a
 * handler setUp() or the test method registered is the joined body's for the wait, and what the
 * body leaves is handed back, so that the rest of the test method and tearDown() can remove it
 * and PHPUnit's own check judges what is left; see HandlerIsolation::joining(). Only
 * testJoinedBodyLeaks() is risky, with and without Swoole. Run by the compatibility workflow.
 *
 * @internal
 * @coversNothing
 */
class HandlerSetUpManualTest extends TestCase
{
    /**
     * @var array<string, list<string>>
     */
    public static array $seen = [];

    protected function setUp(): void
    {
        $name = $this->name();
        if (!str_contains($name, 'SetUp')) {
            return;
        }

        self::$seen[$name] = [];
        set_error_handler(static function (int $number, string $message) use ($name): bool {
            HandlerSetUpManualTest::$seen[$name][] = $message;

            return true;
        });
    }

    protected function tearDown(): void
    {
        if (str_contains($this->name(), 'SetUp')) {
            restore_error_handler();
        }
    }

    public function testSetUpHandlerWithAJoinedBody(): void
    {
        $name = $this->name();

        Counit::createAndJoin(function () use ($name): void {
            Counit::sleep(1);
            trigger_error('after', E_USER_WARNING);

            self::assertSame(['after'], self::$seen[$name]);
        });
    }

    public function testSetUpHandlerWithAnExceptionExpectation(): void
    {
        $name = $this->name();
        $this->expectException(\LogicException::class);

        Counit::create(function () use ($name): void {
            \usleep(200000);
            trigger_error('after', E_USER_WARNING);
            self::assertSame(['after'], self::$seen[$name]);

            throw new \LogicException('expected');
        });
    }

    public function testJoinedBodyRegistersAndTheTestRemoves(): void
    {
        $seen = [];

        Counit::createAndJoin(function () use (&$seen): void {
            set_error_handler(static function (int $number, string $message) use (&$seen): bool {
                $seen[] = $message;

                return true;
            });
            Counit::sleep(1);
            trigger_error('inside', E_USER_WARNING);
        });

        trigger_error('outside', E_USER_WARNING);
        restore_error_handler();

        self::assertSame(['inside', 'outside'], $seen);
    }

    public function testTheTestRegistersAndTheJoinedBodyRemoves(): void
    {
        $seen = [];
        set_error_handler(static function (int $number, string $message) use (&$seen): bool {
            $seen[] = $message;

            return true;
        });

        Counit::createAndJoin(function (): void {
            \usleep(100000);
            trigger_error('inside', E_USER_WARNING);
            restore_error_handler();
        });

        self::assertSame(['inside'], $seen);
    }

    public function testJoinedBodyLeaks(): void
    {
        Counit::createAndJoin(function (): void {
            Counit::sleep(1);
            set_error_handler(static fn (): bool => true);
            set_exception_handler(static function (\Throwable $throwable): void {});
        });

        self::assertTrue(true);
    }
}
