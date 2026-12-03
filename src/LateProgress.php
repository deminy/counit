<?php

declare(strict_types=1);

namespace Deminy\Counit;

/**
 * Prints the progress marker of a verdict that is replayed after the end of the run.
 *
 * PHPUnit's default progress printer prints a test's marker when the test finishes; an event in
 * between only updates the status the marker is chosen from. Outside a prepared test -- where
 * every replayed event arrives -- it prints the marker of an errored, skipped or incomplete test
 * at once, but still only notes a failed or risky one: the `F` of a test that failed after its
 * first yield, and the `R` of one found risky at the end of the run, were never printed, while
 * `E`, `S` and `I` were. The same goes for a deprecation, warning or notice triggered during the
 * end-of-run drain.
 *
 * flush() makes the printer print the marker it is holding, through the public method its own
 * Test\Finished subscriber calls. It does nothing when the printer holds no status (it would
 * print a `.`), and nothing when another progress output is in use (`--compact`, `--teamcity`,
 * `--testdox`, `--no-progress`): those print a replayed verdict on their own, or not at all.
 *
 * The printer is reached through the event dispatcher's subscriber list, and its status through
 * reflection; should PHPUnit change either, the markers are simply not printed, as before, and a
 * notice says so.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class LateProgress
{
    private const SUBSCRIBER = 'PHPUnit\TextUI\Output\Default\ProgressPrinter\Subscriber';

    private static bool $resolved = false;

    private static ?object $printer = null;

    /**
     * Prints the marker of the status the default progress printer is holding, if any. Call it
     * right after emitting a Test\Failed or Test\ConsideredRisky event for a finished test.
     */
    public static function flush(): void
    {
        try {
            if (!self::$resolved) {
                self::$resolved = true;

                foreach (JunitXmlCorrector::registeredSubscribers() as $subscriber) {
                    if ($subscriber instanceof (self::SUBSCRIBER)) {
                        $printer = (new \ReflectionProperty(self::SUBSCRIBER, 'printer'))->getValue($subscriber);
                        if (!is_object($printer) || !is_callable([$printer, 'testFinished'])) {
                            throw new \LogicException();
                        }
                        self::$printer = $printer;

                        break;
                    }
                }
            }

            if (self::$printer !== null && (new \ReflectionProperty(self::$printer, 'status'))->getValue(self::$printer) !== null) {
                self::$printer->testFinished(); // @phpstan-ignore method.notFound
            }
        } catch (\Throwable) {
            self::$printer = null;

            Helper::notice('late-progress', 'could not print the progress marker of a verdict reported after the end of the run (PHPUnit\'s internals have changed); the summary and the listings are not affected.');
        }
    }
}
