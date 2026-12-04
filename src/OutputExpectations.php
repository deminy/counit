<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase as BaseTestCase;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * The run-level join switch for --disallow-test-output (beStrictAboutOutputDuringTests).
 *
 * With output capture and replay in place (see OutputCapture), a test with a registered output
 * expectation is joined per test -- detected through the public TestCase::expectsOutput(), no
 * reflection needed -- and verified natively. Two output surfaces remain that only a joined body
 * can serve: the "test printed unexpected output" risky check (TestRunner reads the test's
 * captured output right after runBare() -- under counit, before a non-joined body's post-yield
 * output could ever be replayed), and getActualOutputForAssertion()/getActualOutput() first
 * called after a yield (the retrieval itself is the only join trigger, and it happens after the
 * decision point). Both are exact only when every test is joined -- so while
 * --disallow-test-output is active, counit joins every test, mirroring TimeLimit: PHPUnit's
 * strictness at PHPUnit's speed, the run serializes for the duration (STDERR notice). Without
 * the option, a non-expecting test's post-yield output goes to the terminal in one batch instead
 * of into PHPUnit's buffer -- visible, never silently swallowed.
 *
 * An expectation registered only after the first yield is not seen at the join decision. PHPUnit
 * compared the output with nothing then, so verifyLate() makes PHPUnit's comparison when the
 * test's coroutine has finished (see LateExpectations). What is expected is private: two lists on
 * the OutputBuffer object TestCase holds (as of PHPUnit 13.4), or two nullable strings on
 * TestCase itself (before). The shape is detected from the properties; when neither is found the
 * expectation stays unverified, as it was before, and a notice says so.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class OutputExpectations
{
    private static bool $disallowTestOutput = false;

    private static bool $noticeIssued = false;

    /**
     * The properties holding the expected regular expression(s) and string(s), in that order,
     * each as [holder, property] -- the holder being the TestCase property that holds the object
     * the property lives on, or null when the property is TestCase's own. Null until resolved; an
     * empty list when unavailable.
     *
     * @var list<array{?\ReflectionProperty, \ReflectionProperty}>|null
     */
    private static ?array $expectationProperties = null;

    /**
     * Remembers whether the run disallows test output; called from CounitExtension::bootstrap()
     * with the same Configuration instance PHPUnit's own TestRunner reads. Before this runs, the
     * resolution falls back to the shipped default (false), never breaking a run whose extension
     * did not bootstrap.
     */
    public static function initialize(Configuration $configuration): void
    {
        self::$disallowTestOutput = $configuration->disallowTestOutput();
    }

    /**
     * Whether every test must be joined because the run disallows test output.
     */
    public static function disallowedForRun(): bool
    {
        return self::$disallowTestOutput;
    }

    /**
     * Announces -- once, to STDERR (excluded from the coroutine hooks, so it cannot yield) --
     * that the run is serialized because --disallow-test-output is active. Silenced by
     * COUNIT_SILENCE_TEARDOWN_NOTICE=1, like the other counit notices. Per-test output-expectation
     * joins are deliberately silent.
     */
    public static function announceSerializedRun(): void
    {
        if (self::$noticeIssued || getenv('COUNIT_SILENCE_TEARDOWN_NOTICE') !== false) {
            self::$noticeIssued = true;

            return;
        }
        self::$noticeIssued = true;

        fwrite(STDERR, 'counit notice: --disallow-test-output is active, so every test is joined at its first yield to give PHPUnit the complete output to check -- the run is serialized (PHPUnit\'s strictness, PHPUnit\'s speed, no concurrency). Set COUNIT_SILENCE_TEARDOWN_NOTICE=1 to silence this notice.' . PHP_EOL);
    }

    /**
     * Compares the output of a finished test with the expectation it registered after its first
     * yield, the way PHPUnit does. Nothing happens for a test without an expectation.
     *
     * @return bool whether the test expects output and the comparison could be made: PHPUnit does
     *              not print the output of such a test
     *
     * @throws \Throwable PHPUnit's comparison failure
     */
    public static function verifyLate(BaseTestCase $test, string $output): bool
    {
        if (!$test->expectsOutput()) {
            return false;
        }

        self::$expectationProperties ??= self::resolve();

        if (self::$expectationProperties === []) {
            return false;
        }

        $expected = [];
        foreach (self::$expectationProperties as [$holder, $property]) {
            $object = $holder === null ? $test : $holder->getValue($test);
            $value  = is_object($object) ? $property->getValue($object) : null;
            // A list as of PHPUnit 13.4, a nullable string before.
            $expected[] = array_values(array_filter(is_array($value) ? $value : [$value], is_string(...)));
        }

        [$regularExpressions, $strings] = $expected;

        // Before PHPUnit 13.4 a test has one expectation, and the regular expression wins.
        if (self::$expectationProperties[0][0] === null && $regularExpressions !== []) {
            $strings = [];
        }

        foreach ($regularExpressions as $regularExpression) {
            Assert::assertMatchesRegularExpression($regularExpression, $output);
        }

        foreach ($strings as $string) {
            Assert::assertSame($string, $output);
        }

        return true;
    }

    /**
     * @return list<array{?\ReflectionProperty, \ReflectionProperty}>
     */
    private static function resolve(): array
    {
        try {
            foreach ([['outputBuffer', ['expectedRegularExpressions', 'expectedStrings']], [null, ['outputExpectedRegex', 'outputExpectedString']]] as [$holderName, $propertyNames]) {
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

                if (property_exists($class, $propertyNames[0]) && property_exists($class, $propertyNames[1])) {
                    return [
                        [$holder, new \ReflectionProperty($class, $propertyNames[0])],
                        [$holder, new \ReflectionProperty($class, $propertyNames[1])],
                    ];
                }
            }
        } catch (\Throwable) {
            // Falls through to the notice.
        }

        Helper::notice('output-expectations-late', 'could not inspect PHPUnit\'s output-expectation state (PHPUnit\'s internals have changed); an expectOutputString() or expectOutputRegex() call made after the test\'s first yield is not verified.');

        return [];
    }
}
