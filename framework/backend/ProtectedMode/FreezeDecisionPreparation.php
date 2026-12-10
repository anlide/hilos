<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Generator;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\FreezeIntent;

/** Release-history preparation of a decision from one exact authority session. */
final class FreezeDecisionPreparation
{
    /** @var ?Generator<int, int, mixed, array{FreezeIntent, bool, bool}> History and release verdicts of the decision */
    public ?Generator $walk = null;

    /**
     * @param PeerNodeSession $session Authenticated source of the decision
     * @param FreezeIntent $intent Complete decision that began preparation
     */
    public function __construct(public readonly PeerNodeSession $session, public readonly FreezeIntent $intent)
    {
    }
}
