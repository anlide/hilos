<?php

declare(strict_types=1);

namespace Hilos\Core\Group\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Group\AbstractGroup;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\I18n\Translation\TabTranslationDecision;

/**
 * GroupResponseSignalData - server-to-client answer to a group join or refresh.
 *
 * Carries the `{group, translationRevision?, payload?}` wire form sent to the connection that joined: the group
 * name is the FULL one, the address the connection was actually let into, because for a
 * group the server addresses itself the name the client sent and the name it joined are
 * different, and the client opens its group scope under the latter. The payload is whatever
 * the group class built ({@see AbstractGroup::buildGroupPayload()}), and a group that
 * carries no content is a legitimate outcome rather than an error.
 */
final class GroupResponseSignalData extends BaseDTO implements SignalDataInterface
{
    public const string group = 'group';
    public const string translationRevision = 'translationRevision';
    public const string payload = 'payload';

    /**
     * Creates a group response signal payload.
     *
     * @param string $group Full group name the connection joined
     * @param ?SignalDataInterface $payload Content the group built, or null when it carries none
     * @param ?int $translationRevision Decision used for an accepted translated group
     * @throws InvalidArgumentException When the revision is outside the browser integer range
     */
    public function __construct(
        public readonly string $group,
        public readonly ?SignalDataInterface $payload = null,
        public readonly ?int $translationRevision = null,
    ) {
        if ($translationRevision !== null && !TabTranslationDecision::isSafeNumber($translationRevision)) {
            throw new InvalidArgumentException('Translation revision must be a positive safe integer');
        }
    }

    /**
     * Converts the signal payload to its wire array.
     *
     * A group with no content omits the key rather than sending an empty map, for the reason
     * {@see PageResponseSignalData::toArray()} omits its own: PHP encodes an empty array as
     * the JSON array `[]`, which an object-shaped payload schema rejects, and the frame - the
     * acknowledgement a joining connection waits on - would die at the parse boundary.
     *
     * @return array<string, mixed> DTO payload in the `{group, translationRevision?, payload?}` wire form
     */
    public function toArray(): array
    {
        $wire = [self::group => $this->group];
        if ($this->translationRevision !== null) {
            $wire[self::translationRevision] = $this->translationRevision;
        }
        $payload = $this->payload?->toArray() ?? [];
        if ($payload !== []) {
            $wire[self::payload] = $payload;
        }

        return $wire;
    }

    /**
     * Restores the signal payload from its wire array.
     *
     * The content comes back as the untyped {@see SignalData} rather than the class that
     * built it: the frame is common to every group, so it names no payload type and there is
     * nothing here to rebuild one from. The wire shape survives the roundtrip, which is what
     * this side is for.
     *
     * @param array<string, mixed> $data Source data in the `{group, translationRevision?, payload?}` wire form
     * @return static Restored DTO instance
     * @throws InvalidFormatException When the name, revision or payload is invalid
     */
    public static function fromArray(array $data): static
    {
        $revision = array_key_exists(self::translationRevision, $data) ? self::requireInt($data, self::translationRevision) : null;
        if ($revision !== null && !TabTranslationDecision::isSafeNumber($revision)) {
            throw new InvalidFormatException('Translation revision must be a positive safe integer');
        }

        $payload = self::optionalArray($data, self::payload);

        return new static(
            group: self::requireString($data, self::group),
            payload: $payload === null ? null : new SignalData($payload),
            translationRevision: $revision,
        );
    }
}
