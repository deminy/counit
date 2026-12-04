<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\LateSkip;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\OtherSubject;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Regression guard for aggregate code coverage: tests that are skipped or go incomplete after
 * their first yield. PHPUnit does not report the coverage of such a test; at the first yield
 * the tests looked passed, and what they had run by then used to be reported: 44.44% (4/9)
 * where plain PHPUnit reports 11.11% (1/9), the passing test's line. Run by the compatibility
 * workflow (with --coverage-filter pointed at ../src). The targets are what makes counit
 * attribute lines per test; see Coverage.
 *
 * @internal
 */
#[CoversClass(Subject::class)]
#[CoversClass(OtherSubject::class)]
class LateSkipTest extends TestCase
{
    public function testSkipsAfterYield(): void
    {
        self::assertSame(4, Subject::beforeYield(1));
        sleep(1);
        self::markTestSkipped('deliberate skip after the yield');
    }

    public function testIncompleteAfterYield(): void
    {
        self::assertSame(4, Subject::beforeYield(1));
        sleep(1);
        self::assertSame(15, Subject::afterYield(1));
        self::markTestIncomplete('deliberate incomplete after the yield');
    }

    public function testPassesAfterYield(): void
    {
        sleep(1);
        self::assertSame(4, OtherSubject::twice(2));
    }
}
