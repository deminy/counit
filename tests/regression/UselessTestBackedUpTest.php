<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for the assertion-count risky checks of a test PHPUnit backs global state up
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
class UselessTestBackedUpTest extends TestCase
{
    public function testAssertsDuringFirstBarrier(): void
    {
        usleep(100000);
        self::assertTrue(true);
        usleep(100000);
        self::assertTrue(true);
    }

    /**
     * @backupGlobals enabled
     * @doesNotPerformAssertions
     */
    public function testBackedUpDeclaresNone(): void
    {
        usleep(50000);
    }

    public function testAssertsDuringSecondBarrier(): void
    {
        usleep(100000);
        self::assertTrue(true);
        usleep(100000);
        self::assertTrue(true);
    }

    /**
     * @backupGlobals enabled
     */
    public function testBackedUpUseless(): void
    {
        usleep(50000);
    }
}
