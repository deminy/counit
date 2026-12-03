<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for a process-isolated test that also carries a global-state bracket. Its
 * snapshot is taken in the child process, so the parent needs neither the pre-snapshot drain
 * barrier nor the join (see GlobalState) -- and the barrier used to lose assertions there:
 * PHPUnit starts an isolated test without resetting or harvesting the static assertion counter,
 * so what the drained coroutine of the first test asserted sat in no counting window and was
 * wiped by the next test's reset (3 assertions reported instead of 5). Run by the compatibility
 * workflow, which asserts the exact blocking-mode summary, with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class BackupIsolatedTest extends TestCase
{
    public function testInFlightWhileTheIsolatedTestStarts(): void
    {
        self::assertArrayNotHasKey('counit_bg_isolated', $GLOBALS);

        sleep(1);

        self::assertArrayNotHasKey('counit_bg_isolated', $GLOBALS);
        self::assertTrue(true);
    }

    /**
     * @runInSeparateProcess
     * @backupGlobals enabled
     */
    public function testIsolatedWithBackedUpGlobals(): void
    {
        $GLOBALS['counit_bg_isolated'] = 'child only';

        self::assertSame('child only', $GLOBALS['counit_bg_isolated']);
    }

    public function testAfterTheIsolatedTest(): void
    {
        sleep(1);

        self::assertArrayNotHasKey('counit_bg_isolated', $GLOBALS);
    }
}
