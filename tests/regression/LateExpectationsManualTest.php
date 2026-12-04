<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * What a manual-approach test registers only after its callable's first yield -- an exception
 * expectation, a mock, an output expectation, a warning -- is verified when the callable
 * finishes (see LateExpectations): PHPUnit's own verification ran at the first yield, so an
 * unmet expectation used to pass, an expected exception was an error, and the warning was lost.
 * Nothing is verified twice: not what the test method itself registers (PHPUnit verifies that),
 * and not a test with several coroutines, which is verified when the last of them finishes.
 * The compatibility workflow asserts the same summary and listings with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class LateExpectationsManualTest extends TestCase
{
    public function testLateExceptionNeverThrown(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $this->expectException(\RuntimeException::class);
            self::assertTrue(true);
        }, 1);
    }

    public function testLateExceptionThrown(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $this->expectException(\RuntimeException::class);
            throw new \RuntimeException('expected');
        }, 1);
    }

    public function testLateExceptionWrongClass(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $this->expectException(\RuntimeException::class);
            throw new \LogicException('other');
        }, 1);
    }

    public function testLateMockUnmet(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $mock = $this->createMock(\Countable::class);
            $mock->expects(self::once())->method('count')->willReturn(1);
        }, 1);
    }

    public function testLateMockMet(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $mock = $this->createMock(\Countable::class);
            $mock->expects(self::once())->method('count')->willReturn(1);
            self::assertSame(1, $mock->count());
        }, 1);
    }

    public function testLateOutputMismatch(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $this->expectOutputString('expected');
            echo 'late';
        }, 1);
    }

    public function testLateOutputMatch(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $this->expectOutputString('late');
            echo 'late';
        }, 1);
    }

    public function testLateWarning(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            self::assertTrue(true);
            $this->addWarning('manual warning after the yield');
        }, 1);
    }

    public function testLateMessageNeverThrown(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $this->expectExceptionMessage('never');
        }, 1);
    }

    public function testLateMessageAndCodeMatch(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $this->expectExceptionMessage('expected');
            $this->expectExceptionCode(7);

            throw new \RuntimeException('expected', 7);
        }, 1);
    }

    public function testLateSkipIsNotAnExpectedException(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $this->expectException(\RuntimeException::class);
            $this->markTestSkipped('skipped late');
        }, 1);
    }

    public function testLateStubIsNoAssertion(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $stub = $this->createMock(\Countable::class);
            $stub->method('count')->willReturn(2);
            self::assertSame(2, $stub->count());
        }, 1);
    }

    public function testTwoCoroutinesVerifyOnce(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $mock = $this->createMock(\Countable::class);
            $mock->expects(self::once())->method('count')->willReturn(1);
            self::assertSame(1, $mock->count());
        }, 1);
        Counit::create(function () {
            Counit::sleep(2);
            self::assertTrue(true);
        }, 1);
    }

    /**
     * What the test method itself registers after its Counit::create() call is verified by
     * PHPUnit when the method returns; it must not be verified a second time when the body
     * finishes (the body threw nothing and printed nothing).
     */
    public function testExceptionExpectedByTheTestMethod(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
        $this->expectException(\RuntimeException::class);

        throw new \RuntimeException('thrown by the test method');
    }

    public function testOutputExpectedByTheTestMethod(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
        $this->expectOutputString('printed by the test method');
        echo 'printed by the test method';
    }

    public function testWarningAddedByTheTestMethod(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
        $this->addWarning('warning of the test method');
    }

    /**
     * A test with several coroutines is verified when the last of them finishes: the second
     * coroutine here finishes while the first still has to meet what it registered.
     */
    public function testTwoCoroutinesMockMetAfterTheOtherFinished(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $mock = $this->createMock(\Countable::class);
            $mock->expects(self::once())->method('count')->willReturn(1);
            Counit::sleep(2);
            self::assertSame(1, $mock->count());
        }, 1);
        Counit::create(function () {
            Counit::sleep(2);
            self::assertTrue(true);
        });
    }

    public function testTwoCoroutinesExceptionThrownAfterTheOtherFinished(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $this->expectException(\RuntimeException::class);
            Counit::sleep(2);

            throw new \RuntimeException('expected');
        }, 1);
        Counit::create(function () {
            Counit::sleep(2);
        });
    }

    public function testTwoCoroutinesOutput(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $this->expectOutputString('ab');
            echo 'a';
        }, 1);
        Counit::create(function () {
            Counit::sleep(2);
            echo 'b';
        });
    }

    /**
     * A never() rule one coroutine registers and a later one violates fails the test: verifying
     * (and stripping) the mock when the first coroutine finishes would let the call through.
     */
    public function testTwoCoroutinesNeverViolatedByTheSecond(): void
    {
        $mock = null;
        Counit::create(function () use (&$mock) {
            Counit::sleep(1);
            $mock = $this->createMock(\Countable::class);
            $mock->expects(self::never())->method('count');
        }, 1);
        Counit::create(function () use (&$mock) {
            Counit::sleep(2);
            if ($mock instanceof \Countable) {
                $mock->count();
            }
        });
    }

    public function testTwoCoroutinesExceptionThrownByTheSecond(): void
    {
        Counit::create(function () {
            Counit::sleep(1);
            $this->expectException(\RuntimeException::class);
        }, 1);
        Counit::create(function () {
            Counit::sleep(2);

            throw new \RuntimeException('expected');
        });
    }
}
