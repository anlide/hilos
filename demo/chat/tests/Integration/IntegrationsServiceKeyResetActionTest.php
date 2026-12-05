<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\Hilos\DemoHilosAgent;
use Demo\Chat\Auth\ChatOAuthProviderDirectory;
use Demo\Chat\Constants\ChatEnvConstants;
use Demo\Chat\Hilos;
use Hilos\Auth\Method\AuthMethodSettings;
use Hilos\Auth\Method\DTO\AuthMethodsSignalData;
use Hilos\Auth\OAuth\OAuthConfigResolver;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\ChangeLogReceipt as EntityChangeLogReceipt;
use Hilos\Integrations\ServiceKey\ServiceKeySource;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetActionDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetInfoActionDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;

/** Exercises reset previews and confirmations through the Chat page dispatcher. */
final class IntegrationsServiceKeyResetActionTest extends AbstractIntegrationsServiceKeyActionTestCase
{
    private const string ACCEPT_KEY = 'integrations-reset-test';
    private const string REQUEST_ID = 'integrations-reset-request';
    private const string CLIENT_ID = 'integrations-reset-client';
    private const string SCOPE = 'read:user';
    private const string LOCAL_SECRET = 'integrations-reset-local-secret';
    private const string ENV_SECRET = 'integrations-reset-env-secret';

    public function testReadyProviderFallsBackToEnvOrAnnouncesTheLossOfReadiness(): void
    {
        $this->withGitHubSecret(true, function (DemoHilosAgent $agent): void {
            $code = OAuthProviderPreset::GITHUB->value;
            $provider = ChatOAuthProviderDirectory::get($code);
            self::assertNotNull($provider);
            $resolver = new OAuthConfigResolver();
            $rowId = Hilos::$db->oauthProviders[$code]->id;
            $methods = AuthMethodsSignalData::current()->authMethods;
            $readiness = array_column($methods, AuthMethodsSignalData::ready, AuthMethodsSignalData::key);
            self::assertTrue($readiness[$code] ?? null);

            putenv(ChatEnvConstants::OAUTH_GITHUB_CLIENT_SECRET . '=' . self::ENV_SECRET);
            self::assertSame(['source' => 'here', 'afterSource' => 'env', 'warning' => null], $this->preview($agent));
            $reset = new HilosIntegrationsServiceKeyResetActionDTO($code, ServiceKeySource::ENV, false);
            $frames = $this->dispatch($agent, $reset);
            $this->assertResetSuccess($frames);
            self::assertSame([], $this->framesNamed($frames, HilosSignalConstants::HILOS_AUTH_METHODS));
            self::assertSame(self::ENV_SECRET, $resolver->providerConfig($provider)?->clientSecret);

            $this->underAgent($agent, static fn () => Hilos::$db->oauthProviders[$code]->actions->writeClientSecret(self::LOCAL_SECRET));
            putenv(ChatEnvConstants::OAUTH_GITHUB_CLIENT_SECRET . '=');
            $this->drainSignals();
            self::assertSame([
                'source' => 'here',
                'afterSource' => 'none',
                'warning' => 'Sign-in with GitHub will no longer be offered.',
            ], $this->preview($agent));
            $reset = new HilosIntegrationsServiceKeyResetActionDTO($code, ServiceKeySource::NONE, true);
            $frames = $this->dispatch($agent, $reset);
            $this->assertResetSuccess($frames);
            self::assertFalse($resolver->isReady($provider));

            $broadcasts = $this->framesNamed($frames, HilosSignalConstants::HILOS_AUTH_METHODS);
            self::assertCount(1, $broadcasts);
            self::assertSame(SignalTypeConstants::WS_ALL_CONNECTED, $broadcasts[0]->signalType->getType());
            self::assertInstanceOf(WebSocketSignalData::class, $broadcasts[0]->data);
            self::assertInstanceOf(AuthMethodsSignalData::class, $broadcasts[0]->data->data);
            foreach ($methods as $index => $method) {
                if ($method[AuthMethodsSignalData::key] === $code) {
                    $methods[$index][AuthMethodsSignalData::ready] = false;
                }
            }
            self::assertSame($methods, $broadcasts[0]->data->data->authMethods);

            $row = Hilos::$db->oauthProviders[$code];
            self::assertSame($rowId, $row->id);
            self::assertSame(self::CLIENT_ID, $row->clientId);
            self::assertSame(self::SCOPE, $row->scope);
            self::assertFalse($row->hasClientSecret());
        });
    }

