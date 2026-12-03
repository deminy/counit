<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for how soon --enforce-time-limit ends a test that waits in a hooked sleep.
 * PHPUnit aborts the test with an exception thrown by its SIGALRM handler; under counit the
 * handler used to run when the sleep had ended, 20 seconds after the limit here. The join now
 * wakes up to let the handler run and aborts the test's coroutine (see Signals; needs Swoole
 * 6.1+). Run by the compatibility workflow with `--enforce-time-limit --default-time-limit=1`,
 * which asserts the summary and that the run takes far less than the sleep.
 *
 * @internal
 * @coversNothing
 */
class TimeLimitOverrunTest extends TestCase
{
    public function testExceedsDefaultLimit(): void
    {
        try {
            sleep(20);
            fwrite(STDERR, 'the body went on after the sleep' . PHP_EOL);
        } finally {
            fwrite(STDERR, 'the body was unwound' . PHP_EOL);
        }

        self::assertTrue(true);
    }

    public function testWithinLimit(): void
    {
        self::assertTrue(true);
    }
}
