<?php

declare(strict_types=1);

namespace Hilos\Pages\Integrations\DTO;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Integrations\ServiceKey\ServiceKeyResetInfo;
use Hilos\Integrations\ServiceKey\ServiceKeySource;

/** Carries reset guidance on the acknowledgement to the requesting connection. */
final class HilosIntegrationsServiceKeyResetInfoReplyDTO extends ActionReplyDTO
{
    public const string source = 'source';
    public const string afterSource = 'afterSource';
    public const string warning = 'warning';
    public const string reason = 'reason';

    /** @param ServiceKeyResetInfo $info Reset guidance from the key's owner */
    public function __construct(public readonly ServiceKeyResetInfo $info)
    {
    }

    /**
     * @param array<string, mixed> $data Reply payload
     * @return static Parsed reset guidance
     * @throws InvalidFormatException When a source or a guidance field is invalid
     */
    public static function fromArray(array $data): static
    {
        $source = ServiceKeySource::tryFrom(self::requireString($data, self::source));
        if ($source === null) {
            throw new InvalidFormatException('Invalid service key source.');
        }
        if ($source !== ServiceKeySource::HERE) {
            return new static(ServiceKeyResetInfo::withoutOverride($source, self::requireString($data, self::reason)));
        }

        $afterSource = ServiceKeySource::tryFrom(self::requireString($data, self::afterSource));
        if ($afterSource === null) {
            throw new InvalidFormatException('Invalid service key default source.');
        }

        return new static(ServiceKeyResetInfo::withOverride($afterSource, self::requireNullableString($data, self::warning)));
    }

    /** @return array{source: string, afterSource: ?string, warning: ?string}|array{source: string, reason: ?string} Reset guidance */
    public function toArray(): array
    {
        if ($this->info->source === ServiceKeySource::HERE) {
            return [
                self::source => $this->info->source->value,
                self::afterSource => $this->info->afterSource?->value,
                self::warning => $this->info->warning,
            ];
        }

        return [
            self::source => $this->info->source->value,
            self::reason => $this->info->reason,
        ];
    }
}
