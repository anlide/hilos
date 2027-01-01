<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Delivery;

use Closure;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Router\GroupTranslationDelivery;

/** Authority of one translation outcome from socket admission up to the first transport byte. */
final class TranslationDelivery
{
    /**
     * @param ?int $revision Original decision, absent for a join that preceded it
     * @param Closure(bool): ConnectionOrderResult $check Recheck the copy and register a wake only for a blocked writer
     * @param ?GroupTranslationDelivery $group Exact join of a translated group, absent for page answers
     * @param ?PageHandoffIdentity $identity Original identity to check even if the answer precedes its row
     * @param ?Closure(): void $bindProfile Membership effect awaiting confirmation of this page answer
     */
    public function __construct(
        public readonly ?int $revision,
        public readonly Closure $check,
        public readonly ?GroupTranslationDelivery $group,
        public readonly ?PageHandoffIdentity $identity,
        private ?Closure $bindProfile = null,
    ) {
    }

    /** Bind once on confirmed admission, at the first accepted byte if the copy was behind at enqueue. */
    public function admitProfile(): void
    {
        $bind = $this->bindProfile;
        $this->bindProfile = null;
        $bind?->__invoke();
    }
}
