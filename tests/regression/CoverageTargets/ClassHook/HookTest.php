<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\ClassHook;

use Deminy\Counit\TestCase;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Regression guard for aggregate code coverage: a class-level hook that waits. While
 * setUpBeforeClass() sleeps, FirstTest's coroutine runs Subject::afterYield(); PHPUnit collects
 * no coverage between two tests, so those lines used to be missing from the report: 0.00% (0/9)
 * where plain PHPUnit reports 33.33% (3/9). Run by the compatibility workflow (the directory,
 * with --coverage-filter pointed at ../src).
 *
 * @internal
 * @coversNothing
 */
class HookTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        sleep(2);
    }

    public function testNothing(): void
    {
        self::assertTrue(true);
    }
}
