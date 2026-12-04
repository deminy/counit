<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\CoroutineGroup;
use Deminy\Counit\Counit;
use Deminy\Counit\TestCase;

require_once __DIR__ . '/CallStackTriggers.php';

/**
 * The automatic approach's counterpart of CallStackManualTest: the test body's own coroutine has
 * always carried the test, but a coroutine the body starts through Counit::create() or
 * CoroutineGroup has a call stack of its own again. A diagnostic triggered there by a callable
 * that is not a closure created in the test method errored the test before the first yield and
 * was dropped after it; what a CoroutineGroup callable triggered after a yield was dropped
 * whatever the callable. Run by the compatibility workflow, which asserts the exact blocking-mode
 * summary with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class CallStackTest extends TestCase
{
    public function testNestedCoroutineBeforeYield(): void
    {
        Counit::create(CallStackTriggers::deprecationBeforeYield(...));

        self::assertTrue(true);
    }

    public function testNestedCoroutineAfterYield(): void
    {
        sleep(1);

        Counit::create(CallStackTriggers::deprecationAfterYield(...));

        self::assertTrue(true);
    }

    public function testNestedCoroutineStartedInStaticContext(): void
    {
        (static function (): void {
            Counit::create(new CallStackTriggers());
            Counit::create([CallStackTriggers::class, 'warningAfterYield']);
        })();

        self::assertTrue(true);
    }

    public function testCoroutineGroup(): void
    {
        CoroutineGroup::run(CallStackTriggers::deprecationBeforeYield(...), CallStackTriggers::warningAfterYield(...));

        self::assertTrue(true);
    }

    public function testCoroutineGroupClosureAfterYield(): void
    {
        sleep(1);

        CoroutineGroup::run(function (): void {
            trigger_error('deprecation in a coroutine group', E_USER_DEPRECATED);
        });

        self::assertTrue(true);
    }
}
