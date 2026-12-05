<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\Hilos\DemoHilosAgent;
use Demo\Chat\Auth\ChatOAuthProviderDirectory;
use Demo\Chat\Constants\ChatEnvConstants;
use Demo\Chat\Hilos;
use Hilos\Auth\Method\DTO\AuthMethodsSignalData;
use Hilos\Auth\OAuth\OAuthConfigResolver;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeySetActionDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;

/** Exercises the Chat Integrations write and its replies through the page dispatcher. */
final class IntegrationsServiceKeySetActionTest extends AbstractIntegrationsServiceKeyActionTestCase
{
    private const string ACCEPT_KEY = 'integrations-service-key-test';
    private const string REQUEST_ID = 'set-github-client-secret';
    private const string CLIENT_ID = 'integrations-test-client';
    private const string SECRET = 'integrations-test-secret';

    /** A stored client ID becomes usable when the administrator saves its secret. */
    public function testSetMakesGitHubAvailableAndAcknowledgesWithoutTheSecret(): void
    {
        $this->withGitHubClientId(true, function (DemoHilosAgent $agent): void {
            $provider = ChatOAuthProviderDirectory::get(OAuthProviderPreset::GITHUB->value);
            self::assertNotNull($provider);
            $resolver = new OAuthConfigResolver();
            self::assertFalse($resolver->isReady($provider));
            $expectedReadiness = array_column(
                AuthMethodsSignalData::current()->authMethods,
                AuthMethodsSignalData::ready,
                AuthMethodsSignalData::key,
            );
            self::assertFalse($expectedReadiness[$provider->key] ?? null);

            $frames = $this->dispatchSet($agent);

            self::assertTrue($resolver->isReady($provider));
            $config = $resolver->providerConfig($provider);
            self::assertNotNull($config);
            self::assertSame(self::CLIENT_ID, $config->clientId);
            self::assertSame(self::SECRET, $config->clientSecret);

            $ack = $this->successAck($frames, HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_SET, self::ACCEPT_KEY, self::REQUEST_ID);
            self::assertNull($ack->reply);

            $broadcasts = $this->framesNamed($frames, HilosSignalConstants::HILOS_AUTH_METHODS);
            self::assertCount(1, $broadcasts);
            self::assertSame(SignalTypeConstants::WS_ALL_CONNECTED, $broadcasts[0]->signalType->getType());
            self::assertInstanceOf(WebSocketSignalData::class, $broadcasts[0]->data);
            self::assertInstanceOf(AuthMethodsSignalData::class, $broadcasts[0]->data->data);
            $expectedReadiness[$provider->key] = true;
            self::assertSame($expectedReadiness, array_column(
                $broadcasts[0]->data->data->authMethods,
                AuthMethodsSignalData::ready,
                AuthMethodsSignalData::key,
            ));
        });
    }

    /** A signed-in viewer gets the view-mode refusal and the provider row stays as it was. */
    public function testViewerCannotSetTheGitHubSecret(): void
    {
        $this->withGitHubClientId(false, function (DemoHilosAgent $agent): void {
            $before = Hilos::$db->oauthProviders[OAuthProviderPreset::GITHUB->value]->rawSnapshotForTest()->toArray();

            $frames = $this->dispatchSet($agent);

            $this->assertViewModeRefusal($frames, HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_SET, self::ACCEPT_KEY, self::REQUEST_ID);
            self::assertSame($before, Hilos::$db->oauthProviders[OAuthProviderPreset::GITHUB->value]->rawSnapshotForTest()->toArray());
        });
    }

    /**
     * @param DemoHilosAgent $agent Index agent owning the Integrations page and the provider row
     * @return list<SignalDTO> Queued frames whose serialized forms omit the submitted secret
     */
    private function dispatchSet(DemoHilosAgent $agent): array
    {
        $request = new WebSocketActionSignalDTO(self::ACCEPT_KEY, HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_SET, [
            HilosIntegrationsServiceKeySetActionDTO::code => OAuthProviderPreset::GITHUB->value,
            HilosIntegrationsServiceKeySetActionDTO::value => self::SECRET,
        ], self::REQUEST_ID);

        return $this->dispatchServiceKeyAction($agent, $request, [self::SECRET]);
    }

    /**
     * @param bool $admin Whether the connection has administrator rights
     * @param callable(DemoHilosAgent):void $test Case to run with an incomplete provider pair
     */
    private function withGitHubClientId(bool $admin, callable $test): void
    {
        $this->withGitHubProvider(
            self::ACCEPT_KEY,
            $admin,
            'Integrations test user',
            self::CLIENT_ID,
            [ChatEnvConstants::OAUTH_GITHUB_CLIENT_SECRET],
            $test,
        );
    }
}
