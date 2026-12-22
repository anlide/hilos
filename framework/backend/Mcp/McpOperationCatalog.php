<?php

declare(strict_types=1);

namespace Hilos\Mcp;

use ArrayIterator;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Mcp\Exception\McpDeclarationException;
use IteratorAggregate;

/**
 * Ordered catalog of validated Hilos and project operation definitions.
 *
 * @implements IteratorAggregate<int, McpOperationDefinition>
 */
final readonly class McpOperationCatalog implements IteratorAggregate
{
    // Keep PHP from converting numeric-string names to integer array keys.
    private const string NAME_KEY_PREFIX = ':';

    /** @var array<string, McpOperationDefinition> Operations indexed in declaration order */
    private array $operations;

    /** @param list<McpOperationDefinition> $definitions Validated definitions with unique names */
    private function __construct(array $definitions)
    {
        $operations = [];
        foreach ($definitions as $definition) {
            $operations[self::NAME_KEY_PREFIX . $definition->name] = $definition;
        }
        $this->operations = $operations;
    }

    /**
     * @param array<mixed> $framework Raw Hilos declarations
     * @param array<mixed> $project Raw project declarations
     * @param array<array-key, mixed> $agents Raw AGENTS registry of the project
     * @return self Complete catalog in Hilos-then-project declaration order
     * @throws McpDeclarationException When declarations are malformed, names repeat, or an executor cannot be addressed by type
     */
    public static function fromDeclarations(array $framework, array $project, array $agents): self
    {
        $definitions = [];
        $firstPositions = [];
        $errors = [];
        foreach ([[$framework, McpSource::HILOS], [$project, McpSource::PROJECT]] as [$declarations, $source]) {
            if (!array_is_list($declarations)) {
                $errors[] = "{$source->value} must be a list.";
                continue;
            }

            foreach ($declarations as $position => $entry) {
                $location = "{$source->value}[{$position}]";
                try {
                    $definition = McpOperationDefinition::fromDeclaration($entry, $source);
                } catch (McpDeclarationException $exception) {
                    $definition = null;
                    $name = is_array($entry) ? ($entry[McpOperationKey::NAME] ?? null) : null;
                    $entryLocation = is_string($name)
                        ? $location . ' (' . json_encode($name, JSON_INVALID_UTF8_SUBSTITUTE) . ')'
                        : $location;
                    foreach ($exception->errors as $error) {
                        $errors[] = "{$entryLocation}: {$error}";
                    }
                    if (!McpOperationDefinition::isValidName($name)) {
                        continue;
                    }
                }

                if ($definition !== null) {
                    $name = $definition->name;
                    $agentError = self::executorRegistrationError($definition->agentType, $agents);
                    if ($agentError !== null) {
                        $agentType = json_encode($definition->agentType, JSON_INVALID_UTF8_SUBSTITUTE);
                        $errors[] = "{$location} (\"{$name}\"): " . McpOperationKey::AGENT_TYPE . " {$agentType} {$agentError}";
                    }
                    $definitions[] = $definition;
                }

                $key = self::NAME_KEY_PREFIX . $name;
                if (isset($firstPositions[$key])) {
                    $errors[] = "{$location}: name \"{$name}\" duplicates {$firstPositions[$key]}.";
                    continue;
                }
                $firstPositions[$key] = $location;
            }
        }

        if ($errors !== []) {
            throw new McpDeclarationException($errors);
        }
        return new self($definitions);
    }

    /**
     * @param string $name Exact, case-sensitive operation name
     * @return McpOperationDefinition|null Matching definition, or null when absent
     */
    public function find(string $name): ?McpOperationDefinition
    {
        return $this->operations[self::NAME_KEY_PREFIX . $name] ?? null;
    }

    /** @return ArrayIterator<int, McpOperationDefinition> Operations in declaration order */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator(array_values($this->operations));
    }

    /**
     * @param string $agentType Executor type from a parsed operation declaration
     * @param array<array-key, mixed> $agents Raw AGENTS registry of the project
     * @return string|null Reason the type cannot address an executor, or null when it can
     */
    private static function executorRegistrationError(string $agentType, array $agents): ?string
    {
        if (!array_key_exists($agentType, $agents)) {
            return 'is not registered in AGENTS.';
        }

        $entry = $agents[$agentType];
        if (AgentRegistry::workerClass($entry) === null) {
            return 'must reference an AGENTS entry with a worker class.';
        }
        if (AgentRegistry::daemonClass($entry) === null) {
            return 'must reference an AGENTS entry with a daemon class.';
        }
        if (AgentRegistry::requiresIndex($entry)) {
            return 'requires an index to select an agent instance.';
        }
        if (AgentRegistry::scope($entry) !== AgentScope::CLUSTER) {
            return 'requires a node to select an agent instance.';
        }

        return match (AgentRegistry::placement($entry)) {
            AgentPlacement::LEADER, AgentPlacement::POLICY => null,
        };
    }
}
