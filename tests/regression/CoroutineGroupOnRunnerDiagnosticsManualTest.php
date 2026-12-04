<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\CoroutineGroup;
use Deminy\Counit\Counit;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;

/**
 * A manual-approach test that runs a CoroutineGroup in the test method itself waits for the
 * members on the coroutine PHPUnit runs on, and the coroutines of other tests resume during that
 * wait. counit's diagnostics handler was not registered for it, so what those tests triggered
 * went to the handler PHPUnit had enabled for the test that runs the group: its progress marker
 * took them, the deprecation of a #[WithoutErrorHandler] test was converted and counted, and
 * while a #[WithoutErrorHandler] test ran its group there was no handler at all -- the other
 * test's warning was lost. See Diagnostics::awaitingMembers(). The deprecation is printed raw,
 * by PHP, in both modes: that is what #[WithoutErrorHandler] asks for. Run by the compatibility
 * workflow, which asserts the exact blocking-mode summary with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class CoroutineGroupOnRunnerDiagnosticsManualTest extends TestCase
{
    public function testWarningDuringAnotherTestsGroup(): void
    {
        Counit::create(self::lateWarning(...), 1);
    }

    #[WithoutErrorHandler]
    public function testUnconvertedDeprecationDuringAnotherTestsGroup(): void
    {
        Counit::create(static function (): void {
            Counit::sleep(1);

            trigger_error('deprecation of a test without error handler', E_USER_DEPRECATED);

            self::assertTrue(true);
        }, 1);
    }

    public function testGroupThatTriggersNothing(): void
    {
        CoroutineGroup::run(self::quietMember(...));
    }

    public function testWarningDuringAGroupWithoutErrorHandler(): void
    {
        Counit::create(static function (): void {
            Counit::sleep(1);

            trigger_error('warning during the group of a test without error handler', E_USER_WARNING);

            self::assertTrue(true);
        }, 1);
    }

    #[WithoutErrorHandler]
    public function testGroupWithoutErrorHandler(): void
    {
        CoroutineGroup::run(self::quietMember(...));
    }

    private static function lateWarning(): void
    {
        Counit::sleep(1);

        trigger_error('warning during the group of another test', E_USER_WARNING);

        self::assertTrue(true);
    }

    private static function quietMember(): void
    {
        Counit::sleep(2);

        self::assertTrue(true);
    }
}
