<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\Waiting;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Waits where counit cannot observe it (as a test does on hooked network or database IO)
 * while BTest starts, and runs only its own target. See BTest.
 *
 * @internal
 */
#[CoversClass(Subject::class)]
class ATest extends TestCase
{
    public function testWaitsUnobserved(): void
    {
        self::assertSame(4, Subject::beforeYield(1));
        \usleep(600000);
        self::assertSame(15, Subject::afterYield(1));
    }
}
