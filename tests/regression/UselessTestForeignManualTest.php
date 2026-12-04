<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * Manual-approach counterpart of UselessTestForeignTest: no test is risky, in either mode
 * (`OK (4 tests, 3 assertions)`). Under Swoole two false verdicts used to be reported at the
 * end of the run: testDeclaresNoneAndWaits ('annotated with "@doesNotPerformAssertions" but
 * performed 1 assertions', when run with testAssertsBetweenUnobservableYields alone), and
 * testAssertsInSetUpOnly ("did not perform any assertions"): its setUp() -- which runs on
 * PHPUnit's own coroutine in the manual approach -- asserts after a wait counit cannot
 * observe, during which another test resumed.
 *
 * @internal
 * @coversNothing
 */
class UselessTestForeignManualTest extends TestCase
{
    protected function setUp(): void
    {
        if ($this->getName() === 'testAssertsInSetUpOnly') {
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

    /**
     * @doesNotPerformAssertions
     */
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
            $this->getName();
        });
    }
}
