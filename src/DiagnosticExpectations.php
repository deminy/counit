<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Whether a test has registered an expectation on something its body is yet to emit as a side
 * effect: a user deprecation (expectUserDeprecationMessage() and its ...Matches() variant) or an
 * error_log() call (expectErrorLog()).
 *
 * PHPUnit verifies both right after the test method invocation returns -- under counit, the
 * body's first yield -- so a deprecation triggered or a line logged only after a sleep/IO call
 * used to fail the test ("Expected deprecation with message ... was not triggered", "error_log()
 * was not called") although the body went on to do exactly what was expected; the late log line
 * also left PHPUnit's capture, which had already been closed, and went to PHP's regular error
 * log. Like an exception expectation these are registered inside the body, so Counit::create()
 * asks at the body's first yield and then joins the coroutine (see the join condition there):
 * PHPUnit verifies the finished body natively, in both approaches, and counts the verification's
 * own assertions -- no credit is applied.
 *
 * Both collection mechanisms are PHPUnit's own and process-wide, which leaves one residual: while
 * the expecting test waits, a deprecation with the expected message or an error_log() call made
 * by ANOTHER test still in flight is collected into its window too, and can satisfy the
 * expectation. An expectation registered only after the first yield is invisible at the join
 * decision, as for expectException(), and PHPUnit never verifies it: such a test passes whether
 * or not the expectation is met (documented; failing it instead would also fail the tests
 * whose late expectation IS met, which pass under PHPUnit).
 *
 * There is no public seam for either question. The state is private, and PHPUnit keeps it in two
 * shapes each across the releases counit supports:
 *  - deprecations: two arrays on TestCase (12.5, 13.0 to 13.3), or two arrays on the
 *    DeprecationExpectation object TestCase holds (as of 13.4);
 *  - error log: a flag on TestCase (12.5, 13.0 to 13.2), or the same flag on the ErrorLogCapture
 *    object TestCase holds (as of 13.3).
 * The shape is detected from the properties themselves rather than from the version number: the
 * state moved in a minor release once and may move again. Each probe is resolved once per
 * process; one that finds neither shape reports "no expectation" -- counit's previous behavior --
 * and says so once (Helper::notice()). A PHPUnit without the expectation method at all needs
 * nothing, and gets no notice.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class DiagnosticExpectations
{
    /**
     * Per probe: the properties to read, each as [holder, property] -- the holder being the
     * TestCase property that holds the object the property lives on, or null when the property is
     * TestCase's own. Null until resolved; an empty list when the probe is unavailable.
     *
     * @var array<string, list<array{?\ReflectionProperty, \ReflectionProperty}>>
     */
    private static array $probes = [];

    public static function isRegisteredFor(BaseTestCase $test): bool
    {
        return self::probe($test, 'deprecation') || self::probe($test, 'error-log');
    }

    /**
     * PHPUnit's check of the messages the test expects, for a body PHPUnit no longer waits for
     * (see LateExpectations), against the deprecations counit saw the test trigger after its
     * first yield. PHPUnit's own collector cannot be used there: it is emptied whenever another
     * test starts. Nothing happens for a test without such an expectation.
     *
     * @param list<string> $triggered
     *
     * @throws ExpectationFailedException
     */
    public static function verifyDeprecations(BaseTestCase $test, array $triggered): void
    {
        self::$probes['deprecation'] ??= self::resolve('deprecation');

        foreach (self::$probes['deprecation'] as $index => [$holder, $property]) {
            try {
                $object   = $holder === null ? $test : $holder->getValue($test);
                $expected = is_object($object) ? $property->getValue($object) : [];
            } catch (\Throwable) {
                continue;
            }

            // The first property holds the literal messages, the second the regular expressions.
            foreach (is_array($expected) ? $expected : [] as $message) {
                if (!is_string($message)) {
                    continue;
                }

                $test->addToAssertionCount(1);

                $met = false;
                foreach ($triggered as $deprecation) {
                    $met = $met || ($index === 0 ? $deprecation === $message : @preg_match($message, $deprecation) > 0);
                }

                if (!$met) {
                    $format = $index === 0
                        ? 'Expected deprecation with message "%s" was not triggered'
                        : 'Expected deprecation with message matching regular expression "%s" was not triggered';

                    throw new ExpectationFailedException(sprintf($format, $message));
                }
            }
        }
    }

    /**
     * PHPUnit's check that error_log() was called, for a body PHPUnit no longer waits for.
     * Possible only where PHPUnit starts the capture when expectErrorLog() is called (as of
     * 13.3): before that it captured every test from start to finish and stopped at the body's
     * first yield, so nothing tells what a later expectErrorLog() call would have seen, and the
     * expectation stays unverified. Nothing happens for a test without the expectation.
     *
     * @throws \Throwable PHPUnit's "error_log() was not called" failure
     */
    public static function verifyErrorLog(BaseTestCase $test): void
    {
        $capture = self::errorLogCapture($test);

        if ($capture !== null) {
            (self::captureMethod($test, $capture, 'verify') ?? static function (): void {})();
        }
    }

    /**
     * Ends the capture a late expectErrorLog() call started: PHPUnit ends a test's capture when
     * the test method returns, which was at the first yield, so this one would otherwise swallow
     * every error_log() call of the rest of the run.
     */
    public static function stopErrorLogCapture(BaseTestCase $test): void
    {
        try {
            $capture = self::errorLogCapture($test);

            if ($capture !== null) {
                (self::captureMethod($test, $capture, 'stop') ?? static function (): void {})();
            }
        } catch (\Throwable) {
            // Nothing to end.
        }
    }

    /**
     * The method of PHPUnit's capture object, or null when it has moved. If the test expects an
     * error_log() call then, the expectation stays unverified and its capture open, as both were
     * before counit verified late expectations at all, and a notice says so.
     */
    private static function captureMethod(BaseTestCase $test, object $capture, string $method): ?\Closure
    {
        if (method_exists($capture, $method)) {
            return $capture->{$method}(...);
        }

        if (self::probe($test, 'error-log')) {
            Helper::notice('error-log-capture', 'could not reach PHPUnit\'s error-log capture (PHPUnit\'s internals have changed); an expectErrorLog() call made after the test\'s first yield is not verified, and the error_log() output of the tests after it is not printed.');
        }

        return null;
    }

    /**
     * The object that holds the test's error-log capture, or null where the state is TestCase's
     * own (before PHPUnit 13.3) or cannot be read.
     */
    private static function errorLogCapture(BaseTestCase $test): ?object
    {
        self::$probes['error-log'] ??= self::resolve('error-log');

        $holder = self::$probes['error-log'][0][0] ?? null;
        $object = $holder?->getValue($test);

        return is_object($object) ? $object : null;
    }

    /**
     * @param 'deprecation'|'error-log' $name
     */
    private static function probe(BaseTestCase $test, string $name): bool
    {
        self::$probes[$name] ??= self::resolve($name);

        try {
            foreach (self::$probes[$name] as [$holder, $property]) {
                $object = $holder === null ? $test : $holder->getValue($test);

                // An empty array (no message expected) and false (no log expected) are the two
                // "nothing registered" values.
                if (is_object($object) && !in_array($property->getValue($object), [[], false, null], true)) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    /**
     * @param 'deprecation'|'error-log' $name
     *
     * @return list<array{?\ReflectionProperty, \ReflectionProperty}>
     */
    private static function resolve(string $name): array
    {
        [$method, $shapes, $consequence] = match ($name) {
            'deprecation' => [
                'expectUserDeprecationMessage',
                [
                    [null, ['expectedUserDeprecationMessage', 'expectedUserDeprecationMessageRegularExpression']],
                    ['deprecationExpectation', ['expectedMessages', 'expectedMessageRegularExpressions']],
                ],
                'expectUserDeprecationMessage() with a deprecation triggered after the test\'s first yield fails with "was not triggered".',
            ],
            'error-log' => [
                'expectErrorLog',
                [
                    [null, ['expectErrorLog']],
                    ['errorLogCapture', ['expectErrorLog']],
                ],
                'expectErrorLog() with an error_log() call after the test\'s first yield fails with "error_log() was not called".',
            ],
        };

        if (!method_exists(BaseTestCase::class, $method)) {
            return [];
        }

        try {
            foreach ($shapes as [$holderName, $propertyNames]) {
                $holder = null;
                $class  = BaseTestCase::class;

                if ($holderName !== null) {
                    if (!property_exists(BaseTestCase::class, $holderName)) {
                        continue;
                    }

                    // A private property is only visible on its declaring class.
                    $holder = new \ReflectionProperty(BaseTestCase::class, $holderName);
                    $type   = $holder->getType();
                    if (!$type instanceof \ReflectionNamedType || !class_exists($type->getName())) {
                        continue;
                    }
                    $class = $type->getName();
                }

                $properties = [];
                foreach ($propertyNames as $propertyName) {
                    if (property_exists($class, $propertyName)) {
                        $properties[] = [$holder, new \ReflectionProperty($class, $propertyName)];
                    }
                }

                if (count($properties) === count($propertyNames)) {
                    return $properties;
                }
            }
        } catch (\Throwable) {
            // Falls through to the notice.
        }

        Helper::notice('diagnostic-expectations-' . $name, sprintf('could not inspect PHPUnit\'s %s expectation state (PHPUnit\'s internals have changed); %s', $name, $consequence));

        return [];
    }
}
