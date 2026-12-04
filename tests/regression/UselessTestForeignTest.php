<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for the two deferred assertion-count risky checks when assertions of one test
 * run while another test waits at a point counit cannot observe (a fully qualified \usleep()
 * stands in for network or database IO): no test of this class is risky, in either mode
 * (`OK (6 tests, 4 assertions)`, exit code 0 with `--fail-on-risky`).
 *
 * Under Swoole testDeclaresNoneAndWaits used to be reported at the end of the run ('annotated
 * with "@doesNotPerformAssertions" but performed 1 assertions'): it waits at such a point while
 * it holds the assertion counter, and testAssertsBetweenUnobservableYields asserts meanwhile.
 * (Reported only when these two tests run on their own, which the workflow step also does: in
 * the whole class a later test made the charged test unprovable, and so silent.) The tests
 * with a setUp() part cover the automatic approach's setUp(), which runs inside the test's
 * coroutine on this branch and was never affected. See Attribution::dropStaleClaim(),
 * Attribution::inflatableFor() and UselessTests.
 *
 * @internal
 * @coversNothing
 */
class UselessTestForeignTest extends TestCase
{
    protected function setUp(): void
    {
        if ($this->getName() === 'testAssertsInSetUpOnly') {
            \usleep(300000);
            self::assertTrue(true);
        }
        if ($this->getName() === 'testDeclaresNoneAfterSetUpWait') {
            usleep(300000);
        }
    }

    public function testAssertsBetweenUnobservableYields(): void
    {
        \usleep(100000);
        self::assertTrue(true);
        \usleep(400000);
    }

    /**
     * @doesNotPerformAssertions
     */
    public function testDeclaresNoneAndWaits(): void
    {
        usleep(50000);
        \usleep(300000);
    }

    public function testResumesDuringSetUpWait(): void
    {
        usleep(100000);
        self::assertTrue(true);
    }

    public function testAssertsInSetUpOnly(): void
    {
        $this->getName();
    }

    public function testAssertsDuringObservedSetUpWait(): void
    {
        usleep(100000);
        self::assertTrue(true);
    }

    /**
     * @doesNotPerformAssertions
     */
    public function testDeclaresNoneAfterSetUpWait(): void
    {
        $this->getName();
    }
}
