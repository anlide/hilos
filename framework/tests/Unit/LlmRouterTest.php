<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\LLMConstants;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\View\Collection\LlmProviderKeys;
use Hilos\Database\View\Collection\Settings;
use Hilos\Database\View\Item\Setting;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\LLM\Exception\LLMConfigurationException;
use Hilos\LLM\External\Chat\AsyncClaudeMessagesChatProvider;
use Hilos\LLM\External\Chat\AsyncOpenAIChatProvider;
use Hilos\LLM\Local\Chat\AsyncOllamaChatProvider;
use Hilos\LLM\Routing\LlmApiKeySource;
use Hilos\LLM\Routing\LlmProfile;
use Hilos\LLM\Routing\LlmProfileCatalogConstants;
use Hilos\LLM\Routing\LlmProfileOverrideSource;
use Hilos\LLM\Routing\LlmProtocol;
use Hilos\LLM\Routing\LlmProvider;
use Hilos\LLM\Routing\LlmRouter;
use Hilos\Moderation\ModerationLlmConstants;
use Hilos\Moderation\ModerationSettingsCatalog;
use Hilos\Tests\Fixtures\LlmModerationTestHilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Unit tests for the LLM profile router (HIL-257), its built-in moderator profiles (HIL-1625) and the closed provider
 * list with each provider's own address and API key (HIL-332).
 */
final class LlmRouterTest extends TestCase
{
    private const string ROLE_TEXT_URL = 'http://role-text.test:11434';

    private const string GLOBAL_LOCAL_URL = 'http://global-local.test:11434';

    private const string EXTERNAL_URL = 'https://external.test/v1';

    private const string API_KEY = 'sk-test';

    private const string OPENAI_API_KEY = 'sk-openai';

    private const string CLAUDE_API_KEY = 'sk-claude';

    private const string STAND_BASE = 'https://emulator.test:18000/llm';

