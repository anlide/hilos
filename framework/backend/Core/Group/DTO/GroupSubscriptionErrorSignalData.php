<?php

declare(strict_types=1);

namespace Hilos\Core\Group\DTO;

use Hilos\BaseDTO;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Group\Exception\GroupSubscriptionException;
use Hilos\Core\Group\GroupErrorCode;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\I18n\Translation\TabTranslationDecision;

/**
 * A refusal echoes the requested name. A failure after admission can also identify
 * the accepted translation decision whose content could not be delivered.
 */
final class GroupSubscriptionErrorSignalData extends BaseDTO implements SignalDataInterface
{
    public const string group = 'group';
    public const string translationRevision = 'translationRevision';
    public const string httpCode = 'httpCode';
    public const string errorCode = 'errorCode';
    public const string message = 'message';

    /**
     * Creates group subscription error signal data.
     *
     * @param string $group Group name the client asked to join
     * @param int $httpCode HTTP status code (404, 403, 400, 401, 500)
     * @param string $errorCode Machine-readable refusal code {@see GroupSubscriptionException::$errorCode}
     * @param string $message Human-readable refusal message
     * @param ?int $translationRevision Decision used for an accepted translated group
     * @throws InvalidArgumentException When the revision is outside the browser integer range
     */
    public function __construct(
        public readonly string $group,
        public readonly int $httpCode,
        public readonly string $errorCode,
        public readonly string $message,
        public readonly ?int $translationRevision = null,
    ) {
        if ($translationRevision !== null && !TabTranslationDecision::isSafeNumber($translationRevision)) {
            throw new InvalidArgumentException('Translation revision must be a positive safe integer');
        }
    }

    /**
     * @param string $group Group the tab requested
     * @param ?int $translationRevision Decision whose content failed, if known
     * @return static Public refusal without diagnostic details
     * @throws InvalidArgumentException When the revision is outside the browser integer range
     */
    public static function internalError(string $group, ?int $translationRevision = null): static
    {
        return new static(
            $group, HttpConstants::HTTP_INTERNAL_ERROR, GroupErrorCode::INTERNAL_ERROR,
            'Internal error during group subscription', $translationRevision,
        );
    }

    /**
     * Converts the refusal to its wire array.
     *
     * @return array<string, mixed> Refusal with an optional decision number
     */
    public function toArray(): array
    {
        $wire = [self::group => $this->group];
        if ($this->translationRevision !== null) {
            $wire[self::translationRevision] = $this->translationRevision;
        }

        return $wire + [
            self::httpCode => $this->httpCode,
            self::errorCode => $this->errorCode,
            self::message => $this->message,
        ];
    }

    /**
     * Restores the refusal from its wire array.
     *
     * All four fields are required for the reason its page twin requires its own: none of
     * them has a value that could stand in for a missing one, and a generic code invented
     * here would hide a broken frame behind a plausible refusal.
     *
     * @param array<string, mixed> $data Source data
     * @return static Restored DTO instance
     * @throws InvalidFormatException When a required field is missing or a field is invalid
     */
    public static function fromArray(array $data): static
    {
        $revision = array_key_exists(self::translationRevision, $data) ? self::requireInt($data, self::translationRevision) : null;
        if ($revision !== null && !TabTranslationDecision::isSafeNumber($revision)) {
            throw new InvalidFormatException('Translation revision must be a positive safe integer');
        }

        return new static(
            group: self::requireString($data, self::group),
            httpCode: self::requireInt($data, self::httpCode),
            errorCode: self::requireString($data, self::errorCode),
            message: self::requireString($data, self::message),
            translationRevision: $revision,
        );
    }
}
