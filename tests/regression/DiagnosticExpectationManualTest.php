<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * The manual approach's counterpart of DiagnosticExpectationTest: the expectation is registered
 * before Counit::create(), which joins the coroutine at its first yield. Two tests fail on
 * purpose. Run by the compatibility workflow, which asserts the same output with and without
 * Swoole.
 *
 * @internal
 * @coversNothing
 */
class DiagnosticExpectationManualTest extends TestCase
{
    public function testDeprecationAfterYield(): void
    {
        $this->expectUserDeprecationMessage('late deprecation');
        Counit::create(function (): void {
            Counit::sleep(1);
            @trigger_error('late deprecation', E_USER_DEPRECATED);
        });
    }

    public function testDeprecationNeverTriggered(): void
    {
        $this->expectUserDeprecationMessageMatches('/never triggered/');
        Counit::create(function (): void {
            Counit::sleep(1);
            self::assertTrue(true);
        });
    }

    public function testErrorLogAfterYield(): void
    {
        $this->expectErrorLog();
        Counit::create(function (): void {
            Counit::sleep(1);
            error_log('late log line');
        });
    }

    public function testErrorLogNeverCalled(): void
    {
        $this->expectErrorLog();
        Counit::create(function (): void {
            Counit::sleep(1);
            self::assertTrue(true);
        });
    }
}
