<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * To test that a test body sees the error_reporting() level of the code that started it.
 *
 * PHPUnit masks the level while a test runs, so that PHP stays quiet about a diagnostic PHPUnit's
 * own error handler has recorded. As of Swoole 6.3 every coroutine has its own level and a new one
 * no longer starts with its creator's, so counit hands the level over: without that, the body runs
 * with the unmasked level and PHP prints every recorded deprecation, warning and notice raw.
 *
 * @internal
 * @coversNothing
 */
class ErrorReportingAutomaticTest extends TestCase
{
    private int $levelInSetUp;

    protected function setUp(): void
    {
        // Outside the test's coroutine: the level PHPUnit has masked for this test.
        $this->levelInSetUp = error_reporting();
    }

    public function testBodySeesTheLevelOfSetUp(): void
    {
        self::assertSame($this->levelInSetUp, error_reporting());
    }
}
