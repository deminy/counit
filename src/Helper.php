<?php

declare(strict_types=1);

namespace Deminy\Counit;

use Swoole\Coroutine;

class Helper
{
    /**
     * Whether PHPUnit runs outside the coroutine scheduler and each test gets a scheduler of its
     * own (see timeLimitedRun()). Set by the `counit` script only.
     *
     * @internal this property is not covered by the backward compatibility promise for counit
     *
     * @var bool
     */
    public static $schedulerPerTest = false;

    /**
     * @var string
     */
    protected static $prefix = '';

    /**
     * @var int
     */
    protected static $counter = 0;

    /**
     * Reasons a notice() was already issued for, so each is announced once per process.
     *
     * @var array<string, true>
     */
    private static $noticesIssued = [];

    /**
     * The status the process is to end with, once endProcess() was called.
     *
     * @var int|null
     */
    private static $exitStatus;

    /**
     * Whether abortCurlWaits() has run: it runs once.
     *
     * @var bool
     */
    private static $curlWaitsAborted = false;

    /**
     * What the test printed in its own scheduler; see inOwnScheduler().
     *
     * @var string
     */
    private static $ownSchedulerOutput = '';

    /**
     * Whether counit's frames were taken out of PHPUnit's stack traces; null before the attempt.
     *
     * @var bool|null
     */
    private static $framesHidden;

    /**
     * Check to see if running unit tests using counit, with the Swoole extension enabled.
     */
    public static function isCoroutineFriendly(): bool
    {
        return extension_loaded('swoole') && (Coroutine::getCid() !== -1);
    }

