<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * Manual-approach counterpart of TestExitTest: the exit() is called inside Counit::create().
 * Further cases of COUNIT_TEST_EXIT_IN, each after a yield unless it says otherwise: "hook" calls
 * it in a Counit::defer() cleanup; "joined" does so in a test counit waits for (it expects an
 * exception, which the body throws first); "masked" in the cleanup of a body that throws before
 * its first yield; "nested" in a coroutine the body starts from a static closure, which has no
 * test object to name the test with.
 *
 * @internal
 * @coversNothing
 */
class TestExitManualTest extends TestCase
{
    public function testSleepsMeanwhile(): void
    {
        Counit::create(static function (): void {
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
    }

    public function testExits(): void
    {
        $in = getenv('COUNIT_TEST_EXIT_IN');

        if ($in === 'joined') {
            $this->expectException(\LogicException::class);
        }

        Counit::create(static function () use ($in): void {
            self::assertTrue(true);

            $with = getenv('COUNIT_TEST_EXIT_WITH');
            $exit = static function () use ($with): never {
                exit(is_numeric($with) ? (int) $with : 'a message instead of a status');
            };

            switch ($in) {
                case 'body':
                    $exit();
                    // no break
                case 'late':
                    Counit::sleep(1);
                    $exit();
                    // no break
                case 'nested':
                    Counit::sleep(1);
                    Counit::create(static function () use ($exit): void {
                        Counit::sleep(1);
                        $exit();
                    });
                    Counit::sleep(2);

                    break;
                case 'masked':
                    Counit::defer($exit);

                    throw new \LogicException('thrown before the cleanup calls exit()');
                default:
                    Counit::defer($exit);
                    Counit::sleep(1);

                    if ($in === 'joined') {
                        throw new \LogicException('thrown before the cleanup calls exit()');
                    }
            }
        }, 1);
    }

    public function testNeverReported(): void
    {
        Counit::create(static function (): void {
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
    }
}
