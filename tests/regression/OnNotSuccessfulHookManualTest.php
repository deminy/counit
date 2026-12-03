<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * Regression guard for onNotSuccessfulTest() in the manual approach. PHPUnit 8/9 call the hook
 * with whatever the test threw -- failure, error or skip -- and take what the hook throws as the
 * verdict; a hook that returns normally lets the test pass. A Throwable a Counit::create() body
 * throws after its first yield arrives when PHPUnit's runBare() has long returned, so the hook
 * used to be skipped; counit now calls it before deferring the verdict (see NotSuccessfulHook).
 * The automatic approach always was exact: its whole runBare() runs inside the coroutine. Run by
 * the compatibility workflow, which asserts the summary and the hook's five lines, identically
 * with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class OnNotSuccessfulHookManualTest extends TestCase
{
    public function testPassesAfterYield(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
    }

    public function testFailsBeforeYield(): void
    {
        Counit::create(function (): void {
            self::fail('deliberate failure before the yield');
        }, 1);
    }

    public function testFailsAfterYield(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            self::fail('deliberate failure after the yield');
        }, 1);
    }

    public function testErrorsAfterYield(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);

            throw new \RuntimeException('deliberate error after the yield');
        }, 1);
    }

    public function testSkipsAfterYield(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            self::markTestSkipped('deliberate skip after the yield');
        }, 1);
    }

    public function testHookTakesTheErrorAfterYield(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            self::assertTrue(true);

            throw new \RuntimeException('taken by the hook');
        }, 1);
    }

    protected function onNotSuccessfulTest(\Throwable $t): void
    {
        fwrite(STDERR, sprintf("\nhook: %s: %s\n", $this->getName(), get_class($t)));

        if ($t->getMessage() === 'taken by the hook') {
            return;
        }

        throw $t;
    }
}
