<?php

declare(strict_types=1);

namespace Deminy\Counit;

/**
 * Tells HandlerIsolation when a stand-in handler leaves its stack.
 *
 * PHP offers no way to observe restore_error_handler()/restore_exception_handler(). But it
 * frees the handler it pops at once, and with it what the handler alone refers to: an object of
 * this class is captured by one stand-in closure and by nothing else, so its destructor runs
 * inside the restore call, on the coroutine that made it. See HandlerIsolation::adopt().
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class HandlerSlot
{
    /**
     * @param 'error'|'exception' $kind
     */
    public function __construct(public readonly string $kind)
    {
    }

    public function __destruct()
    {
        HandlerIsolation::standInReleased($this->kind);
    }
}
