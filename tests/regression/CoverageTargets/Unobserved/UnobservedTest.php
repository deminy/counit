<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\Unobserved;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\OtherSubject;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Pins the residual of code coverage under counit: a yield counit cannot observe. The
 * fully-qualified \usleep() calls below stand for hooked network or database IO; the lines a
 * test runs after such a yield have no owner, and are filtered with the coverage targets of
 * every test in flight then instead of the test's own. Alone, this test is reported as by
 * PHPUnit, 11.11% (1/9); while SubjectTest, whose target is Subject, is still in flight, its
 * Subject::afterYield() lines are kept: 66.66% (6/9) where PHPUnit reports 33.33% (3/9). Never
 * fewer lines than PHPUnit.
 * Run by the compatibility workflow (with --coverage-filter pointed at ../src).
 *
 * @internal
 */
#[CoversClass(OtherSubject::class)]
class UnobservedTest extends TestCase
{
    public function testRunsCodeOutsideItsTargetAfterAnUnobservedYield(): void
    {
        self::assertSame(4, OtherSubject::twice(2));
        \usleep(300000);
        self::assertSame(15, Subject::afterYield(1));
    }
}
