<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Regression guard for the order and the format of verdicts that only become known after a
 * test's first yield. The tests finish in a different order than they start (the first one
 * sleeps longest). counit used to hand the late verdicts to PHPUnit in the order the coroutines
 * finished, skips before failures, and a late error unwrapped: the trailing progress characters
 * read `SIFEEEF`, the failure listing started with testFastFails, and each error was listed as
 * PHP renders a Throwable -- "RuntimeException: mid in <file>:<line>" followed by "Stack
 * trace:" and the complete, unfiltered stack.
 *
 * Blocking mode, and counit now: progress characters `FSFEEEI` (under Swoole they trail the
 * progress line), listings in the order the tests started, and each error as "Class: message"
 * with PHPUnit's filtered trace -- also for an \Error and a \TypeError, which the wrapper of
 * the PHPUnit 8.0 floor must accept too. `Tests: 7, Assertions: 2, Errors: 3, Failures: 2,
 * Skipped: 1, Incomplete: 1.`, exit code 2. See CounitExtension::replayLateVerdicts().
 *
 * @internal
 * @coversNothing
 */
class LateVerdictOrderTest extends TestCase
{
    public function testSlowFails(): void
    {
        usleep(400000);
        self::fail('slow');
    }

    public function testFastSkips(): void
    {
        usleep(100000);
        self::markTestSkipped('fast skip');
    }

    public function testFastFails(): void
    {
        usleep(100000);
        self::fail('fast');
    }

    public function testMidErrors(): void
    {
        usleep(200000);
        throw new \RuntimeException('mid');
    }

    public function testLateErrorClass(): void
    {
        usleep(150000);
        throw new \Error('late php error');
    }

    public function testLateTypeError(): void
    {
        usleep(50000);
        throw new \TypeError('late type error');
    }

    public function testIncompleteLate(): void
    {
        usleep(30000);
        self::markTestIncomplete('late incomplete');
    }
}
