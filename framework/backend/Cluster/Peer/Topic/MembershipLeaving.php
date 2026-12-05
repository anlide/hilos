<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;

/** A planned departure, including one for which the owner has no successor. */
final class MembershipLeaving extends BaseDTO
{
    /** @param ?string $successor Node the owner asks to take over, when known */
    public function __construct(public readonly ?string $successor)
    {
    }

    /** @return array<string, mixed> Departure fields shared by a picture and a change */
    public function toArray(): array
    {
        return [MembershipPicture::FIELD_SUCCESSOR => $this->successor];
    }

    /**
     * @param array<string, mixed> $data Departure fields
     * @return static The owner's planned departure
     * @throws InvalidFormatException When the successor field is missing or mistyped
     */
    public static function fromArray(array $data): static
    {
        return new static(self::requireNullableString($data, MembershipPicture::FIELD_SUCCESSOR));
    }
}
