<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\CoroutineGroup;
use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * A test whose coroutine waits for a CoroutineGroup keeps its place on the error handler stack
 * while the stack below it changes: it resumes while PHPUnit waits for the joined test (PHPUnit's
 * handler and counit's are on the stack), and the group ends during the end-of-run drain
 * (counit's alone). The test was reported for "removed error handlers other than its own". See
 * HandlerIsolation::groupWaitStarting(). Run by the compatibility workflow, which asserts the
 * exact blocking-mode summary with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class HandlerGroupWaitManualTest extends TestCase
{
    public function testGroupFromAnotherTestsJoinIntoTheDrain(): void
    {
        Counit::create(function (): void {
            usleep(50000);

            CoroutineGroup::run(function (): void {
                usleep(300000);

                self::assertTrue(true);
            });
        }, 1);
    }

    public function testJoined(): void
    {
        Counit::createAndJoin(function (): void {
            usleep(100000);

            self::assertTrue(true);
        });
    }
}
