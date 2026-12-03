<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Regression guard for expectUserDeprecationMessage(), expectUserDeprecationMessageMatches() and
 * expectErrorLog(): PHPUnit verifies them when the test method returns -- under counit, the
 * body's first yield -- so a deprecation triggered or a line logged only after a sleep failed the
 * test although the body did what was expected. A test with such an expectation is joined at its
 * first yield (see DiagnosticExpectations). Two tests fail on purpose: an expectation that is
 * never met must still fail. Run by the compatibility workflow, which asserts the same output
 * with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class DiagnosticExpectationTest extends TestCase
{
    public function testDeprecationAfterYield(): void
    {
        $this->expectUserDeprecationMessage('late deprecation');
        sleep(1);
        @trigger_error('late deprecation', E_USER_DEPRECATED);
    }

    public function testDeprecationPatternAfterYield(): void
    {
        $this->expectUserDeprecationMessageMatches('/^late de.+tion$/');
        sleep(1);
        @trigger_error('late deprecation', E_USER_DEPRECATED);
    }

    public function testDeprecationWithoutYield(): void
    {
        $this->expectUserDeprecationMessage('early deprecation');
        @trigger_error('early deprecation', E_USER_DEPRECATED);
    }

    public function testDeprecationNeverTriggered(): void
    {
        $this->expectUserDeprecationMessage('deprecation that is never triggered');
        sleep(1);
        self::assertTrue(true);
    }

    /**
     * @param non-empty-string $message
     */
    #[DataProvider('messages')]
    public function testDeprecationWithDataSet(string $message): void
    {
        $this->expectUserDeprecationMessage($message);
        sleep(1);
        @trigger_error($message, E_USER_DEPRECATED);
    }

    /**
     * @return array<string, array{non-empty-string}>
     */
    public static function messages(): array
    {
        return ['first' => ['first deprecation'], 'second' => ['second deprecation']];
    }

    public function testErrorLogAfterYield(): void
    {
        $this->expectErrorLog();
        sleep(1);
        error_log('late log line');
    }

    public function testErrorLogWithoutYield(): void
    {
        $this->expectErrorLog();
        error_log('early log line');
    }

    public function testErrorLogNeverCalled(): void
    {
        $this->expectErrorLog();
        sleep(1);
        self::assertTrue(true);
    }

    public function testWithoutExpectation(): void
    {
        sleep(1);
        self::assertTrue(true);
    }
}
