<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\HelperCreateOtherTest;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/ABystanderTest.php';

/**
 * Regression guard for the owner of a coroutine that a helper object starts (see
 * HelperCreate): it is the test found on the call stack only when that test is the one whose
 * code is running. Here the nearest test object on the stack is another test's -- a closure
 * ABystanderTest created in its setUp() and left in a static property, as a shared fixture or
 * a listener that is never removed does. Taken for the owner, ABystanderTest got this test's
 * assertion (assertions="3" in the JUnit report where blocking mode says 2) and, with
 * --strict-coverage, a risky verdict for lines of Subject it never ran. The coroutine has no
 * owner instead: this test's number is 1 where blocking mode says 2, a documented residual.
 *
 * Blocking mode and counit: `OK (2 tests, 4 assertions)`, no risky test, assertions="2" for
 * ABystanderTest::testInFlightMeanwhile.
 *
 * @internal
 */
#[CoversClass(Subject::class)]
class ClosureOfAnotherTest extends TestCase
{
    public function testCallsAClosureOfAnotherTest(): void
    {
        self::assertSame(4, Subject::beforeYield(1));
        (ABystanderTest::$spawn)();
        usleep(10000);
    }
}
