<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\WebAuthn;

use Hilos\API\Router\HttpRouter;
use Hilos\Auth\Session\SessionCookieName;
use Hilos\Auth\WebAuthn\WebAuthnRelatedOriginsHandler;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosHttpHeaders;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Daemon\DaemonContext;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The Related Origin Requests document: what it lists, who may read it and which daemons serve it.
 */
final class WebAuthnRelatedOriginsHandlerTest extends TestCase
{
    private const string PATH = '/.well-known/webauthn';

    private const array NOT_FOUND = [
        'status' => 404,
        'headers' => ['Content-Type' => 'application/json'],
        'body' => '{"error":"Not Found"}',
    ];

    private ?EnvAccessor $previousEnv = null;

    private ?AnalyticsCollector $previousCollector = null;

    /** @var array<string, string|false> Process environment before the test, by variable name */
    private array $previousValues = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        $this->previousCollector = Hilos::$ac;
        foreach ([EnvConstants::HILOS_ORIGINS, EnvConstants::APP_ENV, EnvConstants::BACKUP_ENABLED] as $variable) {
            $this->previousValues[$variable->name] = getenv($variable->name);
        }
        Hilos::$env = new EnvAccessor();
        Hilos::$ac = null;
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://example.org');
        putenv(EnvConstants::APP_ENV->name . '=' . AppEnv::TEST->value);
        putenv(EnvConstants::BACKUP_ENABLED->name . '=false');
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        Hilos::$ac = $this->previousCollector;
        foreach ($this->previousValues as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        parent::tearDown();
    }

    public function testTheDocumentListsTheCanonicalOriginsInDeclaredOrder(): void
    {
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://www.example.org:443,http://localhost:80,'
            . 'https://app.example.org:8443,https://www.example.org,http://localhost:8080');

