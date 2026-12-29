<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\StandGateway;

use DOMDocument;
use Hilos\API\Router\HttpRouter;
use Hilos\StandGateway\Behavior;
use Hilos\StandGateway\FlagIconsRoutes;
use Hilos\StandGateway\GatewayRoutes;
use Hilos\StandGateway\StandGatewayHttpClient;
use Hilos\StandGateway\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Socket;

/**
 * The flag-icons resident's file address and its test half, over its real HTTP parser and socket
 * pairs, without another process. The house's own routes and the road over TLS belong to the e2e
 * scenario; this fixture pins the pictures, the refusals and what a cleanup leaves behind.
 */
final class FlagIconsRoutesTest extends TestCase
{
    /** Address as the resident registers it, which is also the path a behavior declaration names. */
    private const string ADDRESS = '/flag-icons/{key}/{version}/flags/4x3/{code}.svg';

    private const string IMAGE = '/flag-icons/test/image';
    private const string FORGET = '/flag-icons/test/forget';

    /** Provider route of another resident, whose arrangements a cleanup here must leave alone. */
    private const string MODEL = '/model/api/generate';

    private const array NOTHING_THERE = [404, 'application/json', '{"ok":false,"error":"IMAGE_NOT_FOUND"}'];
    private const array REFUSED_ONCE = [503, 'application/json', '{"ok":false,"error":"STATUS_DICTATED"}'];

    /** @var list<Socket> Sockets closed after each case */
    private array $sockets = [];

    /** Loads the resident through the same source files its server uses. */
    public static function setUpBeforeClass(): void
    {
        foreach (['InvalidBehaviorException', 'Behavior', 'Store', 'GatewayResident', 'StandGatewayHttpClient', 'StandGatewayTlsServer',
            'GatewayRoutes', 'InvalidFlagIconException', 'FlagIconsRoutes'] as $class) {
            require_once dirname(__DIR__, 3) . '/docker/stand-gateway/src/' . $class . '.php';
        }
    }

    /** Isolates the resident's arrangements. */
    protected function setUp(): void
    {
        Store::reset();
    }