    private ?EnvAccessor $previousEnv = null;
    private ?SettingsAccessor $previousSetting = null;
    private ?DbContext $previousDb = null;
    /** @var class-string<Hilos> Facade bound before the test */
    private string $previousAppClass = Hilos::class;

    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousSetting = Hilos::$setting;
        $this->previousDb = Hilos::$db;
        $this->previousAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, Hilos::class);
        Hilos::$env = new EnvAccessor();
        // No database: a setting reads its saved value from the test accessor, or else its catalog default.
        Hilos::$db = null;
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        Hilos::$setting = $this->previousSetting;
        Hilos::$db = $this->previousDb;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);
        foreach ([
            'LLM_CHAT_PROVIDER', 'LLM_EXTERNAL_API_KEY', 'LLM_EXTERNAL_URL', 'LLM_LOCAL_URL',
            'LLM_OPENAI_API_KEY', 'LLM_CLAUDE_API_KEY', 'LLM_PROVIDER_ENDPOINT_URL',
            'HILOS_MODERATION_TEXT_PROVIDER', 'HILOS_MODERATION_TEXT_URL', 'HILOS_MODERATION_TEXT_MODEL',
            'HILOS_MODERATION_IMAGE_PROVIDER', 'HILOS_MODERATION_IMAGE_URL',
        ] as $key) {
            putenv($key);
        }
    }

    public function testResolvesLocalDefaultProfile(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_LOCAL);

        $profile = new LlmRouter()->resolve('default');

        self::assertSame('default', $profile->key);
        self::assertSame(LlmProvider::LOCAL, $profile->provider);
        self::assertSame(LLMConstants::DEFAULT_LOCAL_URL, $profile->url);
        self::assertSame(LLMConstants::DEFAULT_LOCAL_CHAT_MODEL, $profile->model);
        self::assertNull($profile->apiKey);
        self::assertSame(LLMConstants::DEFAULT_TIMEOUT_SEC, $profile->timeoutSec);
        self::assertNull($profile->placement);
    }

    public function testResolvesExternalProfileWithApiKey(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_EXTERNAL);
        putenv('LLM_EXTERNAL_API_KEY=sk-test');

        $profile = new LlmRouter()->resolve('default');

        self::assertSame(LlmProvider::EXTERNAL, $profile->provider);
        self::assertSame('sk-test', $profile->apiKey);
        self::assertSame(LlmApiKeySource::ENV, $profile->apiKeySource);
        self::assertSame(LLMConstants::DEFAULT_EXTERNAL_URL, $profile->url);
        self::assertSame(LLMConstants::DEFAULT_EXTERNAL_CHAT_MODEL, $profile->model);
    }

    public function testTheFinalProviderGetsTheOnlyCredentialReadAfterBothOverrideLayers(): void
    {
        putenv('HILOS_MODERATION_TEXT_PROVIDER=' . LlmProvider::EXTERNAL->value);
        putenv('LLM_EXTERNAL_API_KEY=');
        putenv('LLM_CLAUDE_API_KEY=');
        putenv('LLM_OPENAI_API_KEY=');
        $this->savedSettings([
            ModerationSettingsCatalog::TEXT_PROVIDER => LlmProvider::OPENAI->value,
            ModerationSettingsCatalog::TEXT_MODEL => ModerationLlmConstants::DEFAULT_TEXT_MODEL,
            ModerationSettingsCatalog::TEXT_TIMEOUT_SEC => LLMConstants::DEFAULT_TIMEOUT_SEC,
        ]);
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, LlmModerationTestHilos::class);
        $keys = $this->createMock(LlmProviderKeys::class);
        $keys->expects(self::once())->method('readApiKey')->with(LlmProvider::OPENAI)->willReturn(self::OPENAI_API_KEY);
        $db = $this->createMock(HilosDbContext::class);
        $db->method('__get')->with(HilosDbContext::llmProviderKeys)->willReturn($keys);
        Hilos::$db = $db;
        $router = new LlmRouter(overrides: new class implements LlmProfileOverrideSource {
            public function override(LlmProfile $profile): LlmProfile
            {
                $provider = LlmProvider::CLAUDE;
                return new LlmProfile($profile->key, $provider, $provider->remoteUrl(), $profile->model, null, $profile->timeoutSec);
            }
        });

        $profile = $router->resolve(ModerationLlmConstants::PROFILE_TEXT);
        self::assertSame(LlmProvider::OPENAI, $profile->provider);
        self::assertSame(self::OPENAI_API_KEY, $profile->apiKey);
        self::assertSame(LlmApiKeySource::DATABASE, $profile->apiKeySource);

        $this->expectException(LLMConfigurationException::class);
        $this->expectExceptionMessage('LLM_EXTERNAL_API_KEY is empty');
        $router->resolveBase(ModerationLlmConstants::PROFILE_TEXT);
    }

    public function testLocalResolutionDoesNotReadCredentialStorageWithModerationActive(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LlmProvider::LOCAL->value);
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, LlmModerationTestHilos::class);
        $db = $this->createMock(HilosDbContext::class);
        $db->expects(self::never())->method('__get');
        Hilos::$db = $db;

        $profile = new LlmRouter()->resolve('default');

        self::assertNull($profile->apiKey);
        self::assertNull($profile->apiKeySource);
    }

    public function testExternalWithoutApiKeyIsConfigurationError(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_EXTERNAL);
        putenv('LLM_EXTERNAL_API_KEY=');

        $this->expectException(LLMConfigurationException::class);

        new LlmRouter()->resolve('default');
    }

    public function testUnknownProfileIsConfigurationError(): void
    {
        $this->expectException(LLMConfigurationException::class);

        new LlmRouter()->resolve('does-not-exist');
    }

    public function testUnknownProviderIsConfigurationError(): void
    {
        putenv('LLM_CHAT_PROVIDER=frontier');

        $this->expectException(LLMConfigurationException::class);
        $this->expectExceptionMessage("Unknown LLM provider 'frontier'; expected one of: local, external, openai, claude");

        new LlmRouter()->resolve('default');
    }

    public function testChatClientForLocalBuildsOllamaProvider(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_LOCAL);

        self::assertInstanceOf(AsyncOllamaChatProvider::class, new LlmRouter()->chatClientFor('default'));
    }

    public function testChatClientForExternalBuildsOpenAiProvider(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_EXTERNAL);
        putenv('LLM_EXTERNAL_API_KEY=sk-test');

        self::assertInstanceOf(AsyncOpenAIChatProvider::class, new LlmRouter()->chatClientFor('default'));
    }

    public function testChatClientForOpenAiBuildsOpenAiProvider(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_OPENAI);
        putenv('LLM_OPENAI_API_KEY=' . self::OPENAI_API_KEY);

        self::assertInstanceOf(AsyncOpenAIChatProvider::class, new LlmRouter()->chatClientFor('default'));
    }

    public function testChatClientForClaudeBuildsClaudeMessagesProvider(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_CLAUDE);
        putenv('LLM_CLAUDE_API_KEY=' . self::CLAUDE_API_KEY);

        self::assertInstanceOf(AsyncClaudeMessagesChatProvider::class, new LlmRouter()->chatClientFor('default'));
    }

    public function testOpenAiWithoutItsOwnKeyIsRefusedByItsVariableAndDoesNotTakeTheExternalKey(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_OPENAI);
        putenv('LLM_EXTERNAL_API_KEY=' . self::API_KEY);
        putenv('LLM_OPENAI_API_KEY=');

        $this->expectException(LLMConfigurationException::class);
        $this->expectExceptionMessage("LLM profile 'default' selects provider 'openai', but LLM_OPENAI_API_KEY is empty");

        new LlmRouter()->resolve('default');
    }

    public function testChatClientForClaudeRequiresItsOwnApiKey(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_CLAUDE);
        putenv('LLM_EXTERNAL_API_KEY=' . self::API_KEY);
        putenv('LLM_CLAUDE_API_KEY');

        $this->expectException(LLMConfigurationException::class);
        $this->expectExceptionMessage("LLM profile 'default' selects provider 'claude', but LLM_CLAUDE_API_KEY is empty");

        new LlmRouter()->chatClientFor('default');
    }

    public function testTwoRolesOnTwoProvidersFromEnvEachGetTheirOwnAddressProtocolAndKey(): void
    {
        putenv('HILOS_MODERATION_TEXT_PROVIDER=' . LLMConstants::PROVIDER_OPENAI);
        putenv('HILOS_MODERATION_IMAGE_PROVIDER=' . LLMConstants::PROVIDER_CLAUDE);
        putenv('LLM_OPENAI_API_KEY=' . self::OPENAI_API_KEY);
        putenv('LLM_CLAUDE_API_KEY=' . self::CLAUDE_API_KEY);
        putenv('LLM_EXTERNAL_API_KEY=' . self::API_KEY);
        $this->savedSettings([]);
        $router = new LlmRouter();

        $this->assertOpenAiTextAndClaudeImage(
            $router->resolveBase(ModerationLlmConstants::PROFILE_TEXT),
            $router->resolveBase(ModerationLlmConstants::PROFILE_IMAGE),
        );
        $this->assertOpenAiTextAndClaudeImage(
            $router->resolve(ModerationLlmConstants::PROFILE_TEXT),
            $router->resolve(ModerationLlmConstants::PROFILE_IMAGE),
        );
    }

    public function testTwoRolesOnTwoProvidersFromSavedSettingsEachGetTheirOwnAddressProtocolAndKey(): void
    {
        putenv('LLM_OPENAI_API_KEY=' . self::OPENAI_API_KEY);
        putenv('LLM_CLAUDE_API_KEY=' . self::CLAUDE_API_KEY);
        putenv('LLM_EXTERNAL_API_KEY=' . self::API_KEY);
        $this->savedSettings([
            ModerationSettingsCatalog::TEXT_PROVIDER => LLMConstants::PROVIDER_OPENAI,
            ModerationSettingsCatalog::IMAGE_PROVIDER => LLMConstants::PROVIDER_CLAUDE,
        ]);
        $router = new LlmRouter();

        self::assertSame(LlmProvider::LOCAL, $router->resolveBase(ModerationLlmConstants::PROFILE_TEXT)->provider);
        $this->assertOpenAiTextAndClaudeImage(
            $router->resolve(ModerationLlmConstants::PROFILE_TEXT),
            $router->resolve(ModerationLlmConstants::PROFILE_IMAGE),
        );
    }

    public function testAnExternalRoleKeepsItsAddressKeyAndModelBesideAnOpenAiKeyAndAStandBase(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_EXTERNAL);
        putenv('HILOS_MODERATION_TEXT_PROVIDER=' . LLMConstants::PROVIDER_EXTERNAL);
        putenv('HILOS_MODERATION_TEXT_MODEL=text-external');
        putenv('LLM_EXTERNAL_URL=' . self::EXTERNAL_URL);
        putenv('LLM_EXTERNAL_API_KEY=' . self::API_KEY);
        putenv('LLM_OPENAI_API_KEY=' . self::OPENAI_API_KEY);
        putenv('LLM_PROVIDER_ENDPOINT_URL=' . self::STAND_BASE);
        $this->savedSettings([]);
        $router = new LlmRouter();

        $default = $router->resolve('default');
        $text = $router->resolve(ModerationLlmConstants::PROFILE_TEXT);

        self::assertSame(LlmProvider::EXTERNAL, $default->provider);
        self::assertSame(self::EXTERNAL_URL, $default->url);
        self::assertSame(self::API_KEY, $default->apiKey);
        self::assertSame(LLMConstants::DEFAULT_EXTERNAL_CHAT_MODEL, $default->model);
        self::assertSame(LlmProvider::EXTERNAL, $text->provider);
        self::assertSame(self::EXTERNAL_URL, $text->url);
        self::assertSame(self::API_KEY, $text->apiKey);
        self::assertSame('text-external', $text->model);
    }

    public function testOverrideSourceReplacesResolvedProfile(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_LOCAL);

        $override = new class implements LlmProfileOverrideSource {
            public function override(LlmProfile $profile): LlmProfile
            {
                return new LlmProfile(
                    $profile->key,
                    $profile->provider,
                    $profile->url,
                    'overridden-model',
                    $profile->apiKey,
                    $profile->timeoutSec,
                    $profile->placement,
                );
            }
        };

        $profile = new LlmRouter(overrides: $override)->resolve('default');

        self::assertSame('overridden-model', $profile->model);
    }

    public function testResolveBaseIgnoresOverrideWhileResolveApplies(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_LOCAL);

        $override = new class implements LlmProfileOverrideSource {
            public function override(LlmProfile $profile): LlmProfile
            {
                return new LlmProfile(
                    $profile->key,
                    $profile->provider,
                    $profile->url,
                    'overridden-model',
                    $profile->apiKey,
                    $profile->timeoutSec,
                    $profile->placement,
                );
            }
        };

        $router = new LlmRouter(overrides: $override);

        self::assertSame(LLMConstants::DEFAULT_LOCAL_CHAT_MODEL, $router->resolveBase('default')->model);
        self::assertSame('overridden-model', $router->resolve('default')->model);
    }

    public function testResolveReadsChangedOverrideOnNextCall(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_LOCAL);

        $override = new class implements LlmProfileOverrideSource {
            public string $model = 'first-model';

            public function override(LlmProfile $profile): LlmProfile
            {
                return new LlmProfile(
                    $profile->key,
                    $profile->provider,
                    $profile->url,
                    $this->model,
                    $profile->apiKey,
                    $profile->timeoutSec,
                    $profile->placement,
                );
            }
        };
        $router = new LlmRouter(overrides: $override);

        self::assertSame('first-model', $router->resolve('default')->model);
        $override->model = 'second-model';
        self::assertSame('second-model', $router->resolve('default')->model);
    }

    public function testModerationProfilesResolveFromTheirRoleEnvWithNoSavedSetting(): void
    {
        $this->savedSettings([]);

        $text = new LlmRouter()->resolve(ModerationLlmConstants::PROFILE_TEXT);
        $image = new LlmRouter()->resolve(ModerationLlmConstants::PROFILE_IMAGE);

        self::assertSame(ModerationLlmConstants::PROFILE_TEXT, $text->key);
        self::assertSame(LlmProvider::LOCAL, $text->provider);
        self::assertSame(LLMConstants::DEFAULT_LOCAL_URL, $text->url);
        self::assertSame(ModerationLlmConstants::DEFAULT_TEXT_MODEL, $text->model);
        self::assertNull($text->apiKey);
        self::assertSame(LLMConstants::DEFAULT_TIMEOUT_SEC, $text->timeoutSec);
        self::assertSame(ModerationLlmConstants::PROFILE_IMAGE, $image->key);
        self::assertSame(LlmProvider::LOCAL, $image->provider);
        self::assertSame(LLMConstants::DEFAULT_LOCAL_URL, $image->url);
        self::assertSame(ModerationLlmConstants::DEFAULT_IMAGE_MODEL, $image->model);
        self::assertSame(LLMConstants::DEFAULT_TIMEOUT_SEC, $image->timeoutSec);
    }

    public function testSavedRoleSettingsApplyInResolveWhileResolveBaseKeepsEnv(): void
    {
        $this->savedSettings([
            ModerationSettingsCatalog::TEXT_PROVIDER => LLMConstants::PROVIDER_LOCAL,
            ModerationSettingsCatalog::TEXT_MODEL => 'text-saved',
            ModerationSettingsCatalog::TEXT_URL => 'http://text-saved.test:11434',
            ModerationSettingsCatalog::TEXT_TIMEOUT_SEC => 7.5,
            ModerationSettingsCatalog::IMAGE_PROVIDER => LLMConstants::PROVIDER_LOCAL,
            ModerationSettingsCatalog::IMAGE_MODEL => 'image-saved',
            ModerationSettingsCatalog::IMAGE_URL => 'http://image-saved.test:11434',
            ModerationSettingsCatalog::IMAGE_TIMEOUT_SEC => 12.0,
        ]);
        $router = new LlmRouter();

        $text = $router->resolve(ModerationLlmConstants::PROFILE_TEXT);
        $image = $router->resolve(ModerationLlmConstants::PROFILE_IMAGE);

        self::assertSame(LlmProvider::LOCAL, $text->provider);
        self::assertSame('text-saved', $text->model);
        self::assertSame('http://text-saved.test:11434', $text->url);
        self::assertSame(7.5, $text->timeoutSec);
        self::assertSame(LlmProvider::LOCAL, $image->provider);
        self::assertSame('image-saved', $image->model);
        self::assertSame('http://image-saved.test:11434', $image->url);
        self::assertSame(12.0, $image->timeoutSec);
        self::assertSame(ModerationLlmConstants::DEFAULT_TEXT_MODEL, $router->resolveBase(ModerationLlmConstants::PROFILE_TEXT)->model);
    }

    /** @return iterable<string, array{string, EnvConstants, string}> Role profile, provider env and provider setting */
    public static function moderationProviders(): iterable
    {
        yield 'text' => [
            ModerationLlmConstants::PROFILE_TEXT,
            EnvConstants::HILOS_MODERATION_TEXT_PROVIDER,
            ModerationSettingsCatalog::TEXT_PROVIDER,
        ];
        yield 'image' => [
            ModerationLlmConstants::PROFILE_IMAGE,
            EnvConstants::HILOS_MODERATION_IMAGE_PROVIDER,
            ModerationSettingsCatalog::IMAGE_PROVIDER,
        ];
    }

    /**
     * @param string $profileKey Moderation role profile
     * @param EnvConstants $providerEnv Env variable that contains the typo
     * @param string $providerSetting Setting that corrects the provider
     */
    #[DataProvider('moderationProviders')]
    public function testASavedLocalProviderCorrectsTheRoleEnvTypoUntilReset(
        string $profileKey,
        EnvConstants $providerEnv,
        string $providerSetting,
    ): void {
        putenv($providerEnv->name . '=loacl');
        $row = $this->createMock(Setting::class);
        $row->method('__get')->with('value')->willReturn(LLMConstants::PROVIDER_LOCAL);
        $hasOverride = true;
        $settings = $this->createMock(Settings::class);
        $settings->method('offsetExists')->willReturnCallback(static function (string $key) use ($providerSetting, &$hasOverride): bool {
            return $hasOverride && $key === $providerSetting;
        });
        $settings->method('offsetGet')->with($providerSetting)->willReturn($row);
        $db = $this->createMock(HilosDbContext::class);
        $db->method('__get')->with(HilosDbContext::settings)->willReturn($settings);
        Hilos::$db = $db;
        Hilos::$setting = new SettingsAccessor();
        $router = new LlmRouter();
        $unknownProviderMessage = "Unknown LLM provider 'loacl'; expected one of: local, external, openai, claude";

        $profile = $router->resolve($profileKey);

        self::assertSame(LlmProvider::LOCAL, $profile->provider);
        self::assertNull($profile->apiKey);

        try {
            $router->resolveBase($profileKey);
            self::fail('The env-only profile should refuse an unknown provider');
        } catch (LLMConfigurationException $exception) {
            self::assertSame($unknownProviderMessage, $exception->getMessage());
        }

        $hasOverride = false;

        $this->expectException(LLMConfigurationException::class);
        $this->expectExceptionMessage($unknownProviderMessage);

        $router->resolve($profileKey);
    }

    public function testAnEmptyUrlFallsBackToTheRoleUrlThenToTheGlobalLocalUrl(): void
    {
        putenv('HILOS_MODERATION_TEXT_URL=' . self::ROLE_TEXT_URL);
        putenv('LLM_LOCAL_URL=' . self::GLOBAL_LOCAL_URL);
        $this->savedSettings([
            ModerationSettingsCatalog::TEXT_URL => '',
            ModerationSettingsCatalog::IMAGE_URL => '',
        ]);

        self::assertSame(self::ROLE_TEXT_URL, new LlmRouter()->resolve(ModerationLlmConstants::PROFILE_TEXT)->url);
        self::assertSame(self::GLOBAL_LOCAL_URL, new LlmRouter()->resolve(ModerationLlmConstants::PROFILE_IMAGE)->url);
    }

    public function testAnEmptyUrlFallsBackToTheRoleUrlAfterASwitchFromExternalToLocal(): void
    {
        putenv('HILOS_MODERATION_TEXT_PROVIDER=' . LLMConstants::PROVIDER_EXTERNAL);
        putenv('HILOS_MODERATION_IMAGE_PROVIDER=' . LLMConstants::PROVIDER_EXTERNAL);
        putenv('HILOS_MODERATION_TEXT_URL=' . self::ROLE_TEXT_URL);
        putenv('LLM_LOCAL_URL=' . self::GLOBAL_LOCAL_URL);
        putenv('LLM_EXTERNAL_API_KEY=' . self::API_KEY);
        $this->savedSettings([
            ModerationSettingsCatalog::TEXT_PROVIDER => LLMConstants::PROVIDER_LOCAL,
            ModerationSettingsCatalog::TEXT_URL => '',
            ModerationSettingsCatalog::IMAGE_PROVIDER => LLMConstants::PROVIDER_LOCAL,
            ModerationSettingsCatalog::IMAGE_URL => '',
        ]);
        $router = new LlmRouter();

        self::assertSame(LlmProvider::EXTERNAL, $router->resolveBase(ModerationLlmConstants::PROFILE_TEXT)->provider);
        $text = $router->resolve(ModerationLlmConstants::PROFILE_TEXT);
        $image = $router->resolve(ModerationLlmConstants::PROFILE_IMAGE);

        self::assertSame(LlmProvider::LOCAL, $text->provider);
        self::assertSame(self::ROLE_TEXT_URL, $text->url);
        self::assertNull($text->apiKey);
        self::assertSame(LlmProvider::LOCAL, $image->provider);
        self::assertSame(self::GLOBAL_LOCAL_URL, $image->url);
        self::assertNull($image->apiKey);
    }

    public function testASavedExternalProviderTakesTheEndpointAndTheKeyFromEnv(): void
    {
        putenv('LLM_EXTERNAL_URL=' . self::EXTERNAL_URL);
        putenv('LLM_EXTERNAL_API_KEY=' . self::API_KEY);
        $this->savedSettings([
            ModerationSettingsCatalog::IMAGE_PROVIDER => LLMConstants::PROVIDER_EXTERNAL,
            ModerationSettingsCatalog::IMAGE_MODEL => 'vision-external',
            ModerationSettingsCatalog::IMAGE_URL => 'http://ignored-for-external.test:11434',
        ]);

        $image = new LlmRouter()->resolve(ModerationLlmConstants::PROFILE_IMAGE);

        self::assertSame(LlmProvider::EXTERNAL, $image->provider);
        self::assertSame(self::EXTERNAL_URL, $image->url);
        self::assertSame(self::API_KEY, $image->apiKey);
        self::assertSame('vision-external', $image->model);
    }

    public function testASavedExternalProviderWithoutAnApiKeyIsAnErrorWithoutFallback(): void
    {
        putenv('LLM_EXTERNAL_API_KEY=');
        $this->savedSettings([ModerationSettingsCatalog::TEXT_PROVIDER => LLMConstants::PROVIDER_EXTERNAL]);

        $this->expectException(LLMConfigurationException::class);

        new LlmRouter()->resolve(ModerationLlmConstants::PROFILE_TEXT);
    }

    public function testASavedUnknownProviderIsAConfigurationError(): void
    {
        $this->savedSettings([ModerationSettingsCatalog::IMAGE_PROVIDER => 'frontier']);

        $this->expectException(LLMConfigurationException::class);
        $this->expectExceptionMessage("Unknown LLM provider 'frontier'; expected one of: local, external, openai, claude");

        new LlmRouter()->resolve(ModerationLlmConstants::PROFILE_IMAGE);
    }

    public function testTheNextResolveSeesASavedChange(): void
    {
        $settings = $this->savedSettings([ModerationSettingsCatalog::TEXT_MODEL => 'first-saved']);
        $router = new LlmRouter();

        self::assertSame('first-saved', $router->resolve(ModerationLlmConstants::PROFILE_TEXT)->model);
        $settings->saved[ModerationSettingsCatalog::TEXT_MODEL] = 'second-saved';
        self::assertSame('second-saved', $router->resolve(ModerationLlmConstants::PROFILE_TEXT)->model);
    }

    public function testBuiltInProfilesAreDeclaredUnderAProjectCatalogOfItsOwnKeys(): void
    {
        $this->savedSettings([]);
        $router = new LlmRouter(LlmRouterProjectTestCatalog::class);

        self::assertSame(
            [
                LlmProfileCatalogConstants::DEFAULT_PROFILE,
                ModerationLlmConstants::PROFILE_TEXT,
                ModerationLlmConstants::PROFILE_IMAGE,
                LlmRouterProjectTestCatalog::PROJECT_PROFILE,
            ],
            array_keys($router->catalog()),
        );
        self::assertSame(ModerationLlmConstants::DEFAULT_IMAGE_MODEL, $router->resolve(ModerationLlmConstants::PROFILE_IMAGE)->model);
        self::assertSame(
            ModerationLlmConstants::DEFAULT_TEXT_MODEL,
            $router->resolve(LlmRouterProjectTestCatalog::PROJECT_PROFILE)->model,
        );
    }

    public function testAProjectEntryUnderABuiltInKeyReplacesTheFrameworkEntry(): void
    {
        $router = new LlmRouter(LlmRouterProjectTestCatalog::class);

        self::assertSame(
            ModerationLlmConstants::DEFAULT_TEXT_MODEL,
            $router->resolveBase(LlmProfileCatalogConstants::DEFAULT_PROFILE)->model,
        );
    }

    public function testAProjectOverrideKeepsItsKeysAndTheFrameworkOverrideHasTheLastWordOnBuiltInKeys(): void
    {
        $this->savedSettings([
            ModerationSettingsCatalog::TEXT_MODEL => 'text-saved',
            ModerationSettingsCatalog::IMAGE_MODEL => 'image-saved',
        ]);
        $projectOverride = new class implements LlmProfileOverrideSource {
            public function override(LlmProfile $profile): LlmProfile
            {
                return new LlmProfile(
                    $profile->key,
                    $profile->provider,
                    $profile->url,
                    'project-model',
                    $profile->apiKey,
                    $profile->timeoutSec,
                    $profile->placement,
                );
            }
        };
        $router = new LlmRouter(LlmRouterProjectTestCatalog::class, $projectOverride);

        self::assertSame('project-model', $router->resolve(LlmRouterProjectTestCatalog::PROJECT_PROFILE)->model);
        self::assertSame('project-model', $router->resolve(LlmProfileCatalogConstants::DEFAULT_PROFILE)->model);
        self::assertSame('text-saved', $router->resolve(ModerationLlmConstants::PROFILE_TEXT)->model);
        self::assertSame('image-saved', $router->resolve(ModerationLlmConstants::PROFILE_IMAGE)->model);
    }

    public function testNoSettingHoldsTheExternalSecret(): void
    {
        putenv('LLM_EXTERNAL_API_KEY=sk-secret-only-in-env');
        $settings = $this->savedSettings([]);
        // The premise: env does carry the key the settings must not.
        self::assertSame('sk-secret-only-in-env', Hilos::$env[EnvConstants::LLM_EXTERNAL_API_KEY]->string());

        foreach (array_keys($settings->catalog()) as $key) {
            self::assertNotSame('sk-secret-only-in-env', $settings->effectiveValueFor($key), $key);
        }
    }

    /**
     * Asserts the text role on OpenAI and the image role on Claude, each with its own address, protocol and key.
     *
     * @param LlmProfile $text Resolved text moderation profile
     * @param LlmProfile $image Resolved image moderation profile
     */
    private function assertOpenAiTextAndClaudeImage(LlmProfile $text, LlmProfile $image): void
    {
        self::assertSame(LlmProvider::OPENAI, $text->provider);
        self::assertSame(LlmProtocol::OPENAI_CHAT, $text->provider->protocol());
        self::assertSame('https://api.openai.com', $text->url);
        self::assertSame(self::OPENAI_API_KEY, $text->apiKey);
        self::assertSame(LlmProvider::CLAUDE, $image->provider);
        self::assertSame(LlmProtocol::CLAUDE_MESSAGES, $image->provider->protocol());
        self::assertSame('https://api.anthropic.com', $image->url);
        self::assertSame(self::CLAUDE_API_KEY, $image->apiKey);
    }

    /**
     * Installs a settings accessor answering the given saved values, the catalog default otherwise.
     *
     * Built after the case's env is set: the moderation defaults are read from env when the catalog is.
     *
     * @param array<string, mixed> $saved Saved setting values keyed by setting key
     * @return LlmRouterSavedSettings The installed accessor, whose saved values a case may change
     */
    private function savedSettings(array $saved): LlmRouterSavedSettings
    {
        $settings = new LlmRouterSavedSettings();
        $settings->saved = $saved;
        Hilos::$setting = $settings;

        return $settings;
    }
}

