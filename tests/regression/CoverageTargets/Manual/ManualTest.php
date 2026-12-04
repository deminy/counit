<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\Manual;

use Deminy\Counit\Counit;
use Deminy\Counit\Tests\CoverageTargets\OtherSubject;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/Subject.php';
require_once __DIR__ . '/../src/OtherSubject.php';

/**
 * The manual-approach counterpart of OutsideTarget\TargetTest and Strict\StrictTest: code a
 * test runs after its first yield is filtered with the test's own coverage target (11.11% (1/9)
 * in both modes; it used to be 44.44% (4/9) under counit), and with --strict-coverage the test
 * that runs unlisted code after its yield is the risky one. Run by the compatibility workflow
 * (with --coverage-filter pointed at ../src).
 *
 * @internal
 */
#[CoversClass(OtherSubject::class)]
class ManualTest extends TestCase
{
    public function testListedCodeAfterYield(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);
            Counit::sleep(1);
            self::assertSame(4, OtherSubject::twice(2));
        });
    }

    public function testUnlistedCodeAfterYield(): void
    {
        Counit::create(function (): void {
            self::assertTrue(true);
            Counit::sleep(1);
            self::assertSame(15, Subject::afterYield(1));
        });
    }
}
