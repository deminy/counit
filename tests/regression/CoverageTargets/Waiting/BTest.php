<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\Waiting;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\OtherSubject;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Runs code it does not list before its first wait, while ATest waits where counit cannot
 * observe it. ATest cannot have been resumed meanwhile (the event loop has not run), so the
 * lines are this test's alone and --strict-coverage reports it, as under PHPUnit.
 *
 * @internal
 */
#[CoversClass(OtherSubject::class)]
class BTest extends TestCase
{
    public function testRunsUnlistedCodeBeforeItsFirstWait(): void
    {
        self::assertSame(4, Subject::beforeYield(1));
        \usleep(200000);
        self::assertSame(4, OtherSubject::twice(2));
    }
}
