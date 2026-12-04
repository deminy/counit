<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\Unobserved;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * In flight next to UnobservedTest, with Subject as its coverage target. See there.
 *
 * @internal
 */
#[CoversClass(Subject::class)]
class SubjectTest extends TestCase
{
    public function testCoversSubjectAfterAnUnobservedYield(): void
    {
        // Longer than UnobservedTest's: still in flight when that test runs its last lines.
        \usleep(600000);
        self::assertSame(4, Subject::beforeYield(1));
    }
}
