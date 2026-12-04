<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * Manual-approach counterpart of UselessTestBackedUpTest: regression guard for the assertion-count risky checks of a test PHPUnit backs global state up
 * for. Before such a test takes its snapshot, counit waits for the tests in flight to finish
 * (see GlobalState), and what they assert meanwhile lands in the counting window PHPUnit has
 * opened for the test already. Under Swoole that used to
 *
 *  - report testBackedUpDeclaresNone as risky ('annotated with "@doesNotPerformAssertions" but
 *    performed 2 assertions'), and
 *  - not report testBackedUpUseless ("did not perform any assertions") at all:
 *    `Tests: 4, Assertions: 4, Risky: 1.`, with the wrong test.
 *
 * Blocking mode, and counit now: `Tests: 4, Assertions: 4, Risky: 1.`, testBackedUpUseless.
 * See Attribution::releaseBarrierWindow().
 *
 * @internal
 * @coversNothing
 */
class UselessTestBackedUpManualTest extends TestCase
{
    public function testAssertsDuringFirstBarrier(): void
    {
        Counit::create(function (): void {
            usleep(100000);
            self::assertTrue(true);
            usleep(100000);
            self::assertTrue(true);
        }, 1);
    }

    /**
     * @backupGlobals enabled
     * @doesNotPerformAssertions
     */
    public function testBackedUpDeclaresNone(): void
    {
        Counit::create(function (): void {
            usleep(50000);
        });
    }

    public function testAssertsDuringSecondBarrier(): void
    {
        Counit::create(function (): void {
            usleep(100000);
            self::assertTrue(true);
            usleep(100000);
            self::assertTrue(true);
        }, 1);
    }

    /**
     * @backupGlobals enabled
     */
    public function testBackedUpUseless(): void
    {
        Counit::create(function (): void {
            usleep(50000);
        });
    }
}
