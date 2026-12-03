<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * The manual-approach counterpart of RunTimeLimitOverrunTest: the body passed to Counit::create()
 * is waiting in Counit::sleep() when the time limit of the run (--timeout) is exceeded. Run by
 * the compatibility workflow with `--timeout 2`.
 *
 * @internal
 * @coversNothing
 */
class RunTimeLimitOverrunManualTest extends TestCase
{
    protected function tearDown(): void
    {
        fwrite(STDERR, 'tearDown() ran' . PHP_EOL);
    }

    public function testHookedSleep(): void
    {
        Counit::create(function (): void {
            try {
                Counit::sleep(20);
                fwrite(STDERR, 'the body went on after the sleep' . PHP_EOL);
            } finally {
                fwrite(STDERR, 'the body was unwound' . PHP_EOL);
            }

            self::assertTrue(true);
        }, 1);
    }

    public function testNeverStarted(): void
    {
        fwrite(STDERR, 'a test was started after the time limit' . PHP_EOL);
        self::assertTrue(true);
    }
}
