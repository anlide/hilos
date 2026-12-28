<?php

declare(strict_types=1);

namespace Demo\Chat\Pages\Hilos;

use Hilos\Pages\AbstractHilosProfileAgreementsHistoryPage;

/** Serves the shared revision catalog with acceptance marks from the person's agent. */
final class ProfileAgreementsHistoryPage extends AbstractHilosProfileAgreementsHistoryPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;
}
