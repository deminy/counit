<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use Deminy\Counit\Helper;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

/**
 * Manual-approach counterpart of UselessTestJoinedTest (the producers join through
 * Counit::createAndJoin()). Regression guard for the assertion-count risky checks of a JOINED test (here: producers of
 * #[Depends]) while other tests assert: one through yields counit observes, one through yields
 * it cannot observe. PHPUnit decides both checks from what the static assertion counter gained
 * during the test's window, and while its coroutine waits for the joined body, the tests in
 * flight assert into that window.
 *
 * Blocking mode and counit: `Tests: 12, Assertions: 16, Risky: 2.`, exit code 0 (1 with
 * --fail-on-risky). The risky tests are testUselessProducer ("did not perform any assertions",
 * under Swoole reported at the end of the run: see UselessTests) and
 * testDeclaresNoneProducerThatAsserts. testDeclaresNoneProducer is not reported: PHPUnit's
 * verdict for the other tests' assertions is withdrawn (see SurplusRiskyVerdicts). Every
 * dependent runs: PHPUnit 12 and 13 do not skip the dependent of a risky producer.
 *
 * testRawCoroutineProducer used to be reported as a third risky test under Swoole
 * (`Risky: 3`): its only assertion is made by a coroutine counit did not start, while the
 * test's own coroutine waits, so its tally was zero and passed for proof. See
 * Attribution::watchForeignCoroutines().
 *
 * Known difference: the message of testDeclaresNoneProducerThatAsserts counts the window
 * ("performed 3 assertions" where blocking mode says 1).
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

    public function testAssertsUnobservedDuringJoins(): void
    {
        Counit::create(function (): void {
            \usleep(200000);
            self::assertTrue(true);
            \usleep(300000);
            self::assertTrue(true);
            \usleep(300000);
            self::assertTrue(true);
            \usleep(300000);
            self::assertTrue(true);
        }, 1);
    }

    #[DoesNotPerformAssertions]
    public function testDeclaresNoneProducer(): int
    {
        Counit::createAndJoin(function (): void {
            usleep(300000);
        });

        return 1;
    }

    #[Depends('testDeclaresNoneProducer')]
    public function testConsumer(int $value): void
    {
        self::assertSame(1, $value);
    }

    public function testUselessProducer(): int
    {
        Counit::createAndJoin(function (): void {
            usleep(300000);
        });

        return 1;
    }

    #[Depends('testUselessProducer')]
    public function testConsumerOfUseless(int $value): void
    {
        self::assertSame(1, $value);
    }

    #[DoesNotPerformAssertions]
    public function testDeclaresNoneProducerThatAsserts(): int
    {
        Counit::createAndJoin(function (): void {
            usleep(300000);
            self::assertTrue(true);
        });

        return 1;
    }

    #[Depends('testDeclaresNoneProducerThatAsserts')]
    public function testConsumerOfLiar(int $value): void
    {
        self::assertSame(1, $value);
    }

    public function testAssertingProducer(): int
    {
        Counit::createAndJoin(function (): void {
            usleep(100000);
            self::assertTrue(true);
        });

        return 1;
    }

    #[Depends('testAssertingProducer')]
    public function testConsumerOfAsserting(int $value): void
    {
        self::assertSame(1, $value);
    }

    public function testRawCoroutineProducer(): int
    {
        Counit::createAndJoin(function (): void {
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

    #[Depends('testRawCoroutineProducer')]
    public function testConsumerOfRawCoroutine(int $value): void
    {
        self::assertSame(1, $value);
    }
}
