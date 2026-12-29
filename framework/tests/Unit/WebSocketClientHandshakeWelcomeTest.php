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
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\Exception\HandshakeAddressRefusedException;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Unit tests for the framework handshake welcome frame and the minted accept key.
 *
 * The welcome carries the build, cookie settings, project time zone, analytics availability and protected mode. It
 * must be the first frame behind the 101 response; the accept key must be a random
 * server-minted identifier, not the client-derivable RFC 6455 Sec-WebSocket-Accept
 * value. With no protected-mode runtime mounted the freeze flag reads inert (false).
 * The session cookie riding the same 101 has its own suite,
 * {@see WebSocketClientHandshakeSessionCookieTest}.
 */
final class WebSocketClientHandshakeWelcomeTest extends TestCase
{
    /** Session cookie of the browser that asked for the operation. */
    private const string INITIATOR_SESSION_TOKEN = '0123456789abcdef0123456789abcdef';

    /** Addresses the installation under test declares; ws.example.org stands on two non-default ports only. */
    private const string ORIGINS = 'https://localhost:8092,https://ws.example.org:8092,https://ws.example.org:8443,'
        . 'https://other.org:8092,https://de.example.org';

    /** Whole answer to an upgrade at an address the installation did not declare. */
    private const string REFUSAL = "HTTP/1.1 421 Misdirected Request\r\nContent-Type: application/json\r\n"
        . "Cache-Control: no-store\r\nConnection: close\r\nContent-Length: 31\r\n\r\n"
        . '{"error":"Misdirected Request"}';

    private ?SignalRouter $previousSignalRouter = null;

    private ?AnalyticsCollector $previousCollector = null;

    private ?EnvAccessor $previousEnv = null;

    private ?ClusterContext $previousCluster = null;

    private ?RtContext $previousRt = null;

    private string|false $previousCookieDomain = false;

    private string|false $previousOrigins = false;

