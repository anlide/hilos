<?php

declare(strict_types=1);

namespace Hilos\Core\Page\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\I18n\Translation\TabTranslationDecision;
use Hilos\Socket\WebSocket\DTO\PageSubscriptionProof;

/**
 * PageResponseSignalData - Server-to-client page subscription response.
 *
 * Carries the `{page, payload?, pageSubscriptionProof?, translationRevision?}` envelope for a subscribing connection: the
 * page key lets the frontend drop a late signal for a page it has already left,
 * and the payload is the page scope the frontend normalizer ingests, split by
 * section ({@see PagePayload}). A subscription is answered by one of these
 * frames, carrying the page's own part and its browser part together (HIL-1236);
 * the browser fan-out sends further ones with the rows that changed.
 * Target client id is handled by the WebSocketSignalData wrapper for routing.
 */
final class PageResponseSignalData extends BaseDTO implements SignalDataInterface
{
    public const string page = 'page';
    public const string payload = 'payload';
    public const string translationRevision = 'translationRevision';

    /**
     * Creates a page response signal payload.
     *
     * @param string $pageKey Subscribed page key echoed on the signal
     * @param PagePayload $payload Page scope payload (entities and plain data)
     * @param ?string $pageSubscriptionProof Proof of the subscription that produced the accompanying snapshot
     * @param ?int $translationRevision Decision accepted for this connection, absent on unnumbered answers
     * @throws InvalidArgumentException When the revision is outside the browser integer range
     */
    public function __construct(
        public readonly string $pageKey,
        public readonly PagePayload $payload,
        public readonly ?string $pageSubscriptionProof = null,
        public readonly ?int $translationRevision = null,
    ) {
        if ($translationRevision !== null && !TabTranslationDecision::isSafeNumber($translationRevision)) {
            throw new InvalidArgumentException('Translation revision must be a positive safe integer');
        }
    }

    /**
     * Converts the signal payload to its wire array.
     *
     * An empty payload is omitted rather than sent as an empty map, the same
     * rule {@see PagePayload::toArray()} applies to its own sections. It has to
     * be: PHP encodes an empty array as the JSON array `[]`, which the client's
     * object-shaped payload schema rejects, and the frame — the acknowledgement
     * a subscribing page waits on — would die at the parse boundary. An absent
     * key reads as "no payload" on both sides.
     *
     * @return array<string, mixed> Page response envelope with optional payload and subscription proof
     */
    public function toArray(): array
    {
        $wire = [self::page => $this->pageKey];
        if (!$this->payload->isEmpty()) {
            $wire[self::payload] = $this->payload->toArray();
        }
        if ($this->pageSubscriptionProof !== null) {
            $wire[PageSubscriptionProof::pageSubscriptionProof] = $this->pageSubscriptionProof;
        }
        if ($this->translationRevision !== null) {
            $wire[self::translationRevision] = $this->translationRevision;
        }

        return $wire;
    }

    /**
     * Restores the signal payload from its wire array.
     *
     * The page key is what the frontend drops a late signal by, so a frame
     * without it is refused. The payload and each of its sections are omitted
     * when empty by {@see self::toArray()} and {@see PagePayload::toArray()},
     * so their absence reads as "nothing in this section" — but a section that
     * arrived as something other than a map is a broken frame, and is no longer
     * quietly read as an empty one.
     *
     * EVERY section of the payload is named here, and the list is the frame's real contract:
     * this is not a reader of convenience but the door the whole answer walks through on the
     * worker-to-master hop, so a section missing from it is a section the client never sees.
     * A page whose only section is the one left out loses its payload entirely and arrives as
     * a bare page key — which is how the windows section was lost on its first outing.
     *
     * @param array<string, mixed> $data Source page response envelope
     * @return static Restored DTO instance
     * @throws InvalidFormatException When the page key is missing or an envelope value has the wrong type
     */
    public static function fromArray(array $data): static
    {
        $revision = array_key_exists(self::translationRevision, $data) ? self::requireInt($data, self::translationRevision) : null;
        if ($revision !== null && !TabTranslationDecision::isSafeNumber($revision)) {
            throw new InvalidFormatException('Translation revision must be a positive safe integer');
        }

        $payload = self::optionalArray($data, self::payload) ?? [];

        return new static(
            pageKey: self::requireString($data, self::page),
            payload: new PagePayload(
                entities: self::optionalArray($payload, PagePayload::entities) ?? [],
                data: self::optionalArray($payload, PagePayload::data) ?? [],
                lists: self::optionalArray($payload, PagePayload::lists) ?? [],
                tables: self::optionalArray($payload, PagePayload::tables) ?? [],
                windows: self::optionalArray($payload, PagePayload::windows) ?? [],
                refusedWindows: self::optionalArray($payload, PagePayload::refusedWindows) ?? [],
            ),
            pageSubscriptionProof: self::optionalString($data, PageSubscriptionProof::pageSubscriptionProof),
            translationRevision: $revision,
        );
    }
}
