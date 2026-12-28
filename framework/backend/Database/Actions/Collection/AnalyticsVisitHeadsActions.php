<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsVisitAuthority;
use Hilos\Database\Entity\Item\AnalyticsVisitHead as EntityAnalyticsVisitHead;
use Hilos\Database\Object\Collection\AnalyticsVisitHeads as ObjectAnalyticsVisitHeads;
use Hilos\Database\View\Collection\AnalyticsVisitHeads as DbCollectionAnalyticsVisitHeads;
use Hilos\Database\View\Item\AnalyticsVisitHead;
use Hilos\HilosException;

/**
 * @extends DbActions<AnalyticsVisitHead, ObjectAnalyticsVisitHeads>
 * @property-read DbCollectionAnalyticsVisitHeads $collection
 * @property-read ObjectAnalyticsVisitHeads $objectCollection
 */
class AnalyticsVisitHeadsActions extends DbActions
{
    /**
     * @param AnalyticsVisitAuthority $owner First owner of the fixed row
     * @throws HilosException When the installation, create grant or insert fails
     */
    public function initialize(AnalyticsVisitAuthority $owner): void
    {
        $this->ensureCanCreate();
        $objectClass = $this->objectCollection::OBJECT_CLASS;
        $head = $objectClass::create();
        $head->id = EntityAnalyticsVisitHead::ROW_ID;
        $head->installOwner($owner);
        $head->attempt = 1;
        $head->ruleVersion = 1;
        $head->gapMs = AnalyticsPresenceCalculator::RECONNECT_WINDOW_MS;
        $head->phase = 'waiting';
        $head->buildGeneration = 0;
        $head->nextVisitNo = 1;
        $head->sync();
        $this->addObjectToCollection($head);
    }
}
