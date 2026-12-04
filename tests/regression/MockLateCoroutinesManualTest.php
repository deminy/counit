<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * The manual approach's counterpart of MockLateCoroutinesTest: with two Counit::create() calls in
 * one test, the deferred mock verification waits for the coroutine that ends last. Verifying when
 * the first one ended failed an expectation the other was still to satisfy, and stripped a
 * never() rule the other was still to violate. One test passes, two fail; the third one's mocks
 * are not verified, as its first coroutine failed. Run by the compatibility workflow, which
 * asserts the exact blocking-mode summary with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class MockLateCoroutinesManualTest extends TestCase
{
    public function testFirstCoroutineEndsBeforeSecondSatisfiesLateMock(): void
    {
        Counit::create(function (): void {
            usleep(300000);

            self::assertTrue(true);
        }, 1);

        Counit::create(function (): void {
            usleep(100000);

            $mock = $this->createMock(\Countable::class);
            $mock->expects(self::once())->method('count')->willReturn(3);

            usleep(400000);

            self::assertSame(3, $mock->count());
        }, 1);
    }

    public function testNeverRuleViolatedAfterFirstCoroutineEnded(): void
    {
        $mock = $this->createMock(\Countable::class);

        Counit::create(function () use ($mock): void {
            usleep(100000);

            $mock->expects(self::never())->method('count');

            self::assertTrue(true);
        }, 1);

        Counit::create(function () use ($mock): void {
            usleep(300000);

            $mock->count();
        });
    }

    public function testNoVerificationAfterFailedCoroutine(): void
    {
        $mock = $this->createMock(\Countable::class);

        Counit::create(function () use ($mock): void {
            usleep(100000);

            $mock->expects(self::once())->method('count')->willReturn(3);

            self::assertSame(1, $mock->count());
        });

        Counit::create(function (): void {
            usleep(300000);
        });
    }
}
