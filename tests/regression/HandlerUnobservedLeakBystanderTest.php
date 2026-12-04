<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for the one handler leak counit cannot attribute: a handler registered after
 * a yield counit cannot observe (a fully-qualified \usleep() here) and never removed, while
 * another test is waiting the same way. Either test can have registered it, so counit reports
 * neither -- PHPUnit reports testLeaksAfterTheYield() -- and above all not testBystander(),
 * which is the last of the two to finish and was once taken for the only possible owner. Run by
 * the compatibility workflow.
 *
 * @internal
 * @coversNothing
 */
class HandlerUnobservedLeakBystanderTest extends TestCase
{
    public function testLeaksAfterTheYield(): void
    {
        \usleep(100000);
        set_error_handler(static fn (): bool => true);

        self::assertTrue(true);
    }

    public function testBystander(): void
    {
        \usleep(300000);

        self::assertTrue(true);
    }
}
