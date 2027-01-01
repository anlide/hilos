<?php

declare(strict_types=1);

namespace Hilos\Core\Router;

/** Socket-local delivery state of one join of a translated group, shared across changes to its parameters. */
final class GroupTranslationDelivery
{
    /** Number of the content this join is owed. Frames and refusals of an earlier edition are never started. */
    public private(set) int $edition = 0;

    /** Highest decision already requested from the library for this edition. */
    public ?int $requestedRevision = null;

    /** A first response may have been built before any decision was accepted. */
    public bool $answered = false;

    /** A queued answer wins against a duplicate, even while the transport has taken no bytes. */
    public ?int $queuedRevision = null;

    /** The transport has started this outcome and must finish it. */
    public ?int $deliveredRevision = null;

    /** Last decision whose numbered answer or refusal the browser received in an earlier edition. */
    public private(set) ?int $answeredRevision = null;

    /** A new list found this join before its decision could be confirmed or had reached the tab. */
    public bool $listOwed = false;

    /** Lets the same decision be requested and answered again with newer content. */
    public function beginEdition(): void
    {
        ++$this->edition;
        $this->answeredRevision = $this->deliveredRevision ?? $this->answeredRevision;
        $this->requestedRevision = $this->queuedRevision = $this->deliveredRevision = null;
    }
}
