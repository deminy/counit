<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\Depends;

/**
 * Regression guard for the progress marker of a late verdict in a run that SIGINT ended early
 * (PHPUnit 13.2+). The second test is joined (it is a #[Depends] producer), so the signal
 * arrives before the third one was started: PHPUnit's progress printer has printed two markers
 * of three. The first test's failure is reported after the run, and its `F` would be "the last
 * test" for the printer, which then pads the line up to its width -- a width LateProgress has
 * set to PHP_INT_MAX to keep the printer from counting the trailing markers, so the run died
 * with a PHP fatal error in place of its summary. Run by the compatibility workflow, which
 * sends SIGINT two seconds into the second test.
 *
 * @internal
 * @coversNothing
 */
class InterruptLateVerdictTest extends TestCase
{
    public function testFailsAfterYield(): void
    {
        sleep(4);
        self::fail('late failure in an interrupted run');
    }

    public function testProducerIsInterrupted(): int
    {
        // The workflow waits for this line (the one InterruptTest's third test prints).
        fwrite(STDERR, 'the third test is running' . PHP_EOL);
        sleep(20);
        self::assertTrue(true);

        return 1;
    }

    #[Depends('testProducerIsInterrupted')]
    public function testConsumerIsNeverStarted(int $value): void
    {
        self::assertSame(1, $value);
    }
}
