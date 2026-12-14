<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\LlmProviderKey;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\LLM\Exception\LLMConfigurationException;
use Hilos\LLM\Routing\LlmProvider;
use Hilos\Utils\Logger;
use SensitiveParameter;
use Throwable;

/** Lists model provider keys and writes their overrides under the index agent's claim. */
final class ModelProviderServiceKeys implements ServiceKeyWritableOwnerInterface
{
    public const array READS_DB = [HilosDbContext::llmProviderKeys];

    /**
     * @param bool $writable Whether the catalog offers writes for model provider keys
     */
    public function __construct(private readonly bool $writable = false)
    {
    }

    /**
     * @param SourceChange $change Committed provider key change
     * @return ?string Catalog code of the existing row affected by the write
     */
    public static function codeForChange(SourceChange $change): ?string
    {
        if ($change->kind !== SourceChange::KIND_DB || $change->sourceKey !== HilosDbContext::llmProviderKeys
            || !in_array($change->mutationType, [TableMutationType::Create, TableMutationType::Update], true)
        ) {
            return null;
        }

        return LlmProvider::tryFrom($change->sourceId)?->apiKeyEnv()?->name;
    }

    /**
     * @param ?string $code Read only this service key, or null for all model provider keys
     * @return list<ServiceKeyRow> The declared model provider rows with their effective sources
     * @throws DatabaseException When a remote provider's stored key cannot be read
     * @throws EnvException When a provider's environment configuration is invalid
     */
    public function rows(?string $code = null): array
    {
        $providers = [];
        foreach (LlmProvider::cases() as $provider) {
            $env = $provider->apiKeyEnv();
            if ($env !== null && ($code === null || $env->name === $code)) {
                $providers[$env->name] = $provider;
            }
        }
        if ($providers === []) {
            return [];
        }

        $rows = [];
        $settable = $this->writable && Hilos::hasFeature(HilosFeature::MODERATION);
        foreach ((new CatalogServiceKeys(array_keys($providers)))->rows() as $row) {
            try {
                $stored = $providers[$row->code]->readStoredApiKey() !== null;
            } catch (LLMConfigurationException $failure) {
                throw new DatabaseException($failure->getMessage());
            }

            $rows[] = new ServiceKeyRow(
                $row->code,
                $row->label,
                $row->service,
                $row->section,
                $stored ? ServiceKeySource::HERE : $row->source,
                $row->envKey,
                $settable,
            );
        }

        return $rows;
    }

    /**
     * @param string $code Stable model provider key code
     * @param string $value New API key, trimmed by the catalog
     * @param SignalSourceInterface $source Owning agent's signal source
     * @throws TableActionException When the provider refuses the value or the write fails
     */
    public function set(string $code, #[SensitiveParameter] string $value, SignalSourceInterface $source): void
    {
        $this->write($code, $value);
    }

    /**
     * @param string $code Stable model provider key code
     * @throws TableActionException When the provider does not offer a write or the override cannot be cleared
     */
    public function clear(string $code): void
    {
        $this->write($code, null);
    }

    /**
     * @param string $code Stable model provider key code
     * @return ServiceKeyResetInfo Reset guidance
     * @throws TableActionException Model provider reset is unavailable
     */
    public function resetInfo(string $code): ServiceKeyResetInfo
    {
        throw new TableActionException('The reset details could not be read.');
    }

    /**
     * @param string $code Stable model provider key code
     * @param ServiceKeySource $expectedAfterSource Default source shown at confirmation
     * @param bool $warningShown Whether confirmation showed a consequence of the reset
     * @param SignalSourceInterface $source Owning agent's signal source
     * @throws TableActionException Model provider reset is unavailable
     */
    public function reset(string $code, ServiceKeySource $expectedAfterSource, bool $warningShown, SignalSourceInterface $source): void
    {
        throw new TableActionException('The service key could not be reset.');
    }

    /**
     * @param string $code Stable model provider key code
     * @param ?string $value New key or null to clear the override
     * @throws TableActionException When the provider does not offer a write or storage refuses it
     */
    private function write(string $code, #[SensitiveParameter] ?string $value): void
    {
        if (!$this->writable || !Hilos::hasFeature(HilosFeature::MODERATION) || Hilos::$db === null) {
            throw new TableActionException('This service key cannot be set here.');
        }

        foreach (LlmProvider::cases() as $provider) {
            if ($provider->apiKeyEnv()?->name !== $code) {
                continue;
            }

            try {
                $keys = Hilos::$db->llmProviderKeys;
                $item = $keys[$provider->value] ?? null;
                if ($item !== null) {
                    Database::transaction(LlmProviderKey::getDatabaseName(), static fn () => $item->actions->writeApiKey($value));
                } elseif ($value !== null) {
                    $keys->actions->createApiKey($provider, $value);
                }
            } catch (Throwable $failure) {
                Logger::error('Model provider API key write failed.', ['exception' => $failure::class]);
                throw new TableActionException('The model provider API key could not be saved.');
            }

            return;
        }

        throw new TableActionException('This service key is unknown.');
    }
}
