<?php

declare(strict_types=1);

namespace Hilos\Core\Router\DTO;

use Hilos\BaseDTO;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\CommandSignalCancellation;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\LocalAgentSignalSend;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalNameInterface;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\SignalTypeInterface;
use Hilos\HilosException;
use Hilos\Utils\Logger;
use Throwable;

/**
 * SignalDTO - DTO for queued signal.
 *
 * Represents a signal queued for dispatch with source, type, name and data.
 */
class SignalDTO extends BaseDTO
{
    /** Master-issued parking identity on commands and their explicit continuations. */
    public const string COMMAND_ATTEMPT_ID = 'commandAttemptId';
    public const string GROUP_OPERATION_ID = 'groupOperationId';
    public const string GROUP_JOIN_ATTEMPT_ID = 'groupJoinAttemptId';
    public const string GROUP_MEMBERSHIP_GENERATION = 'groupMembershipGeneration';
    public const string RESOLVED_GROUP = 'resolvedGroup';
    public const string FIELD_META = 'meta';
    public const string FIELD_DATA = 'data';
    public const string FIELD_DATA_TYPE = 'dataType';

    /**
     * Creates signal DTO with source, type, name and data.
     *
     * The name is checked by value and not left to {@see SignalName}: the core is
     * typed by the interface, so a project is free to bring its own implementation,
     * and the guarantee every reader of signalName relies on has to hold on the
     * envelope rather than on one class.
     *
     * @param SignalSourceInterface $signalSource Signal source (agent, worker, etc.)
     * @param SignalTypeInterface $signalType Signal type (frame, handshake, action, etc.)
     * @param SignalNameInterface $signalName Signal name
     * @param SignalDataInterface $data Signal payload data
     * @param array<string, int|string|array{leaderNodeId: string, term: int, sequence: int}> $meta Internal correlation metadata
     * @param ?LocalAgentSignalSend $localSend Correlation local to the worker or its master
     * @throws InvalidArgumentException When the name is empty or a supplied parking identity is invalid
     */
    public function __construct(
        public readonly SignalSourceInterface $signalSource,
        public readonly SignalTypeInterface $signalType,
        public readonly SignalNameInterface $signalName,
        public readonly SignalDataInterface $data,
        public readonly array $meta = [],
        public readonly ?LocalAgentSignalSend $localSend = null,
    ) {
        if ($signalName->getName() === '') {
            throw new InvalidArgumentException('Signal name must not be empty');
        }
        if (array_key_exists(self::COMMAND_ATTEMPT_ID, $meta)
            && (!is_string($meta[self::COMMAND_ATTEMPT_ID]) || $meta[self::COMMAND_ATTEMPT_ID] === '')) {
            throw new InvalidArgumentException('A command attempt must have a nonempty parking identity');
        }
    }

    /**
     * @internal
     * @param LocalAgentSignalSend $send Exact master-local outcome owner
     * @return static Same envelope and application data with the proposed return path
     */
    public function withLocalSend(LocalAgentSignalSend $send): static
    {
        return clone($this, ['localSend' => $send]);
    }

    /** @return ?string Exact cutoff key while this signal represents a parked request */
    public function parkingKey(): ?string
    {
        if ($this->data instanceof CommandRequestDTO || $this->data instanceof HttpRequestDTO) {
            return CommandSignalCancellation::key($this->data->correlationId, $this->meta[self::COMMAND_ATTEMPT_ID] ?? null);
        }
        return null;
    }

    /** @return bool Whether a worker must number this outgoing signal before queueing it */
    public function isAgentSend(): bool
    {
        return $this->signalSource->getSource() === SignalSource::AGENT
            && $this->signalType->getType() === SignalTypeConstants::AGENT_SIGNAL;
    }

    /**
     * Converts DTO to array for transport.
     *
     * @return array<string, mixed> DTO data with signalSource, signalType, signalName, data, dataType keys
     */
    public function toArray(): array
    {
        // SignalDataInterface guarantees toArray(); store class name for deserialization
        $dataArray = $this->data->toArray();
        $dataType = get_class($this->data);

        // Serialize signalSource - always serialize to array
        $signalSourceArray = [
            'source' => $this->signalSource->getSource(),
            'type' => $this->signalSource->getType(),
            'index' => $this->signalSource->getIndex(),
        ];

        return [
            'signalSource' => $signalSourceArray,
            'signalType' => $this->signalType->getType(),
            'signalName' => $this->signalName->getName(),
            self::FIELD_DATA => $dataArray,
            self::FIELD_DATA_TYPE => $dataType,
            self::FIELD_META => $this->meta,
        ];
    }

