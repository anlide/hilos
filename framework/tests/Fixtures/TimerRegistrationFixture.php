<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use Closure;
use Hilos\Core\EventLoop\EventLoop;
use ReflectionClass;

/** Leave only native base acquisition lazy so a test can fail armAt() while the ready queue stays usable. */
final class TimerRegistrationFixture
{
    /**
     * @param Closure(): void $beforeRegistration Throws for each registration that should fail, then returns normally
     * @return EventLoop Loop with normal timer handles and a native base after the first successful registration
     */
    public static function loop(Closure $beforeRegistration): EventLoop
    {
        $type = new ReflectionClass(EventLoop::class);
        $loop = $type->newLazyGhost(static function (EventLoop $loop) use ($beforeRegistration): void {
            $beforeRegistration();
            $loop->__construct();
        });
        foreach ($type->getProperties() as $property) {
            if ($property->getName() !== 'base') {
                $property->skipLazyInitialization($loop);
            }
        }
        return $loop;
    }
}
