<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Regression guard for Counit::defer() in the automatic approach: the cleanups a test body
 * registers run once the body and tearDownCoroutine() have finished and before tearDown() and
 * #[After] methods -- pass or fail, in reverse registration order -- and what a cleanup throws
 * counts as thrown by the test method, unless the method threw itself. That has to hold with and
 * without Swoole. It did not: in blocking mode (plain PHPUnit, counit without Swoole, the child
 * process of an isolated test) nothing ran the cleanups at all, and with Swoole they ran after
 * tearDown(), and a cleanup error of a test whose body had failed was printed after the summary.
 * Every step of a test is recorded and printed as one line to STDERR by the last hook; the
 * compatibility workflow asserts the same summary and the same sorted lines in both modes.
 *
 * @internal
 * @coversNothing
 */
class DeferredCleanupTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $steps = [];

    protected function tearDown(): void
    {
        $this->line('tearDown');
    }

    public function testYields(): void
    {
        Counit::defer(fn () => $this->line('cleanup'));
        sleep(1);
        self::assertTrue(true);
        $this->line('body end');
    }

    public function testNoYield(): void
    {
        Counit::defer(fn () => $this->line('cleanup'));
        self::assertTrue(true);
        $this->line('body end');
    }

    public function testSeveral(): void
    {
        Counit::defer(fn () => $this->line('cleanup 1'));
        Counit::defer(fn () => $this->line('cleanup 2'));
        Counit::defer(fn () => $this->line('cleanup 3'));
        sleep(1);
        self::assertTrue(true);
        $this->line('body end');
    }

    /**
     * A cleanup that a cleanup registers runs too, after the ones registered before it. It used
     * to run with Swoole only, and to be dropped in blocking mode.
     */
    public function testCleanupRegistersCleanup(): void
    {
        Counit::defer(function (): void {
            $this->line('cleanup');
            Counit::defer(fn () => $this->line('cleanup registered by the cleanup'));
        });
        sleep(1);
        self::assertTrue(true);
        $this->line('body end');
    }

    public function testCleanupThrowsAfterYield(): void
    {
        Counit::defer(function (): void {
            $this->line('cleanup throws');

            throw new \RuntimeException('cleanup error after yield');
        });
        Counit::defer(fn () => $this->line('cleanup before the throwing one'));
        sleep(1);
        self::assertTrue(true);
        $this->line('body end');
    }

    public function testCleanupThrowsNoYield(): void
    {
        Counit::defer(function (): void {
            $this->line('cleanup throws');

            throw new \RuntimeException('cleanup error without yield');
        });
        self::assertTrue(true);
        $this->line('body end');
    }

    public function testCleanupFailsAssertion(): void
    {
        Counit::defer(function (): void {
            $this->line('cleanup fails');
            self::assertSame(1, 2, 'cleanup assertion failure');
        });
        sleep(1);
        self::assertTrue(true);
    }

    public function testCleanupAsserts(): void
    {
        Counit::defer(function (): void {
            self::assertTrue(true);
            self::assertTrue(true);
            $this->line('cleanup asserted twice');
        });
        sleep(1);
        self::assertTrue(true);
    }

    public function testCleanupSkips(): void
    {
        Counit::defer(function (): void {
            $this->line('cleanup skips');
            self::markTestSkipped('skip from cleanup');
        });
        sleep(1);
        self::assertTrue(true);
    }

    public function testBodyFailsAfterYield(): void
    {
        Counit::defer(fn () => $this->line('cleanup'));
        self::assertTrue(true);
        sleep(1);
        self::fail('body failure');
    }

    public function testBodyFailsAndCleanupThrows(): void
    {
        Counit::defer(function (): void {
            $this->line('cleanup throws');

            throw new \RuntimeException('cleanup error after a body failure');
        });
        self::assertTrue(true);
        sleep(1);
        self::fail('body failure, cleanup throws too');
    }

    public function testBodySkipsAfterYield(): void
    {
        Counit::defer(fn () => $this->line('cleanup'));
        sleep(1);
        self::markTestSkipped('body skip');
    }

    #[DataProvider('provideSets')]
    public function testDataSet(bool $fail): void
    {
        Counit::defer(fn () => $this->line('cleanup'));
        sleep(1);
        self::assertFalse($fail);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function provideSets(): array
    {
        return ['passing' => [false], 'failing' => [true]];
    }

    #[RunInSeparateProcess]
    public function testIsolated(): void
    {
        Counit::defer(fn () => $this->line('cleanup'));
        sleep(1);
        self::assertTrue(true);
        $this->line('body end');
    }

    public function testProducer(): string
    {
        Counit::defer(fn () => $this->line('cleanup'));
        sleep(1);
        self::assertTrue(true);
        $this->line('body end');

        return 'produced';
    }

    #[Depends('testProducer')]
    public function testDependent(string $value): void
    {
        self::assertSame('produced', $value);
    }

    #[After]
    protected function afterHook(): void
    {
        fwrite(STDERR, sprintf("ORDER %s: %s\n", $this->nameWithDataSet(), implode(' > ', $this->steps)));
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
