<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\HookSwitch;

use PHPUnit\Event\TestRunner\ChildProcessFinished;
use PHPUnit\Event\TestRunner\ChildProcessFinishedSubscriber;
use PHPUnit\Event\TestRunner\ChildProcessStarted;
use PHPUnit\Event\TestRunner\ChildProcessStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Reports, on STDERR, whether Swoole's coroutine hooks are on while PHPUnit waits for a child
 * process and after it has it. Registered after CounitExtension by
 * tests/regression/hook-switch/phpunit.xml, so its subscribers see what counit's left behind;
 * see Helper::suspendCoroutineHooks(). The compatibility workflow asserts the lines.
 *
 * @internal
 */
final class HookFlagsProbe implements Extension
{
    #[\Override]
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber(new class implements ChildProcessStartedSubscriber {
            #[\Override]
            public function notify(ChildProcessStarted $event): void
            {
                HookFlagsProbe::report('while PHPUnit waits for a child process');
            }
        });
        $facade->registerSubscriber(new class implements ChildProcessFinishedSubscriber {
            #[\Override]
            public function notify(ChildProcessFinished $event): void
            {
                HookFlagsProbe::report('after the wait for a child process');
            }
        });
    }

    public static function report(string $when): void
    {
        if (!extension_loaded('swoole') || \Swoole\Coroutine::getCid() === -1) {
            return;
        }

        fwrite(STDERR, sprintf('coroutine hooks %s: %s' . PHP_EOL, $when, \Swoole\Runtime::getHookFlags() === 0 ? 'off' : 'on'));
    }
}
