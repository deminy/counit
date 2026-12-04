<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression fixture for the Open Test Reporting log (`--log-otr`) of a run in which a test
 * triggers a diagnostic after its first yield while ANOTHER test is being joined.
 *
 * PHPUnit's logger holds one open entry. The deprecation of the test in flight arrives while the
 * joined test's entry is the open one: the logger ends that entry on the spot, opens a second
 * entry for the test in flight, and -- when the joined test then fails -- a second entry for the
 * joined test as well. OtrXmlCorrector folds each second entry back into the test's own one, so
 * the log has one entry per test, with the deprecation and the failure where a blocking run has
 * them. Deliberately failing (one test), so it lives outside the regular test suites and is
 * exercised by the compatibility workflow.
 *
 * @internal
 * @coversNothing
 */
class OtrJoinedDiagnosticTest extends TestCase
{
    public function testInFlight(): void
    {
        usleep(300000);
        trigger_error('deprecation while a passing test is joined', E_USER_DEPRECATED);
        self::assertTrue(true);
    }

    public function testJoinedPasses(): void
    {
        $this->expectException(\RuntimeException::class);
        self::assertTrue(true);
        usleep(600000);

        throw new \RuntimeException('expected');
    }

    public function testInFlightAgain(): void
    {
        usleep(300000);
        trigger_error('deprecation while a failing test is joined', E_USER_DEPRECATED);
        self::assertTrue(true);
    }

    public function testJoinedFails(): void
    {
        $this->expectException(\LogicException::class);
        self::assertTrue(true);
        usleep(600000);
        self::fail('deliberate failure of a joined test');
    }
}
