<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\Joined;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\Subject;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Runs Subject::afterYield() after a yield, while the joined test of JoinedTest (which names
 * another class as its coverage target) is the test PHPUnit collects coverage for. See there.
 *
 * @internal
 * @coversNothing
 */
class FirstTest extends TestCase
{
    public function testCoversAfterYield(): void
    {
        sleep(1);
        self::assertSame(15, Subject::afterYield(1));
    }
}
