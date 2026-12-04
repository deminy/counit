<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\TwoIo;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Regression guard, a variant of Stale\ATest: this test runs its target between two yields
 * counit cannot observe, so it is not even the coroutine running when the segment ends -- BTest
 * is the declared owner at both ends of it. PHPUnit reports 3/9; filed under BTest it was 1/9,
 * and with --strict-coverage BTest was reported risky. Run by the compatibility workflow.
 *
 * @internal
 */
#[CoversClass(Subject::class)]
class ATest extends TestCase
{
    public function testRunsItsTargetBetweenTwoUnobservedYields(): void
    {
        \usleep(1000000);
        self::assertSame(4, Subject::beforeYield(1));
        \usleep(2000000);
    }
}
