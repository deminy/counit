<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * Regression guard for the "This test did not perform any assertions" verdict of a
 * manual-approach test that requests no assertion credit: PHPUnit reaches it at the test's first
 * yield, and exempts a test that is skipped, goes incomplete, errors or fails -- which these
 * tests only do afterwards. The surplus verdicts are withdrawn at the end of the run (see
 * SurplusRiskyVerdicts); the one test that really performs no assertions stays risky. Run by the
 * compatibility workflow with mode-identical assertions.
 *
 * @internal
 * @coversNothing
 */
class SurplusRiskyVerdictManualTest extends TestCase
{
    public function testSkipsAfterYield(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            self::markTestSkipped('deliberate skip after the yield');
        });
    }

    public function testIncompleteAfterYield(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            self::markTestIncomplete('deliberate incomplete after the yield');
        });
    }

    public function testErrorsAfterYield(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);

            throw new \RuntimeException('deliberate error after the yield');
        });
    }

    /**
     * Not risky on any release: PHPUnit 12.5.43 / 13.4.6 and later exempt a failed test, earlier
     * releases count the failing assertion as one performed.
     */
    public function testFailsAfterYield(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            self::fail('deliberate failure after the yield');
        });
    }

    public function testPerformsNoAssertions(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
        });
    }
}
