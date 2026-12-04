<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

/**
 * The manual approach's counterpart of RawCoroutineSleepTest: here the coroutine the test starts
 * itself is created on the coroutine PHPUnit runs on. Run by the compatibility workflow, which
 * asserts the exact blocking-mode summary with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class RawCoroutineSleepManualTest extends TestCase
{
    public function testCoroutineOfItsOwnSleeps(): void
    {
        // A coroutine of counit's first: Diagnostics is inert until one has started.
        Counit::create(function (): void {
            self::assertTrue(true);
        });

        $sleeper = static function (): void {
            Counit::sleep(1);
        };

        if (extension_loaded('swoole') && Coroutine::getCid() > 0) {
            Coroutine::create($sleeper);
        } else {
            $sleeper();
        }
    }

    public function testDiagnosticAfterThatCoroutineResumed(): void
    {
        Counit::create(function (): void {
            Counit::sleep(2);

            trigger_error('notice after the raw coroutine resumed', E_USER_NOTICE);

            self::assertTrue(true);
        }, 1);
    }
}
