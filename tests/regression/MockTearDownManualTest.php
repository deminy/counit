<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * A mock object created in tearDown() is never verified by PHPUnit: runBare() empties the mock
 * registry before it calls tearDown(). In the manual approach tearDown() runs at the callable's
 * first yield, so that mock sits in the registry when the callable finishes, and the late
 * verification (see LateExpectations) must leave it alone -- while a mock the callable itself
 * creates after the yield is still verified. `Tests: 4, Assertions: 5, Failures: 1.` with and
 * without Swoole; the one failure is testLateMockOfTheBodyIsStillVerified.
 *
 * @internal
 * @coversNothing
 */
class MockTearDownManualTest extends TestCase
{
    protected function tearDown(): void
    {
        $mock = $this->createMock(\Countable::class);
        $mock->expects(self::once())->method('count')->willReturn(1);
    }

    public function testBodyYields(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
    }

    public function testBodyDoesNotYield(): void
    {
        Counit::create(function () {
            self::assertTrue(true);
        }, 1);
    }

    public function testTwoCoroutines(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
        Counit::create(function () {
            Counit::sleep(2);
            self::assertTrue(true);
        }, 1);
    }

    public function testLateMockOfTheBodyIsStillVerified(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $mock = $this->createMock(\ArrayAccess::class);
            $mock->expects(self::once())->method('offsetExists')->willReturn(true);
        }, 1);
    }
}
