<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use Deminy\Counit\Helper;
use PHPUnit\Framework\TestCase;

/**
 * Manual-approach counterpart of UselessTestJoinedTest: regression guard for the assertion-count risky checks of a JOINED test (here: producers of
 * @depends) while another test asserts. PHPUnit decides both checks from what the static
 * assertion counter gained during the test's window, and while its coroutine waits for the
 * joined body, the tests in flight assert into that window. Under Swoole that used to
 *
 *  - report testDeclaresNoneProducer as risky ('annotated with "@doesNotPerformAssertions" but
 *    performed 1 assertions') and skip its dependent, and
 *  - hide the "did not perform any assertions" verdict of testUselessProducer, so that its
 *    dependent ran -- and failed -- where blocking mode skips it:
 *    `Tests: 11, Assertions: 10, Failures: 1, Skipped: 2, Risky: 3.` and exit code 1.
 *
 * Blocking mode, and counit now: `Tests: 11, Assertions: 10, Skipped: 2, Risky: 2.`, exit code 0.
 * See Attribution::releaseForeignWindow(). testRawCoroutineProducer is the counterexample: taking
 * the window away from it as well would report it for performing no assertions and skip its
 * dependent (`Tests: 11, Assertions: 9, Skipped: 3, Risky: 3.`).
 *
 * @internal
 * @coversNothing
 */
class UselessTestJoinedManualTest extends TestCase
{
    public function testAssertsDuringJoins(): void
    {
        Counit::create(function (): void {
            usleep(150000);
            self::assertTrue(true);
            usleep(300000);
            self::assertTrue(true);
            usleep(300000);
            self::assertTrue(true);
            usleep(300000);
            self::assertTrue(true);
        }, 1);
    }

    /**
     * @doesNotPerformAssertions
     */
    public function testDeclaresNoneProducer(): int
    {
        Counit::create(function (): void {
            usleep(300000);
        });

        return 1;
    }

    /**
     * @depends testDeclaresNoneProducer
     */
    public function testConsumer(int $value): void
    {
        self::assertSame(1, $value);
    }

    public function testUselessProducer(): int
    {
        Counit::create(function (): void {
            usleep(300000);
        });

        return 1;
    }

    /**
     * @depends testUselessProducer
     */
    public function testConsumerOfUseless(int $value): void
    {
        self::fail('the dependent of a risky producer must be skipped, not run (received: ' . $value . ')');
    }

    /**
     * @doesNotPerformAssertions
     */
    public function testDeclaresNoneProducerThatAsserts(): int
    {
        Counit::create(function (): void {
            usleep(300000);
            self::assertTrue(true);
        });

        return 1;
    }

    /**
     * @depends testDeclaresNoneProducerThatAsserts
     */
    public function testConsumerOfLiar(int $value): void
    {
        self::fail('the dependent of a risky producer must be skipped, not run (received: ' . $value . ')');
    }

    public function testAssertingProducer(): int
    {
        Counit::create(function (): void {
            usleep(100000);
            self::assertTrue(true);
        });

        return 1;
    }

    /**
     * @depends testAssertingProducer
     */
    public function testConsumerOfAsserting(int $value): void
    {
        self::assertSame(1, $value);
    }

    /**
     * Its only assertion is made by a coroutine counit did not start, while the test's own
     * coroutine waits: no tally shows it, so the window must be left alone.
     */
    public function testRawCoroutineProducer(): int
    {
        Counit::create(function (): void {
            $body = function (): void {
                \usleep(100000);
                self::assertTrue(true);
            };
            if (Helper::isCoroutineFriendly()) {
                \Swoole\Coroutine::create($body);
            } else {
                $body();
            }
            usleep(300000);
        });

        return 1;
    }

    /**
     * @depends testRawCoroutineProducer
     */
    public function testConsumerOfRawCoroutine(int $value): void
    {
        self::assertSame(1, $value);
    }
}
