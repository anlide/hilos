<?php

declare(strict_types=1);

namespace Hilos\Contacts\Library;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Hilos\AbstractHilosAgent;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;

/**
 * ContactsLibraryAgent - the single writer of public contact blocks and contacts.
 *
 * Owns `hilos_contact_block` and `hilos_contact` whole: one cluster-wide monopolistic holder placed
 * by policy. Both tables belong to the installation rather than to a user, so every create, update
 * and delete passes through this library while readers read the collections directly without waking
 * the holder.
 *
 * Concrete and registered without a project subclass; write signals arrive with the admin section
 * leaves.
 */
final class ContactsLibraryAgent extends AbstractHilosAgent
{
    /**
     * Both contacts tables, whole and for every operation.
     *
     * @var array<string, list<TruthSourceOperation>>
     */
    public const array OWNS_DB = [
        HilosDbContext::contactBlocks => TruthSourceOperation::ALL,
        HilosDbContext::contacts => TruthSourceOperation::ALL,
    ];

    public const string AGENT_TYPE = HilosAgentType::HILOS_CONTACTS_LIBRARY;

    public const array AGENT_SIGNALS = [];

    public const array AGENT_ACTIONS = [];

    public const array AUTH_ACTIONS = [];

    /** No queue, timer or tick obligation requires waking sooner while idle. */
    protected const MAX_IDLE_SLEEP_SECONDS = 600;
}
