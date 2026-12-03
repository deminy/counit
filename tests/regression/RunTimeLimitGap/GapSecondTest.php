<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\RunTimeLimitGap;

use Deminy\Counit\TestCase;

/**
 * The class that follows GapFirstTest: by the time its first test could start, the time limit of
 * the run is exceeded.
 *
 * @internal
 * @coversNothing
 */
class GapSecondTest extends TestCase
{
    public function testAfterTheLimit(): void
    {
        // PHPUnit 13.4 starts this test and aborts it a second later; 13.5 does not start it.
        sleep(5);
        self::assertTrue(true);
    }

    public function testNeverStarted(): void
    {
        fwrite(STDERR, 'a second test was started after the time limit' . PHP_EOL);
        self::assertTrue(true);
    }
}
