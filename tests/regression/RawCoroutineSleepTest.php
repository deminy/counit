<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use Deminy\Counit\TestCase;
use Swoole\Coroutine;

/**
 * A coroutine a test starts itself (go(), Swoole\Coroutine::create()) is not one of counit's, and
 * it is not the coroutine PHPUnit runs on either. When it yielded through Counit::sleep() or a
 * sleep shim, Diagnostics took it for the latter: counit's converting error handler was pushed
 * while the test was still running -- PHPUnit reported the test as risky for not removing its own
 * error handlers -- and popped again when that coroutine resumed, in the middle of the end-of-run
 * drain, after which every diagnostic a test triggered after its first yield was dropped for the
 * rest of the run. Run by the compatibility workflow, which asserts the exact blocking-mode
 * summary with and without Swoole.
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

        trigger_error('deprecation after the raw coroutine resumed', E_USER_DEPRECATED);

        self::assertTrue(true);
    }
}
