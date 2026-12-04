<?php

declare(strict_types=1);

namespace Deminy\Counit;

/**
 * Per-coroutine capture of a MANUAL-approach test body's output, plus the buffer-level
 * bookkeeping PHPUnit performs when it stops its own buffer.
 *
 * Swoole saves and restores PHP's output-buffer stack per coroutine (PHPCoroutine::save_og() /
 * restore_og(), unconditional, independent of hook flags): a coroutine starts at
 * ob_get_level() === 0 no matter what its creator had open, and buffers it opens are invisible
 * everywhere else. For the automatic approach this branch was never broken: the WHOLE
 * parent::runBare() -- PHPUnit's own ob_start() and output verification included -- runs inside
 * the test's coroutine, whose private buffer survives its yields, so expectations verify against
 * the real output with full concurrency kept. The manual approach had the 1.x defect: its
 * runBare() is PHPUnit's own, running on the main coroutine, so the buffer opened there never saw
 * a byte the callable echoed from inside the coroutine Counit::create() spawns -- expectations
 * compared against '' unconditionally (a yield was not even needed) and the output leaked raw to
 * the terminal. Capturing here and replaying on the calling coroutine (see Counit::create() /
 * createAndJoin()) puts the output back where PHPUnit looks for it.
 *
 * The capture buffer is a plain ob_start(), the same shape PHPUnit 8/9 use for their own, so an
 * explicit ob_flush() inside a body behaves exactly as in blocking mode. Captures are keyed by an
 * opaque handle, not by stack position: several coroutines (and nested create() calls within one)
 * hold captures at the same time and finish in any order.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class OutputCapture
{
    /**
     * The stack level each open capture expects at stop() time, per handle.
     *
     * @var array<int, int>
     */
    private static $levels = [];

    /**
     * @var int
     */
    private static $nextHandle = 0;

    /**
     * Whether the run prints to STDERR; null until first needed. See printLate().
     *
     * @var bool|null
     */
    private static $toStderr;

    /**
     * Opens a capture buffer on the current coroutine.
     */
    public static function start(): int
    {
        $handle = self::$nextHandle++;

        ob_start();
        self::$levels[$handle] = ob_get_level();

        return $handle;
    }

    /**
     * Closes the buffer start() opened.
     *
     * @return array{0: string, 1: int} the captured output, and how far the body left this
     *                                  coroutine's buffer stack off its expected level (positive:
     *                                  buffers it opened and never closed; negative: buffers it
     *                                  closed that were not its own). On a non-zero delta the
     *                                  output cannot be ordered and is dropped -- what PHPUnit
     *                                  itself does -- and the caller reproduces the mismatch via
     *                                  replayLevelMismatch().
     */
    public static function stop(int $handle): array
    {
        $level = isset(self::$levels[$handle]) ? self::$levels[$handle] : ob_get_level();
        unset(self::$levels[$handle]);

        $delta = ob_get_level() - $level;

        if ($delta !== 0) {
            while (ob_get_level() >= $level) {
                if (!ob_end_clean()) {
                    break;
                }
            }

            return ['', $delta];
        }

        return [(string) ob_get_clean(), 0];
    }

    /**
     * Takes the output captured so far out of a capture that is still running, so that stop()
     * returns nothing for it: for an output expectation verified inside the coroutine (see
     * LateExpectations). Null when the body left the buffer nesting unbalanced; stop() deals
     * with that.
     */
    public static function take(int $handle): ?string
    {
        if (!isset(self::$levels[$handle]) || ob_get_level() !== self::$levels[$handle]) {
            return null;
        }

        $output = (string) ob_get_contents();
        ob_clean();

        return $output;
    }

    /**
     * Reproduces, on the coroutine PHPUnit's own output buffer lives on, a buffer-level mismatch
     * the body caused inside its coroutine, so PHPUnit detects it in its own
     * stopOutputBuffering() and reports the native "did not (only) close its own output buffers"
     * risky verdict itself.
     */
    public static function replayLevelMismatch(int $delta): void
    {
        for ($i = 0; $i < $delta; $i++) {
            ob_start();
        }
    }

    /**
     * Prints output a test body produced after PHPUnit had closed the test's own buffer (a
     * manual-approach body that ended after its first yield). PHPUnit's result printer writes
     * a test's output to the stream the run prints to -- STDERR with --stderr or the XML
     * configuration's stderr="true" -- and a plain echo always went to STDOUT, where a blocking
     * run prints nothing. The setting is read from the command line and the configuration file
     * (see Helper::xmlConfigurationAttributes()): PHPUnit 8/9 offer no public accessor for it.
     */
    public static function printLate(string $output): void
    {
        if ($output === '') {
            return;
        }

        if (self::$toStderr === null) {
            $argv           = Helper::optionArguments(isset($_SERVER['argv']) && is_array($_SERVER['argv']) ? $_SERVER['argv'] : []);
            $attributes     = Helper::xmlConfigurationAttributes($argv);
            self::$toStderr = in_array('--stderr', $argv, true)
                || in_array(isset($attributes['stderr']) ? $attributes['stderr'] : '', ['true', '1'], true);
        }

        if (self::$toStderr) {
            // STDERR is excluded from the coroutine hooks, so this cannot yield.
            fwrite(STDERR, $output);

            return;
        }

        echo $output;
    }
}
