<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\Joined;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\OtherSubject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Regression guard for aggregate code coverage: a joined test (an exception expectation) with a
 * coverage target. Its coverage window stays open while it waits, FirstTest's coroutine runs
 * Subject::afterYield() inside it, and PHPUnit used to filter those lines with THIS test's
 * target, which dropped them from the report: 11.11% (1/9) where plain PHPUnit reports
 * 44.44% (4/9). Run by the compatibility workflow (the directory, with --coverage-filter
 * pointed at ../src).
 *
 * @internal
 */
#[CoversClass(OtherSubject::class)]
class JoinedTest extends TestCase
{
    public function testJoinedWithACoverageTarget(): void
    {
        $this->expectException(\RuntimeException::class);
        self::assertSame(4, OtherSubject::twice(2));
        sleep(2);

        throw new \RuntimeException('expected');
    }
}
