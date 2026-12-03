<?php

declare(strict_types=1);

namespace Deminy\Counit;

use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Calls a manual-approach test's onNotSuccessfulTest() for a Throwable its Counit::create() body
 * throws only after the first yield.
 *
 * PHPUnit 8/9 call the hook from runBare(), after tearDown(), with whatever the test threw -- a
 * failure, an error, a skip or an incomplete alike -- and whatever the hook throws in turn is the
 * test's verdict (the default implementation rethrows its argument; an override that returns
 * normally makes the test pass). The automatic approach needs nothing: its whole runBare() runs
 * inside the test's coroutine, so the hook fires natively with the real Throwable. A
 * manual-approach test's runBare() is PHPUnit's own, on the coroutine PHPUnit runs on, and has
 * returned -- test reported as passed -- by the time a post-yield Throwable exists; the hook was
 * silently skipped. invoke() is called from the coroutine's catch block instead, at the point
 * the Throwable is about to be deferred: tearDown() has run by then (at the first yield), so the
 * hook keeps its place after it, and the hook's own Throwable -- not the original -- is what
 * gets deferred and replayed, as in blocking mode.
 *
 * Nothing happens for a class that does not override the hook (the default would only rethrow),
 * so every other test is untouched. The hook is called once per test object: a test wrapping
 * several Counit::create() calls can throw late more than once, where blocking mode stops at the
 * first throw; later Throwables are deferred as they are. Before the first yield, and on every
 * join path, the Throwable reaches PHPUnit synchronously and the call is PHPUnit's own.
 *
 * Known residuals. "Once" counts counit's own call only: a test whose method throws natively
 * (after its Counit::create() call returned at the first yield) and whose body then throws late
 * as well gets PHPUnit's call for the first Throwable and counit's for the second -- counit
 * reports both verdicts there, each through the hook, where blocking mode only ever reaches the
 * body's. A Counit::create() call nested in an automatic-approach test is not covered: its late
 * Throwable is deferred without the hook, since PHPUnit's own call for that test object is still
 * to come whenever the test itself does not pass.
 *
 * The hook is a documented template method of PHPUnit's TestCase; it is protected, hence the
 * reflection. Should the call itself become impossible, the Throwable is deferred unchanged --
 * the pre-existing behavior -- and that is announced once.
 *
 * @internal this class is not covered by the backward compatibility promise for counit
 */
final class NotSuccessfulHook
{
    /**
     * @var array<int, true> spl_object_id() of the tests the hook was already called for
     */
    private static $invoked = [];

    /**
     * @var array<string, bool> per test class: whether it overrides the hook
     */
    private static $overridden = [];

    /**
     * @return \Throwable|null what the test's verdict is to be made of: the Throwable the hook
     *                         threw, or null when the hook returned normally (the test passes)
     */
    public static function invoke(BaseTestCase $test, \Throwable $throwable): ?\Throwable
    {
        $key = spl_object_id($test);
        if (isset(self::$invoked[$key])) {
            return $throwable;
        }

        try {
            $class = get_class($test);
            if (!isset(self::$overridden[$class])) {
                $declaring                = (new \ReflectionMethod($test, 'onNotSuccessfulTest'))->getDeclaringClass()->getName();
                self::$overridden[$class] = $declaring !== BaseTestCase::class;
            }
            if (!self::$overridden[$class]) {
                return $throwable;
            }

            $method = new \ReflectionMethod($test, 'onNotSuccessfulTest');
            if (PHP_VERSION_ID < 80100) {
                // A no-op since PHP 8.1 (and deprecated since 8.5), but required on the PHP 7.2
                // through 8.0 part of this branch's supported range.
                $method->setAccessible(true);
            }
        } catch (\ReflectionException $e) {
            Helper::notice('not-successful-hook', 'could not call onNotSuccessfulTest() for a test that failed after its first yield (PHPUnit\'s internals have changed); the hook is skipped for such tests.');

            return $throwable;
        }

        self::$invoked[$key] = true;

        try {
            $method->invoke($test, $throwable);
        } catch (\Throwable $thrownByHook) {
            return $thrownByHook;
        }

        return null;
    }
}
