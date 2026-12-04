<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\Counit;
use PHPUnit\Framework\TestCase;

/**
 * The manual-approach twin of LateExpectationTest: an expectation a test registers only after
 * its first yield -- fetch a fixture, then expectException(), then make the call that must throw. PHPUnit verifies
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
class LateExpectationManualTest extends TestCase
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
        Counit::create(function (): void {
            Counit::sleep(1);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('late throw');

            throw new \RuntimeException('late throw');
        }, 1);
    }

    public function testExceptionNeverThrown(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            $this->expectException(\RuntimeException::class);
            self::assertTrue(true);
        }, 1);
    }

    public function testExceptionOfAnotherClass(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            $this->expectException(\RuntimeException::class);

            throw new \LogicException('another class');
        }, 1);
    }

    public function testExceptionMessageNeverThrown(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            $this->expectExceptionMessage('never thrown');
            self::assertTrue(true);
        }, 1);
    }

    public function testExceptionObjectThrownAfterAnotherYield(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            $this->expectExceptionObject(new \DomainException('late object', 7));
            Counit::sleep(1);

            throw new \DomainException('late object', 7);
        }, 1);
    }

    public function testOutputMatches(): void
    {
        Counit::create(function (): void {
            echo 'early ';
            Counit::sleep(1);
            $this->expectOutputString('early late');
            echo 'late';
        }, 1);
    }

    public function testOutputDiffers(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            $this->expectOutputString('expected');
            echo 'actual';
        }, 1);
    }

    public function testOutputPatternDiffers(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            $this->expectOutputRegex('/^expected/');
            echo 'actual pattern';
        }, 1);
    }

    public function testDeprecationTriggered(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            $this->expectUserDeprecationMessage('late deprecation');
            @trigger_error('late deprecation', E_USER_DEPRECATED);
        }, 1);
    }

    /**
     * PHPUnit empties its own collector whenever another test starts. Here that happens between
     * the deprecation and the end of the body: the next test is joined, and the tests after it
     * start when it has finished.
     */
    public function testDeprecationPatternTriggeredLongBeforeTheEnd(): void
    {
        Counit::create(function (): void {
            usleep(100000);
            $this->expectUserDeprecationMessageMatches('/^early late de.+tion$/');
            @trigger_error('early late deprecation', E_USER_DEPRECATED);
            Counit::sleep(2);
            self::assertTrue(true);
        }, 1);
    }

    public function testJoinedMeanwhile(): void
    {
        Counit::create(function (): void {
            $this->expectException(\RuntimeException::class);
            Counit::sleep(1);

            throw new \RuntimeException('expected before the first yield');
        }, 1);
    }

    public function testDeprecationNeverTriggered(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            $this->expectUserDeprecationMessage('deprecation that is never triggered');
            self::assertTrue(true);
        }, 1);
    }

    /**
     * PHPUnit verifies the deprecations of a test whose expected exception came as well.
     */
    public function testExceptionThrownButDeprecationNeverTriggered(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            $this->expectUserDeprecationMessage('deprecation missing beside the exception');
            $this->expectException(\RuntimeException::class);

            throw new \RuntimeException('late throw');
        }, 1);
    }

    /**
     * A Counit::defer() cleanup runs inside the test method, so PHPUnit takes what it throws for
     * what the test method threw.
     */
    public function testExceptionThrownByADeferredCleanup(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            $this->expectException(\RuntimeException::class);
            Counit::defer(static function (): void {
                throw new \RuntimeException('thrown by a cleanup');
            });
        }, 1);
    }

    public function testExpectationsOfTearDown(): void
    {
        Counit::create(function (): void {
            Counit::sleep(1);
            self::assertTrue(true);
        }, 1);
    }

    /**
     * What the test triggered before its first yield counts for an expectation registered after
     * it.
     */
    public function testDeprecationTriggeredBeforeTheFirstYield(): void
    {
        Counit::create(function (): void {
            @trigger_error('deprecation before the first yield', E_USER_DEPRECATED);
            Counit::sleep(1);
            $this->expectUserDeprecationMessage('deprecation before the first yield');
        }, 1);
    }

    /**
     * The second call is joined for its expectations, so the test method returns after its body
     * and PHPUnit verifies them. The first coroutine, still in flight then, must not verify them
     * again when it ends: it throws nothing and prints nothing.
     */
    public function testExpectationsOfAJoinedSecondCoroutine(): void
    {
        Counit::create(function (): void {
            Counit::sleep(2);
            self::assertTrue(true);
        }, 1);

        Counit::create(function (): void {
            $this->expectException(\RuntimeException::class);
            $this->expectOutputString('printed by the second coroutine');
            $this->expectUserDeprecationMessage('triggered by the second coroutine');
            echo 'printed by the second coroutine';
            Counit::sleep(1);
            @trigger_error('triggered by the second coroutine', E_USER_DEPRECATED);

            throw new \RuntimeException('thrown by the second coroutine');
        });
    }
}
