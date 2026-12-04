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
 * startTest()/endTest() listener callbacks, and the return from Coroutine::create(). The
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
 * Tests are keyed by spl_object_id() of their TestCase object; AssertionCountListener keeps every
 * one of those objects alive for the whole run, so an ID is never recycled while in use.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
class Attribution
{
    /**
     * Set by CounitExtension when the run is coroutine-friendly and the model's premise holds.
     *
     * @var bool
     */
    public static $enabled = false;

    /**
     * Per test (keyed by spl_object_id()): the static-counter assertions attributed to it.
     *
     * @var array<int, int>
     */
    private static $own = [];

    /**
     * Per test (keyed the same way): the counter window PHPUnit harvested into it -- the counter's
     * value when its endTest() fired. PHPUnit resets the counter before each test starts and adds
     * its value to the test right before endTest(), so that value IS the harvested window.
     *
     * @var array<int, int>
     */
    private static $harvested = [];

    /**
     * Per test (keyed the same way): the counter's value when PHPUnit started the test, i.e. the
     * bottom of the window it later harvests into it. Normally 0 -- PHPUnit resets the counter
     * right before it starts a test -- but not for a process-isolated test: PHPUnit runs it
     * through a different path that neither resets the counter nor harvests a window at all, so
     * whatever the counter happens to hold there must not be mistaken for that test's window.
     *
     * @var array<int, int>
     */
    private static $windowStart = [];

    /**
     * Tests counit ran -- and therefore observed -- a coroutine for.
     *
     * @var array<int, bool>
     */
    private static $observedCoroutines = [];

    /**
     * @var array<int, int> coroutine ID => the key of the test owning that coroutine
     */
    private static $cidOwner = [];

    /**
     * The test PHPUnit is currently running on the main coroutine.
     *
     * @var int|null
     */
    private static $mainOwner;

    /**
     * Owner of the segment since the last observation point (null: nobody claims it).
     *
     * @var int|null
     */
    private static $current;

    /**
     * The static counter's value at the last observation point.
     *
     * @var int
     */
    private static $mark = 0;

    /**
     * Tests whose coroutine was observed executing code it did not hold the counter for -- i.e.
     * it was resumed at a point counit cannot observe (hooked network IO, a fully-qualified
     * \sleep(), a test class in the global namespace). Their own tally is an undercount, so it
     * must never be treated as proof of anything; see UselessTests.
     *
     * @var array<int, true>
     */
    private static $unattributed = [];

    /**
     * The coroutine that claimed the counter for $current (-1: nobody holds it).
     *
     * @var int
     */
    private static $holder = -1;

    /**
     * The coroutine PHPUnit runs on, as seen when it last started a test (-1: not seen yet).
     *
     * @var int
     */
    private static $mainCid = -1;

    /**
     * The number of observation points passed so far, by any coroutine.
     *
     * @var int
     */
    private static $points = 0;

    /**
     * Per coroutine that is running a slice: the value of $points when the slice began (at an
     * observation point of that coroutine). See closeSlice().
     *
     * @var array<int, int>
     */
    private static $sliceStart = [];

    /**
     * The segments that attributed assertions to a test: the value of $points when the segment
     * was closed, and its owner.
     *
     * @var array<int, array{0: int, 1: int}>
     */
    private static $creditedSegments = [];

    /**
     * See releaseForeignWindow() and releaseBarrierWindow().
     *
     * @var int
     */
    private static $relocated = 0;

    /**
     * The number of coroutines counit started through Counit::create() and createAndJoin().
     *
     * @var int
     */
    private static $startedCoroutines = 0;

    /**
     * Per test: Swoole's count of the coroutines ever created and $startedCoroutines, both as
     * they were when PHPUnit started the test. See rawCoroutinesSince().
     *
     * @var array<int, array{0: int, 1: int}>
     */
    private static $coroutinesAtStart = [];

    /**
     * Tests with a number that may include another test's assertions; see closeSlice().
     *
     * @var array<int, true>
     */
    private static $inflatable = [];

    /**
     * @var array<string, bool> namespaces a sleep()/usleep() shim was installed in (or found
     *                          occupied and left alone)
     */
    private static $shimmed = [];

