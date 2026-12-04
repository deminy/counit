<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * More late verdicts than a progress line holds: the markers appended after the progress line
 * must not be counted as tests. PHPUnit's progress printer prints "n / total (x%)" whenever a
 * line of markers is full, which ran up to "126 / 90 (140%)" before LateProgress stopped it. Run
 * by the compatibility workflow.
 *
 * @internal
 * @coversNothing
 */
class LateVerdictManyTest extends TestCase
{
    #[DataProvider('numbers')]
    public function testFailsOrSkipsAfterYield(int $number): void
    {
        usleep(10000);

        if ($number % 3 === 0) {
            self::markTestSkipped('every third one');
        }

        self::assertSame(-1, $number);
    }

    /**
     * @return iterable<array{int}>
     */
    public static function numbers(): iterable
    {
        for ($i = 0; $i < 90; $i++) {
            yield [$i];
        }
    }
}
