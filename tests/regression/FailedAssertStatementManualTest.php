<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * Manual-approach counterpart of FailedAssertStatementTest
 * (`Tests: 2, Assertions: 3, Failures: 1.`; it used to be 2 assertions under Swoole).
 *
 * @internal
 * @coversNothing
 */
class FailedAssertStatementManualTest extends TestCase
{
    public function testFailsAfterYield(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);
            Counit::sleep(1);
            assert(strlen($this->name()) > 100);
        }, 1);
    }

    public function testPasses(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
    }
}
