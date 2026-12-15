<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Companion to TimeLimitAutomaticTest: a test fails, then its tearDown() hangs. PHPUnit has
 * already reported the failure when tearDown() starts, and the --enforce-time-limit alarm must
 * still abort the hang -- with and without Swoole, on every Swoole series. Busy-waits, so no
 * coroutine hook can be what ends it.
 *
 * @internal
 * @coversNothing
 */
class TimeLimitTearDownHangTest extends TestCase
{
    protected function tearDown(): void
    {
        $end = hrtime(true) + 5_000_000_000;
        while (hrtime(true) < $end) {
            // Busy-waits.
        }
        fwrite(STDERR, 'the tearDown() hang was not aborted' . PHP_EOL);
    }

    public function testFails(): void
    {
        self::fail('failed before tearDown()');
    }
}
