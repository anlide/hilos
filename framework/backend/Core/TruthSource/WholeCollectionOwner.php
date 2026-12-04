<?php

declare(strict_types=1);

namespace Hilos\Core\TruthSource;

use Hilos\Core\Agent\AgentRegistry;
use Hilos\Hilos;

/** Resolves a whole-collection update address from the registered worker declarations. */
final class WholeCollectionOwner
{
    /**
     * @param string $collectionKey Database collection key from the application topology
     * @return ?string Unique updating whole-collection owner type, or null for a shared or unresolved collection
     */
    public static function typeOf(string $collectionKey): ?string
    {
        $app = Hilos::appClass();
        if (array_key_exists($collectionKey, $app::SHARED_DB_OWNERS)) {
            return null;
        }

        $owner = null;
        foreach ($app::AGENTS as $type => $entry) {
            $worker = AgentRegistry::workerClass($entry);
            if ($worker === null) {
                continue;
            }
            $operations = OwnershipDeclaration::dbCollectionsOf($worker)[$collectionKey] ?? null;
            if ($operations === null || !$operations->allows(TruthSourceOperation::Update)) {
                continue;
            }
            if ($owner !== null) {
                return null;
            }
            $owner = $type;
        }

        return $owner;
    }
}