        self::assertSame(
            [
                'status' => 200,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Cache-Control' => 'no-store',
                    'X-Content-Type-Options' => 'nosniff',
                ],
                'body' => '{"origins":["https://www.example.org","http://localhost","https://app.example.org:8443",'
                    . '"http://localhost:8080"]}',
            ],
            (new WebAuthnRelatedOriginsHandler())([]),
        );
    }

    public function testAChangedListIsInTheNextAnswer(): void
    {
        $handler = new WebAuthnRelatedOriginsHandler();
        self::assertSame('{"origins":["https://example.org"]}', $handler([])[HttpConstants::RESPONSE_KEY_BODY]);

        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://new.example.org,https://example.org');

        self::assertSame(
            '{"origins":["https://new.example.org","https://example.org"]}',
            $handler([])[HttpConstants::RESPONSE_KEY_BODY],
        );
    }

    public function testAVisitorAndASignedInPersonReadTheSameDocument(): void
    {
        $router = self::router();
        $token = str_repeat('a1', 16);

        $anonymous = $router->route(self::request(HttpConstants::METHOD_GET, self::PATH));

        self::assertIsArray($anonymous);
        self::assertSame(200, $anonymous[HttpConstants::RESPONSE_KEY_STATUS]);
        self::assertSame('{"origins":["https://example.org"]}', $anonymous[HttpConstants::RESPONSE_KEY_BODY]);
        foreach ([
            [HttpConstants::HEADER_COOKIE => SessionCookieName::resolve() . '=' . $token],
            [HilosHttpHeaders::HILOS_SESSION_TOKEN => $token],
        ] as $headers) {
            self::assertSame(
                $anonymous,
                $router->route(self::request(HttpConstants::METHOD_GET, self::PATH, $headers)),
                (string)array_key_first($headers),
            );
        }
    }

    public function testOnlyGetIsServed(): void
    {
        $router = self::router();

        foreach ([HttpConstants::METHOD_POST, HttpConstants::METHOD_PUT, HttpConstants::METHOD_DELETE, 'HEAD', 'PATCH', 'OPTIONS'] as $method) {
            self::assertSame(self::NOT_FOUND, $router->route(self::request($method, self::PATH)), $method);
        }
    }

    public function testNeighboringPathsAreNotFound(): void
    {
        $router = self::router();
        $paths = [
            '/.well-known',
            '/.well-known/',
            '/.well-known/other',
            '/.well-known/webauthn/',
            '/_well-known/webauthn',
        ];

        foreach ($paths as $path) {
            self::assertSame(self::NOT_FOUND, $router->route(self::request(HttpConstants::METHOD_GET, $path)), $path);
        }
    }

    public function testBootServesTheDocumentInAProjectWithSignInUnlessTheProjectAnswersItself(): void
    {
        $request = self::request(HttpConstants::METHOD_GET, self::PATH, [HttpConstants::HEADER_HOST => 'example.org']);

        $signIn = $this->bootedRouter(RelatedOriginsSignInHilos::class, [])->route($request);
        self::assertIsArray($signIn);
        self::assertSame(200, $signIn[HttpConstants::RESPONSE_KEY_STATUS]);
        self::assertSame('{"origins":["https://example.org"]}', $signIn[HttpConstants::RESPONSE_KEY_BODY]);

        self::assertSame(
            self::NOT_FOUND,
            $this->bootedRouter(RelatedOriginsNoSignInHilos::class, [])->route($request),
        );

        $overridden = $this->bootedRouter(RelatedOriginsSignInHilos::class, [
            [HttpConstants::METHOD_GET, self::PATH, static fn (): string => 'Project document'],
        ])->route($request);
        self::assertIsArray($overridden);
        self::assertSame('Project document', $overridden[HttpConstants::RESPONSE_KEY_BODY]);
    }

    /** @return HttpRouter Router that serves the document and nothing else */
    private static function router(): HttpRouter
    {
        $router = new HttpRouter();
        $router->addRoute(HttpConstants::METHOD_GET, self::PATH, new WebAuthnRelatedOriginsHandler());

        return $router;
    }

    /**
     * @param class-string<Hilos> $appClass Project facade the daemon boots for
     * @param list<array{string, string, callable}> $projectRoutes Routes the project declares itself
     * @return HttpRouter Router the daemon mounted at boot
     */
    private function bootedRouter(string $appClass, array $projectRoutes): HttpRouter
    {
        $router = null;
        $daemon = $this->getMockBuilder(DaemonManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['createSignalRouter', 'createAgentManagerDaemon', 'httpRoutes', 'registerHttpRouter'])
            ->getMock();
        $daemon->method('httpRoutes')->willReturn($projectRoutes);
        $daemon->expects(self::once())->method('registerHttpRouter')->willReturnCallback(
            static function (HttpRouter $mountedRouter) use (&$router): void {
                $router = $mountedRouter;
            },
        );

        $binding = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $previousRt = Hilos::$rt;
        $previousCluster = Hilos::$cluster;
        try {
            $binding->setValue(null, $appClass);
            Hilos::$rt = null;
            Hilos::$cluster = null;
            $daemon->boot(new DaemonContext(__DIR__, __DIR__));
        } finally {
            $binding->setValue(null, $previousApp);
            Hilos::$rt = $previousRt;
            Hilos::$cluster = $previousCluster;
        }
        self::assertInstanceOf(HttpRouter::class, $router);

        return $router;
    }

    /**
     * @param string $method HTTP method
     * @param string $path Request path
     * @param array<string, string> $headers Request headers
     * @return array<string, mixed> Request shape for the router
     */
    private static function request(string $method, string $path, array $headers = []): array
    {
        return [
            HttpConstants::REQUEST_KEY_METHOD => $method,
            HttpConstants::REQUEST_KEY_PATH => $path,
            HttpConstants::REQUEST_KEY_HEADERS => $headers,
        ];
    }
}

final class RelatedOriginsSignInHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::AUTH];

    protected static function createDb(): HilosDbContext
    {
        throw new LogicException('Mounting HTTP routes needs no database context');
    }
}

final class RelatedOriginsNoSignInHilos extends Hilos
{
    protected static function createDb(): HilosDbContext
    {
        throw new LogicException('Mounting HTTP routes needs no database context');
    }
}
