<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\NoMetadata;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\OtherSubject;
use Deminy\Counit\Tests\CoverageTargets\Subject;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Pins a documented residual of aggregate code coverage: a run in which no test declares
 * coverage metadata. counit then does not attribute lines per test (see Coverage), so the tests
 * below, which are skipped or go incomplete after their first yield, still contribute the lines
 * they ran: 66.67% (6/9) where plain PHPUnit reports 11.11% (1/9), the passing test's line.
 * With one test that has a coverage attribute anywhere in the suite (or --strict-coverage) the
 * lines are attributed and the report is PHPUnit's. This class deliberately declares no
 * coverage target: the annotation below is for php-cs-fixer only, PHPUnit reads attributes.
 * Run by the compatibility workflow (with --coverage-filter pointed at ../src).
 *
 * @internal
 * @coversNothing
 */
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
