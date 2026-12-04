<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;

/**
 * Regression guard for the two assertion-count risky checks when assertions of one test run
 * while another test waits: no test of this class is risky, in either mode
 * (`OK (9 tests, 7 assertions)`, exit code 0 with `--fail-on-risky`).
 *
 * Under Swoole three false verdicts used to be reported:
 *
 * - testDeclaresNoneAndWaits: "is not expected to perform assertions but performed 1
 *   assertion", at the end of the run. The test waits at a yield counit cannot observe while it
 *   holds the assertion counter, and testAssertsBetweenUnobservableYields asserts meanwhile.
 *   (Reported only when these two tests run on their own, which the workflow step also does:
 *   in the whole class a later test made the charged test unprovable, and so silent.)
 * - testAssertsInSetUpOnly: "did not perform any assertions", at the end of the run. Its
 *   setUp() asserts after a wait counit cannot observe, during which another test resumed.
 * - testDeclaresNoneAfterSetUpWait and testDeclaresNoneProducer: "is not expected to perform
 *   assertions but performed 1 assertion", from PHPUnit itself. PHPUnit's coroutine waits
 *   inside their counting windows (in setUp(); on the joined producer) while another test
 *   asserts.
 *
 * See Attribution::dropStaleClaim(), UselessTests and SurplusRiskyVerdicts.
 *
 * @internal
 * @coversNothing
 */
class UselessTestForeignTest extends TestCase
{
    protected function setUp(): void
    {
        if ($this->name() === 'testAssertsInSetUpOnly') {
            // Fully qualified: not observable, like a wait on network or database IO.
            \usleep(300000);
            self::assertTrue(true);
        }

        if ($this->name() === 'testDeclaresNoneAfterSetUpWait') {
            usleep(300000);
        }
    }

    public function testAssertsBetweenUnobservableYields(): void
    {
        \usleep(100000);
        self::assertTrue(true);
        \usleep(400000);
    }

    #[DoesNotPerformAssertions]
    public function testDeclaresNoneAndWaits(): void
    {
        usleep(50000);
        \usleep(300000);
    }

    public function testResumesDuringSetUpWait(): void
    {
        usleep(100000);
        self::assertTrue(true);
    }

    public function testAssertsInSetUpOnly(): void
    {
        $this->name();
    }

    public function testAssertsDuringObservedSetUpWait(): void
    {
        usleep(100000);
        self::assertTrue(true);
    }

    #[DoesNotPerformAssertions]
    public function testDeclaresNoneAfterSetUpWait(): void
    {
        $this->name();
    }

    public function testAssertsDuringJoin(): void
    {
        usleep(100000);
        self::assertTrue(true);
    }

    #[DoesNotPerformAssertions]
    public function testDeclaresNoneProducer(): int
    {
        usleep(300000);

        return 1;
    }

    #[Depends('testDeclaresNoneProducer')]
    public function testConsumer(int $value): void
    {
        self::assertSame(1, $value);
        self::assertTrue(true);
    }
}