    /**
     * Whether the invocation enforces time limits (--enforce-time-limit, or enforceTimeLimit="true"
     * in the XML configuration), with pcntl available. PHPUnit arms and handles those limits with
     * pcntl_signal() and pcntl_alarm(), which Swoole 6.3.1+ disables while a coroutine scheduler
     * runs. So the `counit` script runs such an invocation outside any scheduler, and each test gets
     * one of its own (inOwnScheduler()), on every Swoole series alike. No concurrency is lost:
     * TimeLimit joins every test of such a run anyway. Class-level hooks, data providers and the
     * manual approach's code outside Counit::create() then run outside any coroutine; see
     * docs/compatibility.md. Options and the configuration file are found as PHPUnit 8/9 find
     * them; see xmlConfigurationAttributes().
     *
     * @param string[] $argv
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function timeLimitedRun(array $argv): bool
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_alarm') || !function_exists('pcntl_async_signals')) {
            return false;
        }
        // PHPUnit does not enforce time limits while a debugging session is active, and TimeLimit
        // then joins nothing; see TimeLimit::enforcedForRun().
        if (extension_loaded('xdebug') && function_exists('xdebug_is_debugger_active') && xdebug_is_debugger_active()) {
            return false;
        }

        // PHPUnit 8 only suggests php-invoker, and enforces nothing without it; see
        // TimeLimit::enforcedForRun().
        if (!class_exists(\SebastianBergmann\Invoker\Invoker::class)) {
            return false;
        }

        foreach (self::optionArguments($argv) as $arg) {
            if (is_string($arg) && self::isLongOption($arg, 'enforce-time-limit', 2)) {
                return true;
            }
        }

        // PHPUnit 8/9 read the attribute as a boolean only when it is "true" or "false".
        return strtolower(self::xmlConfigurationAttributes($argv)['enforceTimeLimit'] ?? '') === 'true';
    }

    /**
     * Runs $callable in a coroutine scheduler of its own and hands its result, or what it threw,
     * back to the caller outside the scheduler; used for each test when $schedulerPerTest is set.
     * An exit() honored inside it (endProcess()) ends the process here, outside it.
     *
     * The scheduler ends as soon as $callable returns: a coroutine or a Swoole\Timer the test
     * left behind stays suspended for good, and nothing of it runs any more (Swoole\Event::exit();
     * checked on Swoole 4.8 to 6.3) -- where Swoole\Coroutine\run() would wait for it, past the
     * test's time limit or forever. What $callable prints is captured and printed again outside
     * the scheduler, into PHPUnit's output buffer: Swoole gives every coroutine an output-buffer
     * stack of its own.
     *
     * PHPUnit's time-limit handler (php-invoker's) throws in whichever coroutine runs PHP code when
     * the alarm is dispatched. Where no catch block of counit's is around -- its bookkeeping after
     * the test, a coroutine the test started itself (go()) -- Swoole would end the process with
     * "Uncaught TimeoutException". So while the scheduler runs, a stand-in throws the exception
     * only below abortable(); anywhere else it is kept as the test's verdict, and the scheduler
     * ends at once, as above. The test's coroutines are then not resumed: its tearDown() does not
     * run.
     *
     * @template T
     *
     * @param callable(): T $callable
     *
     * @return T
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function inOwnScheduler(callable $callable)
    {
        $result   = $thrown = $late = null;
        $finished = false;
        $ending   = false;

        // Leave what the test left behind suspended; see above.
        $end = static function () use (&$late, &$ending): void {
            if ($ending) {
                return;
            }
            $ending = true;
            Coroutine::set(['enable_deadlock_check' => false, 'log_level' => SWOOLE_LOG_ERROR]);
            \Swoole\Timer::clearAll();
            \Swoole\Event::defer(static function () use (&$late): void {
                try {
                    \Swoole\Event::exit();
                } catch (\Throwable $t) {
                    // A time limit exceeded just now: the test's verdict.
                    $late = $late ?? $t;
                }
            });
        };

        // Where a time limit's exception goes; see above.
        $handler = function_exists('pcntl_signal_get_handler') ? pcntl_signal_get_handler(SIGALRM) : null;
        if (!is_callable($handler)) {
            $handler = null;
        } else {
            pcntl_signal(SIGALRM, static function (...$arguments) use ($handler, &$late, $end): void {
                try {
                    $handler(...$arguments);
                } catch (\Throwable $t) {
                    if (Coroutine::getCid() === -1 || self::insideAbortable()) {
                        throw $t;
                    }
                    $late = $late ?? $t;
                    $end();
                }
            }, true);
        }

        try {
            \Swoole\Coroutine\run(static function () use ($callable, &$result, &$thrown, &$finished, $end): void {
                // Chunk size 1: every write reaches the property at once, also from a coroutine
                // that is never resumed.
                ob_start(static function (string $chunk): string {
                    self::$ownSchedulerOutput .= $chunk;

                    return '';
                }, 1);

                try {
                    $result = self::abortable($callable);
                } catch (\Throwable $t) {
                    $thrown = $t;
                } finally {
                    $finished = true;
                    while (ob_get_level() > 0) {
                        ob_end_flush();
                    }

                    if (Coroutine::stats()['coroutine_num'] > 1 || \Swoole\Timer::list()->count() > 0) { // @phpstan-ignore offsetAccess.nonOffsetAccessible
                        $end();
                    }
                }
            });
        } finally {
            if ($handler !== null) {
                pcntl_signal(SIGALRM, $handler, true);
            }
            echo self::$ownSchedulerOutput;
            self::$ownSchedulerOutput = '';
        }

        // What the test threw takes precedence over a limit exceeded after it.
        $thrown = $thrown ?? $late;

        if (self::$exitStatus !== null) {
            exit(self::$exitStatus);
        }
        if ($thrown !== null) {
            throw $thrown;
        }
        if (!$finished) {
            // Every coroutine waited for something that could not come.
            throw new Exception('The test never finished: all of its coroutines were asleep (a deadlock).');
        }

        return $result; // @phpstan-ignore return.type (the callable returned it, as it did not throw)
    }

    /**
     * Calls $callable. Its frame on a coroutine's call stack tells that a catch block of counit's is
     * around, so a time limit's exception may be thrown there; see inOwnScheduler(). A frame has no
     * window, unlike a flag set and cleared around the call. Call it only inside a try block that
     * catches every Throwable.
     *
     * @template T
     *
     * @param callable(): T $callable
     *
     * @return T
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function abortable(callable $callable)
    {
        return $callable();
    }

    /**
     * Whether the current coroutine runs below abortable().
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function insideAbortable(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if ($frame['function'] === 'abortable' && ($frame['class'] ?? null) === self::class) {
                return true;
            }
        }

        return false;
    }

    /**
     * The coroutine hook flags counit runs tests under. STDIO, file and process operations are
     * excluded from the hooks, because all three are used by PHPUnit's own machinery outside any
     * test's assertion-counting window.
     *
     * STDIO and file: PHPUnit writes to STDOUT (progress output) and to files (e.g., the result
     * cache) between tests, and if those calls yielded, pending test coroutines would resume in
     * the gap between one test's assertion-count harvest and the next test's counter reset -- any
     * assertions performed there are wiped by that reset and silently vanish from the run's
     * reported total.
     *
     * Process: PHPUnit spawns a child process, and reads its result back through pipes, for every
     * test annotated with @runInSeparateProcess / @runTestsInSeparateProcesses (or when
     * --process-isolation is used). With those calls hooked, the whole run hangs indefinitely on
     * the first such test.
     *
     * With the exclusions, tests doing real file IO or spawning processes simply block for that
     * operation's duration instead of yielding; network IO and sleep() -- what this package exists
     * to parallelize -- stay hooked.
     *
     * NOTE: Swoole only honors hook flags configured before the coroutine scheduler starts, so
     * this value must be applied via Coroutine::set() before Swoole\Coroutine\run() (as done in
     * the `counit` script); setting it from inside a running coroutine has no effect.
     *
     * Only call this method when the Swoole extension is loaded; the SWOOLE_HOOK_* constants do
     * not exist without it.
     */
    public static function coroutineHookFlags(): int
    {
        return SWOOLE_HOOK_ALL & ~SWOOLE_HOOK_STDIO & ~SWOOLE_HOOK_FILE & ~SWOOLE_HOOK_PROC;
    }

