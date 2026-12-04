<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * Verdicts reached after the first yield are replayed in the order their tests were started in,
 * not in the order their coroutines happened to finish: every test here outlasts the one after
 * it, so completion order is the reverse. The listings are then ordered as in blocking mode, and
 * the progress markers appended after the progress line are the ones blocking mode prints, in
 * the same order -- one per test, also for the test that gets two verdicts (it fails and leaks
 * an error handler: `F`, not `F` and `R`). Run by the compatibility workflow, which compares the
 * markers and the listing order with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class LateVerdictOrderTest extends TestCase
{
    public function testSkipsLast(): void
    {
        usleep(400000);

        self::markTestSkipped('skipped after the yield');
    }

    public function testIncompleteFirst(): void
    {
        usleep(100000);

        self::markTestIncomplete('incomplete after the yield');
    }

    public function testFailsLast(): void
    {
        usleep(400000);

        self::assertSame('expected', 'last');
    }

    public function testFailsFirst(): void
    {
        usleep(100000);

        self::assertSame('expected', 'first');
    }

    public function testErrorsLast(): void
    {
        usleep(300000);

        throw new \RuntimeException('errors last');
    }

    public function testErrorsFirst(): void
    {
        usleep(100000);

        throw new \RuntimeException('errors first');
    }

    public function testFailsAndLeaksHandler(): void
    {
        usleep(50000);

        set_error_handler(static fn (): bool => true);

        self::assertSame('expected', 'leaked');
    }

    public function testPasses(): void
    {
        usleep(10000);

        self::assertTrue(true);
    }
}
