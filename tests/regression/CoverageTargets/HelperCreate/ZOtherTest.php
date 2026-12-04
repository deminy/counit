<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\HelperCreate;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\OtherSubject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * In flight, with a coverage target of its own, while the coroutines of HelperCreateTest run:
 * their lines must not be filtered with this test's target.
 *
 * @internal
 */
#[CoversClass(OtherSubject::class)]
class ZOtherTest extends TestCase
{
    public function testOtherTargetMeanwhile(): void
    {
        self::assertSame(4, OtherSubject::twice(2));
        usleep(500000);
        self::assertSame(4, OtherSubject::twice(2));
    }
}
