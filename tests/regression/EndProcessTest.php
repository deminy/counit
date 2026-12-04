<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use Deminy\Counit\Helper;
use Deminy\Counit\TestCase;

/**
 * Regression guard for Helper::endProcess(): the process ends at once and with the given status
 * from wherever it is called -- the coroutine PHPUnit runs on (setUp()), a test's coroutine, a
 * coroutine nested in it -- while other tests are suspended in a sleep. Swoole lets a coroutine
 * only throw for an exit(), so counit ends the scheduler and exits outside it. Nothing of the
 * run follows: no summary, and no cleanup of the suspended tests, as after exit() in blocking
 * mode, where the method is exit(). Run by the compatibility workflow, one case at a time
 * (COUNIT_END_PROCESS_IN names it), which asserts the exit code, the output and how long the
 * run took.
 *
 * @internal
 * @coversNothing
 */
class EndProcessTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('COUNIT_END_PROCESS_IN') === 'setUp') {
            echo 'printed before the end';
            Helper::endProcess(3);
        }
    }

    public function testSleepsMeanwhile(): void
    {
        try {
            sleep(20);
        } finally {
            fwrite(STDERR, 'a suspended test was resumed' . PHP_EOL);
        }
        self::assertTrue(true);
    }

    public function testEndsTheProcess(): void
    {
        echo 'printed before the end';

        if (getenv('COUNIT_END_PROCESS_IN') === 'first') {
            // Before anything has yielded: the scheduler's event loop has not started.
            Helper::endProcess(3);
        }
        usleep(200000);

        if (getenv('COUNIT_END_PROCESS_IN') === 'nested') {
            Counit::create(static function (): void {
                usleep(200000);
                Helper::endProcess(3);
            });
            sleep(20);
        }

        Helper::endProcess(getenv('COUNIT_END_PROCESS_IN') === 'message' ? 'a message instead of a status' . PHP_EOL : 3);
    }

    public function testIsNotStartedAfterTheEnd(): void
    {
        fwrite(STDERR, 'a test was started after the end' . PHP_EOL);
        self::assertTrue(true);
    }
}
