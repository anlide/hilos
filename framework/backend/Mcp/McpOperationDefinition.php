<?php

declare(strict_types=1);

namespace Hilos\Mcp;

use Hilos\Mcp\Exception\McpDeclarationException;

/** Validated metadata for one operation. */
final readonly class McpOperationDefinition
{
    private const string NAME_PATTERN = '/\A[A-Za-z0-9_.-]{1,128}\z/';
    private const string TEXT_ENCODING = 'UTF-8';
    private const array REQUIRED_FIELDS = [
        McpOperationKey::NAME,
        McpOperationKey::TITLE,
        McpOperationKey::DESCRIPTION,
        McpOperationKey::ADDRESS,
        McpOperationKey::ACCESS,
        McpOperationKey::LEVEL,
        McpOperationKey::PARAMETERS,
        McpOperationKey::DIRECT,
        McpOperationKey::AGENT_TYPE,
    ];
    private const array PARAMETER_FIELDS = [McpOperationKey::NAME, McpOperationKey::TYPE, McpOperationKey::REQUIRED];
    private const string FIND_OPERATION = 'find_operation';
    private const array SERVICE_LEVELS = [
        self::FIND_OPERATION => McpLevel::READ,
        'run_read' => McpLevel::READ,
        'run_change' => McpLevel::CHANGE,
        'run_delete' => McpLevel::DELETE,
    ];

    /**
     * @param list<McpParameter> $parameters Parameters in declaration order
     * @param list<McpWidget> $widgets Widgets in declaration order
     */
    private function __construct(
        public string $name,
        public string $title,
        public string $description,
        public McpAddress $address,
        public McpAccess $access,
        public McpLevel $level,
        public array $parameters,
        public bool $direct,
        public string $agentType,
        public array $widgets,
        public McpSource $source,
    ) {
    }

    /**
     * The caller supplies the source. Diagnostics are relative to the entry.
     *
     * @param mixed $entry One raw PHP declaration
     * @param McpSource $source Origin of the declaration
     * @return self Typed declaration metadata
     * @throws McpDeclarationException When the entry has an invalid field or combination of fields
     */
    public static function fromDeclaration(mixed $entry, McpSource $source): self
    {
        if (!is_array($entry)) {
            throw McpDeclarationException::forField('entry', 'must be an array.');
        }
        self::checkFields($entry, self::REQUIRED_FIELDS, [McpOperationKey::WIDGETS]);

        $name = $entry[McpOperationKey::NAME];
        if (!self::isValidName($name)) {
            throw McpDeclarationException::forField(McpOperationKey::NAME, 'must have 1–128 characters from [A-Za-z0-9_.-].');
        }
        $agentType = self::readString($entry[McpOperationKey::AGENT_TYPE], McpOperationKey::AGENT_TYPE);
        if ($agentType === '') {
            throw McpDeclarationException::forField(McpOperationKey::AGENT_TYPE, 'must be a non-empty string.');
        }
        $address = McpAddress::tryFrom(self::readString($entry[McpOperationKey::ADDRESS], McpOperationKey::ADDRESS))
            ?? throw McpDeclarationException::forField(McpOperationKey::ADDRESS, 'must be site, admin or both.');
        $access = McpAccess::tryFrom(self::readString($entry[McpOperationKey::ACCESS], McpOperationKey::ACCESS))
            ?? throw McpDeclarationException::forField(McpOperationKey::ACCESS, 'must be guest, user or admin.');
        $level = McpLevel::tryFrom(self::readString($entry[McpOperationKey::LEVEL], McpOperationKey::LEVEL))
            ?? throw McpDeclarationException::forField(McpOperationKey::LEVEL, 'must be read, change or delete.');
        $direct = $entry[McpOperationKey::DIRECT];
        if (!is_bool($direct)) {
            throw McpDeclarationException::forField(McpOperationKey::DIRECT, 'must be a boolean.');
        }
        self::checkPlacement($name, $source, $address, $access, $level, $direct);

        return new self(
            name: $name,
            title: self::readText($entry[McpOperationKey::TITLE], McpOperationKey::TITLE),
            description: self::readText($entry[McpOperationKey::DESCRIPTION], McpOperationKey::DESCRIPTION),
            address: $address,
            access: $access,
            level: $level,
            parameters: self::readParameters($entry[McpOperationKey::PARAMETERS]),
            direct: $direct,
            agentType: $agentType,
            widgets: self::readWidgets(array_key_exists(McpOperationKey::WIDGETS, $entry) ? $entry[McpOperationKey::WIDGETS] : [], $level),
            source: $source,
        );
    }

    /**
     * @internal Shared by the entry parser and catalog duplicate check
     * @param mixed $name Raw operation name
     * @return bool Whether the name has the required syntax
     */
    public static function isValidName(mixed $name): bool
    {
        return is_string($name) && preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /** @return bool Whether this is one of the reserved Hilos operations that search for and run the others */
    public function isService(): bool
    {
        return isset(self::SERVICE_LEVELS[$this->name]);
    }

    /** @return bool Whether this is one of the reserved Hilos operations that run another one */
    public function isRunner(): bool
    {
        return $this->isService() && $this->name !== self::FIND_OPERATION;
    }

    /**
     * @internal Shared by catalog visibility and call admission
     * @param McpAddress $address Address a caller came through
     * @return bool Whether the operation is offered at that address
     */
    public function isOfferedAt(McpAddress $address): bool
    {
        return $this->address === $address || $this->address === McpAddress::BOTH;
    }

    /**
     * @param array<mixed> $entry Raw field map
     * @param list<string> $required Required field names
     * @param list<string> $optional Optional field names
     * @param string $prefix Field path prefix ending in a dot when nested
     */
    private static function checkFields(array $entry, array $required, array $optional = [], string $prefix = ''): void
    {
        foreach (array_diff(array_keys($entry), $required, $optional) as $key) {
            throw McpDeclarationException::forField($prefix . $key, 'is an unknown field.');
        }
        foreach ($required as $key) {
            if (!array_key_exists($key, $entry)) {
                throw McpDeclarationException::forField($prefix . $key, 'is required.');
            }
        }
    }

    private static function readString(mixed $value, string $path): string
    {
        if (!is_string($value)) {
            throw McpDeclarationException::forField($path, 'must be a string.');
        }
        return $value;
    }

    private static function readText(mixed $value, string $path): string
    {
        if (!is_string($value) || !mb_check_encoding($value, self::TEXT_ENCODING) || trim($value) === '') {
            throw McpDeclarationException::forField($path, 'must be non-blank UTF-8 text.');
        }
        return $value;
    }

    private static function checkPlacement(
        string $name,
        McpSource $source,
        McpAddress $address,
        McpAccess $access,
        McpLevel $level,
        bool $direct,
    ): void {
        $serviceLevel = self::SERVICE_LEVELS[$name] ?? null;
        if ($serviceLevel !== null) {
            if ($source !== McpSource::HILOS) {
                throw McpDeclarationException::forField(McpOperationKey::NAME, 'is reserved for a Hilos service operation.');
            }
            if ($address !== McpAddress::BOTH) {
                throw McpDeclarationException::forField(McpOperationKey::ADDRESS, 'must be both for a Hilos service operation.');
            }
            if ($level !== $serviceLevel) {
                throw McpDeclarationException::forField(McpOperationKey::LEVEL, "must be {$serviceLevel->value} for this service operation.");
            }
            if (!$direct) {
                throw McpDeclarationException::forField(McpOperationKey::DIRECT, 'must be true for a Hilos service operation.');
            }
        } elseif ($address === McpAddress::BOTH) {
            throw McpDeclarationException::forField(McpOperationKey::ADDRESS, 'may be both only for a Hilos service operation.');
        }

        $accessMatches = match ($address) {
            McpAddress::SITE => $access === McpAccess::GUEST || $access === McpAccess::USER,
            McpAddress::ADMIN => $access === McpAccess::ADMIN,
            McpAddress::BOTH => $access === McpAccess::GUEST,
        };
        if (!$accessMatches) {
            throw McpDeclarationException::forField(McpOperationKey::ACCESS, "is incompatible with the {$address->value} address.");
        }
    }

    /** @return list<McpParameter> Parameters in declaration order */
    private static function readParameters(mixed $entries): array
    {
        if (!is_array($entries) || !array_is_list($entries)) {
            throw McpDeclarationException::forField(McpOperationKey::PARAMETERS, 'must be a list.');
        }
        $parameters = [];
        $names = [];
        foreach ($entries as $index => $entry) {
            $path = McpOperationKey::PARAMETERS . "[{$index}]";
            if (!is_array($entry)) {
                throw McpDeclarationException::forField($path, 'must be an array.');
            }
            self::checkFields($entry, self::PARAMETER_FIELDS, prefix: $path . '.');

            $name = $entry[McpOperationKey::NAME];
            $namePath = $path . '.' . McpOperationKey::NAME;
            if (!is_string($name) || $name === '' || !mb_check_encoding($name, self::TEXT_ENCODING)
                || mb_trim($name, encoding: self::TEXT_ENCODING) !== $name) {
                throw McpDeclarationException::forField($namePath, 'must be a non-empty UTF-8 string without surrounding whitespace.');
            }
            if (isset($names[$name])) {
                throw McpDeclarationException::forField($namePath, 'duplicates an earlier parameter name.');
            }
            $typePath = $path . '.' . McpOperationKey::TYPE;
            $type = McpParameterType::tryFrom(self::readString($entry[McpOperationKey::TYPE], $typePath))
                ?? throw McpDeclarationException::forField($typePath, 'must be string, integer, number, boolean or object.');
            $required = $entry[McpOperationKey::REQUIRED];
            if (!is_bool($required)) {
                throw McpDeclarationException::forField($path . '.' . McpOperationKey::REQUIRED, 'must be a boolean.');
            }
            $names[$name] = true;
            $parameters[] = new McpParameter($name, $type, $required);
        }
        return $parameters;
    }

    /** @return list<McpWidget> Widgets in declaration order */
    private static function readWidgets(mixed $entries, McpLevel $level): array
    {
        if (!is_array($entries) || !array_is_list($entries)) {
            throw McpDeclarationException::forField(McpOperationKey::WIDGETS, 'must be a list.');
        }
        $widgets = [];
        foreach ($entries as $index => $entry) {
            $path = McpOperationKey::WIDGETS . "[{$index}]";
            $widget = McpWidget::tryFrom(self::readString($entry, $path))
                ?? throw McpDeclarationException::forField($path, 'must be confirm, status, cards or table.');
            if (in_array($widget, $widgets, true)) {
                throw McpDeclarationException::forField($path, 'duplicates an earlier widget.');
            }
            if ($widget === McpWidget::CONFIRM && $level === McpLevel::READ) {
                throw McpDeclarationException::forField($path, 'cannot be confirm for a read operation.');
            }
            $widgets[] = $widget;
        }
        return $widgets;
    }
}