    /** Drops connections and arrangements even after a failure. */
    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        Store::reset();
    }

    public function testTwoReleasesOfOneCodeAreDifferentPicturesAndARepeatedReadIsTheSame(): void
    {
        $this->prepare('run-A', 'v1.0.0', 'is', 'valid');
        $this->prepare('run-A', 'v2.0.0', 'is', 'valid');

        $old = $this->read('/flag-icons/run-A/v1.0.0/flags/4x3/is.svg');
        $new = $this->read('/flag-icons/run-A/v2.0.0/flags/4x3/is.svg');

        foreach ([$old, $new] as [$status, $type, $body]) {
            $this->assertSame([200, 'image/svg+xml'], [$status, $type]);
            $picture = new DOMDocument();
            $this->assertTrue($picture->loadXML($body));
            $this->assertSame(['http://www.w3.org/2000/svg', 'svg', '0 0 4 3'], [
                $picture->documentElement->namespaceURI,
                $picture->documentElement->localName,
                $picture->documentElement->getAttribute('viewBox'),
            ]);
        }
        $this->assertNotSame($old[2], $new[2]);

        $this->assertSame($old, $this->read('/flag-icons/run-A/v1.0.0/flags/4x3/is.svg'));
        $this->assertSame($new, $this->read('/flag-icons/run-A/v2.0.0/flags/4x3/is.svg'));
        $this->assertSame(
            $new,
            $this->read('/flag-icons/run-A/v2.0.0/flags/4x3/is.svg?version=v1.0.0', ['version' => 'v1.0.0']),
            'Only the path says which file is read',
        );
    }

    public function testAFileBreaksDisappearsAndReturnsWithoutTouchingAnotherCode(): void
    {
        $iceland = '/flag-icons/run-A/v2.0.0/flags/4x3/is.svg';
        $france = '/flag-icons/run-A/v2.0.0/flags/4x3/fr.svg';
        $this->assertSame(self::NOTHING_THERE, $this->read($iceland), 'Nothing lies at an address nobody prepared');
        $this->prepare('run-A', 'v2.0.0', 'is', 'missing');
        $this->assertSame(self::NOTHING_THERE, $this->read($iceland));

        $this->prepare('run-A', 'v2.0.0', 'is', 'valid');
        $this->prepare('run-A', 'v2.0.0', 'fr', 'valid');
        $good = $this->read($iceland);
        $neighbor = $this->read($france);
        $this->assertSame([200, 'image/svg+xml'], [$good[0], $good[1]]);
        $this->assertSame($good, $neighbor, 'A picture is the same for every code');

        $this->prepare('run-A', 'v2.0.0', 'is', 'invalid');
        $broken = $this->read($iceland);
        $this->assertSame([200, 'image/svg+xml'], [$broken[0], $broken[1]]);
        $this->assertStringStartsWith('<svg ', $broken[2]);
        $reported = libxml_use_internal_errors(true);
        $this->assertFalse(new DOMDocument()->loadXML($broken[2]), 'The broken picture is not a document');
        libxml_clear_errors();
        libxml_use_internal_errors($reported);
        $this->assertSame($broken, $this->read($iceland), 'A read does not spend the mode');
        $this->assertSame($neighbor, $this->read($france));

        $this->prepare('run-A', 'v2.0.0', 'is', 'missing');
        $this->assertSame(self::NOTHING_THERE, $this->read($iceland));
        $this->assertSame($neighbor, $this->read($france));

        $this->prepare('run-A', 'v2.0.0', 'is', 'valid');
        $this->assertSame($good, $this->read($iceland));

        $this->prepare('run-A', 'v2.0.0', 'is', 'missing');
        $this->prepare('run-A', 'v2.0.0', 'fr', 'missing');
        $this->assertSame([], $this->stored()['flagIcons'], 'The last file taken away leaves no empty branch');
    }

    public function testADictatedRefusalAnswersOneReadOfItsOwnFile(): void
    {
        $this->prepare('run-A', 'v1.0.0', 'is', 'valid');
        $this->prepare('run-A', 'v2.0.0', 'is', 'valid');
        $new = $this->read('/flag-icons/run-A/v2.0.0/flags/4x3/is.svg');
        foreach (['run-A:v2.0.0:is', 'run-A:v2.0.0:de', 'run-A:v3.0.0:is', 'run-A:v2.0.0:isl'] as $key) {
            Store::pushBehavior(self::ADDRESS, $key, Behavior::fromFields(['status' => 503]));
        }

        $this->assertSame(200, $this->read('/flag-icons/run-A/v1.0.0/flags/4x3/is.svg')[0], 'The other release spends nothing');
        $this->assertSame(self::NOTHING_THERE, $this->read('/flag-icons/run-A/v3.0.0/flags/4x3/is.svg'));
        $this->assertSame(self::NOTHING_THERE, $this->read('/flag-icons/run-A/v2.0.0/flags/4x3/isl.svg'));
        $this->assertSame(
            self::NOTHING_THERE,
            $this->read(self::ADDRESS . '?key=run-A&version=v2.0.0&code=is'),
            'An address whose placeholders were left unfilled names no file',
        );
        $this->assertSame(503, Store::takeBehavior(self::ADDRESS, 'run-A:v3.0.0:is')?->status);
        $this->assertSame(503, Store::takeBehavior(self::ADDRESS, 'run-A:v2.0.0:isl')?->status);

        $this->assertSame(self::REFUSED_ONCE, $this->read('/flag-icons/run-A/v2.0.0/flags/4x3/is.svg'));
        $this->assertSame($new, $this->read('/flag-icons/run-A/v2.0.0/flags/4x3/is.svg'), 'The refusal left the picture as it was');

        $this->assertSame(self::REFUSED_ONCE, $this->read('/flag-icons/run-A/v2.0.0/flags/4x3/de.svg'));
        $this->assertSame(self::NOTHING_THERE, $this->read('/flag-icons/run-A/v2.0.0/flags/4x3/de.svg'));
    }

    public function testForgetIsScopedToTheWholeKeyAndToThisResident(): void
    {
        $this->prepare('run-A', 'v1.0.0', 'is', 'valid');
        $this->prepare('run-A', 'v2.0.0', 'is', 'invalid');
        $this->prepare('run-A', 'v2.0.0', 'fr', 'valid');
        $this->prepare('run-AB', 'v2.0.0', 'is', 'valid');
        $refusal = Behavior::fromFields(['status' => 503]);
        foreach (['run-A:v2.0.0:is', 'run-A:v1.0.0:de', 'run-AB:v2.0.0:is'] as $key) {
            Store::pushBehavior(self::ADDRESS, $key, $refusal);
            Store::pushRelease(self::ADDRESS, $key);
        }
        Store::pushBehavior(self::MODEL, 'run-A:v2.0.0:is', $refusal);
        Store::pushRelease(self::MODEL, 'run-A:v2.0.0:is');
        Store::pushAnswer('run-A', 'local model answer');

        $this->assertSame(['ok' => true], $this->request(self::FORGET, ['key' => 'run-A']));
        $this->assertSame(['ok' => true], $this->request(self::FORGET, ['key' => 'run-A']));

        $stored = $this->stored();
        $this->assertSame(['run-AB' => ['v2.0.0' => ['is' => 'valid']]], $stored['flagIcons']);
        $this->assertSame([
            self::ADDRESS => ['run-AB:v2.0.0:is' => [$refusal->toArray()]],
            self::MODEL => ['run-A:v2.0.0:is' => [$refusal->toArray()]],
        ], $stored['behaviors']);
        $this->assertSame([
            self::ADDRESS => ['run-AB:v2.0.0:is' => 1],
            self::MODEL => ['run-A:v2.0.0:is' => 1],
        ], $stored['releases']);
        $this->assertSame(['run-A' => ['local model answer']], $stored['answers']);

        $this->request(self::FORGET, ['key' => 'run-AB']);
        $stored = $this->stored();
        $this->assertSame([[], [self::MODEL], [self::MODEL]], [
            $stored['flagIcons'],
            array_keys($stored['behaviors']),
            array_keys($stored['releases']),
        ], 'The last key forgotten leaves no empty branch');

        // A key of digits alone comes back from the store as a number; a declaration that named the test but no file is not a file's.
        $this->prepare('2026', 'v1.0.0', 'is', 'valid');
        Store::pushBehavior(self::ADDRESS, '2026:v1.0.0:is', $refusal);
        Store::pushBehavior(self::ADDRESS, '2026', $refusal);
        $this->assertSame(['ok' => true], $this->request(self::FORGET, ['key' => '2026']));
        $stored = $this->stored();
        $this->assertSame([[], [2026]], [$stored['flagIcons'], array_keys($stored['behaviors'][self::ADDRESS])]);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> Route, body, refusal code */
    public static function mistakenRequests(): iterable
    {
        $image = ['key' => 'run-A', 'version' => 'v2.0.0', 'code' => 'is', 'mode' => 'missing'];

        yield 'image: misspelt field before the missing one' => [
            self::IMAGE,
            ['key' => 'run-A', 'version' => 'v2.0.0', 'country' => 'is', 'mode' => 'missing'],
            'FIELD_UNKNOWN',
        ];
        yield 'image: extra field before a bad key' => [self::IMAGE, ['key' => '', 'status' => 503] + $image, 'FIELD_UNKNOWN'];
        yield 'image: missing key before a missing version' => [self::IMAGE, ['code' => 'is', 'mode' => 'missing'], 'KEY_INVALID'];
        yield 'image: empty key' => [self::IMAGE, ['key' => ''] + $image, 'KEY_INVALID'];
        yield 'image: number for a key' => [self::IMAGE, ['key' => 7] + $image, 'KEY_INVALID'];
        yield 'image: key of a behavior for a key of a test' => [self::IMAGE, ['key' => 'run-A:v2.0.0:is'] + $image, 'KEY_INVALID'];
        yield 'image: key with its line break' => [self::IMAGE, ['key' => "run-A\n"] + $image, 'KEY_INVALID'];
        yield 'image: missing version before a bad code' => [
            self::IMAGE,
            ['key' => 'run-A', 'code' => 'IS', 'mode' => 'missing'],
            'VERSION_INVALID',
        ];
        yield 'image: unknown version' => [self::IMAGE, ['version' => 'v3.0.0'] + $image, 'VERSION_INVALID'];
        yield 'image: version without its letter' => [self::IMAGE, ['version' => '2.0.0'] + $image, 'VERSION_INVALID'];
        yield 'image: number for a version' => [self::IMAGE, ['version' => 2] + $image, 'VERSION_INVALID'];
        yield 'image: missing code before a bad mode' => [
            self::IMAGE,
            ['key' => 'run-A', 'version' => 'v2.0.0', 'mode' => 'broken'],
            'CODE_INVALID',
        ];
        yield 'image: code in capitals' => [self::IMAGE, ['code' => 'IS'] + $image, 'CODE_INVALID'];
        yield 'image: three-letter code' => [self::IMAGE, ['code' => 'isl'] + $image, 'CODE_INVALID'];
        yield 'image: number for a code' => [self::IMAGE, ['code' => 42] + $image, 'CODE_INVALID'];
        yield 'image: code with its line break' => [self::IMAGE, ['code' => "is\n"] + $image, 'CODE_INVALID'];
        yield 'image: missing mode' => [self::IMAGE, ['key' => 'run-A', 'version' => 'v2.0.0', 'code' => 'is'], 'MODE_INVALID'];
        yield 'image: unknown mode' => [self::IMAGE, ['mode' => 'broken'] + $image, 'MODE_INVALID'];
        yield 'image: boolean for a mode' => [self::IMAGE, ['mode' => true] + $image, 'MODE_INVALID'];
        yield 'forget: field of another route' => [self::FORGET, ['key' => 'run-A', 'version' => 'v2.0.0'], 'FIELD_UNKNOWN'];
        yield 'forget: missing key' => [self::FORGET, [], 'KEY_INVALID'];
        yield 'forget: key with a space' => [self::FORGET, ['key' => 'run A'], 'KEY_INVALID'];
    }

    /**
     * @param string $path Test route
     * @param array<string, mixed> $body Request with a mistake
     * @param string $error Refusal code the route answers with
     */
    #[DataProvider('mistakenRequests')]
    public function testAMistakenRequestIsRefusedWithItsCodeAndChangesNothing(string $path, array $body, string $error): void
    {
        $this->prepare('run-A', 'v2.0.0', 'is', 'valid');
        $prepared = $this->stored();
        $this->assertSame(['run-A' => ['v2.0.0' => ['is' => 'valid']]], $prepared['flagIcons']);

        $this->assertSame(['ok' => false, 'error' => $error], $this->request($path, $body, 400));

        $this->assertSame($prepared, $this->stored());
    }

    /**
     * @param string $key Key of the test
     * @param string $version Release
     * @param string $code Country code
     * @param string $mode What lies at the address from now on
     */
    private function prepare(string $key, string $version, string $code, string $mode): void
    {
        $this->assertSame(
            ['ok' => true],
            $this->request(self::IMAGE, ['key' => $key, 'version' => $version, 'code' => $code, 'mode' => $mode]),
        );
    }

    /** @return array<string, mixed> Whole state of the gateway as it lies in its file */
    private function stored(): array
    {
        return json_decode((string)file_get_contents('/tmp/stand-gateway-state.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param string $path Test route
     * @param array<string, mixed> $body JSON body
     * @param int $status Expected HTTP status
     * @return array<string, mixed> Decoded JSON response
     */
    private function request(string $path, array $body, int $status = 200): array
    {
        [$answered, $type, $response] = $this->exchange('POST', $path, $body);
        $this->assertSame([$status, 'application/json'], [$answered, $type]);

        return json_decode($response, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param string $address Address of a picture and optional query
     * @param array<string, mixed> $body JSON body, which a read has no use for
     * @return array{int, string, string} Status, content type and the untouched body
     */
    private function read(string $address, array $body = []): array
    {
        return $this->exchange('GET', $address, $body);
    }

    /**
     * Sends one request over a connection of its own and takes everything the gateway answered.
     *
     * @param string $method HTTP method
     * @param string $path Request path and optional query
     * @param array<string, mixed> $body JSON body
     * @return array{int, string, string} Status, content type and body
     */
    private function exchange(string $method, string $path, array $body): array
    {
        $pair = [];
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        $this->sockets = [...$this->sockets, ...$pair];
        $this->assertTrue(socket_set_nonblock($pair[0]));
        $client = new StandGatewayHttpClient($pair[0]);
        $router = new HttpRouter();
        $client->setRouter($router);
        new FlagIconsRoutes()->register(new GatewayRoutes($router, $client));
        $json = json_encode($body, JSON_THROW_ON_ERROR);
        $request = $method . ' ' . $path . " HTTP/1.1\r\nHost: stand-gateway\r\nContent-Type: application/json\r\n"
            . 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json;
        $this->assertSame(strlen($request), socket_write($pair[1], $request));
        $client->read();
        $client->write();

        [$head, $response] = explode("\r\n\r\n", $this->receive($pair[1]), 2);
        $this->assertSame(1, preg_match('/^HTTP\/1\.1 (\d{3}) /', $head, $status));
        $this->assertSame(1, preg_match('/^Content-Type: (.+)\r$/m', $head . "\r\n", $type));

        return [(int)$status[1], $type[1], $response];
    }

    /**
     * @param Socket $peer Caller's socket
     * @return string All bytes available without waiting
     */
    private function receive(Socket $peer): string
    {
        $response = '';
        while (true) {
            $read = [$peer];
            $write = $except = null;
            if (socket_select($read, $write, $except, 0) !== 1) {
                return $response;
            }
            $chunk = socket_read($peer, 65536);
            if ($chunk === '' || $chunk === false) {
                return $response;
            }
            $response .= $chunk;
        }
    }
}
