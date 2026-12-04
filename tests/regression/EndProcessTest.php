<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\CoroutineGroup;
use Deminy\Counit\Counit;
use Deminy\Counit\Helper;
use Deminy\Counit\TestCase;
use PHPUnit\Framework\Attributes\Depends;

/**
 * Regression guard for Helper::endProcess(): the process ends at once and with the given status
 * from wherever it is called -- the coroutine PHPUnit runs on (setUp()), a test's coroutine, a
 * coroutine nested in it -- while other tests are suspended in a sleep. Swoole lets a coroutine
 * only throw for an exit(), so counit ends the scheduler and exits outside it. Nothing of the
 * run follows: no summary, and no cleanup of the suspended tests, as after exit() in blocking
 * mode, where the method is exit(). Run by the compatibility workflow, one case at a time
 * (COUNIT_END_PROCESS_IN names it), which asserts the exit code, the output and how long the
 * run took.
 *
 * COUNIT_END_PROCESS_IN=request adds a test that waits in a curl request no one answers. As of
 * Swoole 6.3 no coroutine may wait on a curl handle when PHP frees the handle at shutdown; on
 * PHP 8.5, where the extension's assertions are compiled in, the process was aborted (exit code
 * 134) instead of ending with the status given. counit aborts such a test first, as it aborts
 * one that exceeded a time limit: its finally blocks run. So it does with a request the aborted
 * test makes in a finally block, and with the requests of CoroutineGroup::run() callables.
 * A cleanup (Counit::defer()) that is aborted in a request is the last one to run.
 * COUNIT_END_PROCESS_IN=joined and =producer: see testCatchesTheAbortOfItsRequestWhileJoined().
 *
 * @internal
 * @coversNothing
 */
class EndProcessTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('COUNIT_END_PROCESS_IN') === 'setUp') {
            echo 'printed before the end';
            Helper::endProcess(3);
        }
    }

    public function testSleepsMeanwhile(): void
    {
        try {
            sleep(20);
        } finally {
            fwrite(STDERR, 'a suspended test was resumed' . PHP_EOL);
        }
        self::assertTrue(true);
    }

    public function testRequestsMeanwhile(): void
    {
        if (getenv('COUNIT_END_PROCESS_IN') !== 'request' || !Helper::isCoroutineFriendly() || !function_exists('curl_init')) {
            self::assertTrue(true);

            return;
        }

        try {
            self::request();
            fwrite(STDERR, 'a suspended test was resumed' . PHP_EOL);
        } finally {
            fwrite(STDERR, 'the test that waited for a request was aborted' . PHP_EOL);

            // What an aborted test does next can be another request.
            try {
                self::request();
                fwrite(STDERR, 'a suspended test was resumed' . PHP_EOL);
            } finally {
                fwrite(STDERR, 'the request of its finally block was aborted' . PHP_EOL);
            }
        }
    }

    public function testRequestsInAGroupMeanwhile(): void
    {
        if (getenv('COUNIT_END_PROCESS_IN') !== 'request' || !Helper::isCoroutineFriendly() || !function_exists('curl_init')) {
            self::assertTrue(true);

            return;
        }

        $callable = static function (): void {
            try {
                self::request();
            } finally {
                fwrite(STDERR, 'a callable of the group was aborted' . PHP_EOL);
            }
        };

        CoroutineGroup::run($callable, $callable);
        fwrite(STDERR, 'a suspended test was resumed' . PHP_EOL);
    }

    public function testRequestsInACleanupMeanwhile(): void
    {
        self::assertTrue(true);

        if (getenv('COUNIT_END_PROCESS_IN') !== 'request' || !Helper::isCoroutineFriendly() || !function_exists('curl_init')) {
            return;
        }

        // Cleanups run in reverse order: the one that is aborted is the last one to run.
        Counit::defer(static function (): void {
            fwrite(STDERR, 'a cleanup ran after the end' . PHP_EOL);
        });
        Counit::defer(static function (): void {
            try {
                self::request();
            } finally {
                fwrite(STDERR, 'the cleanup that waited for a request was aborted' . PHP_EOL);
            }
        });
    }

    public function testEndsTheProcess(): void
    {
        echo 'printed before the end';

        if (getenv('COUNIT_END_PROCESS_IN') === 'first') {
            // Before anything has yielded: the scheduler's event loop has not started.
            Helper::endProcess(3);
        }
        usleep(200000);

        if (getenv('COUNIT_END_PROCESS_IN') === 'nested') {
            Counit::create(static function (): void {
                usleep(200000);
                Helper::endProcess(3);
            });
            sleep(20);
        }

        Helper::endProcess(getenv('COUNIT_END_PROCESS_IN') === 'message' ? 'a message instead of a status' . PHP_EOL : 3);
    }

    /**
     * COUNIT_END_PROCESS_IN=joined: PHPUnit waits for this test (it expects an exception) when
     * the test before it ends the process, and the test turns the abort of its request into a
     * result, as an HTTP client does with a failed request. Its coroutine must not hand control
     * back to PHPUnit, which would report the test and start the next one.
     */
    public function testCatchesTheAbortOfItsRequestWhileJoined(): void
    {
        if (getenv('COUNIT_END_PROCESS_IN') !== 'joined' || !Helper::isCoroutineFriendly() || !function_exists('curl_init')) {
            self::assertTrue(true);

            return;
        }

        $this->expectException(\RuntimeException::class);

        try {
            self::request();
        } catch (\Throwable) {
            return;
        }

        fwrite(STDERR, 'a suspended test was resumed' . PHP_EOL);
    }

    /**
     * COUNIT_END_PROCESS_IN=producer: as "joined", for a test PHPUnit waits for because another
     * test depends on it, which Counit::createAndJoin() runs.
     */
    public function testCatchesTheAbortOfItsRequestAsAProducer(): int
    {
        self::assertTrue(true);

        if (getenv('COUNIT_END_PROCESS_IN') === 'producer' && Helper::isCoroutineFriendly() && function_exists('curl_init')) {
            try {
                self::request();
            } catch (\Throwable) {
                return 2;
            }

            fwrite(STDERR, 'a suspended test was resumed' . PHP_EOL);
        }

        return 1;
    }

    #[Depends('testCatchesTheAbortOfItsRequestAsAProducer')]
    public function testConsumes(int $produced): void
    {
        if (getenv('COUNIT_END_PROCESS_IN') === 'producer') {
            fwrite(STDERR, 'a test was started after the end' . PHP_EOL);
        }
        self::assertGreaterThan(0, $produced);
    }

    public function testIsNotStartedAfterTheEnd(): void
    {
        fwrite(STDERR, 'a test was started after the end' . PHP_EOL);
        self::assertTrue(true);
    }

    /**
     * A curl request to a listening socket nothing accepts on: the connection is made, the
     * request is sent and no response ever comes.
     */
    private static function request(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($server);
        $handle = curl_init('http://' . stream_socket_get_name($server, false) . '/');
        self::assertNotFalse($handle);
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($handle, CURLOPT_TIMEOUT, 20);
        curl_exec($handle);
    }
}