    /**
     * The command-line arguments PHPUnit reads its options from: everything before a bare "--",
     * which ends option parsing. What follows it is never an option, however it is spelled.
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     *
     * @param array<mixed> $argv
     *
     * @return array<mixed>
     */
    public static function optionArguments(array $argv): array
    {
        $end = array_search('--', array_values($argv), true);

        return $end === false ? array_values($argv) : array_slice(array_values($argv), 0, (int) $end);
    }

    /**
     * The attributes of the <phpunit> element of the XML configuration file this run uses,
     * resolved the way PHPUnit resolves it: an explicit -c/--configuration option first (a file,
     * or a directory holding phpunit.xml / phpunit.xml.dist), then phpunit.xml / phpunit.xml.dist
     * in the working directory unless --no-configuration is given -- which does not switch an
     * explicit option off. Long options may be abbreviated, as PHPUnit allows (--conf).
     * For run-level settings PHPUnit 8/9 expose through no public accessor; a command-line
     * option wins by being present, otherwise the attribute decides.
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     *
     * @param array<mixed> $argv
     *
     * @return array<string, string>
     */
    public static function xmlConfigurationAttributes(array $argv): array
    {
        $argv            = self::optionArguments($argv);
        $attributes      = [];
        $configFile      = null;
        $noConfiguration = false;
        foreach ($argv as $i => $arg) {
            if (!is_string($arg)) {
                continue;
            }
            if ($arg === '-c' || (self::isLongOption($arg, 'configuration', 3) && strpos($arg, '=') === false)) {
                $configFile = isset($argv[$i + 1]) && is_string($argv[$i + 1]) ? $argv[$i + 1] : null;
            } elseif (self::isLongOption($arg, 'configuration', 3)) {
                $configFile = substr($arg, strpos($arg, '=') + 1);
            } elseif (strpos($arg, '-c') === 0 && $arg !== '-c' && strpos($arg, '--') !== 0) {
                $configFile = substr($arg, 2);
            } elseif (self::isLongOption($arg, 'no-configuration', 6)) {
                $noConfiguration = true;
            }
        }
        if ($configFile !== null && is_dir($configFile)) {
            $directory  = rtrim($configFile, '/\\');
            $configFile = is_file($directory . '/phpunit.xml') ? $directory . '/phpunit.xml' : $directory . '/phpunit.xml.dist';
        } elseif ($configFile === null && !$noConfiguration) {
            if (is_file('phpunit.xml')) {
                $configFile = 'phpunit.xml';
            } elseif (is_file('phpunit.xml.dist')) {
                $configFile = 'phpunit.xml.dist';
            }
        }
        if ($configFile !== null && is_file($configFile)) {
            $xml = @simplexml_load_file($configFile);
            if ($xml !== false) {
                foreach ($xml->attributes() as $name => $value) {
                    $attributes[(string) $name] = (string) $value;
                }
            }
        }

        return $attributes;
    }

