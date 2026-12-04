<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for a failed assert() statement (zend.assertions=1, assert.exception=1):
 * TestResult::run() counts one assertion for the \AssertionError and reports a FAILURE. One
 * thrown after the first yield -- in the body or in tearDown() -- used to be replayed as an
 * ERROR, uncounted: `Tests: 4, Assertions: 5, Errors: 2, Failures: 1.` and exit code 2 where
 * blocking mode reports `Tests: 4, Assertions: 7, Failures: 3.` and exit code 1. See
 * Counit::failedAssertStatement().
 *
 * @internal
 * @coversNothing
 */
class FailedAssertStatementTest extends TestCase
{
    protected function tearDown(): void
    {
        if (strpos($this->getName(), 'InTearDown') !== false) {
            assert(strlen($this->getName()) > 100);
        }
    }

    public function testFailsBeforeYield(): void
    {
        self::assertTrue(true);
        assert(strlen($this->getName()) > 100);
    }

    public function testFailsAfterYield(): void
    {
        self::assertTrue(true);
        usleep(100000);
        assert(strlen($this->getName()) > 100);
    }

    public function testFailsInTearDownAfterYield(): void
    {
        usleep(100000);
        self::assertTrue(true);
    }

    public function testPasses(): void
    {
        usleep(100000);
        self::assertTrue(true);
    }
}
