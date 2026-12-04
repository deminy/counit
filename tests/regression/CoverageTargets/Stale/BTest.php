<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\Stale;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\OtherSubject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Is seen running (its first sleep is observed), runs its own target and then waits where
 * counit cannot observe it, while ATest resumes. See ATest.
 *
 * @internal
 */
#[CoversClass(OtherSubject::class)]
class BTest extends TestCase
{
    public function testHoldsTheLabelAcrossAnUnobservedYield(): void
    {
        sleep(1);
        self::assertSame(4, OtherSubject::twice(2));
        \usleep(2000000);
        self::assertTrue(true);
    }
}
