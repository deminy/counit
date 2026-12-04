<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\Depends;

/**
 * The progress marker of a diagnostic triggered after a yield goes where PHPUnit prints it in
 * blocking mode whenever counit can tell: the first test is joined (it is a #[Depends]
 * producer), so PHPUnit is still running it when its deprecation is triggered and prints its
 * `D` in the test's place in the progress line. Only the second test, which PHPUnit reported at
 * its first yield, gets its `W` after the progress line (see LateProgress). Run by the
 * compatibility workflow.
 *
 * @internal
 * @coversNothing
 */
class PostYieldDiagnosticsJoinedTest extends TestCase
{
    public function testJoinedProducerTriggersDeprecation(): int
    {
        usleep(50000);
        trigger_error('deprecation of a joined test', E_USER_DEPRECATED);
        self::assertTrue(true);

        return 1;
    }

    #[Depends('testJoinedProducerTriggersDeprecation')]
    public function testConsumerTriggersWarning(int $value): void
    {
        usleep(50000);
        trigger_error('warning after the first yield', E_USER_WARNING);
        self::assertSame(1, $value);
    }
}
