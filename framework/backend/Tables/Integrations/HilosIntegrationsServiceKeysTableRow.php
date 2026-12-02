<?php

declare(strict_types=1);

namespace Hilos\Tables\Integrations;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Integrations\ServiceKey\ServiceKeyEnvPresence;

/**
 * Service key metadata for the browser table.
 */
final class HilosIntegrationsServiceKeysTableRow extends AbstractTableRow
{
    public const string code = 'code';
    public const string label = 'label';
    public const string service = 'service';
    public const string sectionPage = 'sectionPage';
    public const string sectionParams = 'sectionParams';
    public const string sectionLabel = 'sectionLabel';
    public const string section = 'section';
    public const string source = 'source';
    public const string settable = 'settable';
    public const string envPresence = 'envPresence';
    public const string daemonMismatchPage = 'daemonMismatchPage';

    /**
     * @param string $code Stable row key
     * @param string $label Credential label
     * @param string $service Outside service label
     * @param ?string $sectionPage Page that uses the key
     * @param array<string, string> $sectionParams Route parameters for that page
     * @param ?string $sectionLabel Link caption for that page
     * @param string $section Top-level section key or the outside-sections filter value
     * @param string $source Effective configuration source
     * @param bool $settable Whether the key owner offers a write
     * @param ?ServiceKeyEnvPresence $envPresence Cluster counts for an environment-backed key
     * @param ?string $daemonMismatchPage Served page for confirmed differences
     */
    public function __construct(
        public string $code,
        public string $label,
        public string $service,
        public ?string $sectionPage,
        public array $sectionParams,
        public ?string $sectionLabel,
        public string $section,
        public string $source,
        public bool $settable,
        public ?ServiceKeyEnvPresence $envPresence = null,
        public ?string $daemonMismatchPage = null,
    ) {
    }

    /** @return ?string Confirmed source for filtering, or null while presence is unknown */
    public function knownSource(): ?string
    {
        return $this->envPresence === null ? $this->source : $this->envPresence->source()?->value;
    }

    /** @return string Stable row key */
    public function getRowKey(): string
    {
        return $this->code;
    }

    /** @return string Payload key carrying the row key */
    public static function keyField(): string
    {
        return self::code;
    }

    /** @return array<string, mixed> Service key row payload */
    public function toArray(): array
    {
        return [
            self::code => $this->code,
            self::label => $this->label,
            self::service => $this->service,
            self::sectionPage => $this->sectionPage,
            self::sectionParams => (object) $this->sectionParams,
            self::sectionLabel => $this->sectionLabel,
            self::section => $this->section,
            self::source => $this->source,
            self::settable => $this->settable,
            ...($this->envPresence === null ? [] : [self::envPresence => $this->envPresence->toArray()]),
            ...($this->daemonMismatchPage === null ? [] : [self::daemonMismatchPage => $this->daemonMismatchPage]),
        ];
    }

    /**
     * @param array<string, mixed> $data Service key row payload
     * @return static Reconstructed row
     * @throws InvalidFormatException When the settable flag is missing or environment metadata is invalid
     */
    public static function fromArray(array $data): static
    {
        $presence = self::optionalArray($data, self::envPresence);

        return new static(
            code: $data[self::code],
            label: $data[self::label],
            service: $data[self::service],
            sectionPage: $data[self::sectionPage],
            sectionParams: (array) $data[self::sectionParams],
            sectionLabel: $data[self::sectionLabel],
            section: $data[self::section],
            source: $data[self::source],
            settable: self::requireBool($data, self::settable),
            envPresence: $presence === null ? null : ServiceKeyEnvPresence::fromArray($presence),
            daemonMismatchPage: self::optionalString($data, self::daemonMismatchPage),
        );
    }
}
