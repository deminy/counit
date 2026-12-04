<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\Stale;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Regression guard for code coverage after a yield counit cannot observe (a fully-qualified
 * \usleep() here; hooked network or database IO in real suites). This test runs its target,
 * Subject, right after such a yield -- at a moment when BTest, whose target is OtherSubject, was
 * the last test counit saw running and is waiting at such a yield itself. Lines filed under
 * the test seen last were filtered with BTest's targets: 1/9 instead of PHPUnit's 4/9, and
 * with --strict-coverage BTest was reported risky for code this test ran. Run by the
 * compatibility workflow (the directory, with --coverage-filter pointed at ../src).
 *
 * @internal
 */
#[CoversClass(Subject::class)]
class ATest extends TestCase
{
    public function testRunsItsTargetAfterAnUnobservedYield(): void
    {
        \usleep(2000000);
        self::assertSame(15, Subject::afterYield(1));
    }
}
