<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Event\Code\Test;

/**
 * Prints the progress markers of the verdicts that are replayed after the end of the run: one
 * marker per test, after the progress line, in the order the tests were started in.
 *
 * PHPUnit's default progress printer prints a test's marker when the test finishes; an event in
 * between only updates the status the marker is chosen from. Outside a prepared test -- where
 * every replayed event arrives -- it prints the marker of an errored, skipped or incomplete test
 * at once, but still only notes a failed or risky one: the `F` of a test that failed after its
 * first yield, and the `R` of one found risky at the end of the run, were never printed, while a
 * test that got two verdicts (a failure and a handler leak, say) would get two markers.
 *
 * So the printer is used as what it is, a per-test status holder, for the tests whose verdicts
 * are replayed: begin() tells it a test is prepared, which makes it note every replayed event
 * instead of printing; note() takes the status it holds over after each replayed event, keeping
 * the most important one per test by PHPUnit's own ranking; end() hands the statuses back one
 * test at a time and has the printer print each through the public method its own Test\Finished
 * subscriber calls.
 *
 * begin() does two more things. A deprecation, warning or notice triggered while the remaining
 * tests finished left a status behind that no Test\Finished event collects: its marker is
 * printed first (one for all of them, the most important). And the printer is stopped from
 * counting: it prints "n / total (x%)" whenever a line of markers is full, which the markers
 * after the progress line would run up to "126 / 100 (126%)" -- or, in a run that was
 * interrupted, print "n / n (100%)" for a run that did not get that far.
 *
 * Nothing is done when another progress output is in use (`--compact`, `--teamcity`,
 * `--testdox`, `--no-progress`): those print a replayed verdict on their own, or not at all. A
 * run without a replayed verdict prints nothing extra.
 *
 * The printer is reached through the event dispatcher's subscriber list, and its state through
 * reflection; should PHPUnit change either, the printer is left alone -- it then prints `E`, `S`
 * and `I` on its own and no `F` or `R` -- and a notice says so.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class LateProgress
{
    private const SUBSCRIBER = 'PHPUnit\TextUI\Output\Default\ProgressPrinter\Subscriber';

    private static ?object $printer = null;

    /**
     * Per test ID: the test and the most important status noted for it.
     *
     * @var array<string, array{test: Test, status: object}>
     */
    private static array $noted = [];

    /**
     * Call it once, when every coroutine has finished and before the first verdict is replayed.
     */
    public static function begin(): void
    {
        self::guarded(static function (): void {
            foreach (JunitXmlCorrector::registeredSubscribers() as $subscriber) {
                if ($subscriber instanceof (self::SUBSCRIBER)) {
                    $printer = (new \ReflectionProperty(self::SUBSCRIBER, 'printer'))->getValue($subscriber);
                    if (!is_object($printer) || !is_callable([$printer, 'testFinished'])) {
                        throw new \LogicException();
                    }

                    // Checked before anything is changed: all or nothing.
                    $maxColumn = new \ReflectionProperty($printer, 'maxColumn');
                    $total     = new \ReflectionProperty($printer, 'numberOfTests');
                    $prepared  = new \ReflectionProperty($printer, 'prepared');
                    $held      = self::status($printer)->getValue($printer);

                    // Neither a full line nor "the last test" can come up any more. The second
                    // matters for a run that ended early (SIGINT): the markers below would
                    // bring the printer's count up to the total, and it would then pad the line
                    // to its width -- to PHP_INT_MAX columns, which PHP cannot survive.
                    $maxColumn->setValue($printer, \PHP_INT_MAX);
                    $total->setValue($printer, 0);
                    if ($held !== null) {
                        $printer->testFinished();
                    }
                    $prepared->setValue($printer, true);

                    self::$printer = $printer;

                    break;
                }
            }
        });
    }

    /**
     * Call it right after replaying an event for a finished test: the status the printer took
     * from the event is the test's.
     */
    public static function note(Test $test): void
    {
        self::guarded(static function () use ($test): void {
            if (self::$printer === null) {
                return;
            }

            $property = self::status(self::$printer);
            $status   = $property->getValue(self::$printer);
            if (!is_object($status)) {
                return;
            }
            $property->setValue(self::$printer, null);

            $noted = self::$noted[$test->id()]['status'] ?? null;
            if ($noted === null || !$noted->isMoreImportantThan($status)) { // @phpstan-ignore method.notFound
                self::$noted[$test->id()] = ['test' => $test, 'status' => $status];
            }
        });
    }

    /**
     * Call it once, after the last verdict was replayed: prints the markers.
     */
    public static function end(): void
    {
        self::guarded(static function (): void {
            if (self::$printer === null) {
                return;
            }

            $property = self::status(self::$printer);

            // An event nobody called note() for: its marker is printed all the same.
            if ($property->getValue(self::$printer) !== null) {
                self::$printer->testFinished(); // @phpstan-ignore method.notFound
            }

            foreach (Counit::inStartOrder(self::$noted) as $noted) {
                $property->setValue(self::$printer, $noted['status']);
                self::$printer->testFinished(); // @phpstan-ignore method.notFound
            }

            // testFinished() has ended the pretended test; nothing is left to undo.
            self::$noted   = [];
            self::$printer = null;
        });
    }

    private static function status(object $printer): \ReflectionProperty
    {
        return new \ReflectionProperty($printer, 'status');
    }

    private static function guarded(\Closure $step): void
    {
        try {
            $step();
        } catch (\Throwable) {
            self::$printer = null;

            Helper::notice('late-progress', 'could not print the progress markers of the verdicts reported after the end of the run (PHPUnit\'s internals have changed); the summary and the listings are not affected.');
        }
    }
}
