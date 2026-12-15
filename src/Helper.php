<?php

declare(strict_types=1);

namespace Deminy\Counit;

use Swoole\Coroutine;

class Helper
{
    /** How often abortCurlWaits() looks for a coroutine that waits in a curl request again. */
    private const ABORT_PASSES = 8;

    /**
     * Whether PHPUnit runs outside the coroutine scheduler and each test body gets a scheduler of
     * its own (see timeLimitedRun()). Set by the `counit` script only.
     *
     * @internal this property is not covered by the backward compatibility promise for counit
     */
    public static bool $schedulerPerTest = false;

    protected static string $prefix = '';

    protected static int $counter = 0;

    private static ?bool $framesHidden = null;

    /**
     * Reasons a notice() was already issued for, so each is announced once per process.
     *
     * @var array<string, true>
     */
    private static array $noticesIssued = [];

    /** The hook flags to restore once PHPUnit's wait for a child process is over; null outside one. */
    private static ?int $suspendedHookFlags = null;

    /** The status of the exit() that ended the run from inside a coroutine; null while there was none. */
    private static ?int $exitStatus = null;

    /** What the test body printed in its own scheduler; see inOwnScheduler(). */
    private static string $ownSchedulerOutput = '';

    /** Whether abortCurlWaits() has run: once per process. */
    private static bool $curlWaitsAborted = false;

    /**
     * Check to see if running unit tests using counit, with the Swoole extension enabled.
     */
    public static function isCoroutineFriendly(): bool
    {
        return extension_loaded('swoole') && (Coroutine::getCid() !== -1);
    }

    /**
     * The coroutine hook flags counit runs tests under. STDIO, file and process operations are
     * excluded from the hooks, because all three are used by PHPUnit's own machinery outside any
     * test's assertion-counting window: it writes to STDOUT (progress output) and to files (e.g.,
     * the result cache) between tests, and it spawns a child process -- reading its result through
     * pipes -- for every test marked #[RunInSeparateProcess] / #[RunTestsInSeparateProcesses] (or
     * when --process-isolation is used). If those calls yielded, pending test coroutines would
     * resume while no window is open, and the assertions they perform there are wiped by the next
     * test's counter reset, silently vanishing from the run's reported total (see CounitExtension
     * for how the total is kept exact). With the exclusions, tests doing real file IO or spawning
     * processes simply block for that operation's duration instead of yielding; network IO and
     * sleep() -- what this package exists to parallelize -- stay hooked.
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
     * Turns the coroutine hooks off while PHPUnit waits for a child process (a process-isolated
     * test, a PHPT section), and back on once it has it. The hook mask alone no longer keeps that
     * wait from yielding: as of PHPUnit 13.5 the wait polls proc_get_status() with usleep(), which
     * SWOOLE_HOOK_SLEEP turns into a yield as soon as the interval reaches a millisecond -- that
     * is, whenever the child needs longer than about 1.5 ms to exit after closing its output,
     * which a loaded machine makes likely. The pending test coroutines then run while no test's
     * assertion-counting window is open, and the next counter reset wipes what they asserted: the
     * run's total came out short, depending on the machine's load, and still exited 0. Nothing
     * else can run while the main coroutine blocks, so only PHPUnit's own calls see the cleared
     * mask. Unlike the mask Coroutine::set() takes, Runtime::setHookFlags() applies at once.
     *
     * resumeCoroutineHooks() is also called at the next test's start and at the end of the run:
     * were PHPUnit ever to skip the event that ends the wait, the run must not stay blocking.
     */
    public static function suspendCoroutineHooks(): void
    {
        if (self::$suspendedHookFlags === null && self::isCoroutineFriendly()) {
            self::$suspendedHookFlags = \Swoole\Runtime::getHookFlags();
            \Swoole\Runtime::setHookFlags(0);
        }
    }

    public static function resumeCoroutineHooks(): void
    {
        if (self::$suspendedHookFlags !== null) {
            \Swoole\Runtime::setHookFlags(self::$suspendedHookFlags);
            self::$suspendedHookFlags = null;
        }
    }

