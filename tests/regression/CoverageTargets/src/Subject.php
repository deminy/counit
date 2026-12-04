<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets;

/**
 * Coverage subject of the fixtures in this directory: one method the tests call before their
 * first yield, one they call only after it, one never called (it keeps the expected numbers
 * below 100%, so that over-collection shows too).
 *
 * @internal
 */
final class Subject
{
    public static function beforeYield(int $n): int
    {
        $x = $n + 1;
        return $x * 2;
    }

    public static function afterYield(int $n): int
    {
        $x = $n + 3;
        $y = $x * 4;
        return $y - 1;
    }

    public static function neverCalled(): int
    {
        $a = 1;
        $b = 2;

        return $a + $b;
    }
}
