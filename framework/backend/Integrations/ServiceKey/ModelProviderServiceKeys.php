<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\LlmProviderKey;
use Hilos\Database\Settings\Exception\SettingAccessorUnavailableException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\LLM\Exception\LLMConfigurationException;
use Hilos\LLM\Routing\LlmProvider;
use Hilos\Moderation\ModerationSettingsCatalog;
use Hilos\Utils\Logger;
use SensitiveParameter;
use Throwable;

/** Lists model provider keys and writes their overrides under the index agent's claim. */
final class ModelProviderServiceKeys implements ServiceKeyWritableOwnerInterface
{
    public const array READS_DB = [HilosDbContext::llmProviderKeys];

    private const string STALE_RESET = 'This key has changed. Check the reset details again.';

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
        $providers = $this->providersByKeyCode($code);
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
     * @throws TableActionException When the reset details cannot be read
     */
    public function resetInfo(string $code): ServiceKeyResetInfo
    {
        try {
            return $this->readResetInfo($code, $this->providerForReset($code));
        } catch (TableActionException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            Logger::error('Model provider API key reset details could not be read.', ['exception' => $failure::class]);
            throw new TableActionException('The reset details could not be read.');
        }
    }

    /**
     * @param string $code Stable model provider key code
     * @param ServiceKeySource $expectedAfterSource Default source shown at confirmation
     * @param bool $warningShown Whether confirmation showed a consequence of the reset
     * @param SignalSourceInterface $source Owning agent's signal source
     * @throws TableActionException When the confirmation has gone stale or the reset fails
     */
    public function reset(string $code, ServiceKeySource $expectedAfterSource, bool $warningShown, SignalSourceInterface $source): void
    {
        $provider = $this->providerForReset($code);
        try {
            Database::transaction(LlmProviderKey::getDatabaseName(), function () use ($code, $provider, $expectedAfterSource, $warningShown): void {
                $info = $this->readResetInfo($code, $provider);
                if ($info->source !== ServiceKeySource::HERE || $info->afterSource !== $expectedAfterSource
                    || ($info->warning !== null) !== $warningShown) {
                    throw new TableActionException(self::STALE_RESET);
                }

                $item = Hilos::$db->llmProviderKeys[$provider->value] ?? null;
                if ($item === null) {
                    throw new TableActionException(self::STALE_RESET);
                }
                $item->actions->clearApiKeyOverride();
            });
        } catch (ItemNotFoundForUpdateException) {
            throw new TableActionException(self::STALE_RESET);
        } catch (TableActionException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            Logger::error('Model provider API key reset failed.', ['exception' => $failure::class]);
            throw new TableActionException('The service key could not be reset.');
        }
    }

    /**
     * @param string $code Stable model provider key code
     * @return LlmProvider The remote provider that owns the key
     * @throws TableActionException When model key storage or the provider is unavailable
     */
    private function providerForReset(string $code): LlmProvider
    {
        if (!$this->writable || !Hilos::hasFeature(HilosFeature::MODERATION) || Hilos::$db === null) {
            throw new TableActionException('This service key cannot be reset here.');
        }

        return $this->providersByKeyCode()[$code] ?? throw new TableActionException('This service key is unknown.');
    }

    /**
     * @param string $code Declared model provider key code
     * @param LlmProvider $provider Owner of that key
     * @return ServiceKeyResetInfo Current source and consequences of removing the override
     * @throws TableActionException When the environment or declaration is unavailable
     * @throws DatabaseException When a persisted moderation setting cannot be read
     * @throws EnvException When the environment key cannot be read
     * @throws LLMConfigurationException When storage or a configured provider cannot be read
     * @throws SettingException When the moderation provider settings cannot be read
     * @throws InvalidFormatException When the declaration reports an invalid default source
     */
    private function readResetInfo(string $code, LlmProvider $provider): ServiceKeyResetInfo
    {
        $row = (new CatalogServiceKeys([$code]))->rows()[0] ?? null;
        if ($row === null || Hilos::$env === null) {
            throw new TableActionException('The reset details could not be read.');
        }

        if ($provider->readStoredApiKey() === null) {
            return $row->source === ServiceKeySource::ENV
                ? ServiceKeyResetInfo::withoutOverride(ServiceKeySource::ENV, 'This key comes from the environment. No local override is stored.')
                : ServiceKeyResetInfo::withoutOverride(ServiceKeySource::NONE, 'This key has no configured value.');
        }

        $warning = null;
        if ($row->source === ServiceKeySource::NONE) {
            $settings = Hilos::$setting
                ?? throw new SettingAccessorUnavailableException('Settings accessor is not initialized');
            $text = LlmProvider::fromValue($settings[ModerationSettingsCatalog::TEXT_PROVIDER]->string());
            $image = LlmProvider::fromValue($settings[ModerationSettingsCatalog::IMAGE_PROVIDER]->string());
            if ($text === $provider || $image === $provider) {
                $warning = 'Moderation checks configured to use ' . $row->service . ' will become unavailable.';
            }
        }

        return ServiceKeyResetInfo::withOverride($row->source, $warning);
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

        $provider = $this->providersByKeyCode()[$code] ?? throw new TableActionException('This service key is unknown.');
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
    }

    /**
     * @param ?string $code Filter by exact catalog code, or null for all providers with API keys
     * @return array<string, LlmProvider> Remote providers by catalog code, in enum order
     */
    private function providersByKeyCode(?string $code = null): array
    {
        $providers = [];
        foreach (LlmProvider::cases() as $provider) {
            $env = $provider->apiKeyEnv();
            if ($env !== null && ($code === null || $env->name === $code)) {
                $providers[$env->name] = $provider;
            }
        }

        return $providers;
    }
}