    /**
     * A test coroutine created by Counit::create() starts running: register its owner and claim
     * the counter for it.
     *
     * @param int|null $key
     */
    public static function coroutineStarted($key): void
    {
        if (!self::$enabled) {
            return;
        }

        self::$startedCoroutines++;

        // The creator's slice ends here: the observation points of the new coroutine are not
        // a sign of a yield of the creator's. It starts a new one in resumed().
        $creator = Coroutine::getPcid();
        $creator = is_int($creator) ? $creator : -1;
        self::closeSlice($creator);

        if ($key !== null) {
            $cid = self::currentCoroutineId();
            if ($cid > 0) {
                self::$cidOwner[$cid] = $key;
            }
            self::$observedCoroutines[$key] = true;

            // The creator hands the counter over; it must hold it for this test. When it does
            // not, it was resumed at a point counit cannot observe (a manual-approach setUp()
            // that waits on hooked IO, say) and what it asserted for the test since then was
            // not attributed.
            if (self::$current !== $key || self::$holder !== $creator) {
                self::$unattributed[$key] = true;
                self::dropStaleClaim($creator);
            }
        }

        self::switchTo($key);
        self::$sliceStart[self::currentCoroutineId()] = self::$points;
    }

    /**
     * The coroutine's callable has finished: claim the tail segment and release the counter.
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

    /**
     * The current coroutine is about to yield: claim its segment and release the counter.
     */
    public static function suspended(): void
    {
        // While the coroutine PHPUnit runs on is suspended, no converting handler of PHPUnit's is
        // on the stack; counit supplies one for the test coroutines that run in that window. See
        // Diagnostics. Before the enabled check, so the push and the pop always come in pairs.
        Diagnostics::suspended();

        if (!self::$enabled) {
            return;
        }

        self::closeSlice(self::currentCoroutineId());
        self::verifyHeldCounter();
        self::switchTo(null);
    }

    /**
     * Whether the test's coroutine was ever observed running unattributed code -- in which case
     * its own per-test tally is an undercount and proves nothing.
     */
    public static function unattributedFor(int $key): bool
    {
        return isset(self::$unattributed[$key]);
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
        Diagnostics::resumed();

        if (!self::$enabled) {
            return;
        }

        $cid = self::currentCoroutineId();
        if (!$fromChild) {
            self::dropStaleClaim($cid);
        }

        self::switchTo(isset(self::$cidOwner[$cid]) ? self::$cidOwner[$cid] : self::$mainOwner);
        self::$sliceStart[$cid] = self::$points;
    }

    /**
     * PHPUnit starts running $key (its TestListener::startTest(), which fires right after PHPUnit
     * reset the counter and before setUp()).
     */
    public static function testStarting(int $key): void
    {
        if (!self::$enabled) {
            return;
        }

        self::$windowStart[$key] = Assert::getCount();
        $created                 = self::createdCoroutines();
        if ($created !== null) {
            self::$coroutinesAtStart[$key] = [$created, self::$startedCoroutines];
        }

        self::claimMain($key);
    }

    /**
     * PHPUnit is running $key on the main coroutine. Called from testStarting(), and --
     * defensively -- from Counit::create(), which covers the one test whose startTest() happened
     * before counit's listener could be registered: at that point nothing has yielded yet, so the
     * counter's whole current value belongs to that test and is claimed retroactively.
     */
    public static function claimMain(int $key): void
    {
        if (!self::$enabled || (self::$mainOwner === $key)) {
            return;
        }

        self::$mainCid = self::currentCoroutineId();
        // What PHPUnit's coroutine ran since the last test (a class-level hook, say) is a slice
        // like any other: see testFinished().
        self::closeSlice(self::$mainCid);
        self::dropStaleClaim(self::$mainCid);

        if (self::$current !== null) {
            self::switchTo(null);
        }

        $now = Assert::getCount();
        // The max() guards against the counter having been reset since the last observation
        // point: PHPUnit resets it before each test starts, while no owner is current.
        $delta           = max(0, $now - self::$mark);
        self::$own[$key] = (isset(self::$own[$key]) ? self::$own[$key] : 0) + $delta;
        self::$points++;
        if ($delta > 0) {
            self::$creditedSegments[] = [self::$points, $key];
        }

        self::$mark      = $now;
        self::$mainOwner = $key;
        self::$current   = $key;
        self::$holder    = self::$mainCid;

        self::$sliceStart[self::$mainCid] = self::$points;
    }

