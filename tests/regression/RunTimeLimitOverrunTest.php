<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\CoroutineGroup;
use Deminy\Counit\TestCase;

/**
 * Regression guard for a test that is still running when the time limit of the run (--timeout,
 * PHPUnit 13.4+) is exceeded. PHPUnit aborts it with an exception thrown by its SIGALRM handler,
 * and PHP only runs a signal handler when PHP code runs: under counit a test waiting in a hooked
 * sleep used to be aborted when the sleep ended (20 seconds late here), and PHPUnit 13.5's
 * watchdog killed the run before that (exit code 137, no summary). The join now wakes up to let
 * the handler run and aborts the test's coroutine (see Signals). Run by the compatibility
 * workflow with `--timeout 2`, one test at a time, which asserts the summary, exit code 124,
 * the lines written to STDERR, and that the run takes far less than the sleep.
 *
 * @internal
 * @coversNothing
 */
class RunTimeLimitOverrunTest extends TestCase
{
    protected function tearDown(): void
    {
        fwrite(STDERR, 'tearDown() ran' . PHP_EOL);
    }

    public function testHookedSleep(): void
    {
        try {
            sleep(20);
            fwrite(STDERR, 'the body went on after the sleep' . PHP_EOL);
        } finally {
            fwrite(STDERR, 'the body was unwound' . PHP_EOL);
        }

        self::assertTrue(true);
    }

    public function testCoroutineGroup(): void
    {
        // The callables are part of the test and are aborted with it. They wait in a sleep counit
        // observes (see Attribution): the abort must leave that bookkeeping balanced, or the
        // test is also reported as risky for an error handler it never registered.
        CoroutineGroup::run(
            static function (): void {
                try {
                    sleep(20);
                    fwrite(STDERR, 'the body went on after the sleep' . PHP_EOL);
                } finally {
                    fwrite(STDERR, 'the body was unwound' . PHP_EOL);
                }
            },
            static function (): void {
                sleep(20);
                fwrite(STDERR, 'the body went on after the sleep' . PHP_EOL);
            },
        );
        fwrite(STDERR, 'the body went on after the sleep' . PHP_EOL);

        self::assertTrue(true);
    }

    public function testNeverYields(): void
    {
        // No yield at all: the handler runs in the test's own coroutine, as under plain PHPUnit.
        $end = hrtime(true) + 20_000_000_000;
        while (hrtime(true) < $end) {
            $end += 0;
        }

        self::assertTrue(true);
    }

    public function testNeverStarted(): void
    {
        fwrite(STDERR, 'a test was started after the time limit' . PHP_EOL);
        self::assertTrue(true);
    }
}
