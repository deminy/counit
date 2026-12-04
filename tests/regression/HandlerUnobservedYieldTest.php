<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for a test that holds an error or exception handler across a yield counit
 * cannot observe -- the shape of every "set a handler, do the IO, restore the handler" helper
 * (a fully-qualified \usleep() stands in for the hooked network call here). PHPUnit compares
 * and restores the handler stacks at the body's first yield, so such a test used to be reported
 * as risky although it removes its handler, lost the handler for the rest of its body (the
 * warning the handler is there for went unhandled, and the test failed), and popped another
 * handler with its own restore call; a test that was joined meanwhile could be blamed for
 * what was left behind. counit now keeps such handlers and serves them through stand-ins (see
 * HandlerIsolation::adopt()). Only testLeaksItsHandler() is risky, with and without Swoole.
 * Run by the compatibility workflow.
 *
 * @internal
 * @coversNothing
 */
class HandlerUnobservedYieldTest extends TestCase
{
    /**
     * @var array<string, list<string>>
     */
    public static array $caught = [];

    public function testRemovesItsHandlerAfterTheYield(): void
    {
        self::collectWarnings('first');
        \usleep(300000);
        trigger_error('for first', E_USER_WARNING);
        restore_error_handler();

        self::assertSame(['for first'], self::$caught['first']);
    }

    /**
     * Waits at the same time as the test above and resumes after it: each must be served by its
     * own handler, and pop no more than its own.
     */
    public function testRemovesItsHandlerWhileAnotherTestHoldsOne(): void
    {
        self::collectWarnings('second');
        \usleep(500000);
        trigger_error('for second', E_USER_WARNING);
        restore_error_handler();
        \usleep(100000);

        self::assertSame(['for second'], self::$caught['second']);
    }

    public function testRemovesItsExceptionHandlerAfterTheYield(): void
    {
        set_exception_handler(static function (\Throwable $throwable): void {});
        \usleep(200000);
        restore_exception_handler();

        self::assertTrue(true);
    }

    public function testLeaksItsHandler(): void
    {
        set_error_handler(static fn (): bool => true);
        \usleep(400000);

        self::assertTrue(true);
    }

    /**
     * Triggered while the tests above wait with their handlers: it must reach PHPUnit, not one
     * of them.
     */
    public function testDeprecationOfABystander(): void
    {
        usleep(100000);
        trigger_error('of a bystander', E_USER_DEPRECATED);

        self::assertTrue(true);
    }

    /**
     * Joined while the tests above are in flight: PHPUnit checks the handler stacks when it
     * ends, and must find nothing of theirs.
     */
    public function testJoinedBystander(): void
    {
        $this->expectException(\RuntimeException::class);
        usleep(450000);

        throw new \RuntimeException('expected');
    }

    private static function collectWarnings(string $key): void
    {
        self::$caught[$key] = [];

        set_error_handler(static function (int $number, string $message) use ($key): bool {
            HandlerUnobservedYieldTest::$caught[$key][] = $message;

            return true;
        });
    }
}
