<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Regression guard for onNotSuccessfulTest(): PHPUnit calls the hook once for every test that
 * fails, errors, skips or goes incomplete -- not for an exception of a registered failure type --
 * with the Throwable that decided the verdict. A verdict reached only after the test's first
 * yield is replayed as an event once the test object is done, so the hook used to be skipped for
 * exactly those tests; counit now calls it inside the test's coroutine (see NotSuccessfulHook).
 * A verdict reached before the first yield, and one of a joined test (the exception
 * expectation), stay native and must not call the hook a second time. The hook writes one line
 * per call to STDERR; the compatibility workflow asserts the same sorted lines with and without
 * Swoole.
 *
 * @internal
 * @coversNothing
 */
class OnNotSuccessfulHookTest extends TestCase
{
    protected function setUp(): void
    {
        $this->registerFailureType(OnNotSuccessfulHookDomainFailure::class);
    }

    protected function tearDown(): void
    {
        if ($this->name() === 'testTearDownErrorsAfterYield') {
            throw new \RuntimeException('tearDown() error');
        }
    }

    public function testPassesAfterYield(): void
    {
        sleep(1);
        self::assertTrue(true);
    }

    public function testFailsBeforeYield(): void
    {
        self::fail('failure before the yield');
    }

    public function testFailsAfterYield(): void
    {
        self::assertTrue(true);
        sleep(1);
        self::fail('failure after the yield');
    }

    public function testErrorsAfterYield(): void
    {
        self::assertTrue(true);
        sleep(1);

        throw new \RuntimeException('error after the yield');
    }

    public function testSkipsAfterYield(): void
    {
        sleep(1);
        self::markTestSkipped('skip after the yield');
    }

    public function testIncompleteAfterYield(): void
    {
        sleep(1);
        self::markTestIncomplete('incomplete after the yield');
    }

    public function testTearDownErrorsAfterYield(): void
    {
        sleep(1);
        self::assertTrue(true);
    }

    public function testRegisteredFailureAfterYield(): void
    {
        self::assertTrue(true);
        sleep(1);

        throw new OnNotSuccessfulHookDomainFailure('registered failure after the yield');
    }

    public function testUnexpectedExceptionAfterYield(): void
    {
        $this->expectException(\LogicException::class);
        sleep(1);

        throw new \RuntimeException('unexpected exception after the yield');
    }

    #[DataProvider('provideDataSets')]
    public function testDataSetFailsAfterYield(bool $shouldFail): void
    {
        self::assertTrue(true);
        sleep(1);
        if ($shouldFail) {
            self::fail('data-set failure after the yield');
        }
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function provideDataSets(): array
    {
        return ['passing' => [false], 'failing' => [true]];
    }

    protected function onNotSuccessfulTest(\Throwable $t): never
    {
        fwrite(STDERR, sprintf("onNotSuccessfulTest(%s): %s\n", $this->nameWithDataSet(), $t::class));

        parent::onNotSuccessfulTest($t);
    }
}

final class OnNotSuccessfulHookDomainFailure extends \RuntimeException
{
}