    /**
     * Announces a degradation once per process (per $reason), on STDERR -- excluded from the
     * coroutine hooks, so writing it cannot yield. counit reads several PHPUnit internals by
     * reflection; when one of them changes, the affected feature falls back to counit's
     * pre-existing behavior instead of failing the run, and must say so here: a fallback without
     * a notice degrades silently, which is how PHPUnit 13.4.0's internal changes went unnoticed
     * on the 1.x line while every run kept exiting 0. Set COUNIT_SILENCE_TEARDOWN_NOTICE=1 to
     * silence every counit notice.
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function notice(string $reason, string $message): void
    {
        if (isset(self::$noticesIssued[$reason])) {
            return;
        }
        self::$noticesIssued[$reason] = true;

        // Only a value that is neither empty nor "0" silences: "=0" asks for the notices.
        if (getenv('COUNIT_SILENCE_TEARDOWN_NOTICE')) {
            return;
        }

        fwrite(STDERR, 'counit notice: ' . $message . ' Set COUNIT_SILENCE_TEARDOWN_NOTICE=1 to silence this notice.' . PHP_EOL);
    }

    public static function getNewKey(): string
    {
        if (empty(self::$prefix)) {
            self::initPrefix();
        }
        return self::$prefix . (++self::$counter);
    }

    /**
     * @return string[]
     */
    public static function getNewKeys(int $count): array
    {
        if ($count < 1) {
            return [];
        }

        $keys = [];
        for ($i = 0; $i < $count; $i++) {
            $keys[] = self::getNewKey();
        }

        return $keys;
    }

    /**
     * Ends the process from inside the coroutine scheduler, where Swoole turns exit() into an
     * exception: the status is recorded, the scheduler is left through Swoole\Event::exit(), and
     * the counit script exits with that status outside it (see pendingExitStatus()). Without the
     * scheduler it is a plain exit().
     *
     * The coroutines that are suspended at that moment are not resumed, so their finally blocks
     * do not run -- as with a plain exit(). One that wakes up anyway is suspended again by
     * parkIfEnding(), which counit's coroutine wrappers call at the top of their catch and
     * finally blocks.
     *
     * Swoole 6.3.0 on PHP 8.5 aborts a process (exit code 134) that ends while a coroutine waits
     * in a curl request, so with Swoole 6.3 or newer counit's coroutines that wait in one are
     * cancelled first.
     *
     * @param mixed $status what exit() was given: an exit status, or a message to print
     * @return never
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function endProcess($status = 0): void
    {
        if (!self::isCoroutineFriendly()) {
            exit(is_int($status) || is_string($status) ? $status : 0);
        }

        // exit() with a string prints it and ends the process with status 0.
        if (self::$exitStatus === null) {
            if (is_string($status)) {
                echo $status;
            }
            self::$exitStatus = is_int($status) ? $status : 0;
        }

        // What the calling coroutine has buffered is printed, as exit() prints it -- written to
        // STDOUT directly, since a test's coroutine buffers into counit's capture, which hands
        // its content to a caller that is never resumed.
        $buffered = '';
        while (ob_get_level() > 0 && ($content = @ob_get_clean()) !== false) {
            $buffered = $content . $buffered;
        }
        fwrite(STDOUT, self::$ownSchedulerOutput . $buffered);
        self::$ownSchedulerOutput = '';

        self::abortCurlWaits();

        // The coroutines that stay suspended are no deadlock to report, and the channels they
        // wait on no misuse to warn about. Event::exit() is deferred into the event loop, as it
        // only stops a loop that runs: the scheduler starts its loop when the coroutine PHPUnit
        // runs on yields for the first time, which can be this very yield.
        Coroutine::set(['enable_deadlock_check' => false, 'log_level' => SWOOLE_LOG_ERROR]);
        \Swoole\Event::defer(static function (): void {
            \Swoole\Event::exit();
        });

        while (true) {
            Coroutine::yield();
        }
    }

    /**
     * Suspends the calling coroutine for good when the process is ending; see endProcess().
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function parkIfEnding(): void
    {
        while (self::$exitStatus !== null && self::isCoroutineFriendly()) {
            Coroutine::yield();
        }
    }

    /**
     * The status endProcess() recorded, for the counit script to exit with; null when the run
     * was not ended that way.
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function pendingExitStatus(): ?int
    {
        return self::$exitStatus;
    }

    /**
     * Keeps counit's own frames out of the stack traces PHPUnit prints, as PHPUnit keeps its
     * own out: without this every failure lists the lines of src/TestCase.php and
     * src/Counit.php it passed through. PHPUnit 9.5 and newer have a public method for it
     * (ExcludeList::addDirectory()); older releases a public static map of class names, each
     * with the number of directory levels above its file to exclude
     * (Blacklist::$blacklistedClassNames), which must be extended before PHPUnit first filters
     * a trace. Hence the calls from where a run enters counit: the extension's constructor,
     * TestCase::runBare() and Counit::create(). Where neither exists the listings show the
     * frames, as before; only the call from the extension says so, once.
     *
     * Side effect, as for PHPUnit's own files: the files of src/ are also left out of the list
     * a process-isolation child requires up front; the child loads them through the autoloader.
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function hideFramesFromStackTraces(bool $announce = false): void
    {
        if (self::$framesHidden === null) {
            self::$framesHidden = false;

            try {
                // The class and the method exist on the PHPUnit release PHPStan reads only.
                if (method_exists(\PHPUnit\Util\ExcludeList::class, 'addDirectory')) { // @phpstan-ignore function.alreadyNarrowedType
                    \PHPUnit\Util\ExcludeList::addDirectory(__DIR__);
                    self::$framesHidden = true;
                } elseif (property_exists(\PHPUnit\Util\Blacklist::class, 'blacklistedClassNames')) {
                    \PHPUnit\Util\Blacklist::$blacklistedClassNames[self::class] = 1;
                    self::$framesHidden                                          = true;
                }
            } catch (\Throwable $e) {
                // Announced below.
            }
        }

        if ($announce && !self::$framesHidden) {
            self::notice('stack-trace-frames', 'could not hide counit\'s own frames from stack traces (PHPUnit\'s internals have changed); the listings show them.');
        }
    }

    protected static function initPrefix(string $prefix = ''): void
    {
        if (empty($prefix)) {
            $prefix = uniqid('test-key-') . '-' . getmypid() . '-';
        }
        self::$prefix = $prefix;
    }

    /**
     * Whether $arg is the long option $option, or an abbreviation of it as PHPUnit 8/9 accept
     * one: a prefix of at least $uniquePrefix characters, the length that no other option of
     * PHPUnit 8/9 shares; with or without "=value".
     * shortcut: $uniquePrefix is taken from PHPUnit 8/9's option lists, which no longer change.
     */
    private static function isLongOption(string $arg, string $option, int $uniquePrefix): bool
    {
        if (strpos($arg, '--') !== 0) {
            return false;
        }
        $name = explode('=', substr($arg, 2), 2)[0];

        return strlen($name) >= $uniquePrefix && strpos($option, $name) === 0;
    }

