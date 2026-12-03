<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;

/**
 * Regression guard for a process-isolated test that also asks for a global-state bracket (here
 * #[WithEnvironmentVariable]; #[BackupGlobals]/#[BackupStaticProperties] alike). PHPUnit takes
 * and restores that test's snapshot inside the child process, so counit's pre-snapshot barrier
 * (see GlobalState) has nothing to protect in the parent -- but it used to run anyway, when the
 * child's events were forwarded: outside any assertion-counting window. The first test's
 * coroutine, still asleep at that point, was drained right there, and its two post-yield
 * assertions were wiped by the next test's counter reset -- the run reported 3 assertions where
 * PHPUnit reports 5. Run by the compatibility workflow, which asserts the exact blocking-mode
 * summary with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class BackupIsolatedTest extends TestCase
{
    public function testInFlightWhileTheIsolatedTestRuns(): void
    {
        self::assertFalse(getenv('COUNIT_WEV_ISOLATED'));

        sleep(1);

        self::assertFalse(getenv('COUNIT_WEV_ISOLATED'));
        self::assertTrue(true);
    }

    #[RunInSeparateProcess]
    #[WithEnvironmentVariable('COUNIT_WEV_ISOLATED', 'injected')]
    public function testIsolatedWithEnvironmentVariable(): void
    {
        self::assertSame('injected', getenv('COUNIT_WEV_ISOLATED'));
    }

    public function testAfterTheIsolatedTest(): void
    {
        sleep(1);

        self::assertFalse(getenv('COUNIT_WEV_ISOLATED'));
    }
}
