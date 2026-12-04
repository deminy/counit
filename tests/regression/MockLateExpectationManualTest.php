<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * The manual approach's counterpart of MockLateExpectationTest: a mock created inside the
 * Counit::create() callable after its first yield, and one created before the call that gets its
 * first expects() rule after the yield, are verified when the callable has finished. Run by the
 * compatibility workflow, which asserts the exact blocking-mode summary with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class MockLateExpectationManualTest extends TestCase
{
    public function testMockCreatedAfterYieldNeverInvoked(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);

            Counit::sleep(1);

            $mock = $this->createMock(\Countable::class);
            $mock->expects(self::once())->method('count')->willReturn(3);
        });
    }

    public function testRuleConfiguredAfterYieldSatisfied(): void
    {
        $mock = $this->createMock(\Countable::class);

        Counit::create(function () use ($mock): void {
            Counit::sleep(1);

            $mock->expects(self::once())->method('count')->willReturn(3);

            self::assertSame(3, $mock->count());
        }, 1);
    }

    public function testRuleConfiguredAfterYieldNeverInvoked(): void
    {
        $mock = $this->createMock(\Countable::class);

        Counit::create(function () use ($mock): void {
            self::assertTrue(true);

            Counit::sleep(1);

            $mock->expects(self::once())->method('count')->willReturn(3);
        });
    }
}
