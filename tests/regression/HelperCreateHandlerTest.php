<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * Regression guard for the error handler of a coroutine that the test method does not start
 * itself (a static closure calls Counit::create() for it; see CoverageTargets/HelperCreate).
 * Such a coroutine has the test for its owner, so its handlers are lifted off the shared
 * stack while it waits, like those of any coroutine of the test. The leak verdict must have
 * the same owner: without one, the handler that is restored after the wait was reported as
 * a leak (PHPUnit saw it at the first yield), and with an owner for the counts only, the
 * handler that is never restored was not reported at all.
 *
 * Blocking mode and counit: `Tests: 2, Assertions: 2, Risky: 1.`, the risky test being
 * testHandlerLeaked.
 *
 * @internal
 * @coversNothing
 */
class HelperCreateHandlerTest extends TestCase
{
    public function testHandlerRestored(): void
    {
        self::assertTrue(true);
        (static function (): void {
            Counit::create(static function (): void {
                set_error_handler(static fn (): bool => true);
                Counit::sleep(1);
                restore_error_handler();
            });
        })();
    }

    public function testHandlerLeaked(): void
    {
        self::assertTrue(true);
        (static function (): void {
            Counit::create(static function (): void {
                set_error_handler(static fn (): bool => true);
                Counit::sleep(1);
            });
        })();
    }
}
