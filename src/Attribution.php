<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Framework\Assert;
use Swoole\Coroutine;

/**
 * Segment accounting: attributes the increments of PHPUnit's static assertion counter to the
 * tests that performed them, so the per-testcase numbers in the JUnit XML report can be corrected
 * to what a blocking run reports (see Counit::correctedAssertionCountFor() and JunitXmlCorrector).
 *
 * The model: Swoole coroutines are cooperative and single-threaded, so at any instant exactly one
 * coroutine is running, and between two observation points with no yield in between every
 * increment of the counter belongs to the owner declared at the earlier point. counit observes
 * every point it controls: test coroutine start/end (Counit::create()), Counit::sleep(), the
 * sleep()/usleep() shims installed per test-class namespace (see installShims()), PHPUnit's
 * Test\PreparationStarted and Test\Finished events, and the return from Coroutine::create(). The
 * attribution is exact when every resume of every coroutine happens at such a point; a yield
 * counit cannot observe (hooked network IO, a fully-qualified \sleep() call, a test class in the
 * global namespace) makes the owning test's own number an undercount, and the test is remembered
 * as unattributed (see $unattributed). A yield of that kind leaves the test's claim on the counter
 * behind while other coroutines run: when one of them reaches an observation point, the claim is
 * found stale and the segment is attributed to nobody (dropStaleClaim()). What a coroutine asserts
 * between two unobservable yields of its own, while the claim of another test is stale and
 * before anything reaches an observation point, cannot be told apart from that test's assertions
 * and inflates its number -- so a number above zero is proof of an assertion of the test's own
 * only when none of the segments it stems from was open while another coroutine ran a slice
 * counit did not see the whole of (see closeSlice() and inflatableFor()).
 *
 * Disabled -- with Counit::correctedAssertionCountFor() falling back to the credit/late
 * arithmetic -- when Swoole's preemptive scheduler is turned on: it switches coroutines without a
 * yield, which breaks the no-switch-between-observation-points premise.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class Attribution
{
    /** Set by CounitExtension when the run is coroutine-friendly and the model's premise holds. */
    public static bool $enabled = false;

    /**
     * Per test (keyed by the test's event ID): the static-counter assertions attributed to it.
     *
     * @var array<string, int>
     */
    private static array $own = [];

    /**
     * Per test (keyed the same way): the counter window PHPUnit harvested into it -- the counter's
     * value when its Test\Finished event fired (the counter is reset at each test's start and
     * added to the test right before the event, so that value IS the harvested window).
     *
     * @var array<string, int>
     */
    private static array $harvested = [];

    /**
     * Per test (keyed the same way): the assertions attributed to OTHER tests while PHPUnit was
     * running this one -- their coroutines ran while this test waited on the coroutine PHPUnit
     * runs on. They are part of the window PHPUnit harvested into this test.
     *
     * @var array<string, int>
     */
    private static array $foreign = [];

    /**
     * Tests counit ran -- and therefore observed -- a coroutine for. A test without one (a
     * process-isolated test, or a test that never went through Counit::create()) had nothing of
     * its own run after PHPUnit reported it, so PHPUnit's number is already exact.
     *
     * @var array<string, true>
     */
    private static array $observedCoroutines = [];

    /**
     * @var array<int, string> coroutine ID => the ID of the test owning that coroutine
     */
    private static array $cidOwner = [];

    /** The test PHPUnit is currently running on the main coroutine. */
    private static ?string $mainOwner = null;

    /** Owner of the segment since the last observation point (null: nobody claims it). */
    private static ?string $current = null;

    /** The static counter's value at the last observation point. */
    private static int $mark = 0;

    /** The coroutine that claimed the counter for $current (-1: nobody holds it). */
    private static int $holder = -1;

    /** The coroutine PHPUnit runs on, as seen when it last started a test (-1: not seen yet). */
    private static int $mainCid = -1;

    /** The number of observation points passed so far, by any coroutine. */
    private static int $points = 0;

    /**
     * Per coroutine that is running a slice: the value of $points when the slice began (at an
     * observation point of that coroutine). See closeSlice().
     *
     * @var array<int, int>
     */
    private static array $sliceStart = [];

    /**
     * The segments that attributed assertions to a test: the value of $points when the segment
     * was closed, and its owner.
     *
     * @var list<array{0: int, 1: string}>
     */
    private static array $creditedSegments = [];

    /**
     * Tests with a number that may include another test's assertions; see closeSlice().
     *
     * @var array<string, true>
     */
    private static array $inflatable = [];

    /**
     * Tests whose coroutine was observed executing code it did not hold the counter for -- i.e.
     * it was resumed at a point counit cannot observe (hooked network IO, a fully-qualified
     * \sleep(), a test class in the global namespace). Their own tally is an undercount, so it
     * must never be treated as proof of anything; see UselessTests.
     *
     * @var array<string, true>
     */
    private static array $unattributed = [];

    /**
     * @var array<string, true> namespaces a sleep()/usleep() shim was installed in (or found
     *                          occupied and left alone)
     */
    private static array $shimmed = [];

    /**
     * A test coroutine created by Counit::create() starts running: register its owner and claim
     * the counter for it.
     */
    public static function coroutineStarted(?string $testId): void
    {
        if (!self::$enabled) {
            return;
        }

        // The creator's slice ends here: the observation points of the new coroutine are not
        // a sign of a yield of the creator's. It starts a new one in resumed().
        $creator = Coroutine::getPcid();
        if (is_int($creator)) {
            self::closeSlice($creator);
        }

        if ($testId !== null) {
            $cid = self::currentCoroutineId();
            if ($cid > 0) {
                self::$cidOwner[$cid] = $testId;
            }
            self::$observedCoroutines[$testId] = true;

            // The creator hands the counter over; it must hold it for this test. When it does
            // not, it was resumed at a point counit cannot observe (a setUp() that waits on
            // hooked IO, say) and what it asserted for the test since then was not attributed.
            if (self::$current !== $testId || self::$holder !== $creator) {
                self::$unattributed[$testId] = true;
                self::dropStaleClaim(is_int($creator) ? $creator : -1);
            }
        }

        self::switchTo($testId);
        self::$sliceStart[self::currentCoroutineId()] = self::$points;
    }

    /**
     * The coroutine's callable (and its deferred cleanups) have finished: claim the tail segment
     * and release the counter.
     */
    public static function coroutineFinished(): void
    {
        if (!self::$enabled) {
            return;
        }

        self::closeSlice(self::currentCoroutineId());
        self::verifyHeldCounter();
        self::switchTo(null);
        unset(self::$cidOwner[self::currentCoroutineId()]);
    }

    /** The current coroutine is about to yield: claim its segment and release the counter. */
    public static function suspended(): void
    {
        // Before the counter switch below clears the ownership state sliceIsTrustworthy() reads:
        // lift the suspending coroutine's own handlers off the shared stacks. See
        // HandlerIsolation.
        HandlerIsolation::sliceEnded();
        // While the coroutine PHPUnit runs on is suspended, no converting handler of PHPUnit's is
        // on the stack; counit supplies one for the test coroutines that run in that window. See
        // Diagnostics.
        Diagnostics::suspended();

        if (!self::$enabled) {
            return;
        }

        self::closeSlice(self::currentCoroutineId());
        self::verifyHeldCounter();
        self::switchTo(null);
    }

    /**
     * Waits, on the coroutine PHPUnit itself runs on, until no other coroutine is in flight: the
     * barrier in front of a test with backed-up global state (see GlobalState) and in front of
     * a retried test (see VerdictSequencing). The wait is a yield of that coroutine like any
     * other, so it is bracketed with suspended()/resumed(): the assertions, diagnostics and
     * handler changes of the tests that finish meanwhile stay their own.
     */
    public static function awaitInFlightCoroutines(): void
    {
        self::suspended();
        while (Coroutine::stats()['coroutine_num'] > 1) { // @phpstan-ignore offsetAccess.nonOffsetAccessible
            Coroutine::sleep(0.01);
            Signals::applyInterrupt();
        }
        self::resumed();
    }

    /**
     * Whether the test's coroutine was ever observed running unattributed code -- in which case
     * its own per-test tally is an undercount and proves nothing.
     */
    public static function unattributedFor(string $testId): bool
    {
        return isset(self::$unattributed[$testId]);
    }

    /**
     * The current coroutine has just been resumed: re-claim the counter for its owner.
     *
     * @param bool $fromChild the coroutine did not yield: it runs again because a coroutine it
     *                        created has yielded or finished. Whatever claim that child left
     *                        behind is taken over, not stale.
     */
    public static function resumed(bool $fromChild = false): void
    {
        // Symmetric with the push in suspended() above, and before the enabled check for the same
        // reason: the two must always come in pairs. See Diagnostics.
        Diagnostics::resumed();

        if (!self::$enabled) {
            return;
        }

        if (!$fromChild) {
            self::dropStaleClaim(self::currentCoroutineId());
        }

        self::switchTo(self::$cidOwner[self::currentCoroutineId()] ?? self::$mainOwner);
        self::$sliceStart[self::currentCoroutineId()] = self::$points;
        // After the counter switch re-established the ownership state sliceIsTrustworthy()
        // reads: put the resuming coroutine's own handlers back on the shared stacks. See
        // HandlerIsolation.
        HandlerIsolation::sliceStarted();
    }

    /**
     * Whether the current coroutine is the counter's declared owner -- i.e. its current slice
     * began at an observation point counit controls, so everything that happened during the
     * slice provably belongs to it. False after a resume counit could not observe (hooked
     * network/DB IO, a fully-qualified \sleep(), a test class in the global namespace); see
     * HandlerIsolation, which uses this to decide whether a handler-stack delta may be claimed.
     */
    public static function sliceIsTrustworthy(): bool
    {
        if (!self::$enabled) {
            return false;
        }

        $owner = self::$cidOwner[self::currentCoroutineId()] ?? null;

        return ($owner !== null) && (self::$current === $owner);
    }

    /**
     * PHPUnit starts preparing/running a test on the main coroutine (Test\PreparationStarted --
     * emitted before setUp()/#[Before] hooks, so their assertions are claimed for the test too).
     */
    public static function testStarting(string $testId): void
    {
        if (!self::$enabled) {
            return;
        }

        self::$mainCid = self::currentCoroutineId();
        // What PHPUnit's coroutine ran since the last test (a class-level hook, say) is a slice
        // like any other: see testFinished().
        self::closeSlice(self::$mainCid);
        self::dropStaleClaim(self::$mainCid);

        self::$mainOwner = $testId;
        self::switchTo($testId);
        self::$sliceStart[self::$mainCid] = self::$points;
    }

    /**
     * PHPUnit reported the test (Test\Finished): capture the window it harvested into the test
     * and release the counter.
     */
    public static function testFinished(string $testId): void
    {
        if (!self::$enabled) {
            return;
        }

        // PHPUnit's coroutine must still hold the counter for the test: see verifyHeldCounter().
        self::closeSlice(self::currentCoroutineId());
        self::verifyHeldCounter();
        self::switchTo(null);
        self::$mainOwner = null;

        self::$sliceStart[self::currentCoroutineId()] = self::$points;

        self::$harvested[$testId] = Assert::getCount();
    }

    /**
     * Whether PHPUnit is running this test right now: between its Test\PreparationStarted and
     * Test\Finished events. True for a joined test for as long as its body runs; false for any
     * other test once its body has yielded for the first time.
     */
    public static function isReportingTest(string $testId): bool
    {
        return self::$mainOwner === $testId;
    }

    /** The static counter was reset outside a test boundary: previous marks no longer compare. */
    public static function counterReset(): void
    {
        self::$current = null;
        self::$holder  = -1;
        self::$mark    = 0;
    }

    /**
     * Whether the test's number may include assertions of another test: one of the segments
     * that attributed assertions to it was closed while another coroutine ran a slice counit
     * did not see the whole of (see closeSlice()). A number above zero then does not prove
     * that the test asserted anything itself.
     */
    public static function inflatableFor(string $testId): bool
    {
        return isset(self::$inflatable[$testId]);
    }

    public static function ownFor(string $testId): int
    {
        return self::$own[$testId] ?? 0;
    }

    public static function harvestedFor(string $testId): int
    {
        return self::$harvested[$testId] ?? 0;
    }

    public static function foreignFor(string $testId): int
    {
        return self::$foreign[$testId] ?? 0;
    }

    public static function observedCoroutineFor(string $testId): bool
    {
        return isset(self::$observedCoroutines[$testId]);
    }

    /**
     * Installs namespace-local sleep()/usleep() shims for the given test class, making the raw
     * sleep() calls of an automatic-approach test observable: PHP resolves an unqualified
     * function call to the current namespace first (at call time), so a shim defined before the
     * first such call in that namespace shadows the global function -- and brackets the same
     * coroutine sleep the Swoole hook would have performed with an observation point on each
     * side. A class in the global namespace cannot be shimmed (there is nothing to shadow); its
     * post-yield assertions stay unattributed, like any other unobserved yield. A namespace that
     * already defines its own sleep() or usleep() is left alone.
     */
    public static function installShims(string $className): void
    {
        if (!self::$enabled) {
            return;
        }

        $pos = strrpos($className, '\\');
        if ($pos === false) {
            return;
        }

        $namespace = substr($className, 0, $pos);
        if (isset(self::$shimmed[$namespace])) {
            return;
        }
        self::$shimmed[$namespace] = true;

        if (function_exists($namespace . '\sleep') || function_exists($namespace . '\usleep')) {
            return;
        }

        eval(sprintf(
            'namespace %s;'
            . ' function sleep(int $seconds): int { return \Deminy\Counit\Attribution::sleepShim($seconds); }'
            . ' function usleep(int $microseconds): void { \Deminy\Counit\Attribution::usleepShim($microseconds); }',
            $namespace
        ));
    }

    /**
     * Shim target; behaves like the (Swoole-hooked) global sleep().
     */
    public static function sleepShim(int $seconds): int
    {
        if ($seconds > 0) {
            self::suspended();

            // The sleep throws when the coroutine is aborted (see Signals): the cleanup code that
            // runs next is observed like any other resume.
            try {
                Coroutine::sleep($seconds);
            } finally {
                self::resumed();
            }
        }

        return 0;
    }

    /**
     * Shim target; behaves like the (Swoole-hooked) global usleep(). Swoole cannot sleep for less
     * than a millisecond, so shorter durations are rounded up to it.
     */
    public static function usleepShim(int $microseconds): void
    {
        if ($microseconds > 0) {
            self::suspended();

            try {
                Coroutine::sleep(max(0.001, $microseconds / 1_000_000));
            } finally {
                self::resumed();
            }
        }
    }

    /**
     * Called at every point where the CURRENT coroutine releases the counter. If it is not the
     * declared owner at that moment, the code it just executed ran unattributed: the coroutine
     * was resumed without passing an observation point, so its own tally cannot be trusted.
     */
    private static function verifyHeldCounter(): void
    {
        $cid   = self::currentCoroutineId();
        $owner = self::$cidOwner[$cid] ?? ($cid === self::$mainCid ? self::$mainOwner : null);

        if ($owner !== null && (self::$current !== $owner || self::$holder !== $cid)) {
            self::$unattributed[$owner] = true;
        }

        self::dropStaleClaim($cid);
    }

    /**
     * The coroutine $cid arrives at an observation point: the slice it has been running since
     * its last one ends. If other coroutines passed observation points meanwhile, it has
     * yielded at a point counit cannot observe, and what it asserted after each such resume
     * went to whichever test held the counter then. Nothing tells which, so every test a
     * segment attributed assertions to during the slice is remembered as inflatable. (A
     * segment still open now belongs to a stale claim, and is dropped by dropStaleClaim().)
     */
    private static function closeSlice(int $cid): void
    {
        $start = self::$sliceStart[$cid] ?? null;
        unset(self::$sliceStart[$cid]);

        if ($start === null || $start === self::$points) {
            return;
        }

        for ($i = count(self::$creditedSegments) - 1; $i >= 0 && self::$creditedSegments[$i][0] > $start; $i--) {
            self::$inflatable[self::$creditedSegments[$i][1]] = true;
        }
    }

    /**
     * Called at an observation point of the coroutine $cid, before it claims or releases the
     * counter. If another coroutine still holds the counter, that coroutine has yielded at a
     * point counit cannot observe: its test is remembered as unattributed, and the increments
     * since its claim -- its own up to that yield, then those of whatever ran afterwards --
     * are attributed to nobody. They still count as foreign to the test PHPUnit is running.
     */
    private static function dropStaleClaim(int $cid): void
    {
        if (self::$current === null || self::$holder === $cid) {
            return;
        }

        self::$unattributed[self::$current] = true;

        $now = Assert::getCount();
        if (self::$mainOwner !== null && self::$mainOwner !== self::$current) {
            self::$foreign[self::$mainOwner] = (self::$foreign[self::$mainOwner] ?? 0) + max(0, $now - self::$mark);
        }

        self::$mark    = $now;
        self::$current = null;
        self::$holder  = -1;
    }

    /**
     * Observation point: attribute the counter increments since the last one to their owner, then
     * hand the counter to $owner (null: nobody -- increments until the next point are discarded,
     * never guessed at).
     */
    private static function switchTo(?string $owner): void
    {
        $now = Assert::getCount();

        if (self::$current !== null) {
            // The max() guards against a counter reset between two observation points. PHPUnit
            // resets the counter at each test's start, which happens while no owner is current
            // (the previous test's Finished event released the counter), so this is belt and
            // braces -- but a negative delta must never shrink an owner's tally.
            $delta                     = max(0, $now - self::$mark);
            self::$own[self::$current] = (self::$own[self::$current] ?? 0) + $delta;
            if ($delta > 0) {
                self::$creditedSegments[] = [self::$points + 1, self::$current];
            }

            if (self::$mainOwner !== null && self::$mainOwner !== self::$current) {
                self::$foreign[self::$mainOwner] = (self::$foreign[self::$mainOwner] ?? 0) + $delta;
            }
        }

        self::$points++;
        self::$mark    = $now;
        self::$current = $owner;
        self::$holder  = $owner === null ? -1 : self::currentCoroutineId();
    }

    /**
     * The ID of the coroutine the current code runs in, or -1 when not inside one. The is_int()
     * check exists for PHPStan only: swoole/ide-helper types getCid() as mixed.
     */
    private static function currentCoroutineId(): int
    {
        $cid = Coroutine::getCid();

        return is_int($cid) ? $cid : -1;
    }
}
