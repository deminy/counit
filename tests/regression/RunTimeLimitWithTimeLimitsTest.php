<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\Large;

/**
 * --timeout together with --enforce-time-limit (PHPUnit 13.4+): the first test passes inside
 * php-invoker's alarm window, the second hangs within its 60-second large-test limit, so only
 * the run's own alarm can abort it. Busy-waits, so no coroutine hook can be what ends it.
 *
 * @internal
 * @coversNothing
 */
#[Large]
class RunTimeLimitWithTimeLimitsTest extends TestCase
{
    public function testQuick(): void
    {
        self::assertTrue(true);
    }

    public function testHangs(): void
    {
        $end = hrtime(true) + 9_000_000_000;
        while (hrtime(true) < $end) {
            // Busy-waits.
        }
        fwrite(STDERR, 'the hang was not aborted' . PHP_EOL);
        self::assertTrue(true);
    }
}
