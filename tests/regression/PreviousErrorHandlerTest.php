<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;

/**
 * An error handler registered before a test is prepared -- here in setUpBeforeClass(); a
 * bootstrap script, an extension or an auto_prepend_file are the same to PHPUnit -- still
 * receives what the test triggers after its first yield, exactly as under PHPUnit: as of
 * PHPUnit 13.2 PHPUnit's own handler forwards every error to it and then records the issue,
 * before that (and for a #[WithoutErrorHandler] test) PHPUnit's handler steps aside and the
 * registered one is the only one called. Every test asserts what the class's handler saw, so the
 * fixture passes with and without Swoole; only the summary depends on the release. It is run
 * together with PreviousErrorHandlerOtherTest, which has a handler of its own registered when
 * testResumesWhileAnotherClassRuns() triggers its warning (testResumesAfterTheLastTest() does
 * so after every class is done): `Tests: 9, Assertions: 18, Warnings: 8.` as of PHPUnit 13.2,
 * `OK (9 tests, 18 assertions)` before. PHPUnit 13.2.0 to 13.2.3 forward without putting the
 * error reporting level back (fixed in 13.2.4): the levels asserted here fail on them, under
 * plain PHPUnit as well. See Diagnostics. Run by the compatibility workflow.
 *
 * @internal
 * @coversNothing
 */
class PreviousErrorHandlerTest extends TestCase
{
    /**
     * @var array<string, int> message => the error reporting level the handler observed
     */
    public static array $seen = [];

    public static function setUpBeforeClass(): void
    {
        set_error_handler(static function (int $number, string $message): bool {
            PreviousErrorHandlerTest::$seen[$message] = error_reporting();

            if ($message === 'handler throws') {
                throw new \RuntimeException('thrown by the handler of the class');
            }

            return true;
        });
    }

    public static function tearDownAfterClass(): void
    {
        restore_error_handler();
    }

    public function testBeforeAndAfterAnObservedYield(): void
    {
        trigger_error('observed, before', E_USER_WARNING);
        usleep(50000);
        trigger_error('observed, after', E_USER_WARNING);

        // The handler observes the level PHPUnit masks while its own handler is enabled.
        self::assertSame(E_ALL, self::$seen['observed, before'] ?? null);
        self::assertSame(E_ALL, self::$seen['observed, after'] ?? null);
        self::assertArrayNotHasKey('observed, after', PreviousErrorHandlerOtherTest::$seen);
    }

    public function testAfterAnUnobservedYield(): void
    {
        // Fully qualified: not observable, like a wait on network or database IO.
        \usleep(60000);
        trigger_error('unobserved, after', E_USER_WARNING);

        self::assertSame(E_ALL, self::$seen['unobserved, after'] ?? null);
    }

    #[WithoutErrorHandler]
    public function testWithoutPhpunitsErrorHandler(): void
    {
        usleep(70000);
        trigger_error('without error handler, after', E_USER_WARNING);

        self::assertSame(E_ALL, self::$seen['without error handler, after'] ?? null);
    }

    public function testJoined(): void
    {
        $this->expectOutputString('output');

        usleep(80000);
        trigger_error('joined, after', E_USER_WARNING);
        echo 'output';

        self::assertSame(E_ALL, self::$seen['joined, after'] ?? null);
    }

    public function testHandlerThrows(): void
    {
        usleep(90000);

        // The handler runs before PHPUnit records the issue: no warning is counted for this.
        try {
            trigger_error('handler throws', E_USER_WARNING);
            self::fail('The handler of the class was not called.');
        } catch (\RuntimeException $e) {
            self::assertSame('thrown by the handler of the class', $e->getMessage());
        }

        @trigger_error('suppressed, after', E_USER_WARNING);
        self::assertSame(0, (self::$seen['suppressed, after'] ?? E_ALL) & E_USER_WARNING);
    }

    public function testResumesWhileAnotherClassRuns(): void
    {
        usleep(400000);
        trigger_error('while another class runs', E_USER_WARNING);

        self::assertSame(E_ALL, self::$seen['while another class runs'] ?? null);
        self::assertArrayNotHasKey('while another class runs', PreviousErrorHandlerOtherTest::$seen);
    }

    public function testResumesAfterTheLastTest(): void
    {
        usleep(900000);
        trigger_error('after the last test', E_USER_WARNING);

        self::assertSame(E_ALL, self::$seen['after the last test'] ?? null);
        self::assertArrayNotHasKey('after the last test', PreviousErrorHandlerOtherTest::$seen);
    }
}
