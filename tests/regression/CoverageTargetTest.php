<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for the risky check "This test does not define a code coverage target but is
 * expected to do so" (requireCoverageMetadata; run with
 * tests/regression/support/require-coverage-metadata.xml). PHPUnit exempts a test that fails,
 * errors, skips, goes incomplete or performs no assertions; under counit the check runs at the
 * test's first yield, when the test still looks passed, so every test here used to be flagged
 * (Risky: 7, and two messages for the test without assertions). The surplus verdicts are
 * withdrawn at the end of the run (see SurplusRiskyVerdicts): only the two passing tests keep
 * the verdict. This class deliberately declares no coverage target: the annotation below is
 * for php-cs-fixer only, PHPUnit reads attributes. Run by the compatibility workflow with
 * mode-identical assertions.
 *
 * @internal
 * @coversNothing
 */
class CoverageTargetTest extends TestCase
{
    public function testPassesWithoutYield(): void
    {
        self::assertTrue(true);
    }

    public function testPassesAfterYield(): void
    {
        sleep(1);
        self::assertTrue(true);
    }

    public function testFailsAfterYield(): void
    {
        self::assertTrue(true);
        sleep(1);
        self::fail('deliberate failure after the yield');
    }

    public function testErrorsAfterYield(): void
    {
        self::assertTrue(true);
        sleep(1);

        throw new \RuntimeException('deliberate error after the yield');
    }

    public function testSkipsAfterYield(): void
    {
        sleep(1);
        self::markTestSkipped('deliberate skip after the yield');
    }

    public function testIncompleteAfterYield(): void
    {
        sleep(1);
        self::markTestIncomplete('deliberate incomplete after the yield');
    }

    public function testPerformsNoAssertionsAfterYield(): void
    {
        sleep(1);
    }
}
