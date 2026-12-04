<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Event\Application\Finished as ApplicationFinished;
use PHPUnit\Event\Application\FinishedSubscriber as ApplicationFinishedSubscriber;
use PHPUnit\Logging\OpenTestReporting\OtrXmlLogger;
use PHPUnit\Logging\OpenTestReporting\Subscriber as OtrSubscriber;
use PHPUnit\Runner\Extension\Facade as ExtensionFacade;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Corrects the Open Test Reporting log (`--log-otr`) once PHPUnit has finished writing it.
 *
 * PHPUnit's logger streams the file: a test's entry is written when the test finishes -- under
 * counit, at the body's first yield, with the `SUCCESSFUL` status, the credited assertion count
 * and the time to that yield. A verdict or a diagnostic that is reported later reaches the logger
 * when that test is not the open one, so the logger starts a SECOND entry for it: after every
 * suite has closed for what is reported after the end-of-run drain -- the last of those entries
 * is never ended, so the verdict reported last was not in the file at all -- or in the middle of
 * the run for a diagnostic triggered while another test is being joined, whose own entry the
 * logger ends on the spot and continues in a second one as well.
 *
 * Nothing can be held back in a stream, so the file is rewritten after the run, in two steps:
 *
 * 1. finish(), after the last late verdict was replayed, has the logger end the entry it still
 *    holds open (its private finishTest(), which is what the next test's start would have
 *    called). This is the only PHPUnit internal used.
 * 2. correct(), when PHPUnit's application has finished and the document is complete, moves what
 *    the surplus entries carry into the test's own entry and removes them: the result replaces
 *    the one written at the first yield when it is more severe (the logger's own rule for a test
 *    with several outcomes), and a reported issue moves in front of the test's end. The assertion
 *    count, the duration and the end time of each test are set as in the JUnit report (see
 *    JunitXmlCorrector); an end time is only ever moved forward.
 *
 * Step 2 reads the file as the format describes it and nothing else: an entry is recognized by
 * its `id`, a test by the class and name its `started` element carries, and a surplus entry by
 * being one more than the tests counit saw finish under that class and name (the pairing
 * JunitXmlCorrector uses). It is therefore the same code for every schema
 * version PHPUnit has written since the logger was reworked (PHPUnit 12.5.40 and 13.4.3). The
 * releases before that are left alone: their logger wrote ends without an ID and several ends for
 * one test in plain PHPUnit runs too, so a late verdict cannot be told apart reliably there.
 *
 * On any mismatch the file is left as PHPUnit wrote it, and a notice says so. The same holds for
 * a log that is not written to a regular file (`--log-otr php://stdout`): a stream cannot be
 * rewritten.
 *
 * Rejected: writing the result elements from counit (it would mirror the logger's formatting of
 * throwables and comparison failures, which changed with every schema version), and shielding
 * the logger from the late events (the file would lose the only trace of a late failure whenever
 * the correction cannot be applied).
 *
 * Residuals: the suites' own end times and resource usage are those of the concurrent run, so a
 * test can end after its suite did; the memory and CPU figures of a test are those of its first
 * yield; a risky verdict counit withdraws (see SurplusRiskyVerdicts) stays in the test's entry;
 * and a test that was being joined when another test triggered a diagnostic has no assertion
 * count and no resource usage in its entry (the logger had ended the entry by the time PHPUnit
 * reported them, and counit does not write elements of its own). The IDs of the removed entries
 * are not reused, so the IDs have gaps, and the file is written by DOM instead of XMLWriter: a
 * quotation mark in an element's text is no longer written as an entity.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class OtrXmlCorrector
{
    private const string TIME_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    /**
     * The logger's ranking of a test's outcomes, least severe first.
     */
    private const array SEVERITY = ['SUCCESSFUL' => 0, 'SKIPPED' => 1, 'ABORTED' => 2, 'FAILED' => 3, 'ERRORED' => 4];

    /**
     * The log file of this run, null when there is none to correct.
     */
    private static ?string $path = null;

    /**
     * Whether finish() has run: the logger holds no entry open anymore.
     */
    private static bool $finished = false;

    /**
     * Call from the extension's bootstrap().
     */
    public static function register(Configuration $configuration, ExtensionFacade $facade): void
    {
        if (!$configuration->hasLogfileOtr() || !Helper::phpunitIncludes(['12.5' => '12.5.40', '13.4' => '13.4.3'])) {
            return;
        }

        self::$path = $configuration->logfileOtr();

        $facade->registerSubscriber(new class implements ApplicationFinishedSubscriber {
            #[\Override]
            public function notify(ApplicationFinished $event): void
            {
                OtrXmlCorrector::correct();
            }
        });
    }

    /**
     * Call after the last late verdict was replayed: ends the late entry the logger still holds
     * open, so that its result reaches the file.
     */
    public static function finish(): void
    {
        if (self::$path === null) {
            return;
        }

        try {
            $logger = null;
            foreach (JunitXmlCorrector::registeredSubscribers() as $subscriber) {
                if ($subscriber instanceof OtrSubscriber) {
                    $logger = (new \ReflectionProperty(OtrSubscriber::class, 'logger'))->getValue($subscriber);

                    break;
                }
            }
            if (!$logger instanceof OtrXmlLogger) {
                throw new \UnexpectedValueException('The Open Test Reporting logger was not found.');
            }

            (new \ReflectionMethod(OtrXmlLogger::class, 'finishTest'))->invoke($logger);
            self::$finished = true;
        } catch (\Throwable) {
            self::abandon();
        }
    }

    /**
     * Rewrites the finished log file; called when PHPUnit's application has finished.
     *
     * @internal this method is not covered by the backward compatibility promise for counit
     */
    public static function correct(): void
    {
        $path = self::$path;
        if ($path === null || !self::$finished) {
            return; // No log, a correction that was given up, or a run that never drained.
        }
        self::$path = null;

        if (!is_file($path)) {
            // A stream such as php://stdout, which cannot be read back and rewritten.
            self::abandon('it is not written to a regular file');

            return;
        }

        try {
            $document = new \DOMDocument();
            if (!@$document->load($path) || !$document->documentElement instanceof \DOMElement) {
                throw new \UnexpectedValueException('The Open Test Reporting log cannot be read.');
            }
            $root = $document->documentElement;

            /** @var array<string, array{\DOMElement, string}> $started ID => start element and start time of a test's own entry */
            $started = [];
            /** @var array<string, list<string>> $entries test key => the IDs of its own entries, in document order */
            $entries = [];
            /** @var array<string, \DOMElement> $finished ID => end element of an entry that is not a surplus one */
            $finished = [];
            /** @var array<string, string> $late ID of a surplus entry => ID of the test's own entry */
            $late = [];
            /** @var list<array{\DOMElement, string}> $lateElements the elements of the surplus entries, with the entry's ID */
            $lateElements = [];

            /** @var array<string, int> $recorded test key => the number of tests counit saw finish under it */
            $recorded = [];
            foreach (JunitXmlCorrector::recordedTestIds() as $className => $names) {
                foreach ($names as $name => $testIds) {
                    $recorded[$className . '::' . $name] = count($testIds);
                }
            }

            foreach (iterator_to_array($root->childNodes) as $element) {
                if (!$element instanceof \DOMElement) {
                    continue;
                }

                $id = $element->getAttribute('id');
                if ($element->localName === 'started') {
                    $key = self::testKey($element);
                    if ($key === null) {
                        continue; // A suite's entry.
                    }

                    // Every test counit saw finish has its own entry by then, so one more is
                    // an entry the logger opened for something reported later.
                    $own = $entries[$key] ?? [];
                    if (isset($recorded[$key]) && count($own) >= $recorded[$key]) {
                        $late[$id]      = $own[count($own) - 1];
                        $lateElements[] = [$element, $id];
                    } else {
                        $started[$id]    = [$element, $element->getAttribute('time')];
                        $entries[$key][] = $id;
                    }
                } elseif (isset($late[$id])) {
                    $lateElements[] = [$element, $id];
                } elseif ($element->localName === 'finished' && !isset($finished[$id])) {
                    $finished[$id] = $element;
                }
            }

            foreach ($lateElements as [$element, $id]) {
                $own = $finished[$late[$id]] ?? null;
                if ($own === null) {
                    throw new \UnexpectedValueException('A surplus entry of the Open Test Reporting log belongs to no finished test.');
                }

                if ($element->localName === 'reported') {
                    $element->setAttribute('id', $own->getAttribute('id'));
                    self::moveBefore($element, $own);

                    continue;
                }

                if ($element->localName === 'finished') {
                    $result    = self::child($element, 'result');
                    $ownResult = self::child($own, 'result');
                    if ($result !== null && ($ownResult === null || self::severity($result) > self::severity($ownResult))) {
                        if ($ownResult === null) {
                            $own->appendChild($result);
                        } else {
                            $own->replaceChild($result, $ownResult);
                        }
                    }
                }

                self::remove($element);
            }

            foreach (JunitXmlCorrector::recordedTestIds() as $className => $names) {
                foreach ($names as $name => $testIds) {
                    $ids = $entries[$className . '::' . $name] ?? [];
                    if (count($ids) !== count($testIds)) {
                        continue; // Not the entries counit recorded these tests for.
                    }

                    foreach ($testIds as $index => $testId) {
                        if (isset($finished[$ids[$index]])) {
                            self::correctFigures($finished[$ids[$index]], $started[$ids[$index]][1], $testId);
                        }
                    }
                }
            }

            $xml = $document->saveXML();
            if ($xml === false || file_put_contents($path, $xml) === false) {
                throw new \UnexpectedValueException('The Open Test Reporting log cannot be written.');
            }
        } catch (\Throwable) {
            self::abandon();
        }
    }

    /**
     * Sets the assertion count, the duration and the end time of a test's own entry.
     */
    private static function correctFigures(\DOMElement $finished, string $startTime, string $testId): void
    {
        $count = Counit::correctedAssertionCountFor($testId);
        foreach ($finished->getElementsByTagName('*') as $element) {
            if ($count !== null && $element->localName === 'assertions' && $element->hasAttribute('count')) {
                $element->setAttribute('count', (string) $count);
            }
        }

        $duration = Counit::durationFor($testId);
        if ($duration === null) {
            return;
        }

        // Only ever forward: the logger's own figures stand for a test that never yielded.
        foreach ($finished->getElementsByTagName('*') as $element) {
            if ($element->localName === 'resourceUsage' && $element->hasAttribute('time') && (float) $element->getAttribute('time') < $duration) {
                $element->setAttribute('time', sprintf('%.9F', $duration));
            }
        }

        $start = \DateTimeImmutable::createFromFormat(self::TIME_FORMAT, $startTime, new \DateTimeZone('UTC'));
        if ($start === false) {
            throw new \UnexpectedValueException('Unexpected timestamp in the Open Test Reporting log.');
        }

        $end = self::timestamp($start->modify(sprintf('+%d microseconds', (int) round($duration * 1_000_000))));
        if (strcmp($end, $finished->getAttribute('time')) > 0) {
            $finished->setAttribute('time', $end);
        }
    }

    /**
     * The class and name of the test a `started` element is for; null for a suite's.
     */
    private static function testKey(\DOMElement $started): ?string
    {
        foreach ($started->getElementsByTagName('*') as $element) {
            if ($element->localName === 'methodSource' && $element->hasAttribute('className')) {
                return $element->getAttribute('className') . '::' . $started->getAttribute('name');
            }
        }

        return null;
    }

    private static function child(\DOMElement $parent, string $localName): ?\DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === $localName) {
                return $child;
            }
        }

        return null;
    }

    private static function severity(\DOMElement $result): int
    {
        return self::SEVERITY[$result->getAttribute('status')] ?? throw new \UnexpectedValueException('Unexpected status in the Open Test Reporting log.');
    }

    /**
     * Moves $element, with the indentation in front of it, in front of $target.
     */
    private static function moveBefore(\DOMElement $element, \DOMElement $target): void
    {
        $indentation = self::indentationOf($element);
        $parent      = $target->parentNode;
        if ($parent === null) {
            throw new \UnexpectedValueException('Unexpected shape of the Open Test Reporting log.');
        }

        $parent->insertBefore($element, $target);
        if ($indentation !== null) {
            $parent->insertBefore($indentation, $target);
        }
    }

    private static function remove(\DOMElement $element): void
    {
        $indentation = self::indentationOf($element);
        if ($indentation !== null) {
            $indentation->parentNode?->removeChild($indentation);
        }
        $element->parentNode?->removeChild($element);
    }

    private static function indentationOf(\DOMElement $element): ?\DOMText
    {
        $previous = $element->previousSibling;

        return $previous instanceof \DOMText && trim($previous->data) === '' ? $previous : null;
    }

    private static function timestamp(\DateTimeImmutable $time): string
    {
        return $time->format(self::TIME_FORMAT);
    }

    private static function abandon(string $reason = 'PHPUnit\'s internals or the log\'s format have changed'): void
    {
        self::$path = null;

        Helper::notice('otr', 'could not correct the Open Test Reporting log (' . $reason . '); a test that failed, errored or was skipped after its first yield is logged as successful there, with a second entry for its verdict.');
    }
}
