<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * The manual-approach twin of LateErrorLogExpectationTest: an expectErrorLog() call made only
 * after the test's first yield. PHPUnit checks the expectation when the test method returns:
 * under counit, at the body's first yield, when it does not exist yet. As of PHPUnit 13.3 the call itself starts the capture, so counit
 * makes PHPUnit's check when the body ends, and ends the capture: left open, it swallowed every
 * error_log() call of the rest of the run (see LateExpectations). Before 13.3 PHPUnit captured
 * every test and stopped at the first yield; a later expectation cannot be verified there, and
 * the line goes to PHP's error log. One test fails on purpose. Run by the compatibility workflow,
 * which asserts the same output with and without Swoole as of PHPUnit 13.3.
 *
 * @internal
 * @coversNothing
 */
class LateErrorLogExpectationManualTest extends TestCase
{
    public function testErrorLogWritten(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            $this->expectErrorLog();
            error_log('late log line');
        }, 1);
    }

    public function testErrorLogNeverWritten(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            $this->expectErrorLog();
            self::assertTrue(true);
        }, 1);
    }

    /**
     * Runs when both captures have ended: its line belongs in PHP's error log.
     */
    public function testErrorLogWithoutExpectation(): void
    {
        Counit::create(function (): void {
            Counit::sleep(3);
            error_log('line for the error log');
            self::assertTrue(true);
        }, 1);
    }
}
