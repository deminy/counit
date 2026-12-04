<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\Depends;

/**
 * The most ordinary way to use an error or exception handler in a test: setUp() registers it,
 * tearDown() removes it. In the automatic approach setUp() runs on the coroutine PHPUnit runs
 * on, while the body and the relocated tearDown() run in the test's own coroutine, so the
 * handler has to change hands; see HandlerIsolation::bodyOwnsPreparationHandlers(). Every test
 * must see its own handler, and only its own, for its whole body, whatever it waits on, joined
 * or not; the only risky tests are the three whose tearDown() leaves the handlers in place,
 * with and without Swoole. Run by the compatibility workflow.
 *
 * @internal
 * @coversNothing
 */
class HandlerSetUpTest extends TestCase
{
    /**
     * @var array<string, list<string>>
     */
    public static array $seen = [];

    protected function setUp(): void
    {
        $name = $this->name();
        if (str_contains($name, 'Bystander')) {
            return;
        }

        self::$seen[$name] = [];
        set_error_handler(static function (int $number, string $message) use ($name): bool {
            HandlerSetUpTest::$seen[$name][] = $message;

            return true;
        });
        set_exception_handler(static function (\Throwable $throwable): void {});
    }

    protected function tearDown(): void
    {
        if (str_contains($this->name(), 'Bystander') || str_contains($this->name(), 'Leaks')) {
            return;
        }

        restore_error_handler();
        restore_exception_handler();
    }

    public function testObservedYield(): void
    {
        trigger_error('before', E_USER_WARNING);
        usleep(150000);
        trigger_error('after', E_USER_WARNING);

        self::assertSame(['before', 'after'], self::$seen[$this->name()]);
    }

    public function testUnobservedYield(): void
    {
        trigger_error('before', E_USER_WARNING);
        \usleep(200000);
        trigger_error('after', E_USER_WARNING);

        self::assertSame(['before', 'after'], self::$seen[$this->name()]);
    }

    public function testNoYield(): void
    {
        trigger_error('only', E_USER_WARNING);

        self::assertSame(['only'], self::$seen[$this->name()]);
    }

    public function testJoinedByAnExceptionExpectation(): void
    {
        $this->expectException(\LogicException::class);

        usleep(100000);
        trigger_error('after', E_USER_WARNING);
        self::assertSame(['after'], self::$seen[$this->name()]);

        throw new \LogicException('expected');
    }

    public function testJoinedProducer(): string
    {
        \usleep(100000);
        trigger_error('after', E_USER_WARNING);
        self::assertSame(['after'], self::$seen[$this->name()]);

        return 'produced';
    }

    #[Depends('testJoinedProducer')]
    public function testDependent(string $produced): void
    {
        usleep(50000);
        trigger_error($produced, E_USER_WARNING);

        self::assertSame(['produced'], self::$seen[$this->name()]);
    }

    public function testBodyRemovesWhatSetUpRegistered(): void
    {
        usleep(50000);
        trigger_error('after', E_USER_WARNING);
        restore_error_handler();
        restore_exception_handler();
        set_error_handler(static fn (): bool => true);
        set_exception_handler(null);

        self::assertSame(['after'], self::$seen[$this->name()]);
    }

    public function testLeaksAfterAnObservedYield(): void
    {
        usleep(50000);
        trigger_error('after', E_USER_WARNING);

        self::assertSame(['after'], self::$seen[$this->name()]);
    }

    public function testLeaksAfterAnUnobservedYield(): void
    {
        \usleep(50000);
        trigger_error('after', E_USER_WARNING);

        self::assertSame(['after'], self::$seen[$this->name()]);
    }

    public function testLeaksWhenJoined(): void
    {
        $this->expectException(\LogicException::class);

        usleep(50000);
        trigger_error('after', E_USER_WARNING);
        self::assertSame(['after'], self::$seen[$this->name()]);

        throw new \LogicException('expected');
    }

    public function testBystander(): void
    {
        usleep(100000);
        // Nobody's handler takes this: PHPUnit records the warning.
        trigger_error('bystander', E_USER_WARNING);
        usleep(200000);

        self::assertSame([], array_filter(self::$seen, static fn (array $messages): bool => in_array('bystander', $messages, true)));
    }
}
