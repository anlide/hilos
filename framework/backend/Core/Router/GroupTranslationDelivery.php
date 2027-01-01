<?php

declare(strict_types=1);

namespace Hilos\Core\Router;

/** Socket-local delivery state of one strings join, shared across changes to its parameters. */
final class GroupTranslationDelivery
{
    /** Highest decision already requested from the library for this operation. */
    public ?int $requestedRevision = null;

    /** A first response may have been built before any decision was accepted. */
    public bool $answered = false;

    /** A queued answer wins against a duplicate, even while the transport has taken no bytes. */
    public ?int $queuedRevision = null;

    /** The transport has started this outcome and must finish it. */
    public ?int $deliveredRevision = null;
}
