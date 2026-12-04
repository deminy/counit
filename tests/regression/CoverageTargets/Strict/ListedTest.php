<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\Strict;

use Deminy\Counit\TestCase;
use Deminy\Counit\Tests\CoverageTargets\OtherSubject;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * Runs its own coverage target after a yield and nothing else: never risky. See StrictTest.
 *
 * @internal
 */
#[CoversClass(OtherSubject::class)]
class ListedTest extends TestCase
{
    public function testListedCodeAfterYield(): void
    {
        usleep(500000);
        self::assertSame(4, OtherSubject::twice(2));
    }
}