    /**
     * Creates DTO from array.
     *
     * The three fields a signal is routed by are required and read through the
     * shared payload helpers, so a frame missing one is refused with the same
     * exception every other DTO refuses with. Each of them may also arrive as
     * the object it will become — a signal built in process and handed over
     * without a serialization round trip — and that form is taken as it is.
     *
     * The empty name is the one check the helpers cannot make: an empty string
     * is a value a payload is allowed to carry, and it is the constructor that
     * holds the line for every reader of a signal name.
     *
     * @param array<string, mixed> $data Source data (signalSource, signalType, signalName, data required)
     * @param ?SignalDataInterface $preparedData Payload already validated by a native reader
     * @return static DTO instance
     * @throws InvalidFormatException When a required field is missing, or a field holds another type
     * @throws InvalidArgumentException When the signal name is empty
     * @throws HilosException When the inner payload refuses to be restored
     */
    public static function fromArray(array $data, ?SignalDataInterface $preparedData = null): static
    {
        return new static(
            signalSource: self::readSignalSource($data),
            signalType: self::readSignalType($data),
            signalName: self::readSignalName($data),
            data: $preparedData ?? self::deserializeSignalData(
                self::optionalArray($data, self::FIELD_DATA) ?? [],
                self::optionalString($data, self::FIELD_DATA_TYPE),
            ),
            meta: self::optionalArray($data, self::FIELD_META) ?? [],
        );
    }

    /**
     * @param array<string, mixed> $meta Internal routed signal metadata
     * @return array<string, mixed> Group fields carried by the worker broadcast envelope
     */
    public static function groupMeta(array $meta): array
    {
        return array_intersect_key($meta, [
            self::GROUP_OPERATION_ID => true,
            self::GROUP_MEMBERSHIP_GENERATION => true,
            self::RESOLVED_GROUP => true,
        ]);
    }

    /**
     * Reads the source a signal came from, in either the object or the wire form.
     *
     * @param array<string, mixed> $data Source data
     * @return SignalSourceInterface Signal source
     * @throws InvalidFormatException When the field is missing, or its parts hold another type
     */
    private static function readSignalSource(array $data): SignalSourceInterface
    {
        $signalSource = $data['signalSource'] ?? null;
        if ($signalSource instanceof SignalSourceInterface) {
            return $signalSource;
        }

        $parts = self::requireArray($data, 'signalSource');

        return new SignalSource(
            source: self::requireString($parts, 'source'),
            type: self::optionalString($parts, 'type'),
            index: self::optionalString($parts, 'index'),
        );
    }

    /**
     * Reads the signal type, in either the object or the wire form.
     *
     * @param array<string, mixed> $data Source data
     * @return SignalTypeInterface Signal type
     * @throws InvalidFormatException When the field is missing or holds another type
     */
    private static function readSignalType(array $data): SignalTypeInterface
    {
        $signalType = $data['signalType'] ?? null;

        return $signalType instanceof SignalTypeInterface
            ? $signalType
            : new SignalType(self::requireString($data, 'signalType'));
    }

    /**
     * Reads the signal name, in either the object or the wire form.
     *
     * @param array<string, mixed> $data Source data
     * @return SignalNameInterface Signal name
     * @throws InvalidFormatException When the field is missing or holds another type
     * @throws InvalidArgumentException When the name is empty
     */
    private static function readSignalName(array $data): SignalNameInterface
    {
        $signalName = $data['signalName'] ?? null;

        return $signalName instanceof SignalNameInterface
            ? $signalName
            : new SignalName(self::requireString($data, 'signalName'));
    }

    /**
     * Deserializes signal data from array.
     *
     * @param array<string, mixed> $dataArray Signal data array
     * @param ?class-string $dataType Signal data class name for deserialization
     * @return SignalDataInterface Deserialized signal data
     */
    private static function deserializeSignalData(array $dataArray, ?string $dataType): SignalDataInterface
    {
        // If dataType is provided, try to deserialize using that class
        if (is_string($dataType) && $dataType !== '') {
            // Aggressively try to load the class - it should be available via autoload
            // Try multiple times with different approaches
            $classLoaded = false;

            // Try to load the class
            if (!class_exists($dataType, false)) {
                spl_autoload_call($dataType);
            }

            if (class_exists($dataType, true)) {
                // Check if class implements SignalDataInterface
                if (is_a($dataType, SignalDataInterface::class, true)) {
                    try {
                        $result = $dataType::fromArray($dataArray);
                        Logger::debug("Deserialized signal data as {$dataType}");
                        return $result;
                    } catch (Throwable $e) {
                        // If deserialization fails, try framework fallback
                        Logger::error("Failed to deserialize signal data as {$dataType}: {$e->getMessage()}");

                        // Try framework class fallback
                        $fallbackResult = self::tryFrameworkClassFallback($dataType, $dataArray);
                        if ($fallbackResult !== null) {
                            return $fallbackResult;
                        }
                    }
                } else {
                    Logger::error("Signal data type {$dataType} does not implement SignalDataInterface");
                }
            } else {
                // Class not found - try framework fallback
                Logger::debug("Class {$dataType} not found, attempting framework fallback");

                // Try framework class fallback
                $fallbackResult = self::tryFrameworkClassFallback($dataType, $dataArray);
                if ($fallbackResult !== null) {
                    return $fallbackResult;
                }
            }
        }

        // Final fallback: create SignalData with provided data array
        Logger::debug("Using SignalData fallback");
        return SignalData::fromArray($dataArray);
    }

