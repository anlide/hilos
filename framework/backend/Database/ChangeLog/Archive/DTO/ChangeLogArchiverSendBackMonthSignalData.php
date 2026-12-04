<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;

/** The Archive page asks the archive owner to lift night protection for a returned month. */
final class ChangeLogArchiverSendBackMonthSignalData extends BaseDTO implements HandoverAskInterface
{
    public const string month = 'month';
    public const string replySignal = 'replySignal';
    public const string acceptKey = 'acceptKey';
    public const string requestId = 'requestId';
    public const string action = 'action';
    public const string successMessage = 'successMessage';

    /**
     * @param ChangeLogMonth $month Requested UTC receipt month
     * @param string $replySignal Agent signal the archive owner answers under
     * @param string $acceptKey Connection that made the request
     * @param ?string $requestId Action correlation, or null when untracked
     * @param string $action Browser action the reply is addressed to
     * @param ?string $successMessage Sentence accompanying acceptance, when supplied
     */
    public function __construct(
        public readonly ChangeLogMonth $month,
        public readonly string $replySignal,
        public readonly string $acceptKey,
        public readonly ?string $requestId,
        public readonly string $action,
        public readonly ?string $successMessage,
    ) {
    }

    /** @return array{month: string, replySignal: string, acceptKey: string, requestId: ?string, action: string, successMessage: ?string} */
    public function toArray(): array
    {
        return [
            self::month => $this->month->toString(),
            self::replySignal => $this->replySignal,
            self::acceptKey => $this->acceptKey,
            self::requestId => $this->requestId,
            self::action => $this->action,
            self::successMessage => $this->successMessage,
        ];
    }

    /**
     * @param array<string, mixed> $data Transport payload
     * @return static Request with its return address
     * @throws InvalidFormatException When the month or handover fields are malformed
     */
    public static function fromArray(array $data): static
    {
        return new static(
            month: ChangeLogMonth::fromString(self::requireString($data, self::month)),
            replySignal: self::requireString($data, self::replySignal),
            acceptKey: self::requireString($data, self::acceptKey),
            requestId: self::optionalString($data, self::requestId),
            action: self::requireString($data, self::action),
            successMessage: self::optionalString($data, self::successMessage),
        );
    }
}
