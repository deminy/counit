<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\HelperCreate;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/Spawner.php';

/**
 * Automatic-approach counterpart of HelperCreateTest: the test's own coroutine has yielded,
 * and other tests are in flight, when a helper object starts a second coroutine for it. The
 * owner must be this test.
 *
 * @internal
 */
#[CoversClass(Subject::class)]
class HelperCreateNestedTest extends TestCase
{
    public function testHelperObjectCreatesAfterAYield(): void
    {
        self::assertSame(4, Subject::beforeYield(1));
        usleep(50000);
        (new Spawner())->spawn();
        usleep(300000);
        self::assertTrue(true);
    }
}
