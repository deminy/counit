<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\SetUpIo;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\OtherSubject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Is seen running while BTest's setUp() waits, and then waits where counit cannot observe it.
 * See BTest.
 *
 * @internal
 */
#[CoversClass(OtherSubject::class)]
class ATest extends TestCase
{
    public function testHoldsTheLabelWhileTheNextTestSetsUp(): void
    {
        usleep(500000);
        self::assertSame(4, OtherSubject::twice(2));
        \usleep(2000000);
    }
}
