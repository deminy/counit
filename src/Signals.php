<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\TestRunner\TestResult\Facade as TestResultFacade;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

/**
 * Lets the signals PHPUnit handles reach a run while the coroutine PHPUnit runs on is waiting.
 *
 * PHPUnit handles three signals, all through pcntl_async_signals(): SIGALRM for the time limit
 * of the run (--timeout, PHPUnit 13.4+) and for the time limit of a test (--enforce-time-limit),
 * whose handlers throw an exception into whatever code is running, and SIGINT (PHPUnit 13.2+),
 * whose handler notes that the run was interrupted so that no further test is started. Under
 * plain PHPUnit the signal also ends the sleep() the test is in, and the handler runs right
 * there: the test is aborted, or continues, at once.
 *
 * PHP only runs a signal handler between two opcodes. While every coroutine is suspended no PHP
 * code runs at all, so under counit the handler ran when the first coroutine resumed, which is
 * when the sleep or IO the test waits in had ended: a run with a 2-second limit ended after the
 * 20-second sleep it was in, and on PHPUnit 13.5 -- whose watchdog process kills a runner that
 * has not reacted 5 seconds after the limit -- it ended with "Killed", exit code 137 and no
 * summary. An interrupted run printed its notice only after every test in flight had finished.
 *
 * So the waits counit owns are bounded: the waiting coroutine wakes up every TICK seconds, which
 * is all it takes for PHP to run a pending handler -- in the waiting coroutine. What the handler
 * did is then applied to the coroutines that are waited for:
 *
 * - A handler that throws (the two time limits) aborts the joined coroutine: it is cancelled with
 *   an exception at the call it is suspended in, so its finally blocks and after-test hooks run
 *   and the rest of the body does not, and the join then throws the handler's exception to its
 *   caller. PHPUnit sees what it sees in blocking mode: the test's body threw the exception.
 *   Both options join every test (see VerdictSequencing and TimeLimit), so the joined coroutine
 *   is the test the alarm was meant for.
 * - An interrupt ends, once, the sleep each suspended coroutine is in, as the signal does for
 *   the test that runs under plain PHPUnit; the test continues from there. Only sleeps are ended:
 *   blocking IO is restarted after a signal in blocking mode, and here it is left alone.
 *
 * Rejected alternatives:
 *
 * - Swoole\Process::signal() and Swoole\Coroutine\System::waitSignal() take the signal over at
 *   the OS level (a handler per signal number exists once), so PHPUnit's own handler would have
 *   to be found and called by counit, for a handler PHPUnit installs again for every test.
 * - Calling pcntl_signal_dispatch() from a timer changes nothing: with pcntl_async_signals()
 *   the dispatch already happens at the first opcode that runs; what was missing is an opcode.
 * - Cancelling without an exception (the only form Swoole 5.1 has) ends the sleep but lets the
 *   rest of the body run, assertions and further sleeps included. Aborting needs the
 *   $throw_exception parameter of Swoole\Coroutine::cancel(), which exists as of Swoole 6.1.
 *   On Swoole 5.1 the waits stay unbounded and a time limit is noticed when the sleep ends, as
 *   before; that only concerns --enforce-time-limit, as PHPUnit 13 needs PHP 8.4, which Swoole
 *   5.1 does not support.
 *
 * Known residuals:
 *
 * - The exception is created by the handler in the waiting coroutine, so its stack trace shows
 *   counit's join instead of the line of the test that was running.
 * - A coroutine suspended in a call Swoole cannot cancel is aborted as soon as it reaches one it
 *   can. Coroutines the aborted test started itself are not aborted; the end-of-run drain waits
 *   for them.
 * - A coroutine past its body (its deferred cleanups and counit's bookkeeping after them, outside
 *   Helper::abortable()) is not aborted, since nothing would catch the abort there: it is waited
 *   for, and the handler's exception is the verdict.
 * - A second SIGINT makes PHPUnit's handler call exit(), which Swoole turns into an exception
 *   inside a coroutine. It is honored where counit sees it -- in its own waits and at the top
 *   of a test's coroutine (see Helper::endProcess()) -- and the process ends at once, as in
 *   blocking mode. A body that catches \Throwable around the call it waits in can still
 *   swallow it. In a run that is not joined no test is the running one for PHPUnit, so its
 *   shutdown handler names none ("Premature end of PHP process", before PHPUnit 13.5).
 * - PHPUnit 13.5 stops a run whose aborted test is still running two seconds after the time
 *   limit, also with exit(): the exit code is the same, but before the exit PHPUnit prints the
 *   result, which starts counit's end-of-run drain, and that waits for the test.
 * - The body is aborted with Swoole\Coroutine\CanceledException, not with the handler's
 *   exception: code that catches \Throwable sees that class, and a body that catches
 *   CanceledException itself and goes on is not reported as aborted.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class Signals
{
    /** How long a wait lasts before the waiting coroutine wakes up to let PHP run pending signal handlers. */
    private const float TICK = 0.05;

    private const array SLEEP_FUNCTIONS = ['sleep', 'usleep', 'time_nanosleep', 'time_sleep_until'];

    private static ?bool $boundedWaits = null;

    private static bool $interruptApplied = false;

    /**
     * Waits until the coroutine $cid has finished; $done is the channel it pushes to as its last
     * action. If a signal handler threw while waiting, the coroutine is aborted and $thrown --
     * what the coroutine itself ended with -- is replaced by the handler's exception, unless the
     * body caught the abort and went on, as it can catch the handler's exception in blocking mode.
     */
    public static function join(Channel $done, int $cid, ?\Throwable &$thrown): void
    {
        if (!self::boundedWaits()) {
            $done->pop();

            return;
        }

        $signal  = null;
        $aborted = false;

        // A handler can throw at any opcode of the waiting coroutine, so the whole wait is inside
        // the try, and the loop also asks Swoole whether the coroutine still exists: the value
        // popped from the channel is lost when the handler throws right as pop() returns. The
        // coroutine pushes without yielding and ends, so apart from that push it never exists
        // without being suspended while this code runs.
        while (true) {
            try {
                while (Coroutine::exists($cid)) {
                    // Cancelling resumes the coroutine at once. It fails while the coroutine is in
                    // a call Swoole cannot cancel, and is tried again after the next tick. (The
                    // stubs PHPStan reads predate the second parameter, added in Swoole 6.1.) Not
                    // while the coroutine is past its body, where nothing would catch the abort:
                    // see Helper::abortable().
                    if ($signal !== null && !$aborted && Helper::insideAbortable($cid) && Coroutine::cancel($cid, true)) { // @phpstan-ignore arguments.count
                        $aborted = true;

                        continue;
                    }

                    // The coroutine's push resumes this one before the coroutine has ended: the
                    // wait is over then, and going round once more would cost a whole tick for
                    // every join. A timeout is told from a pushed value by the error code.
                    if ($done->pop(self::TICK) !== false || $done->errCode === SWOOLE_CHANNEL_OK) {
                        break;
                    }

                    self::applyInterrupt();
                }

                break;
            } catch (\Swoole\ExitException $e) {
                // The handler ended the run; see awaitOthers().
                Helper::endProcess($e->getStatus());
            } catch (\Throwable $e) {
                // Also reached when this coroutine is itself a joined one that is being aborted
                // (a nested join): the abort is passed on to the coroutine it waits for.
                $signal ??= $e;
            }
        }

        if ($signal !== null && (!$aborted || $thrown instanceof Coroutine\CanceledException)) {
            $thrown = $signal;
        }
    }

    /**
     * Waits, on the coroutine PHPUnit runs on, until no other coroutine is left: the end-of-run
     * drain and the barrier in front of a test that must run alone (see Attribution). The wait
     * wakes up every $tick seconds, so that PHP runs a pending signal handler and what it did is
     * applied: an interrupt (see applyInterrupt()), or the end of the run -- PHPUnit's handler
     * calls exit() for a second SIGINT, and as of PHPUnit 13.5 for a run that has not ended two
     * seconds after its time limit. Swoole throws an exception for that exit(); it is thrown
     * here, in counit's own code, where it can be honored (see Helper::endProcess()).
     */
    public static function awaitOthers(float $tick): void
    {
        try {
            while (Coroutine::stats()['coroutine_num'] > 1) { // @phpstan-ignore offsetAccess.nonOffsetAccessible
                Coroutine::sleep($tick);
                self::applyInterrupt();
            }
        } catch (\Swoole\ExitException $e) {
            Helper::endProcess($e->getStatus());
        }
    }

    /**
     * Honors the exit() of PHPUnit's SIGINT handler when the exception Swoole throws for it has
     * unwound a test's coroutine instead of one of the waits above: the handler runs in whichever
     * coroutine executes PHP code first, and that is the test's own when the signal arrives as
     * its sleep or IO ends. Limited to an interrupted run, where the exit() is PHPUnit's; what an
     * exit() a test calls itself does is left as it is.
     */
    public static function honorExit(\Throwable $thrown): void
    {
        if ($thrown instanceof \Swoole\ExitException && self::boundedWaits() && self::interrupted()) {
            Helper::endProcess($thrown->getStatus());
        }
    }

    /**
     * Ends the sleep every suspended coroutine is in, once, after PHPUnit noted that the run was
     * interrupted by SIGINT. Called from every wait of the coroutine PHPUnit runs on: the joins
     * and awaitOthers() above.
     */
    public static function applyInterrupt(): void
    {
        if (self::$interruptApplied || !self::boundedWaits() || !self::interrupted()) {
            return;
        }

        self::$interruptApplied = true;

        $current = Coroutine::getCid();

        // Cancelling resumes the coroutine at once, which can end it and others: the list is
        // copied first and every entry is checked again.
        $cids = Coroutine::list();

        foreach ($cids instanceof \Traversable ? iterator_to_array($cids, false) : [] as $cid) {
            if (!is_int($cid) || $cid === $current || !Coroutine::exists($cid)) {
                continue;
            }

            $trace = Coroutine::getBackTrace($cid, DEBUG_BACKTRACE_IGNORE_ARGS, 1);
            $frame = is_array($trace) ? ($trace[0] ?? null) : null;

            if (is_array($frame)
                && in_array($frame['function'] ?? null, self::SLEEP_FUNCTIONS, true)
                && in_array($frame['class'] ?? null, [null, Coroutine::class, Coroutine\System::class], true)) {
                Coroutine::cancel($cid);
            }
        }
    }

    /**
     * Whether waits are bounded: there are signal handlers to run (pcntl) and a coroutine can be
     * aborted (Swoole 6.1+). Without either the waits are what they were before this class.
     */
    private static function boundedWaits(): bool
    {
        return self::$boundedWaits ??= function_exists('pcntl_async_signals')
            && function_exists('pcntl_signal_get_handler')
            && (new \ReflectionMethod(Coroutine::class, 'cancel'))->getNumberOfParameters() >= 2;
    }

    private static function interrupted(): bool
    {
        // The method exists as of PHPUnit 13.2, which the analyzed vendor tree cannot tell.
        if (!method_exists(TestResultFacade::class, 'wasInterrupted')) { // @phpstan-ignore function.alreadyNarrowedType
            // PHPUnit releases without it install no handler for SIGINT either.
            if (is_callable(pcntl_signal_get_handler(SIGINT))) {
                Helper::notice('signals', 'could not read whether the test run was interrupted (PHPUnit\'s internals have changed); after SIGINT, tests that are in a sleep finish it before the run ends.');
            }

            return false;
        }

        return TestResultFacade::wasInterrupted();
    }
}