    /** Preserve the facade and isolate standalone handshakes from cluster state. */
    protected function setUp(): void
    {
        $this->previousSignalRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        $this->previousCollector = Hilos::$ac;
        Hilos::$ac = null;
        $this->previousEnv = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $this->previousCookieDomain = getenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name);
        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name);
        $this->previousOrigins = getenv(EnvConstants::HILOS_ORIGINS->name);
        putenv(EnvConstants::HILOS_ORIGINS->name . '=' . self::ORIGINS);
        putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name);
        $this->previousCluster = Hilos::$cluster;
        Hilos::$cluster = null;
        $this->previousRt = Hilos::$rt;
        Hilos::$rt = null;
    }

    /** Restore the facade after either standalone or clustered handshakes. */
    protected function tearDown(): void
    {
        Hilos::$sr = $this->previousSignalRouter;
        Hilos::$ac = $this->previousCollector;
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$rt = $this->previousRt;
        putenv('HILOS_BUILD_TIMESTAMP');
        putenv('HILOS_SESSION_COOKIE_NAME');
        $this->previousCookieDomain === false
            ? putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name)
            : putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=' . $this->previousCookieDomain);
        $this->previousOrigins === false
            ? putenv(EnvConstants::HILOS_ORIGINS->name)
            : putenv(EnvConstants::HILOS_ORIGINS->name . '=' . $this->previousOrigins);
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
                    'analyticsEnabled' => false,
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

    /**
     * The welcome, read as the text of the first frame behind the 101, is the frame of the wire contract sample: a free
     * node with a host-only cookie, a freeze holding the connection out with the maintenance surface's words, and the
     * verification window letting its initiator in with the banner's. The build, the zone and the cookie are the test's
     * own environment, so they are compared exactly. Each case sets the node state it needs, so the order of the cases
     * in the sample proves nothing: the free one clears whatever freeze a case before it mounted.
     */
    public function testWelcomesWithTheFramesOfItsWireContractSample(): void
    {
        putenv('HILOS_BUILD_TIMESTAMP=20261212090000');
        putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name . '=Europe/Kyiv');
        putenv('HILOS_SESSION_COOKIE_NAME=hilos_session_token');

        WireContract::read('frame/handshake.json')->prove([
            'free' => function (WireContractCase $case): void {
                Hilos::$rt = null;
                Hilos::$ac = new AnalyticsCollector();
                $case->assertSent($this->firstFrameTextAfter101($this->handshakenProbe()->outboundBytes()));
            },
            'locked-out' => function (WireContractCase $case): void {
                Hilos::$ac = null;
                $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE);
                putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=example.org');
                $case->assertSent($this->firstFrameTextAfter101($this->handshakenProbe(host: 'ws.example.org:8092')->outboundBytes()));
                putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name);
            },
            'admitted' => function (WireContractCase $case): void {
                Hilos::$ac = null;
                $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, [hash('sha256', 'pass')], self::INITIATOR_SESSION_TOKEN);
                $case->assertSent($this->firstFrameTextAfter101(
                    $this->handshakenProbe(sessionToken: self::INITIATOR_SESSION_TOKEN)->outboundBytes(),
                ));
            },
        ]);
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
     * @param string $host Host header the browser sends
     * @param ?string $origin Origin header the browser sends, or null for none
     */
    #[DataProvider('declaredAddresses')]
    public function testAnUpgradeAtADeclaredAddressIsWelcomed(string $host, ?string $origin): void
    {
        $probe = WebSocketClientTestProbe::createSocketless();

        $probe->feed(WebSocketClientTestProbe::upgradeRequest($host, $origin));

        $this->assertTrue($probe->handshakeDone());
        $this->assertStringStartsWith("HTTP/1.1 101 Switching Protocols\r\n", $probe->outboundBytes());
    }

    /** @return iterable<string, array{string, ?string}> Host and Origin headers of an upgrade the installation serves */
    public static function declaredAddresses(): iterable
    {
        yield 'a client that names no page' => ['localhost:8092', null];
        yield 'a page and its socket on a non-default port' => ['ws.example.org:8443', 'https://ws.example.org:8443'];
        yield 'a page on the address of another language' => ['ws.example.org:8443', 'https://de.example.org'];
    }

    /**
     * The answer is read off the wire: the client writes it itself, and nothing of a session precedes or follows it.
     *
     * @param ?string $host Host header the browser sends, or null for none
     * @param ?string $origin Origin header the browser sends, or null for none
     * @param string $reason What the journal is told
     */
    #[DataProvider('undeclaredAddresses')]
    public function testAnUpgradeAtAnUndeclaredAddressIsAnswered421(?string $host, ?string $origin, string $reason): void
    {
        Hilos::$ac = new AnalyticsCollector();
        [$probe, $browser] = WebSocketClientTestProbe::createOnWire();
        try {
            socket_write($browser, WebSocketClientTestProbe::upgradeRequest($host, $origin));
            $refusal = null;
            try {
                $probe->read();
            } catch (HandshakeAddressRefusedException $exception) {
                $refusal = $exception->getMessage();
            }

            $this->assertSame("WebSocket handshake failed: {$reason}", $refusal);
            $this->assertSame(self::REFUSAL, socket_read($browser, 4096));
            $this->assertFalse($probe->handshakeDone());
            $this->assertSame('', $probe->acceptKey);
        } finally {
            $probe->close();
            socket_close($browser);
        }
        Hilos::$ac->flush();
        $this->assertFalse(Hilos::$sr->hasQueuedSignals(), 'A refused upgrade is announced neither to a worker nor to analytics');
    }

    /** @return iterable<string, array{?string, ?string, string}> Host and Origin headers, and the reason they are refused for */
    public static function undeclaredAddresses(): iterable
    {
        yield 'an address nobody added to the list' => ['fr.example.org', null, 'Host "fr.example.org" is not listed in HILOS_ORIGINS'];
        yield 'a declared name on a port nobody added' => [
            'ws.example.org:9000', null, 'Host "ws.example.org:9000" is not listed in HILOS_ORIGINS',
        ];
        yield 'a proxy that lost the port' => ['ws.example.org', null, 'Host "ws.example.org" is not listed in HILOS_ORIGINS'];
        yield 'a request without a host' => [null, null, 'Host header is missing'];
        yield 'a page on a language address nobody added' => [
            'localhost:8092', 'https://fr.example.org', 'Origin "https://fr.example.org" is not listed in HILOS_ORIGINS',
        ];
        yield 'a page and its socket on an address nobody added' => [
            'fr.example.org', 'https://fr.example.org', 'Host "fr.example.org" is not listed in HILOS_ORIGINS',
        ];
    }

    /**
     * Drive a probe through a complete handshake.
     *
     * @param ?string $key Sec-WebSocket-Key value; defaults to a fixed test key
     * @param ?string $host HTTP Host header value; defaults to localhost:8092
     * @param ?string $sessionToken Session cookie the browser presents, or null for none
     * @return WebSocketClientTestProbe Probe with a completed handshake
     */
    private function handshakenProbe(?string $key = null, ?string $host = null, ?string $sessionToken = null): WebSocketClientTestProbe
    {
        $probe = WebSocketClientTestProbe::createSocketless();
        $key ??= base64_encode('0123456789abcdef');
        $hostHeader = $host ?? 'localhost:8092';
        $cookieHeader = $sessionToken === null ? '' : 'Cookie: ' . SessionCookieName::resolve() . '=' . $sessionToken . "\r\n";

        $probe->feed(
            "GET /ws HTTP/1.1\r\n"
            . "Host: {$hostHeader}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . $cookieHeader
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "\r\n",
        );
        $this->assertTrue($probe->handshakeDone());

        return $probe;
    }

    /**
     * Mounts the freeze row of an operation in the phase the case needs.
     *
     * @param string $phase Freeze phase to mount
     * @param list<string> $passHashes Hashes of the passes the window has outstanding
     * @param ?string $initiatorSessionToken Session token of the browser that asked, or null when nothing with one did
     */
    private function freeze(string $phase, array $passHashes = [], ?string $initiatorSessionToken = null): void
    {
        Hilos::$rt = new HandshakeWelcomeTestRtContext();
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::fromRow([
            StateProtectedModeRuntime::phase => $phase,
            StateProtectedModeRuntime::freezeId => null,
            StateProtectedModeRuntime::operation => 'restore',
            StateProtectedModeRuntime::initiatorAcceptKey => 'accept-initiator',
            StateProtectedModeRuntime::initiatorSessionTokenHash => $initiatorSessionToken === null
                ? null
                : StateProtectedModeRuntime::hashSessionToken($initiatorSessionToken),
            StateProtectedModeRuntime::initiatorAgentType => 'backup',
            StateProtectedModeRuntime::passHashes => $passHashes,
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::enteredFromBrowser => false,
        ]));
    }

    /**
     * Decode the first WebSocket frame following the 101 response bytes.
     *
     * @param string $outbound Bytes queued for the client (101 response + frames)
     * @return array<string, mixed> Decoded JSON payload of the first frame
     */
    private function decodeFirstFrameAfter101(string $outbound): array
    {
        $decoded = json_decode($this->firstFrameTextAfter101($outbound), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * Read the text of the first WebSocket frame following the 101 response bytes, as the socket carries it.
     *
     * Also pins the frame shape: a single final unmasked text frame, and nothing
     * else queued behind it. Both length forms are read, because the welcome
     * outgrew the 7-bit one when HIL-268 gave the protected-mode block its copy —
     * a frozen connection's welcome carries whole sentences.
     *
     * @param string $outbound Bytes queued for the client (101 response + frames)
     * @return string Payload text of the first frame
     */
    private function firstFrameTextAfter101(string $outbound): string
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

        return substr($frame, $headerLength, $payloadLength);
    }
}

final class HandshakeWelcomeTestRtContext extends RtContext
{
    /**
     * Registers no project runtime state: the framework mount supplies the freeze row.
     */
    public function configure(): void
    {
    }
}
