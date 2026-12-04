<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\AssertionFailedError;

/**
 * Regression guard for transformException(): PHPUnit passes an error that reaches it from the
 * test method through this template method and reports what it returns -- in the listing, in the
 * reports and to onNotSuccessfulTest(). A failure, a skip and an exception of a registered
 * failure type are not passed through it. An error thrown only after the test's first yield is
 * reported by counit (see LateFailures), which used to list the original exception; it now goes
 * through the test's override first. What the override returns is reported as an error whatever
 * its class, an assertion failure included. The hook writes one line per call to STDERR; the
 * compatibility workflow asserts the same summary and the same sorted lines with and without
 * Swoole.
 *
 * @internal
 * @coversNothing
 */
class TransformExceptionTest extends TestCase
{
    protected function setUp(): void
    {
        $this->registerFailureType(TransformExceptionDomainFailure::class);
    }

    public function testErrorBeforeYield(): void
    {
        self::assertTrue(true);

        throw new \DomainException('error before the yield');
    }

    public function testErrorAfterYield(): void
    {
        self::assertTrue(true);
        sleep(1);

        throw new \DomainException('error after the yield');
    }

    public function testFailureAfterYield(): void
    {
        self::assertTrue(true);
        sleep(1);
        self::fail('failure after the yield');
    }

    public function testSkipAfterYield(): void
    {
        self::assertTrue(true);
        sleep(1);
        self::markTestSkipped('skip after the yield');
    }

    public function testRegisteredFailureAfterYield(): void
    {
        self::assertTrue(true);
        sleep(1);

        throw new TransformExceptionDomainFailure('registered failure after the yield');
    }

    public function testErrorTransformedIntoAFailureAfterYield(): void
    {
        self::assertTrue(true);
        sleep(1);

        throw new \LengthException('error that is transformed into an assertion failure');
    }

    protected function transformException(\Throwable $t): \Throwable
    {
        if ($t instanceof \LengthException) {
            return new AssertionFailedError('transformed into a failure: ' . $t->getMessage(), 0, $t);
        }

        return new \RuntimeException('transformed: ' . $t->getMessage(), 0, $t);
    }

    protected function onNotSuccessfulTest(\Throwable $t): never
    {
        fwrite(STDERR, sprintf("onNotSuccessfulTest(%s): %s: %s\n", $this->name(), $t::class, $t->getMessage()));

        parent::onNotSuccessfulTest($t);
    }
}

final class TransformExceptionDomainFailure extends \RuntimeException
{
}
