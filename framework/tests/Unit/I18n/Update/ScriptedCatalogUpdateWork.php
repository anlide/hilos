<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n\Update;

use Closure;
use Hilos\I18n\Update\CatalogUpdateRun;
use Hilos\I18n\Update\CatalogUpdateStep;
use Hilos\I18n\Update\CatalogUpdateWork;
use Throwable;

/** Work whose every step the test decides, counting the calls it gets. */
final class ScriptedCatalogUpdateWork implements CatalogUpdateWork
{
    /** @var list<CatalogUpdateRun> Attempt handed to each step, in call order */
    public array $steps = [];

    public int $closes = 0;

    /** Answer of the next step; a test changes it to make the source ready or broken. */
    public CatalogUpdateStep|Throwable $answer = CatalogUpdateStep::Pending;

    /** Failure of the release, or null for a clean one. */
    public ?Throwable $closeFailure = null;

    /** @var ?Closure(): void What happens inside a step before it answers */
    public ?Closure $duringStep = null;

    public function advance(CatalogUpdateRun $run): CatalogUpdateStep
    {
        $this->steps[] = $run;
        if ($this->duringStep !== null) {
            ($this->duringStep)();
        }
        if ($this->answer instanceof Throwable) {
            throw $this->answer;
        }

        return $this->answer;
    }

    public function close(): void
    {
        $this->closes++;
        if ($this->closeFailure !== null) {
            throw $this->closeFailure;
        }
    }
}
