<?php

declare(strict_types=1);

namespace Deminy\Counit;

class Exception extends \Exception
{
    /**
     * For a Swoole\Coroutine::create() call that returned false: nothing ran, and nothing will.
     * Swoole has raised a warning with the reason (e.g. the max_coroutine limit is reached).
     *
     * @internal
     */
    public static function coroutineNotCreated(): self
    {
        return new self('The coroutine could not be created; see the warning Swoole raised for the reason.');
    }
}
