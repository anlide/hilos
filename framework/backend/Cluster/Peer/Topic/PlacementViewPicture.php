<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;

/** The current placement view, or the absence of an authoritative view. */
final class PlacementViewPicture extends PlacementTopicPayload implements PeerTopicPicture
{
    public const string FIELD_VIEW = 'view';

    /** @param ?PlacementView $view Current authoritative view, if the publisher has one */
    public function __construct(public readonly ?PlacementView $view)
    {
    }

    /**
     * @param array<string, mixed> $data Picture supplied by the topic owner
     * @return static Restored picture
     * @throws PeerTransportException When the required nullable view is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $view = self::requireNullableArray($data, self::FIELD_VIEW);
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
        return new static($view === null ? null : PlacementView::fromArray($view));
    }

    /** @return array<string, mixed> The complete view or explicit null */
    public function toArray(): array
    {
        return [self::FIELD_VIEW => $this->view?->toArray()];
    }

    /**
     * @param PeerTopicChange $change Full replacement from the topic owner
     * @return self Replacement picture
     * @throws PeerTransportException When the change belongs to another topic
     */
    public function withChange(PeerTopicChange $change): self
    {
        if (!$change instanceof PlacementViewChange) {
            throw new PeerTransportException('Placement view picture requires a placement view change');
        }
        return $change->picture;
    }
}
