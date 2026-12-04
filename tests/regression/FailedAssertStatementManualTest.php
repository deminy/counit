<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * Manual-approach counterpart of FailedAssertStatementTest: `Tests: 4, Assertions: 7,
 * Failures: 3.` and exit code 1 with and without Swoole (it used to be `Tests: 4, Assertions: 5,
 * Errors: 2, Failures: 1.` and exit code 2 under Swoole).
 *
 * @internal
 * @coversNothing
 */
class FailedAssertStatementManualTest extends TestCase
{
    public function testFailsBeforeYield(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);
            assert(strlen($this->getName()) > 100);
        }, 1);
    }

    public function testFailsAfterYield(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);
            Counit::sleep(1);
            assert(strlen($this->getName()) > 100);
        }, 1);
    }

    public function testFailsAfterYieldNoCredit(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);
            Counit::sleep(1);
            assert(strlen($this->getName()) > 100);
        });
    }

    public function testPasses(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
    }
}
