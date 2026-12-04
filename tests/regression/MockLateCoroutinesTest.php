<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use Deminy\Counit\TestCase;

/**
 * The deferred mock verification of a test that is not joined (see MockExpectations) waits for
 * the last coroutine of the test, and runs once: a nested Counit::create() coroutine that ends
 * first must not verify an expectation the body is still to satisfy, a mock registered before the
 * nested call must not be forgotten, and a mock created in tearDown() -- after PHPUnit's
 * verification -- is not verified, as under PHPUnit. One test fails, three pass. Run by the
 * compatibility workflow, which asserts the exact blocking-mode summary with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class MockLateCoroutinesTest extends TestCase
{
    protected function tearDown(): void
    {
        if ($this->name() === 'testMockCreatedInTearDownIsNotVerified') {
            $mock = $this->createMock(\Countable::class);
            $mock->expects(self::once())->method('count')->willReturn(3);
        }
    }

    public function testNestedCoroutineEndsBeforeBodySatisfiesLateMock(): void
    {
        Counit::create(function (): void {
            usleep(200000);
        });

        usleep(100000);

        $mock = $this->createMock(\Countable::class);
        $mock->expects(self::once())->method('count')->willReturn(3);

        usleep(300000);

        self::assertSame(3, $mock->count());
    }

    public function testBodyEndsBeforeNestedCoroutineSatisfiesLateMock(): void
    {
        usleep(100000);

        $mock = $this->createMock(\Countable::class);
        $mock->expects(self::once())->method('count')->willReturn(3);

        Counit::create(function () use ($mock): void {
            usleep(200000);

            self::assertSame(3, $mock->count());
        });
    }

    public function testMockRegisteredBeforeNestedCoroutineNeverInvoked(): void
    {
        $mock = $this->createMock(\Countable::class);

        Counit::create(function (): void {
            usleep(100000);
        });

        self::assertTrue(true);

        usleep(200000);

        $mock->expects(self::once())->method('count')->willReturn(3);
    }

    public function testMockCreatedInTearDownIsNotVerified(): void
    {
        usleep(100000);

        self::assertTrue(true);
    }
}
