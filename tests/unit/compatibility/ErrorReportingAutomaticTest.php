<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests;

use Deminy\Counit\TestCase;

/**
 * To test that a test sees the error_reporting() level of the code that started it.
 *
 * As of Swoole 6.3 every coroutine has its own level and a new one no longer starts with its
 * creator's, so counit hands the level over: without that, a level set outside the test's
 * coroutine (in a bootstrap file, in setUpBeforeClass()) is lost inside it.
 *
 * @internal
 * @coversNothing
 */
class ErrorReportingAutomaticTest extends TestCase
{
    /**
     * @var int
     */
    private static $previousLevel;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // Outside any test's coroutine.
        self::$previousLevel = error_reporting(E_ALL & ~E_USER_NOTICE);
    }

    public static function tearDownAfterClass(): void
    {
        error_reporting(self::$previousLevel);

        parent::tearDownAfterClass();
    }

    public function testBodySeesTheLevelOfItsCreator(): void
    {
        self::assertSame(E_ALL & ~E_USER_NOTICE, error_reporting());
    }
}