    /**
     * Ends the process from inside the coroutine scheduler, as exit() does in blocking mode: at
     * once, with the given status, with the shutdown functions run and with nothing further of
     * the run. $status is what exit() takes: an integer status, or a string that is printed
     * (status 0). Call it with the status of a Swoole\ExitException that counit caught, or
     * instead of exit().
     *
     * Swoole turns exit() inside a coroutine into an exception at the call site, which unwinds
     * into whatever catches a Throwable there: PHPUnit reports it as an error of the test that
     * happens to run, or as a crash of its own, and the run goes on. A coroutine cannot end the
     * process, but it can end the scheduler: Event::exit() makes Swoole\Coroutine\run() return
     * to the `counit` script as soon as this coroutine yields, with every coroutine left
     * suspended where it is -- no finally block and no Counit::defer() cleanup of theirs runs, as
     * none runs after exit() in blocking mode (one exception: abortCurlWaits()) -- and the
     * script, outside any coroutine, where exit() is not intercepted, exits with
     * pendingExitStatus(). The output buffers of the
     * calling coroutine are printed first, as exit() flushes them; Swoole keeps a buffer stack
     * per coroutine, and those of the other coroutines are lost with them. (Checked on Swoole
     * 5.1 to 6.3. Event::defer() and Timer::after() are no way out: their callbacks run in a
     * coroutine too.)
     *
     * Without Swoole, or outside a coroutine, this is exit($status).
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function endProcess(mixed $status = 0): never
    {
        if (!self::isCoroutineFriendly()) {
            exit(is_int($status) || is_string($status) ? $status : 0);
        }

        // exit() with a string prints it and ends the process with status 0. (Not a second
        // time, when the end is passed on by leaveSchedulerIfEnding().)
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
        // wait on no misuse to warn about.
        // Event::exit() is deferred into the event loop, as it only stops a loop that runs: the
        // scheduler starts its loop when the coroutine PHPUnit runs on yields for the first
        // time, which can be this very yield (a call from setUp() of the first test).
        Coroutine::set(['enable_deadlock_check' => false, 'log_level' => SWOOLE_LOG_ERROR]);
        \Swoole\Event::defer(static function (): void {
            \Swoole\Event::exit();
        });

        while (true) {
            Coroutine::yield();
        }
    }

    /**
     * Passes the end of the process on to the calling coroutine; called where a coroutine that
     * counit started has handed control back. A coroutine that calls endProcess() before its
     * first yield is still running on its creator's stack: its yield returns to the creator
     * and not to the event loop, and the creator -- the coroutine PHPUnit runs on, for a test
     * -- would go on and start every remaining test before it yields for the first time.
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function leaveSchedulerIfEnding(): void
    {
        if (self::$exitStatus !== null && self::isCoroutineFriendly()) {
            self::endProcess(self::$exitStatus);
        }
    }

    /**
     * Suspends the calling coroutine for good when the process is ending: called where a
     * coroutine that endProcess() took out of its wait arrives in counit's code again -- with
     * the exception it was aborted with, or by returning, when its body caught that. Nothing of
     * the run may follow: its verdict is not filed, its cleanups do not run, and above all the
     * coroutine that waits for it is not resumed -- that is PHPUnit's for a joined test, which
     * would go on with the next test. Nothing of it is printed: it is not the coroutine that
     * ended the process. A no-op (one comparison) in a run that is not ending.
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
     * The status to end the process with once Swoole\Coroutine\run() has returned, or null when
     * the run ended by itself; see endProcess().
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function pendingExitStatus(): ?int
    {
        return self::$exitStatus;
    }

    /**
     * Whether this invocation actually runs tests -- as opposed to a CLI command (--version,
     * --help, --list-*, --migrate-configuration, ...), an invalid invocation (unknown option,
     * missing test file or configuration file), or anything else PHPUnit finishes by calling
     * exit() directly instead of returning an exit code from Application::run().
     *
     * The distinction matters because the `counit` script runs Application::run() inside a
     * coroutine, and Swoole intercepts exit() there: it throws a Swoole\ExitException at the
     * exit() call site, which PHPUnit's own catch-all then mistakes for an internal error -- the
     * output gains a bogus "An error occurred inside PHPUnit" block and the exit code becomes
     * 255 (formerly with a raw fatal backtrace on top), where blocking mode prints a clean
     * message and exits 0 or 2. Invocations that run no tests need no coroutine scheduler at
     * all, so the script routes them through its plain blocking branch, where PHPUnit's direct
     * exits work natively -- output and exit code byte-identical to plain PHPUnit.
     *
     * The decision mirrors Application::run()'s own routing through PHPUnit's public CLI-parser
     * API (no option strings duplicated): every command accessor the three
     * executeCommandsThat*() methods consult, plus the pre-flight checks that end in a direct
     * exit before any test could run -- a named configuration that resolves to no file (through
     * PHPUnit's own XmlConfigurationFileFinder, which accepts a DIRECTORY and falls back to the
     * cwd candidates: `-c <dir>` is a valid, test-running shape and must stay concurrent), a
     * --test-files-file/--test-id-filter-file that does not exist, a path argument that does not
     * exist ("Test file ... not found"), and the empty invocation (no configuration resolvable,
     * no arguments, no test-files-file: PHPUnit prints its help with exit code 1). The probe is
     * deliberately one-sided: only a POSITIVE identification routes to blocking mode; on any
     * surprise (changed internals, an accessor gone) the concurrent path is kept, so a real test
     * run can never be silently downgraded to blocking speed.
     *
     * PHPUnit bail-outs the probe cannot see -- any exit discovered only after the CLI parse: a
     * malformed or unreadable XML configuration, a missing bootstrap script, a test-suite
     * <directory> that does not exist on disk, and their kin -- do happen inside the coroutine.
     * InterceptedExit gives them their blocking outcome after the fact: it swallows the crash
     * block PHPUnit prints for the intercepted exit and restores the exit's own status. The
     * routing here stays the first line: an invocation it identifies never enters the
     * scheduler, whatever PHPUnit's crash reporting looks like.
     *
     * @param list<string> $argv
     */
    public static function invocationRunsTests(array $argv): bool
    {
        $queuedEvents = self::queuedEventCount();

        try {
            // fromParameters() expects the full argv: its parser discards the first element (the
            // program name) itself, exactly as Application::run() hands it over.
            $cliConfiguration = self::cliArgumentsBuilder()->fromParameters($argv);
        } catch (\PHPUnit\TextUI\CliArguments\Exception) {
            // Invalid CLI usage: PHPUnit reports it and exits directly. That exit must not
            // happen inside a coroutine.
            return false;
        } catch (\Throwable) {
            // Changed PHPUnit internals (the builder could not even be constructed): keep the
            // concurrent path, as below.
            self::announceUnroutableInvocation();

            return true;
        } finally {
            self::discardEventsQueuedSince($queuedEvents);
        }

        try {
            $commands = [
                'generateConfiguration', 'migrateConfiguration', 'validateConfiguration',
                'hasAtLeastVersion', 'version', 'checkPhpConfiguration', 'checkVersion', 'help',
                'warmCoverageCache', 'listSuites', 'listGroups', 'listTestIds', 'listTests',
                'hasListTestsXml', 'listTestFiles', 'showEffectiveConfiguration',
            ];
            foreach ($commands as $command) {
                // validateConfiguration and listTestIds exist only as of PHPUnit 13,
                // showEffectiveConfiguration as of PHPUnit 13.5.
                if (method_exists($cliConfiguration, $command) && $cliConfiguration->{$command}() === true) {
                    return false;
                }
            }

            // PHPUnit's own resolution: `-c <file>` returns the path as named (existing or
            // not), `-c <dir>` resolves the phpunit.xml/phpunit.dist.xml/phpunit.xml.dist
            // candidates inside it (false when none -- PHPUnit then proceeds on its DEFAULT
            // configuration and still runs the path arguments), and without -c the same
            // candidates in the cwd. Only a named-but-nonexistent file is a pre-flight exit.
            $configurationFile = (new \PHPUnit\TextUI\CliArguments\XmlConfigurationFileFinder())->find($cliConfiguration);
            if ($configurationFile !== false && !is_file($configurationFile)) {
                return false;
            }

            // Both filter files are validated by PHPUnit before any test runs; both accessor
            // pairs exist only as of PHPUnit 13.
            foreach ([['hasTestFilesFile', 'testFilesFile'], ['hasTestIdFile', 'testIdFile']] as [$has, $get]) {
                if (method_exists($cliConfiguration, $has) && $cliConfiguration->{$has}() === true
                    && method_exists($cliConfiguration, $get) && !is_file((string) $cliConfiguration->{$get}())) {
                    return false;
                }
            }

            foreach ($cliConfiguration->arguments() as $argument) {
                if (!file_exists($argument)) {
                    return false;
                }
            }

            // Nothing to run at all: no resolvable configuration, no path arguments, no test
            // list. PHPUnit prints its help and exits 1. (The method_exists() guard covers the
            // PHPUnit 12.5 line, which the analyzed vendor tree cannot see.)
            if ($configurationFile === false && $cliConfiguration->arguments() === []
                && !(method_exists($cliConfiguration, 'hasTestFilesFile') && $cliConfiguration->hasTestFilesFile() === true)) { // @phpstan-ignore function.alreadyNarrowedType
                return false;
            }
        } catch (\Throwable) {
            // Changed PHPUnit internals: keep the concurrent path rather than silently running
            // every suite at blocking speed.
            self::announceUnroutableInvocation();

            return true;
        }

        return true;
    }

