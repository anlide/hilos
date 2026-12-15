<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Database\Settings\SettingsCatalog;
use Demo\Chat\Hilos;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Hilos\Backup\Anonymization\AnonymizationCoverageValidator;
use Hilos\Backup\Anonymization\CatalogRestoreAnonymizer;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\EnvConstants;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\Migration;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\LLM\Routing\LlmApiKeySource;
use Hilos\LLM\Routing\LlmProvider;
use Hilos\Moderation\ModerationLlmConstants;
use Hilos\Tests\Fixtures\FixtureCleanup;

/** Upgrades a separate pre-provider-key installation for each case. */
final class LlmModerationUpgradeIntegrationTest extends IntegrationTestCase
{
    private ?ChatDatabasePair $pair = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pair = new ChatDatabasePair();
        $this->pair->open();
        $this->pair->migrateProject(targetIndex: 185);
    }

    protected function tearDown(): void
    {
        FixtureCleanup::run(
            fn () => $this->pair?->close(),
            fn () => $this->pair?->close(),
            fn () => parent::tearDown(),
        );
    }

    /** The historical text overrides and the environment-only image role share the compatible service. */
    public function testUpgradePreservesTextSettingsAndResolvesBothRolesWithTheEnvironmentKey(): void
    {
        self::assertSame(185, Migration::getCurrentIndex());
        self::assertSame([], Database::sql(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'hilos_llm_provider_key'",
        )->rows());
        Database::sql(
            "INSERT INTO hilos_setting (`key`, `type`, `value`) VALUES "
            . "('moderation.text.provider', 'string', 'external'), ('moderation.text.model', 'string', 'legacy-text')",
        );

        $this->pair->upgradeProject();

        self::assertSame(1, Database::sql('SELECT `index` FROM migration WHERE `index` = 186 AND failed = 0')->countRows());
        self::assertSame([], Database::sql('SELECT provider FROM hilos_llm_provider_key')->rows());
        self::assertSame([
            ['key' => 'moderation.text.model', 'value' => 'legacy-text'],
            ['key' => 'moderation.text.provider', 'value' => 'external'],
        ], Database::sql(
            "SELECT `key`, `value` FROM hilos_setting WHERE `key` LIKE 'moderation.text.%' OR `key` LIKE 'moderation.image.%' ORDER BY `key`",
        )->rows());

        $url = 'https://compatible.example.invalid/v1';
        $apiKey = bin2hex(random_bytes(16));
        $environment = [
            EnvConstants::HILOS_MODERATION_TEXT_PROVIDER->name => LlmProvider::LOCAL->value,
            EnvConstants::HILOS_MODERATION_TEXT_MODEL->name => 'env-text',
            EnvConstants::HILOS_MODERATION_IMAGE_PROVIDER->name => LlmProvider::EXTERNAL->value,
            EnvConstants::HILOS_MODERATION_IMAGE_MODEL->name => 'env-image',
            EnvConstants::LLM_EXTERNAL_URL->name => $url,
            EnvConstants::LLM_EXTERNAL_API_KEY->name => $apiKey,
        ];
        $previousSettings = Hilos::$setting;
        $previousEnv = [];
        try {
            foreach ($environment as $name => $value) {
                $previousEnv[$name] = getenv($name);
                putenv("{$name}={$value}");
            }
            Hilos::$setting = new SettingsAccessor(SettingsCatalog::class);
            $models = [ModerationLlmConstants::PROFILE_TEXT => 'legacy-text', ModerationLlmConstants::PROFILE_IMAGE => 'env-image'];
            foreach ($models as $role => $model) {
                $profile = Hilos::$llm->resolve($role);
                self::assertTrue($profile->model === $model, "{$role} model");
                self::assertSame(LlmProvider::EXTERNAL, $profile->provider, $role);
                self::assertTrue($profile->url === $url, "{$role} URL");
                self::assertSame(LlmApiKeySource::ENV, $profile->apiKeySource, $role);
                self::assertTrue($profile->apiKey === $apiKey, $role);
            }
            self::assertSame([], Database::sql('SELECT provider FROM hilos_llm_provider_key')->rows());
        } finally {
            Hilos::$setting = $previousSettings;
            foreach ($previousEnv as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }

    /** The restore pass over the upgraded schema clears the stored key and keeps its provider row. */
    public function testAnonymizationNullsTheStoredKeyOnTheUpgradedDatabase(): void
    {
        $this->pair->upgradeProject();
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $database = Database::getConnectionConfig($index)->database;
        try {
            Database::sql("INSERT INTO hilos_llm_provider_key (provider, api_key) VALUES ('external', UUID())");
        } catch (DatabaseException $failure) {
            self::fail('Could not insert the synthetic provider key (' . $failure::class . ', code ' . $failure->getCode() . ').');
        }
        self::assertSame([['provider' => 'external']], Database::sql(
            'SELECT provider FROM hilos_llm_provider_key WHERE api_key IS NOT NULL',
        )->rows());

        AnonymizationCoverageValidator::validateLiveSchema(PiiRegistry::collect(), [$index => LiveSchemaReader::read($index)]);
        $anonymizer = CatalogRestoreAnonymizer::fromCatalog();
        $anonymizer->validateTargetSchema($index, $database);
        $anonymizer->anonymizeConnection($index, $database);

        self::assertSame([['provider' => 'external']], Database::sql(
            'SELECT provider FROM hilos_llm_provider_key WHERE api_key IS NULL',
        )->rows());
    }
}
