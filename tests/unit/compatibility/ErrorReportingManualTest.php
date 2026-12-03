<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\CoroutineGroup;
use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * To test that code counit runs in a coroutine sees the error_reporting() level of the code that
 * started it; the manual-approach counterpart of ErrorReportingAutomaticTest (see there).
 *
 * @internal
 * @coversNothing
 */
class ErrorReportingManualTest extends TestCase
{
    public function testCreate(): void
    {
        $level = error_reporting();

        Counit::create(function () use ($level): void {
            self::assertSame($level, error_reporting());
        });
    }

    public function testCreateAndJoin(): void
    {
        $level = error_reporting();

        Counit::createAndJoin(function () use ($level): void {
            self::assertSame($level, error_reporting());
        });
    }

    public function testCoroutineGroup(): void
    {
        $level  = error_reporting();
        $actual = null;

        CoroutineGroup::run(function () use (&$actual): void {
            $actual = error_reporting();
        });

        self::assertSame($level, $actual);
    }
}
