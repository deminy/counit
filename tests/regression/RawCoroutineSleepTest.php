<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use Deminy\Counit\TestCase;
use Swoole\Coroutine;

/**
 * A coroutine a test starts itself (go(), Swoole\Coroutine::create()) is not one of counit's, and
 * it is not the coroutine PHPUnit runs on either. When it yielded through Counit::sleep() or a
 * sleep shim, Diagnostics took it for the latter: counit's delegating error handler was pushed
 * while PHPUnit was still running -- TestResult::run() then popped it in place of its own -- and
 * the pop that followed when that coroutine resumed, in the middle of the end-of-run drain, left
 * the tests still waiting without a converting handler: a notice triggered after a yield passed
 * silently where blocking mode errors the test. Run by the compatibility workflow, which asserts
 * the exact blocking-mode summary with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class RawCoroutineSleepTest extends TestCase
{
    public function testCoroutineOfItsOwnSleeps(): void
    {
        $sleeper = static function (): void {
            Counit::sleep(1);
        };

        if (extension_loaded('swoole') && Coroutine::getCid() > 0) {
            Coroutine::create($sleeper);
        } else {
            $sleeper();
        }

        self::assertTrue(true);
    }

    public function testDiagnosticAfterThatCoroutineResumed(): void
    {
        sleep(2);

        trigger_error('notice after the raw coroutine resumed', E_USER_NOTICE);

        self::assertTrue(true);
    }
}
