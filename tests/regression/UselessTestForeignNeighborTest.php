<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;

/**
 * Regression guard for the other side of UselessTestForeignTest: a test that declared it
 * performs no assertions and then asserts is still reported ("is not expected to perform
 * assertions but performed 1 assertion"; `Tests: 2, Assertions: 2, Risky: 1.` in either mode)
 * in a run in which another test waits at a point counit cannot observe -- as long as that
 * wait is over when the assertion is attributed. The verdict must not be given up for the
 * whole run because of one such test: nearly every real run has one (a database query, an
 * HTTP call). See Attribution::inflatableFor().
 *
 * @internal
 * @coversNothing
 */
class UselessTestForeignNeighborTest extends TestCase
{
    public function testWaitsUnobserved(): void
    {
        // Fully qualified: not observable, like a wait on network or database IO.
        \usleep(50000);
        self::assertTrue(true);
    }

    #[DoesNotPerformAssertions]
    public function testDeclaresNoneButAsserts(): void
    {
        usleep(300000);
        self::assertTrue(true);
    }
}
