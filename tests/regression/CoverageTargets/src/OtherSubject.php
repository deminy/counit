<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets;

/**
 * The second coverage subject of the fixtures in this directory: the class a test names as its
 * coverage target while it, or a test running next to it, also runs Subject's code.
 *
 * @internal
 */
final class OtherSubject
{
    public static function twice(int $n): int
    {
        return $n * 2;
    }
}