    /**
     * PHPUnit reported the test (endTest()): capture the window it harvested into the test and
     * release the counter.
     */
    public static function testFinished(int $key): void
    {
        if (!self::$enabled) {
            return;
        }

        // PHPUnit's coroutine must still hold the counter for the test: see verifyHeldCounter().
        $cid = self::currentCoroutineId();
        self::closeSlice($cid);
        self::verifyHeldCounter();
        self::switchTo(null);
        self::$mainOwner = null;

        self::$sliceStart[$cid] = self::$points;

        // The window PHPUnit harvests into the test is what the counter gained while the test
        // ran; see $windowStart for why the bottom of that window is not always zero.
        $start                 = isset(self::$windowStart[$key]) ? self::$windowStart[$key] : 0;
        self::$harvested[$key] = max(0, Assert::getCount() - $start);
    }

    /**
     * PHPUnit's coroutine has waited for the joined body of $key and is about to hand the test
     * back to PHPUnit, which adds whatever the static counter gained during the test's window
     * to the test and decides both assertion-count risky checks from the sum. While it waited,
     * the tests in flight asserted into that window. When the test's own share is provably
     * zero, those foreign assertions are taken out of the counter, so that PHPUnit reaches the
     * verdict blocking mode reaches: "did not perform any assertions" for a joined test that
     * asserts nothing (it was hidden), and none for one that declared it performs no assertions
     * (it was reported for the neighbours' assertions -- and a risky producer's dependents are
     * skipped). The assertions are not lost: they are added back to the run's total by
     * CounitExtension (see relocatedCount()), and their owners' own tallies are untouched.
     *
     * Nothing is done when the proof is missing: the test's coroutine was resumed at a point
     * counit cannot observe, its number may include other tests' assertions, it asserted
     * itself, its window does not start at zero (a process-isolated test), or a coroutine
     * counit did not start was created during the window (see rawCoroutinesSince(); the
     * test's zero is then no proof for UselessTests either). A joined test
     * that asserts keeps the whole window: its verdicts are right either way, and only the
     * number PHPUnit prints for a declared-none test that asserts can include its neighbours'.
     */
    public static function releaseForeignWindow(int $key): void
    {
        if (!self::$enabled
            || self::$mainOwner !== $key
            || self::$current !== $key
            || !isset(self::$windowStart[$key])
            || self::$windowStart[$key] !== 0
            || isset(self::$unattributed[$key])
            || isset(self::$inflatable[$key])
            || (isset(self::$own[$key]) && self::$own[$key] !== 0)) {
            return;
        }

        $now = Assert::getCount();
        if ($now <= 0 || $now !== self::$mark) {
            // Nothing foreign, or the test asserted since the last observation point.
            return;
        }

        if (self::rawCoroutinesSince($key)) {
            // The zero proves nothing, for the deferred pass of UselessTests either.
            self::$unattributed[$key] = true;

            return;
        }

        Assert::resetCount();
        self::$mark       = 0;
        self::$relocated += $now;
    }

    /**
     * PHPUnit's coroutine has waited, in startTest(), for the tests in flight to finish before a
     * backed-up test takes its snapshot (see AssertionCountListener::startTest()). PHPUnit has
     * reset the static counter for that test already, and the test has not run a line yet: all
     * the counter holds was asserted by the tests that were drained. It is taken out, as in
     * releaseForeignWindow() but without the need for a proof, and added back to the run's
     * total the same way -- otherwise a backed-up test that declared it performs no assertions
     * is reported for them, and one without assertions is not reported by PHPUnit.
     */
    public static function releaseBarrierWindow(): void
    {
        if (!self::$enabled || self::$current !== null) {
            return;
        }

        $now = Assert::getCount();
        if ($now <= 0) {
            return;
        }

        Assert::resetCount();
        self::$mark       = 0;
        self::$relocated += $now;
    }

    /**
     * The assertions releaseForeignWindow() and releaseBarrierWindow() took out of the static
     * counter: part of the run's total, but of no test's window.
     */
    public static function relocatedCount(): int
    {
        return self::$relocated;
    }

    /**
     * The static counter was reset outside a test boundary: previous marks no longer compare.
     */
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
    public static function inflatableFor(int $key): bool
    {
        return isset(self::$inflatable[$key]);
    }

    public static function ownFor(int $key): int
    {
        return isset(self::$own[$key]) ? self::$own[$key] : 0;
    }

