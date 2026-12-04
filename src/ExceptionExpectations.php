<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Whether a test has an exception expectation registered (expectException() and friends), and
 * PHPUnit's own verification of one, for a body PHPUnit no longer waits for (see
 * LateExpectations).
 *
 * PHPUnit keeps the expectation private on TestCase, in two different shapes across the versions
 * counit supports: a single ExceptionExpectation object with public methods (as of PHPUnit 13.4),
 * or four scalar properties and three private methods on TestCase (before). Both are resolved
 * once per process; if neither is found the probe reports "no expectation", which degrades to
 * counit's pre-existing behavior rather than breaking a run, and says so once (Helper::notice()).
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class ExceptionExpectations
{
    /**
     * PHPUnit 12.5's four private expectation properties, in declaration order.
     */
    private const SCALAR_PROPERTIES = [
        'expectedException',
        'expectedExceptionMessage',
        'expectedExceptionMessageRegExp',
        'expectedExceptionCode',
    ];

    /**
     * The verification steps of PHPUnit's runTest(), by the name of the ExceptionExpectation
     * method and of the private TestCase method that preceded it.
     */
    private const VERIFICATION_METHODS = [
        'shouldBeVerifiedFor' => 'shouldExceptionExpectationsBeVerified',
        'verify'              => 'verifyExceptionExpectations',
        'assertWasRaised'     => 'expectedExceptionWasNotRaised',
    ];

    private static ?string $mode = null;

    private static ?\ReflectionProperty $objectProperty = null;

    /**
     * @var array<string, \ReflectionMethod> the scalar shape's private TestCase methods, by the
     *                                       name of the ExceptionExpectation method they became
     */
    private static array $scalarMethods = [];

    /**
     * @var list<\ReflectionProperty>
     */
    private static array $scalarProperties = [];

    public static function isRegisteredFor(BaseTestCase $test): bool
    {
        if (self::$mode === null) {
            self::resolve();

            // Without the probe, a test whose expected exception is thrown only after a sleep/IO
            // yield falls back to failing with "exception not thrown" plus a deferred duplicate.
            if (self::$mode === 'unavailable') {
                Helper::notice('exception-expectations', 'could not inspect PHPUnit\'s exception-expectation state (PHPUnit\'s internals have changed); expectException() with a throw after the test\'s first yield degrades to a premature "exception not thrown" failure plus a deferred report.');
            }
        }

        try {
            if (self::$mode === 'object' && self::$objectProperty !== null) {
                $expectation = self::$objectProperty->getValue($test);

                // shouldBeVerifiedFor() is public and answers exactly the question asked here for
                // a throwable that is not one of PHPUnit's own: is any expectation registered?
                return is_object($expectation)
                    && method_exists($expectation, 'shouldBeVerifiedFor')
                    && $expectation->shouldBeVerifiedFor(new \RuntimeException());
            }

            if (self::$mode === 'scalars') {
                foreach (self::$scalarProperties as $property) {
                    if ($property->getValue($test) !== null) {
                        return true;
                    }
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    /**
     * PHPUnit's own answer to "is this Throwable to be checked against the expectation rather
     * than to end the test?" -- false for PHPUnit's own exceptions (a failed assertion, a skip),
     * unless one of those is what the test expects.
     */
    public static function shouldBeVerifiedFor(BaseTestCase $test, \Throwable $throwable): bool
    {
        try {
            return self::isVerifiableFor($test) && self::call($test, 'shouldBeVerifiedFor', $throwable) === true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * PHPUnit's own verification of a thrown Throwable against the expectation; to be called
     * only after shouldBeVerifiedFor() said so.
     *
     * @throws \Throwable PHPUnit's failure when the Throwable is not the expected one
     */
    public static function verify(BaseTestCase $test, \Throwable $throwable): void
    {
        self::call($test, 'verify', $throwable);
    }

    /**
     * PHPUnit's own check for a body that ended without throwing; nothing happens for a test
     * without an expectation.
     *
     * @throws \Throwable PHPUnit's "Failed asserting that exception ... is thrown" failure
     */
    public static function assertWasRaised(BaseTestCase $test): void
    {
        if (self::isVerifiableFor($test)) {
            self::call($test, 'assertWasRaised');
        }
    }

    /**
     * Whether the test has an expectation and PHPUnit's three verification steps can be reached.
     * When PHPUnit kept the state but moved the steps, the expectation is left unverified -- as it
     * was before counit verified late expectations at all -- and a notice says so.
     */
    private static function isVerifiableFor(BaseTestCase $test): bool
    {
        if (!self::isRegisteredFor($test)) {
            return false;
        }

        $missing = false;
        foreach (array_keys(self::VERIFICATION_METHODS) as $method) {
            $missing = $missing || self::callable($test, $method) === null;
        }

        if ($missing) {
            Helper::notice('exception-expectations-late', 'could not reach PHPUnit\'s exception-expectation verification (PHPUnit\'s internals have changed); an expectException() call made after the test\'s first yield is not verified.');
        }

        return !$missing;
    }

    /**
     * @param key-of<self::VERIFICATION_METHODS> $method
     *
     * @throws \Throwable whatever PHPUnit's method throws
     */
    private static function call(BaseTestCase $test, string $method, ?\Throwable $throwable = null): mixed
    {
        $callable = self::callable($test, $method);

        if ($callable === null) {
            return null;
        }

        // assertWasRaised() takes the test (the private method that preceded it, nothing); the
        // two other steps take the Throwable.
        if ($callable instanceof \ReflectionMethod) {
            return $throwable === null ? $callable->invoke($test) : $callable->invoke($test, $throwable);
        }

        return $callable($throwable ?? $test);
    }

    /**
     * @param key-of<self::VERIFICATION_METHODS> $method
     *
     * @return \Closure|\ReflectionMethod|null a Closure to call with the step's argument, or the
     *                                         private TestCase method to invoke on the test
     */
    private static function callable(BaseTestCase $test, string $method): \Closure|\ReflectionMethod|null
    {
        if (self::$mode === 'object' && self::$objectProperty !== null) {
            $expectation = self::$objectProperty->getValue($test);

            return is_object($expectation) && method_exists($expectation, $method)
                ? $expectation->{$method}(...)
                : null;
        }

        return self::$scalarMethods[$method] ?? null;
    }

    private static function resolve(): void
    {
        self::$mode = 'unavailable';

        try {
            if (property_exists(BaseTestCase::class, 'exceptionExpectation')) {
                self::$objectProperty = new \ReflectionProperty(BaseTestCase::class, 'exceptionExpectation');
                self::$mode           = 'object';

                return;
            }

            if (property_exists(BaseTestCase::class, self::SCALAR_PROPERTIES[0])) {
                foreach (self::SCALAR_PROPERTIES as $name) {
                    if (property_exists(BaseTestCase::class, $name)) {
                        self::$scalarProperties[] = new \ReflectionProperty(BaseTestCase::class, $name);
                    }
                }
                self::$mode = self::$scalarProperties === [] ? 'unavailable' : 'scalars';

                foreach (self::VERIFICATION_METHODS as $method => $privateMethod) {
                    if (method_exists(BaseTestCase::class, $privateMethod)) {
                        self::$scalarMethods[$method] = new \ReflectionMethod(BaseTestCase::class, $privateMethod);
                    }
                }
            }
        } catch (\Throwable) {
            self::$mode = 'unavailable';
        }
    }
}
