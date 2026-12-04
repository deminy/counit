<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\HelperCreateOtherTest;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\OtherSubject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/OtherSubject.php';
require_once __DIR__ . '/Starter.php';

/**
 * The innocent test of ClosureOfAnotherTest: its setUp() leaves a closure of this test object
 * in a static property, and it is still in flight when the other test calls the closure. What
 * that call starts must not be counted for this test.
 *
 * @internal
 */
#[CoversClass(OtherSubject::class)]
class ABystanderTest extends TestCase
{
    public static \Closure $spawn;

    protected function setUp(): void
    {
        self::$spawn = function (): void {
            (new Starter())->start();
        };
    }

    public function testInFlightMeanwhile(): void
    {
        self::assertSame(4, OtherSubject::twice(2));
        usleep(600000);
        self::assertSame(4, OtherSubject::twice(2));
    }
}
