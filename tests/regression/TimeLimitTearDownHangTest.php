<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Companion to TimeLimitAutomaticTest: a test fails, then its tearDown() hangs. The
 * --enforce-time-limit alarm must still abort the hang -- with and without Swoole, on every
 * Swoole series. Busy-waits, so no coroutine hook can be what ends it.
 *
 * @internal
 * @coversNothing
 */
class TimeLimitTearDownHangTest extends TestCase
{
    protected function tearDown(): void
    {
        $end = microtime(true) + 5;
        while (microtime(true) < $end) {
            // Busy-waits.
        }
        fwrite(STDERR, 'the tearDown() hang was not aborted' . PHP_EOL);
    }

    public function testFails(): void
    {
        self::fail('failed before tearDown()');
    }
}
