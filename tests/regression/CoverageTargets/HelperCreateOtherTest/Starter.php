<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\HelperCreateOtherTest;

use Deminy\Counit\Counit;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/../src/Subject.php';

/**
 * Not a test: an object of the tests' own code that starts a coroutine.
 *
 * @internal
 */
final class Starter
{
    public function start(): void
    {
        Counit::create(static function (): void {
            usleep(100000);
            Assert::assertSame(15, Subject::afterYield(1));
        });
    }
}
