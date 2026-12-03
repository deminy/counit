<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Runner\CodeCoverage as CodeCoverageFacade;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * The run-level join switch for --require-coverage-contribution (requireCoverageContribution,
 * PHPUnit 13.2 and later).
 *
 * With the option, PHPUnit flags a test as risky ("This test does not contribute to code
 * coverage") when the coverage window it opened around the test collected no executed line.
 * Under counit that window closes at the body's first yield, so a test whose covered code runs
 * after a sleep or an IO call was flagged although it does contribute -- and failed a
 * --fail-on-risky run that passes under PHPUnit.
 *
 * Whether such a test contributed cannot be decided after the fact: its post-yield lines are
 * collected in whichever window is open when its coroutine resumes (another test's, or the
 * drain window; see Coverage), together with the lines of every other coroutine that ran there,
 * and neither Swoole nor the coverage drivers tell which coroutine executed a line. Withdrawing
 * the verdict of every test that yielded would silence the check for exactly the tests counit
 * is for. So, like --disallow-test-output and --enforce-time-limit, the option joins every test
 * while code coverage is collected: PHPUnit's strictness at PHPUnit's speed (STDERR notice). A
 * run that does not collect coverage is not affected -- PHPUnit does not check there either --
 * and as a side effect the per-test coverage data of a joined run is exact.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class CoverageContribution
{
    private static bool $required = false;

    private static bool $noticeIssued = false;

    /**
     * Remembers whether the run requires every test to contribute to code coverage; called from
     * CounitExtension::bootstrap(). PHPUnit sets code coverage up only after the extensions'
     * bootstrap, so whether it is collected is asked in requiredForRun().
     */
    public static function initialize(Configuration $configuration): void
    {
        // The option exists only as of PHPUnit 13.2.
        self::$required = method_exists($configuration, 'requireCoverageContribution') && $configuration->requireCoverageContribution() === true; // @phpstan-ignore function.alreadyNarrowedType
    }

    /**
     * Whether every test must be joined because PHPUnit checks each test's own coverage window.
     */
    public static function requiredForRun(): bool
    {
        if (!self::$required) {
            return false;
        }

        try {
            if (!CodeCoverageFacade::instance()->isActive()) {
                return false;
            }
        } catch (\Throwable) {
            self::$required = false;
            Helper::notice('coverage-contribution', 'could not tell whether code coverage is collected (PHPUnit\'s internals have changed); with --require-coverage-contribution, a test whose covered code runs after its first yield may be reported as risky.');

            return false;
        }

        if (Helper::isCoroutineFriendly()) {
            self::announceSerializedRun();
        }

        return true;
    }

    /**
     * Announces -- once, to STDERR (excluded from the coroutine hooks, so it cannot yield) --
     * that the run is serialized. Silenced by COUNIT_SILENCE_TEARDOWN_NOTICE=1, like the other
     * counit notices.
     */
    private static function announceSerializedRun(): void
    {
        if (self::$noticeIssued || getenv('COUNIT_SILENCE_TEARDOWN_NOTICE') !== false) {
            self::$noticeIssued = true;

            return;
        }
        self::$noticeIssued = true;

        fwrite(STDERR, 'counit notice: --require-coverage-contribution is active and code coverage is collected, so every test is joined at its first yield to let PHPUnit see the code it covers -- the run is serialized (PHPUnit\'s strictness, PHPUnit\'s speed, no concurrency). Set COUNIT_SILENCE_TEARDOWN_NOTICE=1 to silence this notice.' . PHP_EOL);
    }
}
