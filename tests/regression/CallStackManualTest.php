<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\CoroutineGroup;
use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CallStackTriggers.php';

/**
 * PHPUnit finds the test a diagnostic belongs to by walking the call stack for a TestCase
 * object, and a mock's parameter rule finds the test to count its assertion for the same way. A
 * coroutine has a call stack of its own, so with a callable that is not a closure created in the
 * test method -- a first-class callable, a callable array, an invokable object, a static closure
 * -- there was none: the test errored with NoTestCaseObjectOnCallStackException for a diagnostic
 * triggered before the first yield, and the diagnostic was dropped for one triggered after it.
 * counit's own outermost frame now carries the test (see Diagnostics::onStackOf()). Run by the
 * compatibility workflow, which asserts the exact blocking-mode summary with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class CallStackManualTest extends TestCase
{
    public function testFirstClassCallableBeforeYield(): void
    {
        Counit::create(CallStackTriggers::deprecationBeforeYield(...), 1);
    }

    public function testFirstClassCallableAfterYield(): void
    {
        Counit::create(CallStackTriggers::deprecationAfterYield(...), 1);
    }

    public function testCallableArrayAfterYield(): void
    {
        Counit::create([CallStackTriggers::class, 'warningAfterYield'], 1);
    }

    public function testJoinedInvokableObject(): void
    {
        Counit::createAndJoin(new CallStackTriggers());
    }

    public function testCoroutineGroup(): void
    {
        CoroutineGroup::run(CallStackTriggers::deprecationBeforeYield(...), CallStackTriggers::warningAfterYield(...));
    }

    public function testMockParameterRuleInStaticClosure(): void
    {
        $mock = $this->createMock(\Countable::class);
        $mock->expects(self::once())->method('count')->with()->willReturn(3);

        Counit::create(static function () use ($mock): void {
            self::assertCount(3, $mock);
        }, 1);
    }
}
