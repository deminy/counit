<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\CoroutineGroup;
use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;

/**
 * Regression guard for the assertions the members of a CoroutineGroup make. A member runs in
 * a coroutine of its own; what it asserted after the group's creator had yielded used to be
 * attributed to nobody under Swoole: the test's number in the JUnit report was too low
 * (assertions="0"), a test that declares it performs no assertions was not reported for them,
 * and a test whose group asserts nothing was not reported either (`Risky: 0`). The members
 * claim the assertion counter for the test now; see Attribution::memberStarted().
 *
 * Blocking mode and counit: `Tests: 5, Assertions: 10, Risky: 2.`, exit code 0. The risky tests are
 * testGroupWithoutAssertions ("did not perform any assertions") and testDeclaresNoneButGroupAsserts
 * ("performed 2 assertions"); under Swoole both are reported at the end of the run.
 *
 * @internal
 * @coversNothing
 */
class CoroutineGroupAssertionsTest extends TestCase
{
    public function testAssertsMeanwhile(): void
    {
        usleep(50000);
        self::assertTrue(true);
        usleep(100000);
        self::assertTrue(true);
        usleep(100000);
        self::assertTrue(true);
    }

    public function testGroupAsserts(): void
    {
        CoroutineGroup::run(function (): void {
            usleep(100000);
            self::assertTrue(true);
        }, function (): void {
            usleep(150000);
            self::assertTrue(true);
        });
    }

    public function testGroupWithoutAssertions(): void
    {
        CoroutineGroup::run(function (): void {
            usleep(100000);
        }, function (): void {
            usleep(150000);
        });
    }

    #[DoesNotPerformAssertions]
    public function testDeclaresNoneButGroupAsserts(): void
    {
        CoroutineGroup::run(function (): void {
            usleep(100000);
            self::assertTrue(true);
        }, function (): void {
            usleep(150000);
            self::assertTrue(true);
        });
    }

    public function testAssertsAroundGroup(): void
    {
        self::assertTrue(true);
        usleep(50000);
        CoroutineGroup::runWithTimeout(5.0, function (): void {
            usleep(100000);
            self::assertTrue(true);
        });
        self::assertTrue(true);
    }
}
