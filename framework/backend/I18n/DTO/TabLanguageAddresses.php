<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;

/**
 * The language addresses a tab whose language is set by the address of its page is handed (HIL-2314).
 *
 * The door of the language choice leads by them: a language with a host of its own is opened on that
 * host with the same path, and a language without one on the main host.
 */
final class TabLanguageAddresses extends BaseDTO
{
    /** @var string Wire key of the declared language hosts, keyed by the exact built-in language code */
    public const string hosts = 'hosts';

    /** @var string Wire key of the main host, where a language without an address of its own leads */
    public const string mainHost = 'mainHost';

    /**
     * @param array<string, string> $hosts Host of every declared language address, keyed by the exact built-in language code
     * @param string $mainHost Bare main host name
     */
    public function __construct(
        public readonly array $hosts,
        public readonly string $mainHost,
    ) {
    }

    /**
     * @param array<string, mixed> $data Wire values
     * @return static Parsed language addresses
     * @throws InvalidFormatException When a key is absent, the hosts are not a map of strings or the main host is not a
     *     non-empty string
     */
    public static function fromArray(array $data): static
    {
        $mainHost = self::requireString($data, self::mainHost);
        if ($mainHost === '') {
            throw new InvalidFormatException('Payload carries an empty string under key ' . self::mainHost);
        }

        return new static(self::requireStringMap($data, self::hosts), $mainHost);
    }

    /** @return array{hosts: array<string, string>, mainHost: string} Wire values */
    public function toArray(): array
    {
        return [
            self::hosts => $this->hosts,
            self::mainHost => $this->mainHost,
        ];
    }
}
