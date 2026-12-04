<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\Assert;

/**
 * Callables for CallStackTest and CallStackManualTest that are NOT closures created in a test
 * method: nothing on their own frames carries the test object PHPUnit looks for on the call stack
 * when one of them triggers a diagnostic.
 *
 * @internal
 */
final class CallStackTriggers
{
    public function __invoke(): void
    {
        trigger_error('notice from an invokable object', E_USER_NOTICE);

        Assert::assertTrue(true);
    }

    public static function deprecationBeforeYield(): void
    {
        trigger_error('deprecation before the first yield', E_USER_DEPRECATED);

        Assert::assertTrue(true);
    }

    public static function deprecationAfterYield(): void
    {
        Counit::sleep(1);

        trigger_error('deprecation after the first yield', E_USER_DEPRECATED);

        Assert::assertTrue(true);
    }

    public static function warningAfterYield(): void
    {
        Counit::sleep(1);

        trigger_error('warning after the first yield', E_USER_WARNING);

        Assert::assertTrue(true);
    }
}
