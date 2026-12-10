<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Auth\Session\SessionCookieName;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Constants\WebSocketConstants;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Unit tests for the framework handshake welcome frame and the minted accept key.
 *
 * The welcome `{type: 'handshake', data: {build, sessionCookieName, sessionCookieDomain, projectTimeZone, protectedMode}}`
 * must be the first frame behind the 101 response; the accept key must be a random
 * server-minted identifier, not the client-derivable RFC 6455 Sec-WebSocket-Accept
 * value. With no protected-mode runtime mounted the freeze flag reads inert (false).
 * The session cookie riding the same 101 has its own suite,
 * {@see WebSocketClientHandshakeSessionCookieTest}.
 */
final class WebSocketClientHandshakeWelcomeTest extends TestCase
{
    private ?SignalRouter $previousSignalRouter = null;

    private ?EnvAccessor $previousEnv = null;

    private ?ClusterContext $previousCluster = null;

    private string|false $previousCookieDomain = false;

    /** Preserve the facade and isolate standalone handshakes from cluster state. */
    protected function setUp(): void
    {
        $this->previousSignalRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        $this->previousEnv = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $this->previousCookieDomain = getenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name);
        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name);
        putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name);
        $this->previousCluster = Hilos::$cluster;
        Hilos::$cluster = null;
    }

    /** Restore the facade after either standalone or clustered handshakes. */
    protected function tearDown(): void
    {
        Hilos::$sr = $this->previousSignalRouter;
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        putenv('HILOS_BUILD_TIMESTAMP');
        putenv('HILOS_SESSION_COOKIE_NAME');
        $this->previousCookieDomain === false
            ? putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name)
            : putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=' . $this->previousCookieDomain);
        putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name);
    }

    public function testWelcomeIsTheFirstFrameAfterThe101Response(): void
    {
        $probe = $this->handshakenProbe();

        $welcome = $this->decodeFirstFrameAfter101($probe->outboundBytes());
        $this->assertSame(
            [
                'type' => 'handshake',
                'data' => [
                    'build' => 'dev',
                    'sessionCookieName' => SessionCookieName::resolve(),
                    'sessionCookieDomain' => null,
                    'projectTimeZone' => TimeConstants::UTC_TIME_ZONE,
                    'protectedMode' => [
                        'active' => false,
                        'operation' => null,
                        'title' => null,
                        'message' => null,
                        'acceptsPass' => false,
                        'passIssued' => false,
                        'bannerMessage' => null,
                    ],
                ],
            ],
            $welcome,
        );
    }

    public function testWelcomeCarriesOverriddenSessionCookieName(): void
    {
        putenv('HILOS_SESSION_COOKIE_NAME=custom_session_token');

        $probe = $this->handshakenProbe();

        $welcome = $this->decodeFirstFrameAfter101($probe->outboundBytes());
        $this->assertSame('custom_session_token', $welcome['data']['sessionCookieName'] ?? null);
    }

    public function testWelcomeCarriesSessionCookieDomainWhenHostMatchesDeclaredDomain(): void
    {
        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=example.org');

        $welcome = $this->decodeFirstFrameAfter101(
            $this->handshakenProbe(host: 'ws.example.org:8092')->outboundBytes(),
        );

        $this->assertSame('example.org', $welcome['data']['sessionCookieDomain'] ?? null);
    }

    public function testWelcomeCarriesNullSessionCookieDomainWhenUnsetOrHostIsForeign(): void
    {
        $unsetWelcome = $this->decodeFirstFrameAfter101(
            $this->handshakenProbe(host: 'ws.example.org:8092')->outboundBytes(),
        );
        $this->assertArrayHasKey('sessionCookieDomain', $unsetWelcome['data']);
        $this->assertNull($unsetWelcome['data']['sessionCookieDomain']);

        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=example.org');

        $foreignWelcome = $this->decodeFirstFrameAfter101(
            $this->handshakenProbe(host: 'other.org:8092')->outboundBytes(),
        );
        $this->assertArrayHasKey('sessionCookieDomain', $foreignWelcome['data']);
        $this->assertNull($foreignWelcome['data']['sessionCookieDomain']);
    }

    public function testWelcomeCarriesUtcWhenTheProjectZoneIsUnset(): void
    {
        putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name);

        $welcome = $this->decodeFirstFrameAfter101($this->handshakenProbe()->outboundBytes());

        $this->assertSame(TimeConstants::UTC_TIME_ZONE, $welcome['data']['projectTimeZone'] ?? null);
    }

    public function testWelcomeCarriesAConfiguredProjectTimeZone(): void
    {
        putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name . '=Europe/Kyiv');

        $welcome = $this->decodeFirstFrameAfter101($this->handshakenProbe()->outboundBytes());

        $this->assertSame('Europe/Kyiv', $welcome['data']['projectTimeZone'] ?? null);
    }

    public function testWelcomeCarriesTheConfiguredBuildTimestamp(): void
    {
        putenv('HILOS_BUILD_TIMESTAMP=20260610153000');

        $probe = $this->handshakenProbe();

        $welcome = $this->decodeFirstFrameAfter101($probe->outboundBytes());
        $this->assertSame('20260610153000', $welcome['data']['build'] ?? null);
    }

    public function testAcceptKeyIsMintedNotTheRfcAcceptValue(): void
    {
        $key = base64_encode('0123456789abcdef');
        $probe = $this->handshakenProbe($key);

        $rfcAccept = base64_encode(sha1($key . WebSocketConstants::RFC6455_ACCEPT_MAGIC, true));
        $this->assertStringContainsString("Sec-WebSocket-Accept: {$rfcAccept}", $probe->outboundBytes());
        $this->assertNotSame($rfcAccept, $probe->acceptKey);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{22}$/', $probe->acceptKey);
        $this->assertSame($probe->acceptKey, $probe->capturedAcceptKey);
    }

    public function testClusterAcceptKeyCarriesTheCachedLocalNodeId(): void
    {
        $previousEnabled = getenv(EnvConstants::CLUSTER_ENABLED->name);
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=true');
        Hilos::$cluster = new ClusterContext();
        new ReflectionProperty(ClusterContext::class, 'identity')->setValue(
            Hilos::$cluster,
            NodeIdentity::of('node.a', 'Node A', NodeRole::Master, []),
        );

        try {
            $probe = $this->handshakenProbe();

            $this->assertMatchesRegularExpression('/^node\.a\.[A-Za-z0-9_-]{22}$/', $probe->acceptKey);
            $this->assertSame($probe->acceptKey, $probe->capturedAcceptKey);
        } finally {
            putenv(EnvConstants::CLUSTER_ENABLED->name . ($previousEnabled === false ? '' : '=' . $previousEnabled));
        }
    }

    public function testEachHandshakeMintsAUniqueAcceptKey(): void
    {
        $first = $this->handshakenProbe();
        $second = $this->handshakenProbe();

        $this->assertNotSame($first->acceptKey, $second->acceptKey);
    }

    /**
     * Drive a probe through a complete handshake.
     *
     * @param ?string $key Sec-WebSocket-Key value; defaults to a fixed test key
     * @param ?string $host HTTP Host header value; defaults to localhost:8092
     * @return WebSocketClientTestProbe Probe with a completed handshake
     */
    private function handshakenProbe(?string $key = null, ?string $host = null): WebSocketClientTestProbe
    {
        $probe = WebSocketClientTestProbe::createSocketless();
        $key ??= base64_encode('0123456789abcdef');
        $hostHeader = $host ?? 'localhost:8092';

        $probe->feed(
            "GET /ws HTTP/1.1\r\n"
            . "Host: {$hostHeader}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "\r\n",
        );
        $this->assertTrue($probe->handshakeDone());

        return $probe;
    }

    /**
     * Decode the first WebSocket frame following the 101 response bytes.
     *
     * Also pins the frame shape: a single final unmasked text frame, and nothing
     * else queued behind it. Both length forms are read, because the welcome
     * outgrew the 7-bit one when HIL-268 gave the protected-mode block its copy —
     * a frozen connection's welcome carries whole sentences.
     *
     * @param string $outbound Bytes queued for the client (101 response + frames)
     * @return array<string, mixed> Decoded JSON payload of the first frame
     */
    private function decodeFirstFrameAfter101(string $outbound): array
    {
        $delimiterPos = strpos($outbound, "\r\n\r\n");
        $this->assertNotFalse($delimiterPos, 'No 101 response in the outbound bytes');

        $frame = substr($outbound, $delimiterPos + 4);
        $this->assertGreaterThanOrEqual(2, strlen($frame), 'No frame follows the 101 response');
        $this->assertSame(0x81, ord($frame[0]), 'Welcome must be a final text frame');

        $lengthByte = ord($frame[1]);
        $this->assertLessThan(127, $lengthByte, 'Welcome payload is never long enough for the 64-bit length form');
        $headerLength = $lengthByte === 126 ? 4 : 2;
        $payloadLength = $lengthByte === 126 ? unpack('n', substr($frame, 2, 2))[1] : $lengthByte;
        $this->assertSame(
            $headerLength + $payloadLength,
            strlen($frame),
            'Welcome must be the only frame behind the 101',
        );

        $payload = substr($frame, $headerLength, $payloadLength);
        $decoded = json_decode($payload, true);
        $this->assertIsArray($decoded);

        return $decoded;
    }
}
