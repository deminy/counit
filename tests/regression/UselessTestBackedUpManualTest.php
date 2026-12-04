<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

/**
 * Manual-approach counterpart of UselessTestBackedUpTest. Regression guard for the assertion-count risky checks of a test PHPUnit backs global state
 * up for. Before such a test takes its snapshot, counit waits for the tests in flight (see
 * GlobalState), after PHPUnit has opened the test's counting window; the wait is bracketed
 * (Attribution::awaitInFlightCoroutines()), so what those tests assert meanwhile stays theirs.
 *
 * Blocking mode and counit: `Tests: 4, Assertions: 4, Risky: 1.`; the risky test is
 * testBackedUpUseless ("did not perform any assertions"), and testBackedUpDeclaresNone is not
 * reported for the assertions of the tests it waited for.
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

    #[BackupGlobals(true)]
    #[DoesNotPerformAssertions]
    public function testBackedUpDeclaresNone(): void
    {
        Counit::create(function (): void {
            usleep(50000);
        });
    }

    public function testAssertsDuringSecondBarrier(): void
    {
        Counit::create(function (): void {
            \usleep(100000);
            self::assertTrue(true);
            \usleep(100000);
            self::assertTrue(true);
        }, 1);
    }

    #[BackupGlobals(true)]
    public function testBackedUpUseless(): void
    {
        Counit::create(function (): void {
            usleep(50000);
        });
    }
}
