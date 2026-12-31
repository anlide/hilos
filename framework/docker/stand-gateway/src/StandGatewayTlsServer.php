<?php

declare(strict_types=1);

namespace Hilos\StandGateway;

use Hilos\API\Router\HttpRouter;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Socket\Client\HttpClient;
use Hilos\Socket\Exception\SocketTlsHandshakeException;
use Hilos\Socket\Server\AbstractTlsServer;
use Socket;

/**
 * StandGatewayTlsServer - the stand's one fake operator, assembled from its channels and served over TLS.
 *
 * One container serves the non-mail channels (HIL-653). Each channel registers a route
 * prefix, and message channels also use a mail domain. A new channel adds a resident class
 * to the shared service. A channel with a product client also needs the client's endpoint
 * configured in the stack's Compose file.
 *
 * Only the house's own routes stay unprefixed, and there are four, because they are about
 * the gateway rather than about any channel: a reset that wipes the whole store, a health
 * probe the compose healthcheck waits on, the behavior handle, and the release of an answer
 * a behavior holds. The levers a spec dictates - a status, a delay, a cut, a hold, the wait
 * for a release - are the house's too (HIL-922): they work the same on every provider route
 * of every resident, so a spec learns one arrangement.
 *
 * A resident's routes are assembled per connection rather than once: a declared
 * behavior is played out on the connection that carries the call, and each connection
 * routes through its own {@see GatewayRoutes} bound to its own client.
 *
 * Not every resident is called by the daemon. {@see OAuthRoutes} is opened by a BROWSER, which
 * the product sends to the provider for real, and answers a page a person acts on there; that
 * person is the one half of a resident that cannot live in this house at all, and lives in the
 * spec's own set instead.
 *
 * Not every resident delivers anything either. {@see ModelRoutes} and {@see ExternalModelRoutes} are
 * interlocutors - the local model and the external one: the daemon asks them and a spec dictated
 * what they answer, so nothing they are told is forwarded to the mailbox. {@see FlagIconsRoutes} is
 * an interlocutor too - a file host, whose answer is a picture rather than JSON and whose call is
 * told apart by its address rather than by its body. {@see CldrRoutes} serves synthetic npm package
 * manifests and archives in the gateway's test mode. The Concert Tickets spec calls it directly over HTTPS.
 *
 * The gateway speaks real TLS and does it through the framework's own server (HIL-921):
 * the daemon verifies the peer on the stand exactly as it does in production, and the
 * encrypted read that behaves differently from a bare one (HIL-732) is the read the
 * daemon's client meets here. HTTP is parsed by the framework's {@see HttpClient} and
 * routed by its {@see HttpRouter}; what stays the gateway's own is turning a raw body
 * into fields, because the core hands a route the body undecoded, and sending an answer
 * the way a spec dictated ({@see StandGatewayHttpClient}).
 *
 * What was here before and is not any more: a route that listed delivered messages.
 * Everything the gateway catches is forwarded to the stand's Mailpit, so what arrived
 * is read where mail is read - by the runner and by a person, out of the same inbox.
 *
 * @extends AbstractTlsServer<StandGatewayHttpClient>
 */
final class StandGatewayTlsServer extends AbstractTlsServer
{
    /** Every key a release may carry: the pair of the held answer and nothing else. */
    private const array RELEASE_FIELDS = [Behavior::FIELD_PATH, Behavior::FIELD_KEY];

    /** @var list<GatewayResident> Channels living in the gateway, registered on every connection */
    private array $residents;

    /**
     * Selects the gateway's residents. CLDR requires a readable APP_ENV that resolves to test mode.
     *
     * @param string $host Host to bind
     * @param int $port Port to bind
     * @param string $certificateFile PEM file holding the certificate and its private key
     */
    public function __construct(string $host, int $port, string $certificateFile)
    {
        parent::__construct($host, $port, $certificateFile);

        $this->residents = [
            new TelegramRoutes(),
            new SmsRoutes(),
            new OAuthRoutes(),
            new ModelRoutes(),
            new ExternalModelRoutes(),
            new FlagIconsRoutes(),
        ];

        try {
            if (
                isset(Hilos::$env[EnvConstants::APP_ENV])
                && AppEnv::fromString(Hilos::$env[EnvConstants::APP_ENV]->string()) === AppEnv::TEST
            ) {
                $this->residents[] = new CldrRoutes();
            }
        } catch (EnvException) {
            // An unreadable mode leaves CLDR disabled and the other residents available.
        }
    }

    /**
     * Builds a JSON answer with a status other than 200.
     *
     * @param array<string, mixed> $payload Response payload
     * @param int $status HTTP status
     * @return array{status: int, headers: array<string, string>, body: string} Response the router sends as is
     */
    public static function json(array $payload, int $status): array
    {
        return [
            HttpConstants::RESPONSE_KEY_STATUS => $status,
            HttpConstants::RESPONSE_KEY_HEADERS => [HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON],
            HttpConstants::RESPONSE_KEY_BODY => (string)json_encode($payload),
        ];
    }

    /**
     * Name the framework's connection-failure log line carries.
     *
     * @return string Server name
     */
    public function getServerName(): string
    {
        return 'Stand Gateway';
    }

