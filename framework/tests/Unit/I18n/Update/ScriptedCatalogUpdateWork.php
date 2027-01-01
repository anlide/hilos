<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n\Update;

use Closure;
use Hilos\I18n\Update\CatalogSourceVersions;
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

    public CatalogSourceVersions|Throwable|null $versions = null;

    /** Failure of the release, or null for a clean one. */
    public ?Throwable $closeFailure = null;

    /** @var ?Closure(): void What happens inside a step before it answers */
    public ?Closure $duringStep = null;

    /** @var ?Closure(): void What the test observes at the start of release */
    public ?Closure $duringClose = null;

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

    /** @return CatalogSourceVersions Releases supplied by the test so far */
    public function sourceVersions(): CatalogSourceVersions
    {
        if ($this->versions instanceof Throwable) {
            throw $this->versions;
        }
        return $this->versions ?? new CatalogSourceVersions(null, null);
    }

    public function close(): void
    {
        $this->closes++;
        if ($this->duringClose !== null) {
            ($this->duringClose)();
        }
        if ($this->closeFailure !== null) {
            throw $this->closeFailure;
        }
    }
}
