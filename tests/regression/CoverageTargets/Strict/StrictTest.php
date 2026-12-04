<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\Strict;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\OtherSubject;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Regression guard for the risky check of --strict-coverage, "This test executed code that is
 * not listed as code to be covered or used". Two of the three tests below run code outside
 * their target, one before its first yield and one after it; the joined one does not, but
 * OtherTest's coroutine runs ITS target while the joined test waits. PHPUnit flags the first
 * two. counit used to flag the joined test for OtherTest's code and to miss the code run after
 * a yield (the summary line was the same by coincidence). Run by the compatibility workflow
 * (the directory, with --coverage-filter pointed at ../src).
 *
 * @internal
 */
#[CoversClass(OtherSubject::class)]
class StrictTest extends TestCase
{
    public function testJoinedWhileAnotherTestRunsItsOwnCode(): void
    {
        $this->expectException(\RuntimeException::class);
        self::assertSame(4, OtherSubject::twice(2));
        usleep(1500000);

        throw new \RuntimeException('expected');
    }

    public function testUnlistedCodeAfterYield(): void
    {
        self::assertSame(4, OtherSubject::twice(2));
        usleep(500000);
        self::assertSame(15, Subject::afterYield(1));
    }

    public function testUnlistedCodeBeforeYield(): void
    {
        self::assertSame(4, Subject::beforeYield(1));
        usleep(500000);
    }
}
