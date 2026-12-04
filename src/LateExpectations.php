<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Constraint\Exception as ExceptionConstraint;
use PHPUnit\Framework\Constraint\ExceptionCode;
use PHPUnit\Framework\Constraint\ExceptionMessage;
use PHPUnit\Framework\Constraint\ExceptionMessageRegularExpression;
use PHPUnit\Framework\Exception as PhpunitException;
use PHPUnit\Framework\TestCase as BaseTestCase;
use PHPUnit\Framework\Warning;

/**
 * Verifies what a manual-approach test registered only AFTER its callable's first yield.
 *
 * A manual-approach test's runBare() is PHPUnit's own and runs on the main coroutine: it checks
 * the exception expectation, verifies the mock objects, throws the collected warnings and
 * compares the output the moment the test method returns -- the callable's first yield. What is
 * registered before that yield makes Counit::create() join the body (see ExceptionExpectations,
 * MockExpectations and the output join there), so PHPUnit verifies a finished body natively.
 * What is registered after it was never looked at again:
 *
 *  - expectException() and friends: a body that never threw PASSED, and one that threw the
 *    expected exception was reported as an error;
 *  - a mock created after the yield: its expects() was never verified, so an unmet expectation
 *    passed (flagged risky at most);
 *  - addWarning(): the warning was lost without a trace;
 *  - expectOutputString()/expectOutputRegex(): never compared, and the output went to the
 *    terminal.
 *
 * bodyFinished() runs inside the test's coroutine once the callable has finished, in the order
 * runBare() uses -- exception expectation, mock objects, warnings, output -- and returns the
 * test's verdict: null for a pass, or the Throwable Counit::create() then defers like any other
 * late verdict (onNotSuccessfulTest(), late reporting, the JUnit correction all apply). The
 * assertions PHPUnit counts for these checks are counted here too, on the static counter, so the
 * run's total matches a blocking run.
 *
 * Two rules keep a test from being verified twice, or too early:
 *
 *  - Only what PHPUnit's own verification has not seen is verified. testEnded() (called from
 *    AssertionCountListener::endTest(), the first seam after runBare()) records what the test
 *    had registered by then: an expectation or a warning the test method itself registers after
 *    its Counit::create() call is PHPUnit's to verify, and it did. A body that finishes before
 *    its test has ended (the test method waited for it) is left to PHPUnit altogether.
 *  - A test that calls Counit::create() several times is verified when the LAST of its
 *    coroutines finishes: an expectation one body registers can be met by a body, or by a part
 *    of the same body, that runs later. An expected exception is the exception: it is checked
 *    in the coroutine that throws, whose Throwable it is; and once one of the coroutines has a
 *    verdict, the test has it and nothing more is verified.
 *
 * Only for a body that yielded and is not joined; everything else stays PHPUnit's own
 * verification. The automatic approach needs none of this on this branch: its whole runBare()
 * runs inside the coroutine.
 *
 * The exception check mirrors TestCase::runTest() through the public getters and the public
 * constraint classes. Mocks, warnings and the output expectation are private properties of
 * PHPUnit's TestCase: each is reflected on that class, and a failure skips that one check and
 * says so once (Helper::notice()).
 *
 * Known residuals:
 *  - a test with several coroutines has its output compared in the order the coroutines
 *    finish, and only from the moment the expectation exists: what a coroutine that finished
 *    before it was registered printed has gone to the terminal;
 *  - a warning added after the yield by a test that also added one before it is not reported a
 *    second time: PHPUnit already recorded the test as a warning;
 *  - Prophecy predictions and setOutputCallback() are not covered;
 *  - a mock the body creates while the test's tearDown() itself waits at a yield (IO in
 *    tearDown()) is taken for one of tearDown()'s own: it is neither verified nor counted, so
 *    an unmet expectation on it passes, as it did before this class existed (a violated
 *    never() still fails, at the call);
 *  - PHPUnit 8.5/9.6 check expectError() against two constraints, so that a PHP \Error is
 *    accepted too; this check uses the one constraint of the older releases: an expectError()
 *    registered late counts one assertion fewer there, and a PHP \Error fails it.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class LateExpectations
{
    /**
     * @var array<string, \ReflectionProperty|null>
     */
    private static $properties = [];

    /**
     * Per test (spl_object_id()): the number of its Counit::create() coroutines still running.
     *
     * @var array<int, int>
     */
    private static $inFlight = [];

    /**
     * Per test with coroutines in flight when it ended: what PHPUnit's own verification covered.
     *
     * @var array<int, array{exception: bool, output: bool, warnings: int, mocks: array<int, object>}>
     */
    private static $ended = [];

    /**
     * Per test: 'exception' once its exception expectation has been checked, 'verdict' once one
     * of its coroutines has produced a verdict.
     *
     * @var array<int, array<string, true>>
     */
    private static $verified = [];

    /**
     * Per test: the output of the coroutines that finished before the last one, kept for a late
     * output expectation.
     *
     * @var array<int, string>
     */
    private static $output = [];

    /**
     * A manual-approach test's Counit::create() coroutine is about to run its callable.
     */
    public static function bodyStarted(BaseTestCase $test): void
    {
        $key                  = spl_object_id($test);
        self::$inFlight[$key] = (self::$inFlight[$key] ?? 0) + 1;
    }

    /**
     * PHPUnit has finished (and verified) a test: called from AssertionCountListener::endTest().
     * Records, for a manual-approach test with coroutines still in flight, what that
     * verification covered.
     */
    public static function testEnded(BaseTestCase $test): void
    {
        $key = spl_object_id($test);
        if (!isset(self::$inFlight[$key])) {
            return;
        }

        $warnings          = self::read($test, 'warnings');
        self::$ended[$key] = [
            'exception' => ExceptionExpectations::isRegisteredFor($test),
            'output'    => self::hasOutputExpectation($test),
            'warnings'  => is_array($warnings) ? count($warnings) : 0,
            // runBare() emptied the registry before tearDown(): what it holds now was created
            // there, and PHPUnit never verifies such a mock.
            'mocks'     => MockExpectations::registeredFor($test),
        ];
    }

    /**
     * A manual-approach test's Counit::create() coroutine has run its callable.
     *
     * @param \Throwable|null $thrown what the callable threw, if anything
     * @param int|null $outputHandle the OutputCapture handle of the coroutine
     * @param bool $late whether the body yielded and is not joined: PHPUnit is not waiting for it
     * @return \Throwable|null the coroutine's verdict: null when it passes
     */
    public static function bodyFinished(BaseTestCase $test, ?\Throwable $thrown, ?int $outputHandle, bool $late): ?\Throwable
    {
        $key  = spl_object_id($test);
        $last = !isset(self::$inFlight[$key]) || --self::$inFlight[$key] <= 0;

        try {
            // Not late, or the test has not ended: PHPUnit's own verification is still to come.
            if (!$late || !isset(self::$ended[$key]) || isset(self::$verified[$key]['verdict'])) {
                return $thrown;
            }

            $thrown = self::verify($test, $key, self::$ended[$key], $thrown, $outputHandle, $last);
            if ($thrown !== null) {
                self::$verified[$key]['verdict'] = true;
            }

            return $thrown;
        } finally {
            if ($last) {
                // Object ids are reused: nothing may outlive the test's last coroutine.
                unset(self::$inFlight[$key], self::$ended[$key], self::$verified[$key], self::$output[$key]);
            }
        }
    }

    /**
     * Counts one assertion on PHPUnit's static counter, where runTest() and verifyMockObjects()
     * count on the test object: PHPUnit has harvested that already.
     */
    public static function countAssertion(): void
    {
        Assert::assertTrue(true); // @phpstan-ignore staticMethod.alreadyNarrowedType
    }

    /**
     * @param array{exception: bool, output: bool, warnings: int, mocks: array<int, object>} $ended
     */
    private static function verify(BaseTestCase $test, int $key, array $ended, ?\Throwable $thrown, ?int $outputHandle, bool $last): ?\Throwable
    {
        if (!$ended['exception'] && !isset(self::$verified[$key]['exception']) && ($thrown !== null || $last) && ExceptionExpectations::isRegisteredFor($test)) {
            self::$verified[$key]['exception'] = true;
            $thrown                            = self::verifyException($test, $thrown);
        }

        if ($thrown !== null) {
            return $thrown;
        }

        $expectsOutput = $outputHandle !== null && !$ended['output'] && self::hasOutputExpectation($test);

        if (!$last) {
            if ($expectsOutput) {
                self::$output[$key] = (self::$output[$key] ?? '') . OutputCapture::take($outputHandle);
            }

            return null;
        }

        try {
            MockExpectations::verifyLate($test, $ended['mocks']);
        } catch (\Throwable $t) {
            return $t;
        }

        $warnings = self::read($test, 'warnings');
        $warnings = is_array($warnings) ? array_filter($warnings, 'is_string') : [];
        if ($ended['warnings'] === 0 && $warnings !== []) {
            return new Warning(implode("\n", array_unique($warnings)));
        }

        return $expectsOutput ? self::verifyOutput($test, self::$output[$key] ?? '', $outputHandle) : null;
    }

    private static function hasOutputExpectation(BaseTestCase $test): bool
    {
        return method_exists($test, 'hasExpectationOnOutput') // @phpstan-ignore function.alreadyNarrowedType
            && $test->hasExpectationOnOutput();
    }

    /**
     * Mirrors TestCase::runTest(): which Throwables an expectation applies to
     * (checkExceptionExpectations()), the constraints it is checked against, and the failures for
     * a body that threw nothing.
     */
    private static function verifyException(BaseTestCase $test, ?\Throwable $thrown): ?\Throwable
    {
        try {
            $class   = $test->getExpectedException();
            $message = method_exists($test, 'getExpectedExceptionMessage') ? $test->getExpectedExceptionMessage() : null; // @phpstan-ignore function.alreadyNarrowedType
            $regExp  = method_exists($test, 'getExpectedExceptionMessageRegExp') ? $test->getExpectedExceptionMessageRegExp() : null; // @phpstan-ignore function.alreadyNarrowedType
            $code    = method_exists($test, 'getExpectedExceptionCode') ? $test->getExpectedExceptionCode() : null; // @phpstan-ignore function.alreadyNarrowedType

            if ($thrown !== null) {
                $applies = !($thrown instanceof PhpunitException);
                if (is_string($class) && (ltrim($class, '\\') === PhpunitException::class || is_subclass_of($class, PhpunitException::class))) {
                    $applies = true;
                }
                if (!$applies) {
                    return $thrown;
                }

                if ($class !== null) {
                    Assert::assertThat($thrown, new ExceptionConstraint($class));
                }
                if ($message !== null) {
                    Assert::assertThat($thrown, new ExceptionMessage($message));
                }
                if ($regExp !== null) {
                    Assert::assertThat($thrown, new ExceptionMessageRegularExpression($regExp));
                }
                if ($code !== null) {
                    Assert::assertThat($thrown, new ExceptionCode($code));
                }

                return null;
            }

            if ($class !== null) {
                Assert::assertThat(null, new ExceptionConstraint($class));
            } elseif ($message !== null) {
                self::countAssertion();

                throw new AssertionFailedError(sprintf('Failed asserting that exception with message "%s" is thrown', $message));
            } elseif ($regExp !== null) {
                self::countAssertion();

                throw new AssertionFailedError(sprintf('Failed asserting that exception with message matching "%s" is thrown', $regExp));
            } elseif ($code !== null) {
                self::countAssertion();

                throw new AssertionFailedError(sprintf('Failed asserting that exception with code "%s" is thrown', $code));
            }
        } catch (\Throwable $t) {
            return $t;
        }

        return null;
    }

    /**
     * Mirrors the end of TestCase::runBare(): the output is compared with the expectation, and
     * is not printed.
     */
    private static function verifyOutput(BaseTestCase $test, string $earlier, int $outputHandle): ?\Throwable
    {
        $regExp = self::read($test, 'outputExpectedRegex');
        $string = self::read($test, 'outputExpectedString');
        if (!is_string($regExp) && !is_string($string)) {
            // Output only retrieved for an assertion of the test's own (PHPUnit 9), or unreadable.
            return null;
        }

        $output = OutputCapture::take($outputHandle);
        if ($output === null) {
            return null;
        }
        $output = $earlier . $output;

        try {
            if (is_string($regExp)) {
                if (method_exists(Assert::class, 'assertMatchesRegularExpression')) { // @phpstan-ignore function.alreadyNarrowedType (PHPUnit 9.1+)
                    Assert::assertMatchesRegularExpression($regExp, $output);
                } else {
                    Assert::assertRegExp($regExp, $output);
                }
            } else {
                Assert::assertEquals($string, $output);
            }
        } catch (\Throwable $t) {
            return $t;
        }

        return null;
    }

    /**
     * @return mixed the value of a private property of PHPUnit's TestCase, or null when it cannot be read
     */
    private static function read(BaseTestCase $test, string $name)
    {
        if (!array_key_exists($name, self::$properties)) {
            self::$properties[$name] = null;

            try {
                // Reflected on the declaring class: a private property is invisible through a subclass.
                $property = new \ReflectionProperty(BaseTestCase::class, $name);
                if (PHP_VERSION_ID < 80100) {
                    $property->setAccessible(true);
                }
                self::$properties[$name] = $property;
            } catch (\Throwable $t) {
                Helper::notice('late-expectations', 'could not read what a manual-approach test registered after its first yield (PHPUnit\'s internals have changed); a warning or an output expectation registered there is not reported.');
            }
        }

        $property = self::$properties[$name];

        try {
            return $property !== null ? $property->getValue($test) : null;
        } catch (\Throwable $t) {
            return null;
        }
    }
}
