<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for a test that calls exit(): under plain PHPUnit the run stops at once, with
 * "Fatal error: Premature end of PHP process when running <test>." and the exit code PHPUnit's
 * shutdown function sets. Swoole turns exit() inside a coroutine into a thrown
 * Swoole\ExitException, which PHPUnit used to report as the test's error -- the run went on,
 * printed a summary and exited with 2 for another reason. counit now ends the process for it
 * (see Counit::honorTestExit()). Run by the compatibility workflow, one case at a time
 * (COUNIT_TEST_EXIT_IN names where: "body" before the first yield, "late" after it;
 * COUNIT_TEST_EXIT_WITH the status, or "message" for a string instead of one), which compares
 * the outcome with plain PHPUnit's.
 *
 * @internal
 * @coversNothing
 */
class TestExitTest extends TestCase
{
    public function testSleepsMeanwhile(): void
    {
        usleep(300000);
        self::assertTrue(true);
    }

    public function testExits(): void
    {
        self::assertTrue(true);

        if (getenv('COUNIT_TEST_EXIT_IN') !== 'body') {
            usleep(100000);
        }

        $with = getenv('COUNIT_TEST_EXIT_WITH');

        exit(is_numeric($with) ? (int) $with : 'a message instead of a status');
    }

    public function testNeverReported(): void
    {
        usleep(100000);
        self::assertTrue(true);
    }
}
