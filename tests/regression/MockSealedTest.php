<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * PHPUnit's sealed-mock check (the `requireSealedMockObjects` setting) runs with the mock
 * verification. A mock sealed or given an expects() rule before the first yield joins its test,
 * so the check is PHPUnit's own; for a test that is not joined the verification -- and the check
 * with it -- is moved to the end of the body (see MockExpectations), so a mock sealed only after
 * the first yield is not reported, the rules sealing adds for unconfigured methods are verified,
 * and a mock created after the yield is checked at all. Three of the tests are risky ("has not
 * been sealed"), one fails. Run by the compatibility workflow with
 * tests/regression/support/require-sealed-mock-objects.xml, on PHPUnit releases that can seal
 * test doubles; it asserts the exact blocking-mode summary with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class MockSealedTest extends TestCase
{
    public function testSealedBeforeYield(): void
    {
        $mock = $this->createMock(\Iterator::class);
        $mock->expects(self::once())->method('valid')->willReturn(true)->seal();

        usleep(100000);

        self::assertTrue($mock->valid());
    }

    public function testNeverSealed(): void
    {
        $mock = $this->createMock(\Iterator::class);
        $mock->expects(self::once())->method('valid')->willReturn(true);

        usleep(100000);

        self::assertTrue($mock->valid());
    }

    public function testSealedAfterYield(): void
    {
        $mock    = $this->createMock(\Iterator::class);
        $stubber = $mock->method('valid')->willReturn(true);

        usleep(100000);

        $stubber->seal();

        self::assertTrue($mock->valid());
    }

    public function testSealedAfterYieldThenUnconfiguredCall(): void
    {
        $mock    = $this->createMock(\Iterator::class);
        $stubber = $mock->method('valid')->willReturn(true);

        usleep(100000);

        $stubber->seal();

        self::assertTrue($mock->valid());

        $mock->key();
    }

    public function testCreatedAfterYieldNeverSealed(): void
    {
        usleep(100000);

        $mock = $this->createMock(\Iterator::class);
        $mock->expects(self::once())->method('valid')->willReturn(true);

        self::assertTrue($mock->valid());
    }

    public function testCreatedAndSealedAfterYield(): void
    {
        usleep(100000);

        $mock = $this->createMock(\Iterator::class);
        $mock->expects(self::once())->method('valid')->willReturn(true)->seal();

        self::assertTrue($mock->valid());
    }

    public function testCreatedAfterYieldWithoutExpectations(): void
    {
        usleep(100000);

        $mock = $this->createMock(\Iterator::class);

        self::assertInstanceOf(\Iterator::class, $mock);
    }
}
