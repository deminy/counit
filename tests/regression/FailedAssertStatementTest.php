<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for the assertion a failed assert() statement counts as: PHPUnit adds one
 * when the AssertionError leaves the test, and one thrown after the first yield used to go
 * uncounted (`Tests: 4, Assertions: 5, Failures: 3.` where blocking mode reports 7; in the
 * JUnit report `assertions="1"` instead of 2 for testFailsAfterYield). Needs
 * zend.assertions=1. See Counit::countFailedAssertStatement().
 *
 * @internal
 * @coversNothing
 */
class FailedAssertStatementTest extends TestCase
{
    protected function tearDown(): void
    {
        if (str_contains($this->name(), 'InTearDown')) {
            assert(strlen($this->name()) > 100);
        }
    }

    public function testFailsBeforeYield(): void
    {
        self::assertTrue(true);
        assert(strlen($this->name()) > 100);
    }

    public function testFailsAfterYield(): void
    {
        self::assertTrue(true);
        usleep(100000);
        assert(strlen($this->name()) > 100);
    }

    /**
     * The relocated after-test hooks defer their failure themselves
     * (TestCase::invokeRelocatedAfterTestHooks()): a third place that has to count it.
     */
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
