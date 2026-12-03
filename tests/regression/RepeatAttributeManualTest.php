<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\Attributes\Repeat;
use PHPUnit\Framework\Attributes\Retry;
use PHPUnit\Framework\TestCase;

/**
 * The manual-approach twin of RepeatAttributeTest: a #[Repeat] or #[Retry] test whose
 * Counit::create() body fails only after a yield is joined, so PHPUnit skips the remaining
 * repetitions / retries the attempt exactly as in blocking mode. Run by the compatibility
 * workflow with mode-identical assertions.
 *
 * @internal
 * @coversNothing
 */
class RepeatAttributeManualTest extends TestCase
{
    private static int $attempts = 0;

    #[Repeat(3)]
    public function testRepeatedFailsAfterYield(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);
            Counit::sleep(1);
            self::fail('fails after the yield');
        });
    }

    #[Retry(3)]
    public function testRetriedFlakyAfterYield(): void
    {
        Counit::create(function (): void {
            self::$attempts++;
            self::assertTrue(true);
            Counit::sleep(1);
            if (self::$attempts < 2) {
                self::fail('deliberate first-attempt failure after the yield');
            }
        });
    }
}
