<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * The second class of PreviousErrorHandlerTest's run, with an error handler of its own
 * registered in setUpBeforeClass(): PHPUnit is waiting for testJoined() here when a test of the
 * first class triggers its warning, and that warning is the first class's handler's, not this
 * one's. The expected summary is given there. Run by the compatibility workflow.
 *
 * @internal
 * @coversNothing
 */
class PreviousErrorHandlerOtherTest extends TestCase
{
    /**
     * @var array<string, int> message => the error reporting level the handler observed
     */
    public static array $seen = [];

    public static function setUpBeforeClass(): void
    {
        set_error_handler(static function (int $number, string $message): bool {
            PreviousErrorHandlerOtherTest::$seen[$message] = error_reporting();

            return true;
        });
    }

    public static function tearDownAfterClass(): void
    {
        restore_error_handler();
    }

    public function testJoined(): void
    {
        $this->expectOutputString('output');

        usleep(600000);
        trigger_error('joined, of the other class', E_USER_WARNING);
        echo 'output';

        self::assertSame(E_ALL, self::$seen['joined, of the other class'] ?? null);
        self::assertArrayNotHasKey('joined, of the other class', PreviousErrorHandlerTest::$seen);
    }

    public function testAfterAnObservedYield(): void
    {
        usleep(50000);
        trigger_error('observed, of the other class', E_USER_WARNING);

        self::assertSame(E_ALL, self::$seen['observed, of the other class'] ?? null);
        self::assertArrayNotHasKey('observed, of the other class', PreviousErrorHandlerTest::$seen);
    }
}
