<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use Deminy\Counit\TestCase;

/**
 * Regression guard for an expectation a test registers only after its first yield -- fetch a
 * fixture, then expectException(), then make the call that must throw. PHPUnit verifies
 * expectations when the test method returns: under counit, at the body's first yield, when such
 * an expectation does not exist yet. It was never verified: a test whose expected exception never
 * came, whose output differed or whose deprecation was never triggered passed, and an expected
 * exception that did come was reported as the test's error. counit now makes PHPUnit's
 * verification when the body ends (see LateExpectations). Seven tests fail on purpose. Run by the
 * compatibility workflow, which asserts the same output with and without Swoole.
 *
 * @internal
 * @coversNothing
 */
class LateExpectationTest extends TestCase
{
    /**
     * The after-test hooks follow the verification. Nothing is counted for the two tests whose
     * output differs: PHPUnit 13.0 does not call tearDown() after a failed output expectation.
     */
    protected function tearDown(): void
    {
        if (!str_ends_with($this->name(), 'Differs')) {
            self::assertNotSame('', $this->name());
        }

        // PHPUnit has verified the test by now: what is registered here is never verified.
        if ($this->name() === 'testExpectationsOfTearDown') {
            $this->expectException(\RuntimeException::class);
            $this->expectOutputString('output that is never compared');
        }
    }

    public function testExceptionThrown(): void
    {
        sleep(1);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('late throw');

        throw new \RuntimeException('late throw');
    }

    public function testExceptionNeverThrown(): void
    {
        sleep(1);
        $this->expectException(\RuntimeException::class);
        self::assertTrue(true);
    }

    public function testExceptionOfAnotherClass(): void
    {
        sleep(1);
        $this->expectException(\RuntimeException::class);

        throw new \LogicException('another class');
    }

    public function testExceptionMessageNeverThrown(): void
    {
        sleep(1);
        $this->expectExceptionMessage('never thrown');
        self::assertTrue(true);
    }

    public function testExceptionObjectThrownAfterAnotherYield(): void
    {
        sleep(1);
        $this->expectExceptionObject(new \DomainException('late object', 7));
        sleep(1);

        throw new \DomainException('late object', 7);
    }

    public function testOutputMatches(): void
    {
        echo 'early ';
        sleep(1);
        $this->expectOutputString('early late');
        echo 'late';
    }

    public function testOutputDiffers(): void
    {
        sleep(1);
        $this->expectOutputString('expected');
        echo 'actual';
    }

    public function testOutputPatternDiffers(): void
    {
        sleep(1);
        $this->expectOutputRegex('/^expected/');
        echo 'actual pattern';
    }

    public function testDeprecationTriggered(): void
    {
        sleep(1);
        $this->expectUserDeprecationMessage('late deprecation');
        @trigger_error('late deprecation', E_USER_DEPRECATED);
    }

    /**
     * PHPUnit empties its own collector whenever another test starts. Here that happens between
     * the deprecation and the end of the body: the next test is joined, and the tests after it
     * start when it has finished.
     */
    public function testDeprecationPatternTriggeredLongBeforeTheEnd(): void
    {
        usleep(100000);
        $this->expectUserDeprecationMessageMatches('/^early late de.+tion$/');
        @trigger_error('early late deprecation', E_USER_DEPRECATED);
        sleep(2);
        self::assertTrue(true);
    }

    public function testJoinedMeanwhile(): void
    {
        $this->expectException(\RuntimeException::class);
        sleep(1);

        throw new \RuntimeException('expected before the first yield');
    }

    public function testDeprecationNeverTriggered(): void
    {
        sleep(1);
        $this->expectUserDeprecationMessage('deprecation that is never triggered');
        self::assertTrue(true);
    }

    /**
     * PHPUnit verifies the deprecations of a test whose expected exception came as well.
     */
    public function testExceptionThrownButDeprecationNeverTriggered(): void
    {
        sleep(1);
        $this->expectUserDeprecationMessage('deprecation missing beside the exception');
        $this->expectException(\RuntimeException::class);

        throw new \RuntimeException('late throw');
    }

    /**
     * A Counit::defer() cleanup runs inside the test method, so PHPUnit takes what it throws for
     * what the test method threw.
     */
    public function testExceptionThrownByADeferredCleanup(): void
    {
        sleep(1);
        $this->expectException(\RuntimeException::class);
        Counit::defer(static function (): void {
            throw new \RuntimeException('thrown by a cleanup');
        });
    }

    public function testExpectationsOfTearDown(): void
    {
        sleep(1);
        self::assertTrue(true);
    }

    /**
     * What the test triggered before its first yield counts for an expectation registered after
     * it.
     */
    public function testDeprecationTriggeredBeforeTheFirstYield(): void
    {
        @trigger_error('deprecation before the first yield', E_USER_DEPRECATED);
        sleep(1);
        $this->expectUserDeprecationMessage('deprecation before the first yield');
    }
}
