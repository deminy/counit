<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\MockObject\Rule\InvokedCount;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Whether a test has registered a mock object PHPUnit will actually verify -- the input to
 * counit's join decision for mock expectations.
 *
 * PHPUnit verifies every registered mock from runBare(), immediately after runTest() returns --
 * under counit, the test body's first yield. That is not merely "too early": a mock whose
 * expectation is already satisfied at that instant passes verification and is then STRIPPED
 * (__phpunit_verify() unsets its invocation mocker), so for the rest of the body it is no longer
 * a mock at all -- its expectations, its willReturn()/willThrowException() configuration and its
 * counting are gone. A later over-invocation, or a never() violation, was silently allowed and
 * the run still exited 0; a mock whose expectation was not yet satisfied failed verification
 * right there, producing a false "was never invoked" failure for a test that would have
 * satisfied it two lines later.
 *
 * Joining the test's coroutine (the #[Depends]-producer mechanism) puts runTest()'s return back
 * after the real body, so PHPUnit's own verification sees the finished mock and classifies the
 * verdict natively -- which is also why every existing join path (a #[Depends] producer, a
 * post-condition-customizing class, --enforce-time-limit, ...) already got mocks right by
 * accident. Relocating the verification into the coroutine instead is impossible, not merely
 * undesirable: besides the verdict-derivation objection recorded for the post-condition phase
 * (PHPUnit derives the verdict from whether the verification threw, so a relocated failure could
 * only ever be deferred), runBare() clears the mock registry right after the after-test hooks --
 * by the coroutine's end there is nothing left to verify.
 *
 * Only mocks carrying an invocation-count rule qualify: PHPUnit skips (and, crucially, does not
 * strip) everything else, so plain stubs and mocks configured with only a parameters rule keep
 * working exactly as they do today, without paying for a join.
 *
 * PHPUnit keeps the registry in a private TestCase::$mockObjects property up to PHPUnit 13.3;
 * as of 13.4.0 the same list lives in a private property of the same name on a separate
 * MockObjectRegistry object, held by the private TestCase::$mockObjectRegistry. Both shapes are
 * probed; if neither is found, the probe reports "nothing to verify", which degrades to counit's
 * pre-existing behavior rather than breaking a run, and a notice says so once.
 *
 * What the join decision cannot see is an expectation that does not exist yet at the first yield:
 * a mock created after it, or a mock created before it that gets its first expects() rule -- or is
 * sealed -- after it. PHPUnit's verification at the first yield came too early for those: the
 * expectation was never verified (a violated one passed), and the "no expectations were
 * configured" notice and the sealed-mock check described a mock that was not finished. So for a
 * test that is NOT joined, PHPUnit's verification is moved to the end of the body:
 * deferVerification() takes the registered mocks out of the registry at the first yield (PHPUnit
 * then verifies nothing, and has nothing to strip), and verifyDeferred() puts them back, together
 * with the ones registered since, once the body has returned, and runs PHPUnit's own verification
 * inside the test's coroutine. The loop is PHPUnit's, so the assertion it counts per mock, the
 * reset rule, the notice and the sealed-mock check are the installed release's own, and they are
 * skipped for a body that threw, as in blocking mode. A failed verification is thrown into the
 * body's path and reported as any failure after a yield is (see LateFailures). Should PHPUnit's
 * verification not be reachable, nothing is taken out and a notice says so.
 *
 * A test can have several coroutines in flight: a nested Counit::create() call in its body, or
 * several calls in a manual-approach test. In blocking mode all of them have finished when
 * PHPUnit verifies, so the deferred verification waits for the last one ($inFlight counts them):
 * run when the first one ends, it failed an expectation another coroutine was still to satisfy,
 * and stripped a never() rule another one was still to violate. It runs once per test ($settled):
 * a mock registered after it -- in a relocated tearDown(), say -- is not verified, as under
 * PHPUnit, and neither are the mocks of a test one of whose coroutines threw. One difference
 * remains: when the body of an automatic-approach test ends while a nested coroutine is still in
 * flight, the verification follows the after-test hooks instead of preceding them.
 *
 * The join for a mock that carries a count rule at the first yield is kept although the deferred
 * verification could replace it: joined, the verdict is PHPUnit's own, in place; deferred, it is
 * a late verdict with the residuals those share.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class MockExpectations
{
    private static ?bool $available = null;

    private static ?\ReflectionProperty $property = null;

    /**
     * Set when the list sits on PHPUnit's MockObjectRegistry (13.4.0+): the hop from the test to
     * the registry object that $property is then read from.
     */
    private static ?\ReflectionProperty $registryProperty = null;

    /**
     * PHPUnit's verification loop: MockObjectRegistry::verify() (13.4.0+), or the private
     * TestCase::verifyMockObjects() before. Null when it has an unexpected shape; the join
     * decision does not depend on it.
     */
    private static ?\ReflectionMethod $verification = null;

    /**
     * Per test that was not joined: the mocks taken out of the registry at its first yield. See
     * deferVerification().
     *
     * @var \WeakMap<BaseTestCase, list<mixed>>|null
     */
    private static ?\WeakMap $deferred = null;

    /**
     * Per test: how many of its coroutines that were not joined are in flight. The deferred
     * verification runs when the last one ends.
     *
     * @var \WeakMap<BaseTestCase, int>|null
     */
    private static ?\WeakMap $inFlight = null;

    /**
     * The tests whose deferred verification has run, or is not to run because one of their
     * coroutines threw.
     *
     * @var \WeakMap<BaseTestCase, true>|null
     */
    private static ?\WeakMap $settled = null;

    public static function isVerifiableFor(BaseTestCase $test): bool
    {
        foreach (self::entries($test) ?? [] as $entry) {
            if (self::hasCountRule($entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A coroutine of the test was not joined at its first yield: take the mocks the test has
     * registered so far (none of which carries a count rule) out of the registry, before PHPUnit
     * verifies them, and keep them for verifyDeferred(). Every call is paired with one of
     * coroutineFinished().
     */
    public static function deferVerification(BaseTestCase $test): void
    {
        self::$inFlight ??= new \WeakMap();
        self::$inFlight[$test] = (self::$inFlight[$test] ?? 0) + 1;

        $entries = self::entries($test);
        $holder  = self::holder($test);

        if ($entries === null || $entries === [] || $holder === null || self::$property === null || isset(self::$settled[$test])) {
            return;
        }

        if (self::$verification === null) {
            self::verificationUnavailable();

            return;
        }

        self::$deferred ??= new \WeakMap();
        self::$deferred[$test] = [...(self::$deferred[$test] ?? []), ...$entries];
        self::$property->setValue($holder, []);
    }

    /**
     * Runs PHPUnit's mock verification for a test that was not joined, over the mocks taken out
     * at a first yield and the ones registered since. Call it inside a coroutine of the test once
     * its callable has returned after a yield; it does nothing while another coroutine of the
     * test is in flight, and nothing once the test is settled. Throws what PHPUnit's verification
     * throws.
     */
    public static function verifyDeferred(BaseTestCase $test): void
    {
        if ((self::$inFlight[$test] ?? 0) > 1 || isset(self::$settled[$test])) {
            return;
        }

        self::settle($test);

        $deferred = self::$deferred[$test] ?? [];
        unset(self::$deferred[$test]);

        $entries = [...$deferred, ...(self::entries($test) ?? [])];
        $holder  = self::holder($test);

        if ($entries === [] || $holder === null || self::$property === null) {
            return;
        }

        if (self::$verification === null) {
            self::verificationUnavailable();

            return;
        }

        self::$property->setValue($holder, $entries);

        // The marker of a notice or a risky verdict the verification raises is the test's own.
        $valueObject = $test->valueObjectForEvents();
        $setAside    = LateProgress::setAside($valueObject);

        try {
            if (self::$registryProperty === null) {
                self::$verification->invoke($test);
            } else {
                self::$verification->invoke($holder, $test, EventFacade::emitter());
            }
        } finally {
            LateProgress::attribute($valueObject, $setAside);

            // As PHPUnit does once a test's mocks are verified.
            self::$property->setValue($holder, []);
        }
    }

    /**
     * A coroutine of the test that was not joined has ended. One that threw settles the test:
     * PHPUnit does not verify the mocks of a test whose body failed.
     */
    public static function coroutineFinished(BaseTestCase $test, bool $threw): void
    {
        if (isset(self::$inFlight[$test])) {
            self::$inFlight[$test] = max(0, self::$inFlight[$test] - 1);
        }

        if ($threw) {
            self::settle($test);
        }
    }

    /**
     * PHPUnit counts an invocation-count rule that fails at call time ("was not expected to be
     * called") as one assertion of the test, when it handles the exception. For a test that is
     * not joined that handling never sees an exception thrown after the first yield -- which only
     * a mock created or configured after it can throw.
     */
    public static function countViolationAtCallTime(mixed $test, \Throwable $throwable): void
    {
        if ($test instanceof BaseTestCase
            && $throwable instanceof ExpectationFailedException
            && ($throwable->getTrace()[0]['class'] ?? null) === InvokedCount::class) {
            $test->addToAssertionCount(1);
        }
    }

    private static function settle(BaseTestCase $test): void
    {
        self::$settled ??= new \WeakMap();
        self::$settled[$test] = true;
    }

    /**
     * The entries of the test's mock registry, or null when it cannot be read.
     *
     * @return list<mixed>|null
     */
    private static function entries(BaseTestCase $test): ?array
    {
        $holder = self::holder($test);
        if ($holder === null || self::$property === null) {
            return null;
        }

        try {
            $registered = self::$property->getValue($holder);
        } catch (\Throwable) {
            $registered = null;
        }

        if (!is_array($registered)) {
            self::unavailable();

            return null;
        }

        return array_values($registered);
    }

    /** The object that holds the list of registered mocks, or null when it cannot be reached. */
    private static function holder(BaseTestCase $test): ?object
    {
        if (self::$available === null) {
            self::resolve();

            if (self::$available === false) {
                self::unavailable();
            }
        }

        if (self::$available !== true) {
            return null;
        }

        if (self::$registryProperty === null) {
            return $test;
        }

        try {
            $holder = self::$registryProperty->getValue($test);
        } catch (\Throwable) {
            $holder = null;
        }

        if (!is_object($holder)) {
            self::unavailable();

            return null;
        }

        return $holder;
    }

    /**
     * Announced rather than degrading silently: without the probe, a mock expectation satisfied
     * only after the test's first yield falls back to a premature "was never invoked" failure,
     * and a violation after that point is not reported at all.
     */
    private static function unavailable(): void
    {
        self::$available = false;

        Helper::notice('mock-expectations', 'could not inspect PHPUnit\'s mock-object registry (PHPUnit\'s internals have changed); a mock expectation satisfied or violated after the test\'s first yield degrades to PHPUnit\'s premature verification.');
    }

    private static function verificationUnavailable(): void
    {
        Helper::notice('mock-expectations-late', 'could not reach PHPUnit\'s mock-object verification (PHPUnit\'s internals have changed); a mock that is created, or given its first expectation, after the test\'s first yield is not verified.');
    }

    private static function mockOf(mixed $entry): mixed
    {
        return is_array($entry) ? ($entry['mockObject'] ?? null) : $entry;
    }

    /**
     * Mirrors the gate of PHPUnit's verification: everything without an invocation-count rule is
     * skipped there -- never verified, never stripped -- so it needs no join.
     * __phpunit_hasInvocationCountRule() lives on PHPUnit's internal mock interface, not on the
     * public MockObject one; probe for it rather than depending on an internal type.
     */
    private static function hasCountRule(mixed $entry): bool
    {
        $mock = self::mockOf($entry);

        try {
            return is_object($mock) && method_exists($mock, '__phpunit_hasInvocationCountRule') && $mock->__phpunit_hasInvocationCountRule() === true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function resolve(): void
    {
        self::$available = false;

        try {
            // Reflect the declaring class explicitly: a private property is invisible when
            // reflecting a subclass, which would silently defeat the whole check.
            if (property_exists(BaseTestCase::class, 'mockObjects')) {
                self::$property  = new \ReflectionProperty(BaseTestCase::class, 'mockObjects');
                self::$available = true;

                if (method_exists(BaseTestCase::class, 'verifyMockObjects')) {
                    $verification = new \ReflectionMethod(BaseTestCase::class, 'verifyMockObjects');
                    if (!$verification->isStatic() && $verification->getNumberOfParameters() === 0) {
                        self::$verification = $verification;
                    }
                }
            } elseif (property_exists(BaseTestCase::class, 'mockObjectRegistry')) {
                $registryProperty = new \ReflectionProperty(BaseTestCase::class, 'mockObjectRegistry');
                $registryType     = $registryProperty->getType();
                $registryClass    = $registryType instanceof \ReflectionNamedType ? $registryType->getName() : '';
                if (class_exists($registryClass) && property_exists($registryClass, 'mockObjects')) {
                    self::$registryProperty = $registryProperty;
                    self::$property         = new \ReflectionProperty($registryClass, 'mockObjects');
                    self::$available        = true;

                    if (method_exists($registryClass, 'verify')) {
                        $verification = new \ReflectionMethod($registryClass, 'verify');
                        if (!$verification->isStatic() && $verification->getNumberOfParameters() === 2) {
                            self::$verification = $verification;
                        }
                    }
                }
            }
        } catch (\Throwable) {
            self::$available = false;
        }
    }
}
