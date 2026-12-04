<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\SetUpIo;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Regression guard, a variant of Stale\ATest for the coroutine PHPUnit itself runs on: setUp()
 * waits where counit cannot observe it (a database connection in real suites) and then runs
 * the test's target, at a moment when ATest was the last test counit saw running. PHPUnit
 * reports 3/9. Before the lines were attributed per test counit reported 2/9 (the lines of
 * ATest ran in this test's window); filed under ATest they were 1/9; with --strict-coverage a
 * test was reported risky either way. Run by the compatibility workflow.
 *
 * @internal
 */
#[CoversClass(Subject::class)]
class BTest extends TestCase
{
    private int $fixture = 0;

    protected function setUp(): void
    {
        \usleep(1000000);
        $this->fixture = Subject::beforeYield(1);
    }

    public function testUsesWhatSetUpComputedAfterItsWait(): void
    {
        self::assertSame(4, $this->fixture);
    }
}