    /**
     * Try to deserialize using framework class fallback
     *
     * Attempts to find and use framework equivalent of custom class.
     *
     * @param class-string $originalClass Original class name (may be custom class outside framework)
     * @param array<string, mixed> $dataArray Data array for deserialization
     * @return ?SignalDataInterface Deserialized signal data or null if fallback failed
     */
    private static function tryFrameworkClassFallback(string $originalClass, array $dataArray): ?SignalDataInterface
    {
        $frameworkClass = self::getFrameworkClassFallback($originalClass);
        if ($frameworkClass === null) {
            return null;
        }

        // Check if framework class exists (with autoload enabled)
        if (!class_exists($frameworkClass, true)) {
            Logger::debug("Framework fallback class {$frameworkClass} not found");
            return null;
        }

        try {
            Logger::debug("Using framework fallback: {$frameworkClass} (original: {$originalClass})");
            $result = $frameworkClass::fromArray($dataArray);

            // Try to normalize back to original class if it's now available
            if (!class_exists($originalClass, false)) {
                spl_autoload_call($originalClass);
            }

            if (class_exists($originalClass, true) && is_a($originalClass, SignalDataInterface::class, true)) {
                try {
                    $normalizedResult = $originalClass::fromArray($dataArray);
                    Logger::debug("Normalized to original class: {$originalClass}");
                    return $normalizedResult;
                } catch (Throwable $e) {
                    Logger::debug("Normalization failed, using framework class: {$e->getMessage()}");
                }
            }

            return $result;
        } catch (Throwable $e) {
            Logger::error("Framework class fallback failed for {$frameworkClass}: {$e->getMessage()}");
            return null;
        }
    }

    /**
     * Get framework class fallback for custom class
     *
     * Intelligently maps custom classes (outside Hilos namespace) to their framework equivalents
     * by analyzing namespace structure.
     *
     * Examples:
     * - Custom\Chat\DTO\WebSocketHandshakeSignalDTO -> Hilos\DTO\WebSocket\WebSocketHandshakeSignalDTO
     * - Custom\SomeApp\DTO\Agent\AgentSignalDTO -> Hilos\DTO\Agent\AgentSignalDTO
     * - Custom\SomeApp\DTO\SomeDTO -> Hilos\DTO\SomeDTO
     *
     * @param class-string $customClass Custom class name (outside Hilos namespace)
     * @return ?class-string Framework class name or null if no mapping exists
     */
    private static function getFrameworkClassFallback(string $customClass): ?string
    {
        // Check if it's a custom class (not in Hilos namespace)
        if (str_starts_with($customClass, 'Hilos\\')) {
            return null;
        }

        // Parse namespace structure: Custom\Chat\DTO\WebSocketHandshakeSignalDTO
        $parts = explode('\\', $customClass);
        $className = end($parts); // Last part is class name

        // Build candidate list based on namespace structure
        $candidates = [];

        // If namespace has more than 4 parts (Custom\App\DTO\SubNamespace\ClassName),
        // try to preserve middle parts in framework namespace
        // Example: Custom\SomeApp\DTO\Agent\SomeDTO -> Hilos\DTO\Agent\SomeDTO
        if (count($parts) > 4) {
            // Extract middle parts between Custom\App\DTO and ClassName
            // Custom\SomeApp\DTO\Agent\SomeDTO -> [Agent]
            $middleParts = array_slice($parts, 3, -1);
            if (!empty($middleParts)) {
                $middlePath = implode('\\', $middleParts);
                $candidates[] = "Hilos\\DTO\\{$middlePath}\\{$className}";
            }
        }

        // Always try WebSocket namespace first (common case)
        $candidates[] = "Hilos\\DTO\\WebSocket\\{$className}";

        // Try generic DTO namespace as fallback
        $candidates[] = "Hilos\\DTO\\{$className}";

        // Try each candidate and return first that exists
        return array_find($candidates, fn($candidate) => class_exists($candidate, true));

        // No framework class found
    }
}