    /**
     * Gives the accepted connection a client that speaks TLS, with its own routes of every resident and of the gateway.
     *
     * The router is set here because nothing else would set it: in the daemon the manager
     * hands its router to every HTTP client it accepts, and this process has no manager.
     * It is a router per connection because its routes are bound to this client: a
     * behavior declared for a call is played out on the connection the call came over.
     *
     * @param Socket $socket Accepted client socket
     * @return StandGatewayHttpClient Client instance
     * @throws EnvException When the client cannot read its buffer or keep-alive env values, or the router its session cookie name
     * @throws SocketTlsHandshakeException When called before TLS startup preparation
     */
    protected function onCreateClient($socket): StandGatewayHttpClient
    {
        $client = new StandGatewayHttpClient($socket, $this->createTransport($socket));
        $router = new HttpRouter();
        $routes = new GatewayRoutes($router, $client);

        foreach ($this->residents as $resident) {
            $resident->register($routes);
        }

        // Gateway-wide, and therefore unprefixed: none of them belongs to a channel.
        $routes->test(HttpConstants::METHOD_GET, '/test/health', $this->testHealth(...));
        $routes->test(HttpConstants::METHOD_POST, '/test/reset', $this->testReset(...));
        $routes->test(HttpConstants::METHOD_POST, '/test/behavior', fn(array $fields): array => $this->testBehavior($routes, $fields));
        $routes->test(HttpConstants::METHOD_POST, '/test/release', fn(array $fields): array => $this->testRelease($routes, $fields));

        $client->setRouter($router);

        return $client;
    }

    /**
     * The constructor selects the residents. Each accepted connection registers their routes in its own router.
     */
    protected function onStart(): void
    {
    }

    /**
     * Test route: whether the gateway is up and serving.
     *
     * The healthcheck the stack waits on before it starts the daemon. It exists as its
     * own route because the probe must not depend on any channel's state - and because
     * the message list it used to probe is gone.
     *
     * @param array<string, mixed> $fields Request fields (unused)
     * @return array<string, mixed> Acknowledgement
     */
    private function testHealth(array $fields): array
    {
        return ['ok' => true];
    }

    /**
     * Clears the shared gateway store, including published CLDR releases.
     *
     * @param array<string, mixed> $fields Request fields (unused)
     * @return array<string, mixed> Acknowledgement
     */
    private function testReset(array $fields): array
    {
        Store::reset();

        return ['ok' => true];
    }

    /**
     * Test route: declare how a provider route answers its next call carrying a key.
     *
     * The declaration is checked in the order its contract lists - an unknown key, the path,
     * the key, then the levers - and a refusal is a 400 with the code, so the spec helper
     * fails where the declaration was made rather than later on a provider that answered as
     * usual. The path is checked against this connection's routes, which is where the
     * residents registered their provider halves.
     *
     * @param GatewayRoutes $routes Routes of the connection the declaration came over
     * @param array<string, mixed> $fields Request fields
     * @return array<string, mixed> Acknowledgement, or a 400 naming the refusal
     */
    private function testBehavior(GatewayRoutes $routes, array $fields): array
    {
        try {
            Behavior::refuseUnknownField($fields);

            $path = self::providerPath($routes, $fields);
            $key = self::callKey($fields);

            Store::pushBehavior($path, $key, Behavior::fromFields($fields));
        } catch (InvalidBehaviorException $refusal) {
            return self::json(['ok' => false, 'error' => $refusal->error], HttpConstants::HTTP_BAD_REQUEST);
        }

        return ['ok' => true];
    }

    /**
     * Test route: let out one answer a behavior holds on a provider route for a key.
     *
     * One release lets out one held answer of the pair; a release that comes before the call
     * waits in the store, so the call leaves the moment it arrives. It is refused like a
     * declaration, with the same codes in the same order - an unknown key, the path, the key -
     * because it names the same pair a declaration does.
     *
     * @param GatewayRoutes $routes Routes of the connection the release came over
     * @param array<string, mixed> $fields Request fields
     * @return array<string, mixed> Acknowledgement, or a 400 naming the refusal
     */
    private function testRelease(GatewayRoutes $routes, array $fields): array
    {
        try {
            if (array_diff(array_keys($fields), self::RELEASE_FIELDS) !== []) {
                throw new InvalidBehaviorException(InvalidBehaviorException::FIELD_UNKNOWN);
            }

            $path = self::providerPath($routes, $fields);
            $key = self::callKey($fields);

            Store::pushRelease($path, $key);
        } catch (InvalidBehaviorException $refusal) {
            return self::json(['ok' => false, 'error' => $refusal->error], HttpConstants::HTTP_BAD_REQUEST);
        }

        return ['ok' => true];
    }

    /**
     * Reads the provider route a declaration or a release names.
     *
     * Checked against this connection's routes, which is where the residents registered their
     * provider halves.
     *
     * @param GatewayRoutes $routes Routes of the connection the request came over
     * @param array<string, mixed> $fields Request fields
     * @return string Provider route
     * @throws InvalidBehaviorException When the path is missing, not a string, or not a provider route
     */
    private static function providerPath(GatewayRoutes $routes, array $fields): string
    {
        $path = $fields[Behavior::FIELD_PATH] ?? null;
        if (!is_string($path) || !$routes->isProvider($path)) {
            throw new InvalidBehaviorException(InvalidBehaviorException::PATH_NOT_PROVIDER);
        }

        return $path;
    }

    /**
     * Reads the value of the call a declaration or a release is keyed by.
     *
     * @param array<string, mixed> $fields Request fields
     * @return string Key of the call
     * @throws InvalidBehaviorException When the key is missing, not a string, or empty
     */
    private static function callKey(array $fields): string
    {
        $key = $fields[Behavior::FIELD_KEY] ?? null;
        if (!is_string($key) || $key === '') {
            throw new InvalidBehaviorException(InvalidBehaviorException::KEY_REQUIRED);
        }

        return $key;
    }
}
