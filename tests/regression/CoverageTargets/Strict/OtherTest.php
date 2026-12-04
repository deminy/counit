<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\Strict;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Runs its own coverage target, Subject, one second into the run: while the joined test of
 * StrictTest (whose target is OtherSubject) waits. Never risky. See StrictTest.
 *
 * @internal
 */
#[CoversClass(Subject::class)]
class OtherTest extends TestCase
{
    public function testOtherListedCodeAfterYield(): void
    {
        sleep(1);
        self::assertSame(15, Subject::afterYield(1));
    }
}
