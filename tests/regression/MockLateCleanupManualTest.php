<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * The manual approach's counterpart of MockLateCleanupTest: the cleanups of a Counit::create()
 * callable run before the mocks of a test that is not joined are verified, and an expectation a
 * cleanup violates at call time counts as one assertion, as under PHPUnit. Run by the
 * compatibility workflow, which asserts the exact blocking-mode summary and the failing tests
 * with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class MockLateCleanupManualTest extends TestCase
{
    public function testCleanupSatisfiesLateExpectation(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);
            Counit::sleep(1);

            $mock = $this->createMock(\Countable::class);
            $mock->expects(self::once())->method('count')->willReturn(3);
            Counit::defer(static function () use ($mock): void {
                $mock->count();
            });
        });
    }

    public function testCleanupViolatesLateExpectation(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);
            Counit::sleep(1);

            $mock = $this->createMock(\Countable::class);
            $mock->expects(self::once())->method('count')->willReturn(3);
            $mock->count();
            Counit::defer(static function () use ($mock): void {
                $mock->count();
            });
        });
    }

    public function testCleanupLeavesLateExpectationUnsatisfied(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);
            Counit::sleep(1);

            $mock = $this->createMock(\Countable::class);
            $mock->expects(self::once())->method('count')->willReturn(3);
            Counit::defer(static function (): void {
            });
        });
    }

    public function testCleanupSatisfiesLateRuleOnEarlyMock(): void
    {
        $mock = $this->createMock(\Countable::class);

        Counit::create(function () use ($mock): void {
            self::assertTrue(true);
            Counit::sleep(1);

            $mock->expects(self::exactly(2))->method('count')->willReturn(3);
            $mock->count();
            Counit::defer(static function () use ($mock): void {
                $mock->count();
            });
        });
    }
}
