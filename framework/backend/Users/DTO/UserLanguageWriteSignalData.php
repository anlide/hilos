<?php

declare(strict_types=1);

namespace Hilos\Users\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Exception\InvalidFormatException;

/**
 * The coordinator hands a person's requested language to the person's agent.
 *
 * Sent when a person chooses a language in the browser (HIL-2304).
 */
final class UserLanguageWriteSignalData extends BaseDTO implements HandoverAskInterface
{
    public const string userId = 'userId';
    public const string languageId = 'languageId';
    public const string localeId = 'localeId';
    public const string replySignal = 'replySignal';
    public const string acceptKey = 'acceptKey';
    public const string requestId = 'requestId';
    public const string action = 'action';
    public const string successMessage = 'successMessage';

    /**
     * @param int $userId Person whose language is being written
     * @param int $languageId Requested language id; the owner validates it
     * @param ?int $localeId Requested regional dialect id, or null; the owner validates it
     * @param string $replySignal Signal the coordinator receives the answer under
     * @param string $acceptKey Connection that submitted the choice
     * @param ?string $requestId Client request id, or null when untracked
     * @param string $action Browser action name the acknowledgement is addressed to
     * @param ?string $successMessage Sentence to speak on success
     * @throws InvalidFormatException When the person id, language id, or locale id is not positive
     */
    public function __construct(
        public readonly int $userId,
        public readonly int $languageId,
        public readonly ?int $localeId,
        public readonly string $replySignal,
        public readonly string $acceptKey,
        public readonly ?string $requestId,
        public readonly string $action,
        public readonly ?string $successMessage,
    ) {
        if ($userId <= 0) {
            throw new InvalidFormatException('User id must be positive');
        }
        if ($languageId <= 0) {
            throw new InvalidFormatException('Language id must be positive');
        }
        if ($localeId !== null && $localeId <= 0) {
            throw new InvalidFormatException('Locale id must be positive');
        }
    }

    /**
     * @param array<string, mixed> $data Transport payload
     * @return static Restored language write ask
     * @throws InvalidFormatException When required fields are absent or malformed
     */
    public static function fromArray(array $data): static
    {
        return new static(
            userId: self::requireInt($data, self::userId),
            languageId: self::requireInt($data, self::languageId),
            localeId: self::requireNullableInt($data, self::localeId),
            replySignal: self::requireString($data, self::replySignal),
            acceptKey: self::requireString($data, self::acceptKey),
            requestId: self::optionalString($data, self::requestId),
            action: self::requireString($data, self::action),
            successMessage: self::optionalString($data, self::successMessage),
        );
    }

    /** @return array<string, int|string|null> Transport payload */
    public function toArray(): array
    {
        return [
            self::userId => $this->userId,
            self::languageId => $this->languageId,
            self::localeId => $this->localeId,
            self::replySignal => $this->replySignal,
            self::acceptKey => $this->acceptKey,
            self::requestId => $this->requestId,
            self::action => $this->action,
            self::successMessage => $this->successMessage,
        ];
    }
}
