<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for a PHPUnit warning of a test that yields. PHPUnit 8/9 collect a test's
 * warnings (addWarning(), which every deprecated assertion and expectation method calls) and
 * throw them as one PHPUnit\Framework\Warning at the very end of runBare(); TestResult::run()
 * records that as a warning, which leaves the exit code at 0. For a test that yielded, the throw
 * comes after the first yield and is replayed at the end of the run through the public
 * addWarning() (see CounitExtension), and the JUnit report gets the <warning> element; a replay
 * through addError() would turn it into an error and the run's exit code into 2.
 * Run by the compatibility workflow, which asserts the exact blocking-mode summary and exit
 * code, with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class LateWarningTest extends TestCase
{
    public function testWarnsAfterYield(): void
    {
        usleep(200000);
        self::assertTrue(true);
        $this->addWarning('deliberate PHPUnit warning after the yield');
    }

    public function testWarnsWithoutYield(): void
    {
        self::assertTrue(true);
        $this->addWarning('deliberate PHPUnit warning without a yield');
    }
}