/**
 * Settings accessor for LlmRouterTest: a saved value where the case wrote one, else the catalog default.
 */
final class LlmRouterSavedSettings extends SettingsAccessor
{
    /** @var array<string, mixed> Saved setting values keyed by setting key */
    public array $saved = [];

    /**
     * @param string $key Setting key
     * @return mixed Saved value, or the catalog default when the case saved none
     */
    public function effectiveValueFor(string $key): mixed
    {
        return array_key_exists($key, $this->saved) ? $this->saved[$key] : parent::effectiveValueFor($key);
    }
}

/**
 * Project profile catalog for LlmRouterTest: its own key, and an entry under the built-in `default`.
 */
final class LlmRouterProjectTestCatalog implements CatalogProviderInterface
{
    public const string PROJECT_PROFILE = 'project.role';

    /**
     * @return array<string, array<string, mixed>> Profiles keyed by profile key
     */
    public static function getCatalog(): array
    {
        $entry = [
            LlmProfileCatalogConstants::PROVIDER_ENV => EnvConstants::LLM_CHAT_PROVIDER->name,
            LlmProfileCatalogConstants::LOCAL_URL_ENV => EnvConstants::LLM_LOCAL_URL->name,
            LlmProfileCatalogConstants::LOCAL_URL_FALLBACK_ENV => null,
            LlmProfileCatalogConstants::LOCAL_MODEL_ENV => EnvConstants::HILOS_MODERATION_TEXT_MODEL->name,
            LlmProfileCatalogConstants::EXTERNAL_MODEL_ENV => EnvConstants::HILOS_MODERATION_TEXT_MODEL->name,
            LlmProfileCatalogConstants::TIMEOUT_ENV => null,
            LlmProfileCatalogConstants::PLACEMENT => null,
        ];

        return [
            LlmProfileCatalogConstants::DEFAULT_PROFILE => $entry,
            self::PROJECT_PROFILE => $entry,
        ];
    }
}
