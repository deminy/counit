<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * The manual-approach companion to OnNotSuccessfulHookTest: a body failure, a body skip and a
 * Counit::defer() cleanup error after the first yield each call onNotSuccessfulTest() once, as
 * in blocking mode (where Counit::create() rethrows them into PHPUnit's own handling). Run by the
 * compatibility workflow with mode-identical assertions.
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

    public function testBodyFailsAfterYield(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);
            Counit::sleep(1);
            self::fail('manual-approach failure after the yield');
        }, 1);
    }

    public function testBodySkipsAfterYield(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            self::markTestSkipped('manual-approach skip after the yield');
        }, 1);
    }

    public function testCleanupErrorsAfterYield(): void
    {
        Counit::create(function (): void {
            Counit::defer(static function (): void {
                throw new \RuntimeException('cleanup error after the yield');
            });
            self::assertTrue(true);
            Counit::sleep(1);
        }, 1);
    }

    protected function onNotSuccessfulTest(\Throwable $t): never
    {
        fwrite(STDERR, sprintf("onNotSuccessfulTest(%s): %s\n", $this->nameWithDataSet(), $t::class));

        parent::onNotSuccessfulTest($t);
    }
}