    /**
     * Cancels counit's coroutines that wait in a curl request; see endProcess().
     */
    private static function abortCurlWaits(): void
    {
        if (self::$curlWaitsAborted || version_compare((string) phpversion('swoole'), '6.3.0', '<')) {
            return;
        }
        self::$curlWaitsAborted = true;

        $current = Coroutine::getCid();
        for ($pass = 0; $pass < 16; $pass++) {
            $aborted = false;
            // Cancelling resumes the coroutine at once, which can end it and others: the list
            // is copied first and every entry is checked again.
            $cids = Coroutine::list();
            foreach ($cids instanceof \Traversable ? iterator_to_array($cids, false) : [] as $cid) {
                if (!is_int($cid) || $cid === $current || !Coroutine::exists($cid)) {
                    continue;
                }
                $trace = Coroutine::getBackTrace($cid, DEBUG_BACKTRACE_IGNORE_ARGS);
                $frame = is_array($trace) ? ($trace[0] ?? null) : null;
                if (!is_array($trace)
                    || !is_array($frame)
                    || isset($frame['class'])
                    || !is_string($frame['function'] ?? null)
                    || strpos($frame['function'], 'curl_') !== 0
                    || array_intersect([Counit::class, CoroutineGroup::class], array_column($trace, 'class')) === []) {
                    continue;
                }

                try {
                    // The second parameter exists as of Swoole 6.1.
                    $aborted = Coroutine::cancel($cid, true) || $aborted; // @phpstan-ignore arguments.count
                } catch (\Throwable $e) {
                    // Whatever the aborted coroutine let through must not keep the process alive.
                }
            }
            if (!$aborted) {
                break;
            }
        }
    }
}
