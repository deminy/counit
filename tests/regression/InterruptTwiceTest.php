<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for a second SIGINT (PHPUnit 13.2+): PHPUnit's handler then calls exit(), and
 * the process ends at once, without a summary. Swoole turns an exit() inside a coroutine into an
 * exception, so under counit the run used to go on: until the tests in flight had finished and
 * then into a PHPUnit crash block with exit code 255, or -- while every test is joined -- with
 * the running test reported as errored by a Swoole\ExitException. counit now ends the scheduler
 * and exits for real (see Helper::endProcess()). Run by the compatibility workflow, which sends
 * SIGINT two seconds into the third test and again two seconds later, and asserts the exit code,
 * the missing summary and how long the run took: with `--stop-on-error` (every test joined) and
 * without.
 *
 * @internal
 * @coversNothing
 */
class InterruptTwiceTest extends TestCase
{
    public function testOne(): void
    {
        sleep(1);
        self::assertTrue(true);
    }

    public function testTwo(): void
    {
        sleep(1);
        self::assertTrue(true);
    }

    public function testThreeGoesOnAfterTheFirstSignal(): void
    {
        // The workflow waits for this line, so that the first signal arrives during the first
        // sleep below however long PHP took to start. That signal ends one sleep only.
        fwrite(STDERR, 'the third test is running' . PHP_EOL);

        for ($i = 0; $i < 7; $i++) {
            sleep(3);
        }

        fwrite(STDERR, 'the third test ran to its end' . PHP_EOL);
        self::assertTrue(true);
    }
}
