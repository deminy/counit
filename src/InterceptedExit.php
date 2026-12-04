<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\TextUI\Application;
use Swoole\ExitException;

/**
 * Gives an exit() that PHPUnit calls inside the coroutine scheduler the outcome it has in blocking
 * mode: the same output and the same exit status.
 *
 * PHPUnit ends an invocation it cannot or need not continue by calling exit() itself: a command
 * (--version, --list-tests, ...), invalid usage, a malformed XML configuration, a missing
 * bootstrap script, a test-suite directory that does not exist, a configuration that selects no
 * test at all. The `counit` script runs Application::run() inside a coroutine, where Swoole turns
 * exit() into a thrown Swoole\ExitException. Application::run() catches every Throwable and treats
 * it as a crash: it prints "An error occurred inside PHPUnit" with the exception's trace and calls
 * exit(255) -- a second ExitException, the only one the script gets to see. The message PHPUnit
 * printed before the first exit() is intact, but the output gains a crash block and the status
 * the exit() was called with (0, 1 or 2) is replaced by 255.
 *
 * Helper::invocationRunsTests() keeps the invocations it can identify from the command line out of
 * the scheduler altogether. This class covers the rest, which only PHPUnit can find, and only
 * after it has loaded the configuration. It needs no knowledge of the reasons: an output handler
 * is installed for the coroutine Application::run() is called in, and passes everything through
 * unchanged except what PHPUnit's Application prints while it handles a Swoole\ExitException --
 * that is the crash report of an intercepted exit(), by definition, whatever led to it. The
 * handler finds this out from the call stack: a frame of the Application class that was handed
 * the exception as an argument (up to PHPUnit 13.4, which prints the report piece by piece). It
 * swallows the report and keeps the exception's status, the one the invocation ends with
 * (status()). PHPUnit 13.5 builds the whole report first and has dropped the exception by the
 * time it prints: there the report is recognized by its text, printed by a method of the
 * Application class itself (the same text in the output of a bootstrap script or an extension is
 * passed on), and the status is read from the "exit(2)" of the trace it contains. PHP
 * leaves that argument out when zend.exception_ignore_args is on (as in php.ini-production);
 * the fallback below applies then.
 *
 * Alternatives rejected: predicting these exits before the run (it means mirroring PHPUnit's
 * configuration loader, bootstrap loader and test-suite builder, each a moving internal);
 * assuming a status for a report that carries none (bail-outs end with 1 or 2 depending on the
 * reason); running the phases before the test run outside the scheduler (Application::run() is
 * one method).
 *
 * Fail-soft: if the status cannot be had either way, the report is printed and the invocation
 * ends as it did before this class existed -- crash block, status 255 -- and a notice says so.
 *
 * Not covered: an exit() in user code that PHPUnit runs under a catch of its own. In a test body
 * it is that test's error and the run goes on; in a bootstrap script or a data provider PHPUnit
 * reports the Swoole\ExitException as that script's or provider's error (exit code 2), where
 * blocking mode ends with the script's own status.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class InterceptedExit
{
    /**
     * The status of the exit() whose crash report was swallowed; from then on everything is
     * swallowed, as only the rest of the report and PHPUnit's second exit() follow.
     */
    private static ?int $status = null;

    /**
     * Whether a crash report of an intercepted exit() went through unrecognized.
     */
    private static bool $unrecognized = false;

    /**
     * The output-buffer level of the handler, null while none is installed.
     */
    private static ?int $level = null;

    /**
     * Installs the output handler; called by the `counit` script inside the coroutine it runs
     * PHPUnit in, right before Application::run(). The chunk size of 1 makes PHP call the handler
     * on every write, so output is not held back. (PHPUnit's printers write to php://stdout
     * directly; what reaches the handler is what PHPUnit prints with print/printf -- its bail-out
     * and crash messages, and the output of commands.)
     */
    public static function watch(): void
    {
        self::$status       = null;
        self::$unrecognized = false;

        ob_start(static function (string $chunk): string {
            if ($chunk === '' || self::$status !== null) {
                return '';
            }

            $frames = debug_backtrace();

            foreach ($frames as $frame) {
                if (($frame['class'] ?? null) !== Application::class) {
                    continue;
                }
                foreach ($frame['args'] ?? [] as $argument) {
                    if ($argument instanceof ExitException) {
                        self::$status = self::statusOf($argument->getStatus());

                        return '';
                    }
                }
            }

            // PHPUnit 13.5 prints the report in one piece, when the exception is no longer an
            // argument of any frame: the report is known by its text, and only when a method of
            // the Application class is what prints it -- the same text printed by anything
            // PHPUnit calls (a bootstrap script, an extension) is output like any other.
            if (self::printedByApplication($frames) && str_contains($chunk, 'An error occurred inside PHPUnit') && str_contains($chunk, 'swoole exit')) {
                // The status is taken from the first line of the trace in the report.
                $argumentsShown = !filter_var(ini_get('zend.exception_ignore_args'), FILTER_VALIDATE_BOOLEAN);
                if ($argumentsShown && preg_match('/^#0 .*: exit\((\d*)\)$/m', $chunk, $matches) === 1) {
                    self::$status = (int) $matches[1];

                    return '';
                }
                self::$unrecognized = true;
            }

            return $chunk;
        }, 1);

        self::$level = ob_get_level();
    }

    /**
     * Removes the output handler; called by the script when Application::run() is over, however
     * it ended. Buffers left open above the handler are flushed through it first.
     */
    public static function unwatch(): void
    {
        if (self::$level === null) {
            return;
        }

        while (ob_get_level() >= self::$level) {
            if (!ob_end_flush()) {
                break;
            }
        }
        self::$level = null;
    }

    /**
     * The exit status of an invocation that ended with the given Swoole\ExitException: the status
     * of the exit() PHPUnit called first if its crash report was swallowed, otherwise the
     * exception's own (PHPUnit's crash code, when it is the one of its second exit()).
     */
    public static function status(ExitException $final): int
    {
        if (self::$status !== null) {
            return self::$status;
        }

        if (self::$unrecognized) {
            Helper::notice('intercepted-exit', 'could not recover the exit status PHPUnit ended this invocation with (PHPUnit\'s internals have changed, or zend.exception_ignore_args hides it); its message is intact, but it is followed by a crash report and the exit code is 255.');
        }

        return self::statusOf($final->getStatus());
    }

    /**
     * Whether the output the handler was called for comes from a print or printf() in a method of
     * PHPUnit's Application class itself, not from code that method called. $frames is the
     * handler's backtrace: its own frame first, then the internal function that printed, if a
     * function did, then the code that called it.
     *
     * @param list<array<string, mixed>> $frames
     */
    private static function printedByApplication(array $frames): bool
    {
        $printer  = $frames[1] ?? [];
        $function = $printer['function'] ?? null;

        if (!isset($printer['class']) && is_string($function) && function_exists($function) && (new \ReflectionFunction($function))->isInternal()) {
            $printer = $frames[2] ?? [];
        }

        return ($printer['class'] ?? null) === Application::class;
    }

    /**
     * What PHP makes of an exit() argument: an integer is the status; a string is a message,
     * with status 0.
     */
    private static function statusOf(mixed $status): int
    {
        return is_int($status) ? $status : 0;
    }
}
