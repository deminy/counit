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
 * An event emitted inside a test's coroutine after the test was reported -- a deprecation,
 * warning or notice (see Diagnostics), or what PHPUnit's deferred mock verification raises --
 * reaches the printer while PHPUnit is on some other test, or on none: its status went into that
 * test's marker, or stayed behind for all such events together. setAside() and attribute()
 * bracket the emit and note the status for the event's own test instead, so that test gets its
 * `D`, `W`, `N` or `R` with the other markers after the progress line.
 *
 * begin() also stops the printer from counting: it prints "n / total (x%)" whenever a line of
 * markers is full, which the markers after the progress line would run up to "126 / 100
 * (126%)" -- or, in a run that was interrupted, print "n / n (100%)" for a run that did not get
 * that far. A status still left behind at that point is printed first.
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

    private static bool $resolved = false;

    private static ?object $printer = null;

    /** Between begin() and end(). */
    private static bool $replaying = false;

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
            $printer = self::printer();
            if ($printer === null) {
                return;
            }

            // Checked before anything is changed: all or nothing.
            $maxColumn = new \ReflectionProperty($printer, 'maxColumn');
            $total     = new \ReflectionProperty($printer, 'numberOfTests');
            $prepared  = new \ReflectionProperty($printer, 'prepared');
            $held      = self::status($printer)->getValue($printer);

            // Neither a full line nor "the last test" can come up any more. The second matters
            // for a run that ended early (SIGINT): the markers below would bring the printer's
            // count up to the total, and it would then pad the line to its width -- to
            // PHP_INT_MAX columns, which PHP cannot survive.
            $maxColumn->setValue($printer, \PHP_INT_MAX);
            $total->setValue($printer, 0);
            if ($held !== null) {
                $printer->testFinished(); // @phpstan-ignore method.notFound
            }
            $prepared->setValue($printer, true);

            self::$replaying = true;
        });
    }

    /**
     * For an event that is emitted inside a test's coroutine after the test was reported (a
     * deprecation, warning or notice, or what PHPUnit's deferred mock verification raises): the
     * printer would add it to the status of whichever test PHPUnit is running at that moment.
     * Call setAside() before the event is emitted and attribute() after it: the status the
     * printer held is put back, and the one the event left is noted for the event's own test.
     *
     * Nothing is done while PHPUnit is still running that test -- a joined test, whose body it
     * waits for: the printer is then holding this very test's status, and prints its marker in
     * its place in the progress line, as in blocking mode.
     *
     * @param Test|null $test the test the event belongs to
     * @return array{object|null}|null what attribute() needs; null when there is nothing to do
     */
    public static function setAside(?Test $test): ?array
    {
        if ($test !== null && Attribution::isReportingTest($test->id())) {
            return null;
        }

        return self::guarded(static function (): ?array {
            $printer = self::printer();
            if ($printer === null || self::$replaying) {
                return null;
            }

            $property = self::status($printer);
            $held     = $property->getValue($printer);
            $property->setValue($printer, null);

            return [is_object($held) ? $held : null];
        });
    }

    /**
     * @param array{object|null}|null $setAside what setAside() returned
     */
    public static function attribute(?Test $test, ?array $setAside): void
    {
        if ($setAside === null) {
            return;
        }

        self::guarded(static function () use ($test, $setAside): void {
            $printer = self::printer();
            if ($printer === null) {
                return;
            }

            $property = self::status($printer);
            $status   = $property->getValue($printer);
            $property->setValue($printer, $setAside[0]);

            if ($test !== null && is_object($status)) {
                self::keep($test, $status);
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
            if (self::$printer === null || !self::$replaying) {
                return;
            }

            $property = self::status(self::$printer);
            $status   = $property->getValue(self::$printer);
            if (!is_object($status)) {
                return;
            }
            $property->setValue(self::$printer, null);

            self::keep($test, $status);
        });
    }

    /**
     * Call it once, after the last verdict was replayed: prints the markers.
     */
    public static function end(): void
    {
        self::guarded(static function (): void {
            if (self::$printer === null || !self::$replaying) {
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
            self::$noted     = [];
            self::$replaying = false;
        });
    }

    /**
     * PHPUnit's default progress printer, or null when another progress output is in use.
     */
    private static function printer(): ?object
    {
        if (!self::$resolved) {
            self::$resolved = true;

            foreach (JunitXmlCorrector::registeredSubscribers() as $subscriber) {
                if ($subscriber instanceof (self::SUBSCRIBER)) {
                    $printer = (new \ReflectionProperty(self::SUBSCRIBER, 'printer'))->getValue($subscriber);
                    if (!is_object($printer) || !is_callable([$printer, 'testFinished'])) {
                        throw new \LogicException();
                    }

                    // Everything begin() and the others will read, checked before a status
                    // is moved anywhere: all or nothing.
                    foreach (['maxColumn', 'numberOfTests', 'prepared', 'status'] as $name) {
                        new \ReflectionProperty($printer, $name);
                    }

                    self::$printer = $printer;

                    break;
                }
            }
        }

        return self::$printer;
    }

    private static function keep(Test $test, object $status): void
    {
        $noted = self::$noted[$test->id()]['status'] ?? null;
        if ($noted === null || !$noted->isMoreImportantThan($status)) { // @phpstan-ignore method.notFound
            self::$noted[$test->id()] = ['test' => $test, 'status' => $status];
        }
    }

    private static function status(object $printer): \ReflectionProperty
    {
        return new \ReflectionProperty($printer, 'status');
    }

    /**
     * @template T
     * @param \Closure(): T $step
     * @return T|null
     */
    private static function guarded(\Closure $step): mixed
    {
        try {
            return $step();
        } catch (\Throwable) {
            self::$printer  = null;
            self::$resolved = true;

            Helper::notice('late-progress', 'could not print the progress markers of the verdicts reported after the end of the run (PHPUnit\'s internals have changed); the summary and the listings are not affected.');

            return null;
        }
    }
}
