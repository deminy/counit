<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\LateFailure;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\Subject;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Regression guard for aggregate code coverage under requireCoverageMetadata (run with
 * ../require-coverage-metadata.xml): a test without a coverage target that fails after its
 * first yield. PHPUnit exempts a failed test from the risky check and keeps its coverage; at
 * the first yield the test looked passed, was considered risky, and its coverage used to be
 * dropped: 0.00% (0/9) where plain PHPUnit reports 55.56% (5/9). The passing test is risky in
 * both modes and contributes nothing. This class deliberately declares no coverage target: the
 * annotation below is for php-cs-fixer only, PHPUnit reads attributes.
 *
 * @internal
 * @coversNothing
 */
class LateFailureTest extends TestCase
{
    public function testFailsAfterYield(): void
    {
        self::assertSame(4, Subject::beforeYield(1));
        sleep(1);
        self::assertSame(15, Subject::afterYield(1));
        self::fail('deliberate failure after the yield');
    }

    public function testPassesAfterYield(): void
    {
        sleep(1);
        self::assertSame(15, Subject::afterYield(1));
    }
}
