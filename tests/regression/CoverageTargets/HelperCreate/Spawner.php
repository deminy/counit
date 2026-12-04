<?php

declare(strict_types=1);

namespace Deminy\Counit\Tests\CoverageTargets\HelperCreate;

use Deminy\Counit\Counit;
use Deminy\Counit\Tests\CoverageTargets\Subject;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/../src/Subject.php';

/**
 * Not a test: an object of the test's own code that starts the coroutine for it.
 *
 * @internal
 */
final class Spawner
{
    public function spawn(): void
    {
        Counit::create(static function (): void {
            usleep(200000);
            Assert::assertSame(15, Subject::afterYield(1));
        });
    }

    public function spawnAndJoin(): int
    {
        $value = Counit::createAndJoin(static function (): int {
            usleep(200000);

            return Subject::afterYield(1);
        });
        Assert::assertSame(15, $value);

        return 15;
    }
}