    public function testDisabledAndIncompleteProvidersHaveNoResetWarning(): void
    {
        $this->withGitHubSecret(true, function (DemoHilosAgent $agent): void {
            $code = OAuthProviderPreset::GITHUB->value;
            $key = AuthMethodSettings::DISABLED_KEY;
            $setting = Hilos::$db->settings[$key] ?? null;
            $expected = ['source' => 'here', 'afterSource' => 'none', 'warning' => null];
            TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::all(), $agent->getId());
            $this->underAgent($agent, function () use ($agent, $code, $key, $setting, $expected): void {
                $previous = $setting?->value;
                try {
                    if ($setting === null) {
                        Hilos::$db->settings->actions->add($key, $code, Hilos::$setting->catalog());
                    } else {
                        $setting->actions->updateValue($code);
                    }
                    $this->drainSignals();
                    self::assertSame($expected, $this->preview($agent));
                } finally {
                    if ($setting === null) {
                        (Hilos::$db->settings[$key] ?? null)?->actions->delete();
                    } else {
                        $setting->actions->updateValue($previous);
                    }
                }

                Hilos::$db->oauthProviders[$code]->actions->updateClientId(null);
                $this->drainSignals();
                self::assertSame($expected, $this->preview($agent));
            });
        });
    }

    public function testViewerCanReadTheReasonAndPreviewButCannotConfirmAReset(): void
    {
        $this->withGitHubSecret(false, function (DemoHilosAgent $agent): void {
            $code = OAuthProviderPreset::GITHUB->value;
            $row = Hilos::$db->oauthProviders[$code];
            putenv(ChatEnvConstants::OAUTH_GITHUB_CLIENT_SECRET . '=' . self::ENV_SECRET);
            $this->underAgent($agent, static fn () => $row->actions->writeClientSecret(null));
            $this->drainSignals();
            self::assertSame([
                'source' => 'env',
                'reason' => 'This key comes from the environment. No local override is stored.',
            ], $this->preview($agent));

            $this->underAgent($agent, static fn () => $row->actions->writeClientSecret(self::LOCAL_SECRET));
            $this->drainSignals();
            self::assertSame(['source' => 'here', 'afterSource' => 'env', 'warning' => null], $this->preview($agent));
            $before = $row->rawSnapshotForTest()->toArray();
            $frames = $this->dispatch($agent, new HilosIntegrationsServiceKeyResetActionDTO($code, ServiceKeySource::ENV, false));

            $this->assertViewModeRefusal($frames, HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET, self::ACCEPT_KEY, self::REQUEST_ID);
            self::assertSame($before, $row->rawSnapshotForTest()->toArray());
        });
    }

    /** @return ?array<string, mixed> Reply on the tracked preview acknowledgement */
    private function preview(DemoHilosAgent $agent): ?array
    {
        $request = new HilosIntegrationsServiceKeyResetInfoActionDTO(OAuthProviderPreset::GITHUB->value);
        $frames = $this->dispatch($agent, $request);
        $browserFrames = array_filter($frames, static fn (SignalDTO $frame): bool => $frame->data instanceof WebSocketSignalData);
        self::assertCount(
            1,
            $browserFrames,
            implode(', ', array_map(static fn (SignalDTO $frame): string => $frame->signalName->getName(), $frames)),
        );
        $dbSyncFrames = $this->framesNamed($frames, SignalConstants::DB_SYNC_UPDATED);
        self::assertCount(1, $dbSyncFrames);
        self::assertSame(SignalConstants::DB_SYNC_UPDATED, $dbSyncFrames[0]->signalType->getType());
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $dbSyncFrames[0]->data);
        self::assertSame(HilosDbContext::changeLogReceipts, $dbSyncFrames[0]->data->collectionKey);
        self::assertSame(
            [EntityChangeLogReceipt::open_handovers => 0],
            $dbSyncFrames[0]->data->row,
        );
        self::assertSame(
            [EntityChangeLogReceipt::open_handovers => 1],
            $dbSyncFrames[0]->data->previous,
        );

        return $this->successAck($frames, $request->getAction(), self::ACCEPT_KEY, self::REQUEST_ID)->reply;
    }

    /** @param list<SignalDTO> $frames Frames queued by a successful reset */
    private function assertResetSuccess(array $frames): void
    {
        $ack = $this->successAck($frames, HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET, self::ACCEPT_KEY, self::REQUEST_ID);
        self::assertSame('The service key was reset to its default.', $ack->message);
        self::assertNull($ack->reply);
    }

    /**
     * @param DemoHilosAgent $agent Index agent owning the Integrations page and the provider row
     * @param ActionPayloadDTO $dto Reset or preview request
     * @return list<SignalDTO> Queued frames whose serialized forms omit both test secrets
     */
    private function dispatch(DemoHilosAgent $agent, ActionPayloadDTO $dto): array
    {
        $request = new WebSocketActionSignalDTO(self::ACCEPT_KEY, $dto->getAction(), $dto->toArray(), self::REQUEST_ID);

        return $this->dispatchServiceKeyAction($agent, $request, [
            self::LOCAL_SECRET,
            self::ENV_SECRET,
            ChatEnvConstants::OAUTH_GITHUB_CLIENT_SECRET,
        ]);
    }

    /**
     * @param bool $admin Whether the connection has administrator rights
     * @param callable(DemoHilosAgent):void $test Case to run with a stored provider pair
     */
    private function withGitHubSecret(bool $admin, callable $test): void
    {
        $this->withGitHubProvider(
            self::ACCEPT_KEY,
            $admin,
            'Integrations reset user',
            self::CLIENT_ID,
            [ChatEnvConstants::OAUTH_GITHUB_CLIENT_SECRET, ChatEnvConstants::OAUTH_GITHUB_CLIENT_ID],
            $test,
            clientSecret: self::LOCAL_SECRET,
            scope: self::SCOPE,
        );
    }
}
