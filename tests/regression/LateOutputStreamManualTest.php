<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * Regression guard for the stream a manual-approach test's output is printed to when its body
 * ends after the first yield. PHPUnit has closed the test's output buffer by then, so counit
 * prints the output itself, in one batch -- and used to print it to STDOUT even in a run that
 * prints to STDERR (--stderr, or stderr="true" in the XML configuration), where blocking
 * PHPUnit writes a test's output to STDERR with everything else and nothing to STDOUT.
 *
 * Run by the compatibility workflow with and without --stderr and with
 * support/stderr.xml; `OK (2 tests, 2 assertions)` in every run and in both modes.
 * See OutputCapture::printLate().
 *
 * @internal
 * @coversNothing
 */
class LateOutputStreamManualTest extends TestCase
{
    public function testPrintsAfterYield(): void
    {
        Counit::create(function (): void {
            usleep(100000);
            echo "late output of a manual-approach test\n";
            self::assertTrue(true);
        }, 1);
    }

    public function testPrintsBeforeAndAfterYield(): void
    {
        Counit::create(function (): void {
            echo "early output of a manual-approach test\n";
            usleep(100000);
            echo "more late output\n";
            self::assertTrue(true);
        }, 1);
    }
}
