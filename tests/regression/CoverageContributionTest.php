<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

require_once __DIR__ . '/support/CoverageSubject.php';

/**
 * Regression guard for --require-coverage-contribution (PHPUnit 13.2 and later), which flags a
 * test as risky when the coverage window around it collected no executed line. Under counit the
 * window closes at the body's first yield, so testContributesAfterYield() used to be flagged
 * (Risky: 2, and a failed --fail-on-risky run) although it covers code; counit now joins every
 * test while the option is active and coverage is collected (see CoverageContribution). Only
 * testDoesNotContribute() is risky, with and without Swoole. Run by the compatibility workflow
 * with --coverage-filter pointed at the support/ directory.
 *
 * @internal
 * @coversNothing
 */
class CoverageContributionTest extends TestCase
{
    public function testContributesAfterYield(): void
    {
        sleep(1);
        self::assertSame(15, CoverageSubject::afterYield(1));
    }

    public function testContributesBeforeYield(): void
    {
        self::assertSame(4, CoverageSubject::beforeYield(1));
        sleep(1);
    }

    public function testDoesNotContribute(): void
    {
        sleep(1);
        self::assertTrue(true);
    }
}
