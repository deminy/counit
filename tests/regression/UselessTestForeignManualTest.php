<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

/**
 * Manual-approach counterpart of UselessTestForeignTest: no test is risky, in either mode
 * (`OK (4 tests, 3 assertions)`).
 *
 * @internal
 * @coversNothing
 */
class UselessTestForeignManualTest extends TestCase
{
    protected function setUp(): void
    {
        if ($this->name() === 'testAssertsInSetUpOnly') {
            \usleep(300000);
            self::assertTrue(true);
        }
    }

    public function testAssertsBetweenUnobservableYields(): void
    {
        Counit::create(function (): void {
            \usleep(100000);
            self::assertTrue(true);
            \usleep(400000);
        }, 1);
    }

    #[DoesNotPerformAssertions]
    public function testDeclaresNoneAndWaits(): void
    {
        Counit::create(function (): void {
            usleep(50000);
            \usleep(300000);
        });
    }

    public function testResumesDuringSetUpWait(): void
    {
        Counit::create(function (): void {
            usleep(100000);
            self::assertTrue(true);
        }, 1);
    }

    public function testAssertsInSetUpOnly(): void
    {
        Counit::create(function (): void {
            $this->name();
        });
    }
}
