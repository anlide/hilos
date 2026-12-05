<?php

declare(strict_types=1);

namespace Hilos\Cluster;

/** The term a clustered node can use to judge placement authority. */
interface LeadershipTerm
{
    /** @return int Highest leadership term observed during this process lifetime */
    public function term(): int;
}
