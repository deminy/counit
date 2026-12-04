<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\HelperCreate;

use Deminy\Counit\Counit;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/Spawner.php';

/**
 * Regression guard for a coroutine that is not started by the test method itself: a helper
 * object, a static closure or a callable of another object calls Counit::create() or
 * Counit::createAndJoin() for the test. The coroutine had no owner then: what it asserted was
 * missing from the test's number in the JUnit report (assertions="1" where blocking mode says
 * 2), and in a run that attributes code coverage per test the lines it ran after its first
 * yield were missing from the report (3 of 9 lines where blocking mode reports 6). The owner
 * is the test found on the call stack now; see Counit::create().
 *
 * Blocking mode and counit, with ZOtherTest and HelperCreateNestedTest:
 * `OK (6 tests, 13 assertions)`, 6 of 9 lines, assertions="2" for every test of this class.
 *
 * @internal
 */
#[CoversClass(Subject::class)]
class HelperCreateTest extends TestCase
{
    public function testHelperObjectCreates(): void
    {
        self::assertSame(4, Subject::beforeYield(1));
        (new Spawner())->spawn();
    }

    public function testStaticClosureCreates(): void
    {
        self::assertSame(4, Subject::beforeYield(1));
        (static function (): void {
            Counit::create(static function (): void {
                usleep(200000);
                Assert::assertSame(15, Subject::afterYield(1));
            });
        })();
    }

    public function testCallableOfAnotherObjectCreates(): void
    {
        self::assertSame(4, Subject::beforeYield(1));
        $spawn = (new Spawner())->spawn(...);
        $spawn();
    }

    public function testHelperObjectJoins(): void
    {
        self::assertSame(15, (new Spawner())->spawnAndJoin());
    }
}
