<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\OutsideTarget;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\OtherSubject;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Regression guard for aggregate code coverage: code a test runs after its first yield that is
 * not part of its coverage target. PHPUnit drops such lines; the lines collected at the end of
 * the run used to be reported unfiltered: 44.44% (4/9) where plain PHPUnit reports
 * 11.11% (1/9). Run by the compatibility workflow (with --coverage-filter pointed at ../src).
 *
 * @internal
 */
#[CoversClass(OtherSubject::class)]
class TargetTest extends TestCase
{
    public function testRunsCodeOutsideItsTargetAfterYield(): void
    {
        self::assertSame(4, OtherSubject::twice(2));
        sleep(1);
        self::assertSame(15, Subject::afterYield(1));
    }
}
