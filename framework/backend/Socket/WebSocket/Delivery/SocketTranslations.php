<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Delivery;

use Generator;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;

/** One socket's latest handshake and its finite walk, independent of the page opening. */
final class SocketTranslations
{
    public ?HandshakeResponseSignalData $pending = null;
    public ?int $confirmedRevision = null;
    public ?int $generation = null;

    /** @var ?Generator<int, void> Original walk stopped between visits by loss of RT confirmation */
    public ?Generator $interrupted = null;

    /** A join was left owing a list because this socket's copy was not confirmed. */
    public bool $listsOwed = false;
}
