<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use Deminy\Counit\TestCase;

/**
 * A Counit::defer() cleanup runs as part of the test method, so before PHPUnit verifies the
 * test's mocks: a cleanup can still satisfy an expectation, or violate one. The verification
 * counit defers for a test that is not joined (see MockExpectations) therefore follows the
 * cleanups, and precedes tearDown(). Run by the compatibility workflow, which asserts the exact
 * blocking-mode summary and the failing tests with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class MockLateCleanupTest extends TestCase
{
    public function testCleanupSatisfiesLateExpectation(): void
    {
        self::assertTrue(true);
        sleep(1);

        $mock = $this->createMock(\Countable::class);
        $mock->expects(self::once())->method('count')->willReturn(3);
        Counit::defer(static function () use ($mock): void {
            $mock->count();
        });
    }

    public function testCleanupViolatesLateExpectation(): void
    {
        self::assertTrue(true);
        sleep(1);

        $mock = $this->createMock(\Countable::class);
        $mock->expects(self::once())->method('count')->willReturn(3);
        $mock->count();
        Counit::defer(static function () use ($mock): void {
            $mock->count();
        });
    }

    public function testCleanupLeavesLateExpectationUnsatisfied(): void
    {
        self::assertTrue(true);
        sleep(1);

        $mock = $this->createMock(\Countable::class);
        $mock->expects(self::once())->method('count')->willReturn(3);
        Counit::defer(static function (): void {
        });
    }

    public function testCleanupSatisfiesLateRuleOnEarlyMock(): void
    {
        $mock = $this->createMock(\Countable::class);
        self::assertTrue(true);
        sleep(1);

        $mock->expects(self::exactly(2))->method('count')->willReturn(3);
        $mock->count();
        Counit::defer(static function () use ($mock): void {
            $mock->count();
        });
    }
}
