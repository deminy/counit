<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * The other side of UselessTestForeignTest: a test that declared it performs no assertions and
 * then asserts is still reported ('annotated with "@doesNotPerformAssertions" but performed 1
 * assertions'; `Tests: 2, Assertions: 2, Risky: 1.` in either mode) in a run in which another
 * test waits at a point counit cannot observe -- as long as that wait is over when the
 * assertion is attributed. The verdict must not be given up for the whole run because of one
 * such test: nearly every real run has one (a database query, an HTTP call). See
 * Attribution::inflatableFor().
 *
 * @internal
 * @coversNothing
 */
class UselessTestForeignNeighborTest extends TestCase
{
    public function testWaitsUnobserved(): void
    {
        \usleep(50000);
        self::assertTrue(true);
    }

    /**
     * @doesNotPerformAssertions
     */
    public function testDeclaresNoneButAsserts(): void
    {
        usleep(300000);
        self::assertTrue(true);
    }
}
