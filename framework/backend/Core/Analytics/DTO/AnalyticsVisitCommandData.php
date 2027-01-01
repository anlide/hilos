<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\Analytics\AnalyticsVisitExpectedAction;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;
use stdClass;

/** Test-only probe waiting for expected actions to be published together in one visit. */
final class AnalyticsVisitCommandData extends BaseDTO implements SignalDataInterface
{
    public const int MAX_SAFE_GENERATION = 9007199254740991;
    public const int MAX_ACTIONS = 16;

    private const int REQUIRED_FIELD_COUNT = 2;
    private const string INVALID_PROBE = 'Invalid analytics visit probe';

    /**
     * @param int $afterGeneration Published generation that the session version must strictly supersede, or zero
     * @param list<AnalyticsVisitExpectedAction> $actions One to sixteen distinct expected actions on one browser session
     * @throws InvalidFormatException When the generation bound or action list is invalid or contains duplicate triples
     */
    public function __construct(
        public readonly int $afterGeneration,
        public readonly array $actions,
    ) {
        if ($afterGeneration < 0
            || $afterGeneration > self::MAX_SAFE_GENERATION
            || $actions === []
            || count($actions) > self::MAX_ACTIONS
            || !array_is_list($actions)
        ) {
            throw new InvalidFormatException(self::INVALID_PROBE);
        }

        $seen = [];
        foreach ($actions as $action) {
            if (!($action instanceof AnalyticsVisitExpectedAction)) {
                throw new InvalidFormatException(self::INVALID_PROBE);
            }
            $triple = $action->entryKey . ':' . $action->occurrence . ':' . $action->actionName;
            if (isset($seen[$triple])) {
                throw new InvalidFormatException(self::INVALID_PROBE);
            }
            $seen[$triple] = true;
        }
    }

    /**
     * @param array<string, mixed> $data Command payload
     * @return static Probe with validated generation bound and distinct expected actions
     * @throws InvalidFormatException When the payload has unexpected fields or invalid types or values
     */
    public static function fromArray(array $data): static
    {
        if (count($data) !== self::REQUIRED_FIELD_COUNT) {
            throw new InvalidFormatException(self::INVALID_PROBE);
        }

        try {
            $afterGeneration = self::requireInt($data, AnalyticsCommandConstants::FIELD_AFTER_GENERATION);
            $rawActions = self::requireArray($data, AnalyticsCommandConstants::FIELD_ACTIONS);
        } catch (InvalidFormatException) {
            throw new InvalidFormatException(self::INVALID_PROBE);
        }

        if ($rawActions === [] || count($rawActions) > self::MAX_ACTIONS || !array_is_list($rawActions)) {
            throw new InvalidFormatException(self::INVALID_PROBE);
        }

        $actions = [];
        foreach ($rawActions as $item) {
            if (!is_array($item)) {
                throw new InvalidFormatException(self::INVALID_PROBE);
            }
            $actions[] = AnalyticsVisitExpectedAction::fromArray($item);
        }

        return new static($afterGeneration, $actions);
    }

    /**
     * @param string $json CLI probe encoded as JSON
     * @return static Probe restored from the JSON object
     * @throws InvalidFormatException When the JSON object, nested list or action items are invalid
     */
    public static function fromJson(string $json): static
    {
        // Keep the root object, actions list and action objects distinct from numeric-keyed objects or lists.
        $decoded = json_decode($json);
        if (!($decoded instanceof stdClass)) {
            throw new InvalidFormatException(self::INVALID_PROBE);
        }

        $fields = get_object_vars($decoded);
        if (count($fields) !== self::REQUIRED_FIELD_COUNT || !array_key_exists(AnalyticsCommandConstants::FIELD_ACTIONS, $fields)) {
            throw new InvalidFormatException(self::INVALID_PROBE);
        }

        $rawActions = $fields[AnalyticsCommandConstants::FIELD_ACTIONS];
        if (!is_array($rawActions) || $rawActions === [] || count($rawActions) > self::MAX_ACTIONS) {
            throw new InvalidFormatException(self::INVALID_PROBE);
        }

        $actions = [];
        foreach ($rawActions as $entry) {
            if (!($entry instanceof stdClass)) {
                throw new InvalidFormatException(self::INVALID_PROBE);
            }
            $actions[] = get_object_vars($entry);
        }
        $fields[AnalyticsCommandConstants::FIELD_ACTIONS] = $actions;

        return static::fromArray($fields);
    }

    /** @return array<string, mixed> Exact command payload */
    public function toArray(): array
    {
        return [
            AnalyticsCommandConstants::FIELD_AFTER_GENERATION => $this->afterGeneration,
            AnalyticsCommandConstants::FIELD_ACTIONS => array_map(
                static fn (AnalyticsVisitExpectedAction $action): array => $action->toArray(),
                $this->actions,
            ),
        ];
    }
}
