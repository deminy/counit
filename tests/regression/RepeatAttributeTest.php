<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\Repeat;
use PHPUnit\Framework\Attributes\Retry;

/**
 * Regression guard for the #[Repeat] and #[Retry] attributes (PHPUnit 13.3+), the per-test forms
 * of --repeat/--retry. PHPUnit reads a repetition's verdict the moment it returns, to decide
 * whether to run or skip the next one (or to retry); under counit that was the body's first
 * yield, so a test failing only after it ran every repetition (three failures instead of one
 * failure and two skips, with the skipped repetitions' assertions counted) and was never
 * retried. counit now joins the repetitions/attempts of such a test -- and only of such a test:
 * no option is involved, so the run is not serialized and no notice is printed (see
 * VerdictSequencing::iteratesTest()). Run by the compatibility workflow with mode-identical
 * assertions; the step feature-detects the attributes.
 *
 * @internal
 * @coversNothing
 */
class RepeatAttributeTest extends TestCase
{
    private static int $attempts = 0;

    private static int $runs = 0;

    #[Repeat(3)]
    public function testRepeatedFailsAfterYield(): void
    {
        self::assertTrue(true);
        sleep(1);
        self::fail('fails after the yield');
    }

    #[Repeat(4, 2)]
    public function testRepeatedWithFailureThreshold(): void
    {
        self::$runs++;
        self::assertTrue(true);
        sleep(1);
        if (self::$runs >= 2) {
            self::fail('repetition ' . self::$runs . ' fails after the yield');
        }
    }

    #[Retry(3)]
    public function testRetriedFlakyAfterYield(): void
    {
        self::$attempts++;
        self::assertTrue(true);
        sleep(1);
        if (self::$attempts < 2) {
            self::fail('deliberate first-attempt failure after the yield');
        }
    }

    public function testWithoutAttribute(): void
    {
        sleep(1);
        self::assertTrue(true);
    }
}
