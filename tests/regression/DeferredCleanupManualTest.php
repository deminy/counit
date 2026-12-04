<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * The manual-approach companion to DeferredCleanupTest: a cleanup registered with
 * Counit::defer() inside the callable passed to Counit::createAndJoin() runs once the callable
 * has finished, and one that throws errors the test -- with and without Swoole. In blocking mode
 * createAndJoin() used to call the callable and nothing else, so its cleanups never ran, unlike
 * those of Counit::create(). Run by the compatibility workflow with mode-identical assertions.
 *
 * @internal
 * @coversNothing
 */
class DeferredCleanupManualTest extends TestCase
{
    public function testCreateAndJoinRunsCleanup(): void
    {
        $value = Counit::createAndJoin(function (): string {
            Counit::defer(function (): void {
                fwrite(STDERR, sprintf("cleanup(%s): ran\n", $this->name()));
            });
            Counit::sleep(1);
            self::assertTrue(true);

            return 'returned';
        });
        self::assertSame('returned', $value);
    }

    public function testCreateAndJoinCleanupError(): void
    {
        Counit::createAndJoin(function (): void {
            Counit::defer(static function (): void {
                throw new \RuntimeException('deliberate cleanup error in createAndJoin()');
            });
            Counit::sleep(1);
            self::assertTrue(true);
        });
    }

    /**
     * A cleanup that a cleanup registers runs with the call it belongs to. In blocking mode it
     * used to be left for the enclosing call's cleanups, and with Swoole it never ran.
     */
    public function testNestedCleanupRegistersCleanup(): void
    {
        Counit::create(function (): void {
            $nestedCallReturned = false;
            Counit::createAndJoin(function () use (&$nestedCallReturned): void {
                Counit::defer(function () use (&$nestedCallReturned): void {
                    Counit::defer(function () use (&$nestedCallReturned): void {
                        // Set by reference once the nested call has returned, which PHPStan cannot see.
                        $when = $nestedCallReturned ? 'after the nested call returned' : 'with the nested call'; // @phpstan-ignore ternary.alwaysFalse
                        fwrite(STDERR, sprintf("cleanup(%s): ran %s\n", $this->name(), $when));
                    });
                });
                Counit::sleep(1);
            });
            $nestedCallReturned = true;
            self::assertTrue(true);
        }, 1);
    }

    public function testCreateRunsCleanup(): void
    {
        Counit::create(function (): void {
            Counit::defer(function (): void {
                fwrite(STDERR, sprintf("cleanup(%s): ran\n", $this->name()));
            });
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
    }
}
