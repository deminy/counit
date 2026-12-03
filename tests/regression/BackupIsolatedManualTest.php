<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * The manual-approach companion to BackupIsolatedTest, with the static-attributes bracket: the
 * coroutine of the first test is still in flight when PHPUnit starts the isolated test, and its
 * assertions must stay in the run's total. Run by the compatibility workflow with mode-identical
 * assertions.
 *
 * @internal
 * @coversNothing
 */
class BackupIsolatedManualTest extends TestCase
{
    public function testInFlightWhileTheIsolatedTestStarts(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);
            Counit::sleep(1);
            self::assertTrue(true);
            self::assertTrue(true);
        }, 3);
    }

    /**
     * @runInSeparateProcess
     * @backupStaticAttributes enabled
     */
    public function testIsolatedWithBackedUpStatics(): void
    {
        self::assertTrue(true);
    }

    public function testAfterTheIsolatedTest(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
    }
}
