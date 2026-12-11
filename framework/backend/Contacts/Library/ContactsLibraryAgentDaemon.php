<?php

declare(strict_types=1);

namespace Hilos\Contacts\Library;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;

/**
 * ContactsLibraryAgentDaemon - daemon proxy for the contacts library.
 *
 * Places {@see ContactsLibraryAgent} as a cluster-wide monopolistic singleton: monopolistic because
 * both contacts tables have one writer, and a second process writing them would be a second owner.
 * Placement is decided by policy ({@see AgentPlacement::POLICY} in the project's registry entry).
 */
final class ContactsLibraryAgentDaemon extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_CONTACTS_LIBRARY;

    /**
     * The library is the single writer of the contact blocks and contacts tables.
     *
     * @return bool True because contact blocks and contacts may be written in one process only
     */
    public function requiresMonopolisticProcess(): bool
    {
        return true;
    }
}