    public static function harvestedFor(int $key): int
    {
        return isset(self::$harvested[$key]) ? self::$harvested[$key] : 0;
    }

    public static function harvestRecorded(int $key): bool
    {
        return array_key_exists($key, self::$harvested);
    }

    public static function observedCoroutineFor(int $key): bool
    {
        return isset(self::$observedCoroutines[$key]);
    }

    /**
     * Installs namespace-local sleep()/usleep() shims for the given test class, making the raw
     * sleep() calls of a test observable: PHP resolves an unqualified function call to the
     * current namespace first (at call time), so a shim defined before the first such call in
     * that namespace shadows the global function -- and brackets the same coroutine sleep the
     * Swoole hook would have performed with an observation point on each side. A class in the
     * global namespace cannot be shimmed (there is nothing to shadow); its post-yield assertions
     * stay unattributed, like any other unobserved yield. A namespace that already defines its
     * own sleep() or usleep() is left alone.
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
            Coroutine::sleep($seconds);
            self::resumed();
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
            Coroutine::sleep(max(0.001, $microseconds / 1000000));
            self::resumed();
        }
    }

    /**
     * Whether a coroutine counit did not start itself (go(), Coroutine::create(), a
     * CoroutineGroup, a timer callback) was created since PHPUnit started $key, or whether that
     * cannot be told. What such a coroutine asserts has no owner: when it belongs to the joined
     * test and asserts while the test's own coroutine waits, the test's tally is zero although
     * the test asserted, so a zero is then no proof. Whose coroutine it is cannot be told
     * either, so one created by a test in flight counts as well.
     */
    private static function rawCoroutinesSince(int $key): bool
    {
        $created = self::createdCoroutines();
        if ($created === null || !isset(self::$coroutinesAtStart[$key])) {
            return true;
        }

        return ($created - self::$coroutinesAtStart[$key][0]) !== (self::$startedCoroutines - self::$coroutinesAtStart[$key][1]);
    }

    /**
     * Swoole's count of the coroutines created so far (coroutine IDs are handed out in sequence),
     * or null when it is not available.
     */
    private static function createdCoroutines(): ?int
    {
        $stats = Coroutine::stats();

        return (is_array($stats) && isset($stats['coroutine_last_cid']) && is_int($stats['coroutine_last_cid'])) ? $stats['coroutine_last_cid'] : null;
    }

    /**
     * Called at every point where the CURRENT coroutine releases the counter. If it is not the
     * declared owner at that moment, the code it just executed ran unattributed: the coroutine
     * was resumed without passing an observation point, so its own tally cannot be trusted.
     */
    private static function verifyHeldCounter(): void
    {
        $cid   = self::currentCoroutineId();
        $owner = isset(self::$cidOwner[$cid]) ? self::$cidOwner[$cid] : ($cid === self::$mainCid ? self::$mainOwner : null);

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
        $start = isset(self::$sliceStart[$cid]) ? self::$sliceStart[$cid] : null;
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
     * are attributed to nobody.
     */
    private static function dropStaleClaim(int $cid): void
    {
        if (self::$current === null || self::$holder === $cid) {
            return;
        }

        self::$unattributed[self::$current] = true;

        self::$mark    = Assert::getCount();
        self::$current = null;
        self::$holder  = -1;
    }

    /**
     * Observation point: attribute the counter increments since the last one to their owner, then
     * hand the counter to $owner (null: nobody -- increments until the next point are discarded,
     * never guessed at).
     *
     * @param int|null $owner
     */
    private static function switchTo($owner): void
    {
        $now = Assert::getCount();

        if (self::$current !== null) {
            // The max() guards against a counter reset between two observation points; a negative
            // delta must never shrink an owner's tally.
            $delta                     = max(0, $now - self::$mark);
            self::$own[self::$current] = (isset(self::$own[self::$current]) ? self::$own[self::$current] : 0) + $delta;
            if ($delta > 0) {
                self::$creditedSegments[] = [self::$points + 1, self::$current];
            }
        }

        self::$points++;
        self::$mark    = $now;
        self::$current = $owner;
        self::$holder  = $owner === null ? -1 : self::currentCoroutineId();
    }

    /**
     * The ID of the coroutine the current code runs in, or -1 when not inside one.
     */
    private static function currentCoroutineId(): int
    {
        $cid = Coroutine::getCid();

        return is_int($cid) ? $cid : -1;
    }
}
