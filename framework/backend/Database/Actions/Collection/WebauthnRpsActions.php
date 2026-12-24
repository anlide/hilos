<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Hilos\Core\Exception\ValidationException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Entity\Item\WebauthnRp as EntityWebauthnRp;
use Hilos\Database\Object\Collection\WebauthnRps as ObjectWebauthnRps;
use Hilos\Database\View\Collection\WebauthnRps as DbCollectionWebauthnRps;
use Hilos\Database\View\Item\WebauthnRp;
use Hilos\HilosException;

/**
 * Write operations for the record of the passkey domain (HIL-2819).
 *
 * The write is a collection one even when the row turns out to exist: the one row is created by
 * the first need for it and overwritten only when the database moved to another environment.
 *
 * @extends DbActions<WebauthnRp, ObjectWebauthnRps>
 * @property-read DbCollectionWebauthnRps $collection
 * @property-read ObjectWebauthnRps $objectCollection
 */
class WebauthnRpsActions extends DbActions
{
    /** Width of the rp_id column, the longest DNS name */
    private const int MAX_RP_ID_LENGTH = 253;

    /** Width of the environment column */
    private const int MAX_ENVIRONMENT_LENGTH = 32;

    /**
     * Records the passkey domain of this environment, creating the one row or overwriting it.
     *
     * A record that already says the same is left untouched.
     *
     * @param string $rpId WebAuthn relying party id, a bare host without scheme or port
     * @param string $environment Environment the domain belongs to
     * @throws ValidationException When either value is empty or longer than its column
     * @throws HilosException When ownership, the database or the collection refuses the write
     */
    public function record(string $rpId, string $environment): void
    {
        if ($rpId === '' || strlen($rpId) > self::MAX_RP_ID_LENGTH) {
            throw new ValidationException('Passkey domain must have 1 to ' . self::MAX_RP_ID_LENGTH . ' characters');
        }
        if ($environment === '' || strlen($environment) > self::MAX_ENVIRONMENT_LENGTH) {
            throw new ValidationException('Passkey domain environment must have 1 to ' . self::MAX_ENVIRONMENT_LENGTH . ' characters');
        }

        $record = $this->objectCollection[EntityWebauthnRp::ROW_ID];
        if ($record === null) {
            $this->ensureCanCreate();
            $objectClass = $this->objectCollection::OBJECT_CLASS;
            $record = $objectClass::create();
            $record->id = EntityWebauthnRp::ROW_ID;
            $record->rpId = $rpId;
            $record->environment = $environment;
            $record->sync();
            $this->addObjectToCollection($record);
            return;
        }

        $this->ensureCanWrite(TruthSourceOperation::Update);
        if ($record->rpId === $rpId && $record->environment === $environment) {
            return;
        }
        $record->rpId = $rpId;
        $record->environment = $environment;
        $record->sync();
    }
}
