<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\LoopWatch;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';

/**
 * Regression guard for the assertion-count risky check in a run that attributes code coverage
 * per test. To tell whether a coroutine may have resumed where it cannot be observed, counit
 * defers a callback to the event loop (Attribution::mayHaveRunBesides()), and Swoole runs it
 * in a coroutine of its own. That coroutine must not pass for one a test started (see
 * Attribution::watchForeignCoroutines()): the test that holds the assertion counter when it
 * is noticed -- here a test whose setUp() waits where counit cannot observe it, as it does on
 * hooked network or database IO -- would be remembered as unattributed, and its "did not
 * perform any assertions" verdict lost.
 *
 * Blocking mode and counit, with and without code coverage and --strict-coverage:
 * `Tests: 3, Assertions: 3, Risky: 1.` and 5 of 9 lines; the risky test is
 * testPerformsNoAssertions. Without the announcement, with coverage under Swoole:
 * `OK (3 tests, 3 assertions)`.
 *
 * @internal
 */
#[CoversClass(Subject::class)]
class LoopWatchTest extends TestCase
{
    protected function setUp(): void
    {
        \usleep(100000);
    }

    public function testIsInFlightMeanwhile(): void
    {
        self::assertSame(4, Subject::beforeYield(1));
        usleep(800000);
        self::assertSame(15, Subject::afterYield(1));
    }

    public function testPerformsNoAssertions(): void
    {
        $sum = Subject::beforeYield(1);
        usleep(100000);
        $sum += Subject::afterYield(1);
    }

    public function testAsserts(): void
    {
        usleep(100000);
        self::assertSame(15, Subject::afterYield(1));
    }
}
