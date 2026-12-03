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
    private const LEVEL = E_ALL & ~E_USER_NOTICE;

    /**
     * @var int
     */
    private $previousLevel;

    protected function setUp(): void
    {
        $this->previousLevel = error_reporting(self::LEVEL);
    }

    protected function tearDown(): void
    {
        error_reporting($this->previousLevel);
    }

    public function testCreate(): void
    {
        Counit::create(function (): void {
            self::assertSame(self::LEVEL, error_reporting());
        });
    }

    public function testCreateAndJoin(): void
    {
        Counit::createAndJoin(function (): void {
            self::assertSame(self::LEVEL, error_reporting());
        });
    }

    public function testCoroutineGroup(): void
    {
        $actual = null;

        CoroutineGroup::run(function () use (&$actual): void {
            $actual = error_reporting();
        });

        self::assertSame(self::LEVEL, $actual);
    }
}