    /**
     * Whether the invocation enforces time limits (--enforce-time-limit, or enforceTimeLimit="true"
     * in the XML configuration) or a time limit for the run (--timeout, PHPUnit 13.4+), with pcntl
     * available. PHPUnit arms and handles those limits with pcntl_signal() and pcntl_alarm(), which
     * Swoole 6.3.1+ disables while a coroutine scheduler runs. So the `counit` script runs such an
     * invocation outside any scheduler, and each test body gets one of its own (inOwnScheduler()),
     * on every Swoole series alike. No concurrency is lost: TimeLimit and VerdictSequencing join
     * every test of such a run anyway. Code outside the body -- setUp(), before-test hooks,
     * class-level hooks, data providers -- then runs outside any coroutine; see
     * docs/compatibility.md. On any surprise (changed PHPUnit internals, an unreadable XML file)
     * the answer is false: the run then takes the ordinary concurrent path.
     *
     * @param list<string> $argv
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function timeLimitedRun(array $argv): bool
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_alarm') || !function_exists('pcntl_async_signals')) {
            return false;
        }

        $queuedEvents = self::queuedEventCount();

        try {
            $cli = self::cliArgumentsBuilder()->fromParameters($argv);
            // --timeout exists only as of PHPUnit 13.4.
            if (method_exists($cli, 'hasTimeout') && $cli->hasTimeout()) { // @phpstan-ignore function.alreadyNarrowedType
                return true;
            }
            // PHPUnit does not enforce time limits while a debugging session is active, and
            // TimeLimit then joins nothing; see TimeLimit::enforcedForRun().
            if (extension_loaded('xdebug') && function_exists('xdebug_is_debugger_active') && xdebug_is_debugger_active()) {
                return false;
            }
            if ($cli->hasEnforceTimeLimit()) {
                return $cli->enforceTimeLimit();
            }

            $file = (new \PHPUnit\TextUI\CliArguments\XmlConfigurationFileFinder())->find($cli);

            return $file !== false
                && self::newPhpunitObject(\PHPUnit\TextUI\XmlConfiguration\Loader::class, self::discardingEmitter(...))->load($file)->phpunit()->enforceTimeLimit();
        } catch (\PHPUnit\Exception) {
            // Invalid CLI usage or an unreadable XML file: PHPUnit reports it.
            return false;
        } catch (\Throwable) {
            self::notice('time-limited-run', 'could not tell whether time limits are enforced in this run (PHPUnit\'s internals have changed); if they are, on Swoole 6.3.1+ they may not work.');

            return false;
        } finally {
            self::discardEventsQueuedSince($queuedEvents);
        }
    }

    /**
     * Runs $callable in a coroutine scheduler of its own and hands its result, or what it threw,
     * back to the caller outside the scheduler; used for each test body when $schedulerPerTest is
     * set. An exit() honored inside it (endProcess()) ends the process here, outside it.
     *
     * The scheduler ends as soon as $callable returns: a coroutine or a Swoole\Timer the test
     * left behind stays suspended for good, and nothing of it runs any more (Swoole\Event::exit();
     * checked on Swoole 4.8 to 6.3) -- where Swoole\Coroutine\run() would wait for it, past the
     * test's time limit or forever. What $callable prints is captured and printed again outside
     * the scheduler, into PHPUnit's output buffer: Swoole gives every coroutine an output-buffer
     * stack of its own.
     *
     * A time limit's handler (php-invoker's for --enforce-time-limit, PHPUnit 13.5's for --timeout)
     * throws in whichever coroutine runs PHP code when the alarm is dispatched. Where no catch block
     * of counit's is around -- a wrapper's bookkeeping after the body, a coroutine the test started
     * itself (go()) -- Swoole would end the process with "Uncaught TimeoutException". So while the
     * scheduler runs, a stand-in throws the exception only below abortable(); anywhere else it is
     * kept as the test's verdict, and the scheduler ends at once, as above. The test's coroutines
     * are then not resumed: its tearDown() does not run.
     *
     * PHPUnit 13.5's --timeout handler sets its alarm again when it handles one, which Swoole 6.3.1+
     * refuses inside the scheduler. While the body runs, a stand-in handler aborts the test with
     * PHPUnit's own exception instead, and PHPUnit's handler is called once the scheduler has
     * ended. Known residual: a test that catches the abort and keeps running is stopped by
     * PHPUnit's watchdog process, not by PHPUnit's grace-period alarm, which is set only after the
     * body ends.
     *
     * @template T
     *
     * @param callable(): T $callable
     *
     * @return T
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function inOwnScheduler(callable $callable): mixed
    {
        $limiter  = \PHPUnit\Runner\TimeLimit\TimeLimitHandler::class;
        $handler  = null;
        $fired    = false;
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
                    $late ??= $t;
                }
            });
        };

        // Where a time limit's exception goes; see above.
        $deliver = static function (\Throwable $t) use (&$late, $end): void {
            if (Coroutine::getCid() === -1 || self::insideAbortable()) {
                throw $t;
            }
            $late ??= $t;
            $end();
        };

        if (function_exists('pcntl_signal_get_handler')) {
            $current = pcntl_signal_get_handler(SIGALRM);
            $scope   = $current instanceof \Closure ? (new \ReflectionFunction($current))->getClosureScopeClass()?->getName() : null;
            if ($current instanceof \Closure && $scope === \SebastianBergmann\Invoker\Invoker::class) {
                // --enforce-time-limit: php-invoker's handler only throws, and makes no pcntl call.
                $handler = $current;
                pcntl_signal(SIGALRM, static function (mixed ...$arguments) use ($current, $deliver): void {
                    try {
                        $current(...$arguments);
                    } catch (\Throwable $t) {
                        $deliver($t);
                    }
                });
            } elseif (method_exists($limiter, 'isExceededWithin') && method_exists($limiter, 'exceptionForAbortedTest') && $limiter::isActive()) { // @phpstan-ignore function.alreadyNarrowedType
                // PHPUnit 13.5's --timeout handler.
                if ($scope === $limiter) {
                    $handler = $current;
                    pcntl_signal(SIGALRM, static function () use ($limiter, $deliver, &$fired): void {
                        if (!$fired && $limiter::isExceededWithin(0)) {
                            $fired = true;

                            $deliver($limiter::exceptionForAbortedTest());
                        }
                    });
                } else {
                    self::notice('timeout-handler', 'PHPUnit\'s --timeout handler is not the one counit expects (PHPUnit\'s internals have changed); on Swoole 6.3.1+ an exceeded --timeout may not abort the test.');
                }
            }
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
                pcntl_signal(SIGALRM, $handler);
                if ($fired) {
                    try {
                        // Sets the grace-period alarm; the exception it throws is the stand-in's.
                        $handler(SIGALRM);
                    } catch (\Throwable) {
                    }
                }
            }

            echo self::$ownSchedulerOutput;
            self::$ownSchedulerOutput = '';
        }

        // What the body threw takes precedence over a limit exceeded after it.
        $thrown ??= $late;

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
     * around, so a time limit's exception or an abort (Signals::join()) may be thrown there; see
     * inOwnScheduler(). A frame has no window, unlike a flag set and cleared around the call. Call
     * it only inside a try block that catches every Throwable.
     *
     * @template T
     *
     * @param callable(): T $callable
     *
     * @return T
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function abortable(callable $callable): mixed
    {
        return $callable();
    }

    /**
     * Whether the coroutine $cid (0: the current one) runs below abortable().
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function insideAbortable(int $cid = 0): bool
    {
        /** @var list<array{function: string, class?: string}>|false $frames */
        $frames = $cid === 0 ? debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) : Coroutine::getBackTrace($cid, DEBUG_BACKTRACE_IGNORE_ARGS);
        foreach (is_array($frames) ? $frames : [] as $frame) {
            if ($frame['function'] === 'abortable' && ($frame['class'] ?? null) === self::class) {
                return true;
            }
        }

        return false;
    }

    /**
     * PHPUnit 13.2+ registers its SIGINT handler from Application::run(), inside the scheduler,
     * where Swoole 6.3.1+ refuses pcntl_signal(). The private method has no state of its own (its
     * handler is a static closure over the process id), so it is called here, before the scheduler
     * starts, and the single warning for PHPUnit's own refused call is dropped until the test run
     * starts (stopDroppingRefusedRegistration()). Known residual: an interrupt while PHPUnit loads
     * its configuration already counts as the first one.
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function registerInterruptHandlerEarly(): void
    {
        if (!function_exists('pcntl_signal') || !self::phpunitIncludes(['13.2' => '13.2.0'])) {
            return;
        }

        try {
            (new \ReflectionMethod(\PHPUnit\TextUI\Application::class, 'registerInterruptHandler'))->invoke(new \PHPUnit\TextUI\Application());
        } catch (\Throwable) {
            self::notice('interrupt-handler', 'could not register PHPUnit\'s SIGINT handler before the coroutine scheduler starts (PHPUnit\'s internals have changed); on Swoole 6.3.1+ an interrupt may not stop the run.');

            return;
        }

        set_error_handler(self::dropRefusedRegistration(...), E_WARNING);
    }

    /**
     * Removes the error handler registerInterruptHandlerEarly() registered, if it is still the
     * topmost one; called when the test run starts.
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function stopDroppingRefusedRegistration(): void
    {
        $top = set_error_handler(null);
        restore_error_handler();

        if ($top instanceof \Closure && (new \ReflectionFunction($top))->getName() === 'dropRefusedRegistration') {
            restore_error_handler();
        }
    }

    /**
     * The hook methods PHPUnit collected for a test class, read through PHPUnit's own (cached)
     * HookMethods API. As of PHPUnit 13.4.0 HookMethods takes an event emitter, through which it
     * warns about misconfigured hook attributes while collecting a class's hooks. It gets PHPUnit's
     * real emitter: the per-class result is cached in a static property, and runBare() collects the
     * class's hooks before any counit code asks, so each warning is still reported exactly once.
     *
     * @param class-string<\PHPUnit\Framework\TestCase> $className
     *
     * @return array<string, \PHPUnit\Runner\HookMethodCollection>
     */
    public static function hookMethods(string $className): array
    {
        return self::newPhpunitObject(\PHPUnit\Metadata\Api\HookMethods::class, static fn (): \PHPUnit\Event\Emitter => \PHPUnit\Event\Facade::emitter())
            ->hookMethods($className)
        ;
    }

    /**
     * Adds counit's source directory to the directories PHPUnit treats as its own code, through
     * the public hook PHPUnit has for that (PHPUnit\Util\ExcludeList::addDirectory(), which a
     * test-support library is meant to call): the stack trace of a failure, an error or an issue
     * then lists the frames of the test only, as under plain PHPUnit, where it used to carry up
     * to six frames of the coroutine wrapper (four in blocking mode).
     *
     * The list is one for all of PHPUnit, so this has two more effects, both the ones PHPUnit's
     * own files have: a diagnostic that counit's own code raises while it is suppressed (the @
     * operator, error_reporting(0)) is no longer recorded as a suppressed issue (visible only
     * with ignoreSuppressionOf...="true"), and the trigger of a deprecation names counit's
     * frames "PHPUnit" instead of "third-party code" (--debug, the Open Test Reporting log).
     * The self/direct/indirect classification does not change: PHPUnit puts both names in one
     * group. The files are also left out of the list a process-isolation child requires up
     * front; the child loads them through the autoloader.
     *
     * Called from CounitExtension::bootstrap() and, once per process, from where each approach
     * enters counit (TestCase::invokeTestMethod(), Counit::create()): the child process of a
     * process-isolated test does not bootstrap the extension, and neither does a run that has
     * not registered it. Only the bootstrap call announces a failure: in the child process a
     * notice would be output of the test and turn it into an error, and the main process has
     * announced it by then. The directory is the absolute path of this one, not a pattern.
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function hideFramesFromStackTraces(bool $announce = false): void
    {
        if (self::$framesHidden === null) {
            try {
                \PHPUnit\Util\ExcludeList::addDirectory(__DIR__);
                self::$framesHidden = true;
            } catch (\Throwable) {
                self::$framesHidden = false;
            }
        }

        if ($announce && !self::$framesHidden) {
            self::notice('stack-trace-frames', 'could not hide counit\'s own frames from stack traces (PHPUnit\'s internals have changed); the listings show them.');
        }
    }

    /**
     * PHPUnit's reader of a test's coverage metadata (#[CoversClass], #[UsesClass],
     * #[CoversNothing], ...), which TestRunner filters a test's code coverage with. See Coverage.
     */
    public static function coverageMetadataApi(): \PHPUnit\Metadata\Api\CodeCoverage
    {
        return self::newPhpunitObject(\PHPUnit\Metadata\Api\CodeCoverage::class, static fn (): \PHPUnit\Event\Emitter => \PHPUnit\Event\Facade::emitter());
    }

    /**
     * Announces a degradation once per process (per $reason), on STDERR -- excluded from the
     * coroutine hooks, so writing it cannot yield. counit reads several PHPUnit internals by
     * reflection; when one of them changes, the affected feature falls back to counit's
     * pre-existing behavior instead of failing the run, and must say so here: a fallback without
     * a notice degrades silently, which is how PHPUnit 13.4.0's internal changes went unnoticed
     * while every run kept exiting 0. Set COUNIT_SILENCE_TEARDOWN_NOTICE=1 to silence every
     * counit notice.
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

    /**
     * Whether the installed PHPUnit includes a change that shipped in patch releases of its
     * maintained lines -- PHPUnit has changed behavior counit mirrors that way, without any API to
     * detect it. $firstReleases maps each series that received the change to its first release
     * containing it (e.g. ['12.5' => '12.5.43', '13.4' => '13.4.6']); a series newer than every
     * listed one includes it, an older or unlisted one does not. A development build of a listed
     * series (e.g. "13.4-dev") counts as including it, as its branch has the change. If the
     * version cannot be read, the change is assumed missing and a notice says so.
     *
     * @param non-empty-array<string, string> $firstReleases
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function phpunitIncludes(array $firstReleases): bool
    {
        try {
            $version = \PHPUnit\Runner\Version::id();
            $series  = \PHPUnit\Runner\Version::series();
        } catch (\Throwable) {
            self::notice('phpunit-version', 'could not read PHPUnit\'s version; behavior that changed in recent PHPUnit releases (e.g. how a skip in tearDown() is reported) is mirrored as in older releases.');

            return false;
        }

        if (isset($firstReleases[$series])) {
            return preg_match('/^\d+\.\d+\.\d+/', $version) !== 1 || version_compare($version, $firstReleases[$series], '>=');
        }

        foreach (array_keys($firstReleases) as $listedSeries) {
            if (version_compare($series, (string) $listedSeries, '<=')) {
                return false;
            }
        }

        return true;
    }

    public static function getNewKey(): string
    {
        if (self::$prefix === '') {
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

    protected static function initPrefix(string $prefix = ''): void
    {
        if ($prefix === '') {
            $prefix = uniqid('test-key-') . '-' . getmypid() . '-';
        }
        self::$prefix = $prefix;
    }

    private static function dropRefusedRegistration(int $level, string $message): bool
    {
        return $message === 'pcntl_signal() has been disabled for security reasons';
    }

    /**
     * Takes the test coroutines that wait in a hooked curl call out of it before the process
     * ends. Swoole 6.3 requires that no coroutine waits on a curl handle when the handle is
     * freed, and PHP frees every object at shutdown: `assert(!co)` in the extension's
     * php_swoole_curl.h. PHP 8.5 no longer defines NDEBUG for release builds, so there the
     * assertion is compiled in and aborts the process (SIGABRT, exit code 134) after the
     * shutdown functions have run -- whatever ends the process, a fatal error included. (Seen
     * with Swoole 6.3.0 on PHP 8.5.13; the same extension on PHP 8.4 and Swoole 6.2 on PHP 8.5
     * exit cleanly.) On PHP 8.4 and older nothing is known to go wrong; the coroutines are
     * aborted there all the same, so that one behavior comes with a Swoole series and not with
     * a PHP version, and CI -- which has no job with Swoole on PHP 8.5 -- sees it.
     *
     * The coroutine is aborted as Signals aborts a test that exceeded its time limit: cancelled
     * with an exception at the curl call, so its finally blocks and after-test hooks run and the
     * rest of its body does not; counit then parks it where the exception -- or a body that
     * caught it -- arrives in its code again (parkIfEnding()). What the aborted coroutine does
     * next can be another request, in a finally block or a tearDown(): the coroutines are
     * scanned again until none waits in one, ABORT_PASSES times at most.
     * Only coroutines counit started (Counit::create(), CoroutineGroup::run()) are aborted, as
     * only there the exception is known to be caught: uncaught in a coroutine, it is a fatal
     * error. A coroutine a test started itself and the coroutine PHPUnit runs on (a setUp() or a
     * test of the manual approach outside Counit::create() that waits for a request) are left
     * where they are, and so is a test that answers every failed request with another one: the
     * abort remains for those.
     *
     * A wait is recognized by the function the coroutine is suspended in: every function of
     * ext-curl that Swoole hooks is a global function named curl_*, and no function of user
     * code can be the innermost frame of a suspended coroutine.
     *
     * Rejected alternatives: cancelling without an exception lets the rest of the body run with
     * a failed request; switching the curl hook off does not reach a request in flight; and
     * nothing in PHP ends a process with a given status without freeing its objects.
     */
    private static function abortCurlWaits(): void
    {
        if (self::$curlWaitsAborted || version_compare((string) phpversion('swoole'), '6.3.0', '<')) {
            return;
        }

        self::$curlWaitsAborted = true;

        $current = Coroutine::getCid();

        for ($pass = 0; $pass < self::ABORT_PASSES; $pass++) {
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
                    || !str_starts_with($frame['function'], 'curl_')
                    || array_intersect([Counit::class, CoroutineGroup::class], array_column($trace, 'class')) === []) {
                    continue;
                }

                try {
                    // The stubs PHPStan reads predate the second parameter, added in Swoole 6.1.
                    $aborted = Coroutine::cancel($cid, true) || $aborted; // @phpstan-ignore arguments.count
                } catch (\Throwable) {
                    // Whatever the aborted coroutine let through must not keep the process alive.
                }
            }

            if (!$aborted) {
                break;
            }
        }
    }

    private static function announceUnroutableInvocation(): void
    {
        self::notice('invocation-routing', 'could not inspect the command line through PHPUnit\'s CLI parser (PHPUnit\'s internals have changed); tests still run concurrently, but --version, --help and invalid options may end with an error message and exit code 255.');
    }

    /**
     * PHPUnit's CLI arguments builder. As of PHPUnit 13.4.0 the builder takes an event emitter,
     * through which it reports deprecated options and ignored option values while parsing.
     * Application::run() parses the same argv again right after this probe, with PHPUnit's real
     * emitter, so the probe's copy gets a silent emitter: PHPUnit's own DispatchingEmitter around a
     * dispatcher that discards every event. Handing it the real emitter instead would report each
     * such deprecation/warning twice. Before 13.4.0 the builder cannot be given an emitter: it
     * reports through PHPUnit's global one; see discardEventsQueuedSince().
     */
    private static function cliArgumentsBuilder(): \PHPUnit\TextUI\CliArguments\Builder
    {
        return self::newPhpunitObject(\PHPUnit\TextUI\CliArguments\Builder::class, self::discardingEmitter(...));
    }

    /**
     * An event emitter whose events go nowhere, for the PHPUnit objects counit instantiates
     * before the run (PHPUnit 13.4+ constructor parameter; see newPhpunitObject()).
     */
    private static function discardingEmitter(): \PHPUnit\Event\Emitter
    {
        // The telemetry system is borrowed from PHPUnit's own emitter, since its constructor
        // arguments vary between PHPUnit versions.
        $system = (new \ReflectionProperty(\PHPUnit\Event\DispatchingEmitter::class, 'system'))->getValue(\PHPUnit\Event\Facade::emitter());
        if (!$system instanceof \PHPUnit\Event\Telemetry\System) {
            throw new \UnexpectedValueException('Unable to obtain the telemetry system of PHPUnit\'s event emitter.');
        }

        return new \PHPUnit\Event\DispatchingEmitter(
            new class implements \PHPUnit\Event\Dispatcher {
                public function dispatch(\PHPUnit\Event\Event $event): void
                {
                }
            },
            $system,
        );
    }

    /**
     * The number of events waiting in PHPUnit's deferring dispatcher, which queues every event
     * until the event system is sealed, shortly before the tests run. Null where nobody needs to
     * know (PHPUnit 13.4.0+, see discardEventsQueuedSince()) or where it cannot be read.
     */
    private static function queuedEventCount(): ?int
    {
        if (self::phpunitIncludes(['13.4' => '13.4.0'])) {
            return null;
        }

        try {
            return self::queuedEvents()?->count() ?? 0;
        } catch (\Throwable) {
            self::announceUnsilencedProbe();

            return null;
        }
    }

    /**
     * Before PHPUnit 13.4.0 the CLI arguments builder reports a deprecated option, an ignored
     * option value, a repeated option or two options that exclude each other through PHPUnit's
     * global event emitter. The routing probe parses the command line before Application::run()
     * parses it again, so each such deprecation or warning was queued, counted and listed twice
     * ("PHPUnit Deprecations: 2" where plain PHPUnit reports 1). The probe's copies are taken
     * out of the queue again: everything queued after the first $kept events.
     */
    private static function discardEventsQueuedSince(?int $kept): void
    {
        if ($kept === null) {
            return;
        }

        try {
            $events = self::queuedEvents();
            if ($events === null || $events->count() <= $kept) {
                return;
            }

            $remaining = new \PHPUnit\Event\EventCollection();
            $remaining->add(...array_slice($events->asArray(), 0, $kept));

            (new \ReflectionProperty(\PHPUnit\Event\DeferringDispatcher::class, 'events'))->setValue(self::deferringDispatcher(), $remaining);
        } catch (\Throwable) {
            self::announceUnsilencedProbe();
        }
    }

    /**
     * The queue of PHPUnit's deferring dispatcher; null while PHPUnit has not created one.
     */
    private static function queuedEvents(): ?\PHPUnit\Event\EventCollection
    {
        $dispatcher = self::deferringDispatcher();
        if ($dispatcher === null) {
            return null;
        }

        $events = (new \ReflectionProperty(\PHPUnit\Event\DeferringDispatcher::class, 'events'))->getValue($dispatcher);
        if (!$events instanceof \PHPUnit\Event\EventCollection) {
            throw new \UnexpectedValueException('Unable to read the queue of PHPUnit\'s deferring dispatcher.');
        }

        return $events;
    }

    private static function deferringDispatcher(): ?\PHPUnit\Event\DeferringDispatcher
    {
        $dispatcher = (new \ReflectionProperty(\PHPUnit\Event\Facade::class, 'deferringDispatcher'))->getValue(\PHPUnit\Event\Facade::instance());
        if ($dispatcher !== null && !$dispatcher instanceof \PHPUnit\Event\DeferringDispatcher) {
            throw new \UnexpectedValueException('Unable to read PHPUnit\'s deferring dispatcher.');
        }

        return $dispatcher;
    }

    private static function announceUnsilencedProbe(): void
    {
        self::notice('invocation-routing-events', 'could not discard the events of counit\'s own look at the command line (PHPUnit\'s internals have changed); a deprecation or warning PHPUnit raises while parsing the command line may be counted and listed twice.');
    }

    /**
     * Instantiates a PHPUnit-internal class the way the running PHPUnit version expects: without
     * arguments, or -- for the classes that gained a required event-emitter parameter in PHPUnit
     * 13.4.0 (HookMethods, CliArguments\Builder) -- with the emitter $emitter returns.
     *
     * @template T of object
     *
     * @param class-string<T> $className
     * @param \Closure(): \PHPUnit\Event\Emitter $emitter
     *
     * @return T
     */
    private static function newPhpunitObject(string $className, \Closure $emitter): object
    {
        $class       = new \ReflectionClass($className);
        $constructor = $class->getConstructor();
        if ($constructor === null || $constructor->getNumberOfRequiredParameters() === 0) {
            return $class->newInstance();
        }

        return $class->newInstance($emitter());
    }
}
