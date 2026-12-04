<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Regression guard for the frames a failure's stack trace lists. counit runs the test method
 * through its own wrapper (TestCase::invokeTestMethod(), Counit::create(), the coroutine), and
 * PHPUnit listed those frames below the test's own, in blocking mode as well: up to six lines
 * of src/TestCase.php and src/Counit.php per failure. counit's source directory is now on
 * PHPUnit's list of directories that are left out of stack traces (see
 * Helper::hideFramesFromStackTraces()), so each trace below is the one line of this file, as
 * under plain PHPUnit. The process-isolated target pins the registration in the child process,
 * which does not bootstrap CounitExtension. Run by the compatibility workflow, with and without
 * Swoole.
 *
 * @internal
 * @coversNothing
 */
class StackTraceFramesTest extends TestCase
{
    public function testFailsBeforeTheFirstYield(): void
    {
        self::fail('deliberate failure before the first yield');
    }

    public function testFailsAfterTheFirstYield(): void
    {
        sleep(1);
        self::fail('deliberate failure after the first yield');
    }

    public function testErrorsBeforeTheFirstYield(): void
    {
        throw new \RuntimeException('deliberate error before the first yield');
    }

    #[RunInSeparateProcess]
    public function testFailsInASeparateProcess(): void
    {
        sleep(1);
        self::fail('deliberate failure in a separate process');
    }
}
