<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\Nothing;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversNothing;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Regression guard for aggregate code coverage: a test that covers nothing. PHPUnit collects no
 * coverage for it; what it ran after its first yield used to be reported all the same:
 * 33.33% (3/9) where plain PHPUnit reports 0.00% (0/9). Run by the compatibility workflow
 * (with --coverage-filter pointed at ../src).
 *
 * @internal
 */
#[CoversNothing]
class NothingTest extends TestCase
{
    public function testCoversNothing(): void
    {
        self::assertSame(4, Subject::beforeYield(1));
        sleep(1);
        self::assertSame(15, Subject::afterYield(1));
    }
}
