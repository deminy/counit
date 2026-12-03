<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Retry;

require_once __DIR__ . '/support/CoverageSubject.php';

/**
 * Regression guard for the #[Retry] attribute (PHPUnit 13.3+): a test that fails only after a
 * yield was reported as passed at that yield, so PHPUnit never retried it and the failure was
 * replayed at the end of the run. A retried test is joined (see VerdictSequencing), and the tests
 * still in flight are drained before its first attempt: PHPUnit discards the events of an attempt
 * it retries, and with them whatever another test asserted or triggered meanwhile --
 * testInFlight() is here to prove that neither its assertions nor its deprecation are lost, nor
 * the lines it covers (no coverage window is open while the retried test waits, so counit opens
 * one). One test fails on purpose: it never passes. Run by the compatibility workflow, which
 * asserts the same output with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class RetryAttributeTest extends TestCase
{
    /**
     * @var array<string, int>
     */
    private static array $attempts = [];

    public function testInFlight(): void
    {
        sleep(1);

        // Lands in the window of the retried test's first, failed attempt unless that test waits.
        trigger_error('deprecation of a test in flight', E_USER_DEPRECATED);

        self::assertTrue(true);
        // ... and so do the lines it executes, as far as the coverage report is concerned.
        self::assertSame(15, CoverageSubject::afterYield(1));
    }

    #[Retry(3)]
    public function testPassesOnThirdAttempt(): void
    {
        $attempt = self::countAttempt(__FUNCTION__);
        if ($attempt < 3) {
            // More assertions than the passing attempt performs: a retried attempt's count must
            // not leak into the total.
            self::assertTrue(true);
            self::assertTrue(true);
        }
        sleep(2);
        self::assertSame(3, $attempt, 'fails after its yield until the third attempt');
    }

    #[Retry(2)]
    public function testNeverPasses(): void
    {
        self::countAttempt(__FUNCTION__);
        sleep(1);
        self::fail('fails after its yield on every attempt');
    }

    #[Retry(2)]
    public function testPassesOnSecondAttemptWithoutYield(): void
    {
        self::assertSame(2, self::countAttempt(__FUNCTION__));
    }

    #[DataProvider('keys')]
    #[Retry(2)]
    public function testWithDataSet(string $key): void
    {
        $attempt = self::countAttempt($key);
        sleep(1);
        self::assertSame(2, $attempt);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function keys(): array
    {
        return ['first' => ['first'], 'second' => ['second']];
    }

    public function testAttempts(): void
    {
        sleep(1);
        self::assertSame(
            ['testPassesOnThirdAttempt' => 3, 'testNeverPasses' => 2, 'testPassesOnSecondAttemptWithoutYield' => 2, 'first' => 2, 'second' => 2],
            self::$attempts
        );
    }

    private static function countAttempt(string $key): int
    {
        return self::$attempts[$key] = (self::$attempts[$key] ?? 0) + 1;
    }
}
