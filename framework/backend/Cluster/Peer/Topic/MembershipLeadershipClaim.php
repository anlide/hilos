<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;

/** A master's own term and leadership claim. */
final class MembershipLeadershipClaim extends BaseDTO
{
    /**
     * @param int $term The master's current term, zero before its first vote
     * @param bool $leads Whether it currently leads
     */
    public function __construct(public readonly int $term, public readonly bool $leads)
    {
    }

    /** @return array<string, mixed> Leadership fields shared by a picture and a change */
    public function toArray(): array
    {
        return [MembershipPicture::FIELD_TERM => $this->term, MembershipPicture::FIELD_LEADS => $this->leads];
    }

    /**
     * @param array<string, mixed> $data Leadership fields
     * @return static The master's claim
     * @throws InvalidFormatException When either field is missing or mistyped
     */
    public static function fromArray(array $data): static
    {
        return new static(self::requireInt($data, MembershipPicture::FIELD_TERM), self::requireBool($data, MembershipPicture::FIELD_LEADS));
    }
}
