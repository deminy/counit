<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * The manual-approach companion to TransformExceptionTest: an error the body, or a
 * Counit::defer() cleanup, throws after the first yield goes through the test's
 * transformException() override, as in blocking mode (where Counit::create() rethrows it into
 * PHPUnit's own handling); a failure does not. Run by the compatibility workflow with
 * mode-identical assertions.
 *
 * @internal
 * @coversNothing
 */
class TransformExceptionManualTest extends TestCase
{
    public function testErrorAfterYield(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);
            Counit::sleep(1);

            throw new \DomainException('manual-approach error after the yield');
        }, 1);
    }

    public function testCleanupErrorAfterYield(): void
    {
        Counit::create(function (): void {
            Counit::defer(static function (): void {
                throw new \DomainException('cleanup error after the yield');
            });
            self::assertTrue(true);
            Counit::sleep(1);
        }, 1);
    }

    public function testFailureAfterYield(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);
            Counit::sleep(1);
            self::fail('manual-approach failure after the yield');
        }, 1);
    }

    protected function transformException(\Throwable $t): \Throwable
    {
        return new \RuntimeException('transformed: ' . $t->getMessage(), 0, $t);
    }

    protected function onNotSuccessfulTest(\Throwable $t): never
    {
        fwrite(STDERR, sprintf("onNotSuccessfulTest(%s): %s: %s\n", $this->name(), $t::class, $t->getMessage()));

        parent::onNotSuccessfulTest($t);
    }
}
