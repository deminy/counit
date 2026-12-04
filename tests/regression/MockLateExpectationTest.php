<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Mock expectations PHPUnit's verification cannot see at the test's first yield: a mock created
 * after it, and a mock created before it that gets its first expects() rule after it. Neither
 * joins the test (there is no count rule at the first yield), and PHPUnit's own verification --
 * issued at that yield -- used to be the only one: a violated expectation passed, the verified
 * mock's assertion was missing from the total, and the "no expectations were configured" notice
 * was raised for a mock that got its expectation a line later, or whose test body then failed.
 * counit now moves the verification of a test it does not join to the end of the body (see
 * MockExpectations). Run by the compatibility workflow, which asserts the exact blocking-mode
 * summary with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class MockLateExpectationTest extends TestCase
{
    public function testMockCreatedAfterYieldNeverInvoked(): void
    {
        self::assertTrue(true);

        usleep(200000);

        $mock = $this->createMock(\Countable::class);
        $mock->expects(self::once())->method('count')->willReturn(3);
    }

    public function testMockCreatedAfterYieldSatisfied(): void
    {
        usleep(200000);

        $mock = $this->createMock(\Countable::class);
        $mock->expects(self::once())->method('count')->willReturn(3);

        self::assertSame(3, $mock->count());
    }

    public function testRuleConfiguredAfterYieldNeverInvoked(): void
    {
        $mock = $this->createMock(\Countable::class);

        self::assertTrue(true);

        usleep(200000);

        $mock->expects(self::once())->method('count')->willReturn(3);
    }

    public function testRuleConfiguredAfterYieldSatisfied(): void
    {
        $mock = $this->createMock(\Countable::class);

        usleep(200000);

        $mock->expects(self::once())->method('count')->willReturn(3);

        self::assertSame(3, $mock->count());
    }

    /**
     * A count rule that fails at call time counts as one assertion (PHPUnit issue 6095).
     */
    public function testNeverRuleOfLateMockViolatedAtCallTime(): void
    {
        self::assertTrue(true);

        usleep(200000);

        $mock = $this->createMock(\Countable::class);
        $mock->expects(self::never())->method('count');
        $mock->count();
    }

    /**
     * The one PHPUnit notice of this class: the mock never gets an expectation.
     */
    public function testMockWithoutExpectations(): void
    {
        $mock = $this->createMock(\Countable::class);

        usleep(100000);

        self::assertSame(0, $mock->count());
    }

    /**
     * No notice: PHPUnit does not verify the mocks of a test whose body failed.
     */
    public function testMockWithoutExpectationsInFailingBody(): void
    {
        $mock = $this->createMock(\Countable::class);

        usleep(100000);

        self::assertSame(1, $mock->count());
    }
}
