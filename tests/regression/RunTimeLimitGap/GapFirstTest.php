<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\RunTimeLimitGap;

use Deminy\Counit\TestCase;

/**
 * Regression guard for a time limit of the run (--timeout, PHPUnit 13.4+) that is exceeded
 * between two tests: here in an after-last-test method that keeps PHP busy for three seconds.
 * Run by the compatibility workflow with `--timeout 2` on this directory; GapSecondTest is the
 * class that follows.
 *
 * @internal
 * @coversNothing
 */
class GapFirstTest extends TestCase
{
    public static function tearDownAfterClass(): void
    {
        $end = hrtime(true) + 3_000_000_000;
        while (hrtime(true) < $end) {
            $end += 0;
        }
    }

    public function testPasses(): void
    {
        sleep(1);
        self::assertTrue(true);
    }
}
