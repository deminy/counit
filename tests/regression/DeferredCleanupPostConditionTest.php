<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use Deminy\Counit\TestCase;

/**
 * The joined companion to DeferredCleanupTest: a class that overrides assertPostConditions() has
 * its tests joined, and PHPUnit runs tearDown() itself. The order is the same -- body,
 * tearDownCoroutine(), Counit::defer() cleanups, assertPostConditions(), tearDown() -- with and
 * without Swoole. Run by the compatibility workflow with mode-identical assertions.
 *
 * @internal
 * @coversNothing
 */
class DeferredCleanupPostConditionTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $steps = [];

    protected function assertPostConditions(): void
    {
        $this->line('assertPostConditions');
    }

    protected function tearDown(): void
    {
        fwrite(STDERR, sprintf("ORDER %s: %s > tearDown\n", $this->name(), implode(' > ', $this->steps)));
    }

    public function testYields(): void
    {
        Counit::defer(fn () => $this->line('cleanup'));
        sleep(1);
        self::assertTrue(true);
        $this->line('body end');
    }

    protected function tearDownCoroutine(): void
    {
        $this->line('tearDownCoroutine');
    }

    private function line(string $what): void
    {
        $this->steps[] = $what;
    }
}
