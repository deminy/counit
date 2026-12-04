<?php

declare(strict_types=1);

namespace Deminy\Counit;

use Swoole\Coroutine;

class Helper
{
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
     * explicit option off.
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
        $argv       = self::optionArguments($argv);
        $attributes = [];
        $configFile = null;
        foreach ($argv as $i => $arg) {
            if (!is_string($arg)) {
                continue;
            }
            if ($arg === '-c' || $arg === '--configuration') {
                $configFile = isset($argv[$i + 1]) && is_string($argv[$i + 1]) ? $argv[$i + 1] : null;
            } elseif (strpos($arg, '--configuration=') === 0) {
                $configFile = substr($arg, strlen('--configuration='));
            } elseif (strpos($arg, '-c') === 0 && $arg !== '-c' && strpos($arg, '--') !== 0) {
                $configFile = substr($arg, 2);
            }
        }
        if ($configFile !== null && is_dir($configFile)) {
            $directory  = rtrim($configFile, '/\\');
            $configFile = is_file($directory . '/phpunit.xml') ? $directory . '/phpunit.xml' : $directory . '/phpunit.xml.dist';
        } elseif ($configFile === null && !in_array('--no-configuration', $argv, true)) {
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

        if (getenv('COUNIT_SILENCE_TEARDOWN_NOTICE') !== false) {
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
        if (empty($prefix)) {
            $prefix = uniqid('test-key-') . '-' . getmypid() . '-';
        }
        self::$prefix = $prefix;
    }
}
