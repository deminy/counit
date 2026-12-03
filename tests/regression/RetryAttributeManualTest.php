<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\Attributes\Retry;
use PHPUnit\Framework\TestCase;

/**
 * The manual approach's counterpart of RetryAttributeTest: Counit::create() joins the coroutine
 * of a retried test at its first yield. One test fails on purpose. Run by the compatibility
 * workflow, which asserts the same output with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class RetryAttributeManualTest extends TestCase
{
    private static int $attempts = 0;

    #[Retry(3)]
    public function testPassesOnThirdAttempt(): void
    {
        Counit::create(function (): void {
            $attempt = ++self::$attempts;
            Counit::sleep(1);
            self::assertSame(3, $attempt, 'fails after its yield until the third attempt');
        });
    }

    #[Retry(2)]
    public function testNeverPasses(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            self::fail('fails after its yield on every attempt');
        });
    }
}
