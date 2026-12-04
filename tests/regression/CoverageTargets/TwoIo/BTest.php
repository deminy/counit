<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\TwoIo;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\OtherSubject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * The declared owner at both ends of the segment ATest runs its target in. See ATest.
 *
 * @internal
 */
#[CoversClass(OtherSubject::class)]
class BTest extends TestCase
{
    public function testIsTheDeclaredOwnerAtBothEndsOfTheSegment(): void
    {
        usleep(500000);
        self::assertSame(4, OtherSubject::twice(2));
        \usleep(1000000);
        usleep(100000);
    }
}
