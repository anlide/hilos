<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\API\Router\HttpRouter;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Hilos\AbstractHilosAnalyticsAgent;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\DTO\AnalyticsSessionlessRequestCommandData;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;

/** The probe reads loaded HTTP facts and answers through the command-reply queue. */
final class AnalyticsSessionlessRequestCommandIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    private const string PROBE_ID = '0123456789abcdef0123456789abcdef';

    private const string PATH = '/_hilos-test/analytics/' . self::PROBE_ID;

    private const string IPV4 = '192.0.2.9';

    private const string IPV6 = '2001:db8:0:1::9';

    // Digests of the ASCII identifier, one zero byte, and these network bytes.
    // IPv4: c0000209. IPv6: 20010db8000000010000000000000009.
    private const string IPV4_DIGEST = '1c63fafaf6d20bbfd4ce22e4b702f64b673b00b1f92f55292752d69b74978be9';

    private const string IPV6_DIGEST = '764ee1a07259925d0f954f9d7d20e890ddded24ff94013e71003e02e5dafff2b';

    private const string ZERO_IPV4_DIGEST = 'b89bb0af576b21250c6cb5299572a57a795ab31166aa99d2161379bdd4b297b0';

    private const string NO_ADDRESS_DIGEST = 'd66a1cf445ba646ab92da0b4c381bfd68034e0fc93bb33024f97af37711f5f4c';

    private const array HEADERS = [
        HttpConstants::HEADER_USER_AGENT => 'HilosTest/1.0',
        HttpConstants::HEADER_ACCEPT_LANGUAGE => 'en-US,en;q=0.8',
    ];

    public function testTheUnroutedIpv4GetMatchesOnceItsJournalIsLoaded(): void
    {
        $this->assertResult('absent');

        $this->loadRequest();

        $this->assertResult('match');
    }

    public function testIpv6MatchesItsNetworkBytesAndRejectsADifferentDigest(): void
    {
        $this->loadRequest(ip: self::IPV6);

        $this->assertResult('match', self::IPV6_DIGEST);
        $this->assertResult('mismatch', self::IPV4_DIGEST);
    }

    public function testNeighboringAndCaseVariantPathsDoNotSupplyAProbeRow(): void
    {
        $this->loadRequest('/_hilos-test/analytics/0123456789abcdef0123456789abcdee');
        $this->loadRequest('/_hilos-test/analytics/' . strtoupper(self::PROBE_ID));
        $this->assertResult('absent');

        $this->loadRequest();

        $this->assertResult('match');
    }

    public function testEachWrongOrMissingFactMakesTheExactRowMismatch(): void
    {
        $this->loadRequest();
        $this->assertResult('match');
        $this->loadRequest(self::PATH . '/other', headers: [
            HttpConstants::HEADER_USER_AGENT => 'hilostest/1.0',
            HttpConstants::HEADER_ACCEPT_LANGUAGE => 'en-us,en;q=0.8',
        ]);

        Database::sql(
            'INSERT INTO `hilos_analytics_browser_session` (`session_token`, `first_seen_ts`, `last_seen_ts`) VALUES (?, ?, ?)',
            ['unrelated-test-session', 1, 1],
        );
        $sessionId = Database::lastInsertId();
        Database::sql(
            'SELECT `method`, `status_code`, `browser_session_id`, `ipv4`, HEX(`ipv6`) AS `ipv6_hex`, `user_agent_id`, `accept_language_id`
             FROM `hilos_analytics_api_request` ORDER BY `id`',
        );
        [$original, $other] = Database::rows();

        foreach ([
            'method' => ['method' => HttpConstants::METHOD_POST],
            'method case' => ['method' => 'get'],
            'status' => ['status_code' => HttpConstants::HTTP_OK],
            'missing status' => ['status_code' => null],
            'browser session' => ['browser_session_id' => $sessionId],
            'different IPv4' => ['ipv4' => 3221225994], // 192.0.2.10
            'missing user agent' => ['user_agent_id' => null],
            'user agent case' => ['user_agent_id' => $other['user_agent_id']],
            'missing accept language' => ['accept_language_id' => null],
            'accept language case' => ['accept_language_id' => $other['accept_language_id']],
        ] as $case => $changes) {
            $this->replaceRequestFacts(array_replace($original, $changes));
            $this->assertResult('mismatch', case: $case);
        }

        $this->replaceRequestFacts(array_replace($original, ['ipv6_hex' => '20010db8000000010000000000000009']));
        $this->assertResult('mismatch', self::IPV4_DIGEST, 'both IP families with the matching IPv4 digest');
        $this->assertResult('mismatch', self::IPV6_DIGEST, 'both IP families with the matching IPv6 digest');

        $this->replaceRequestFacts(array_replace($original, ['ipv4' => null]));
        $this->assertResult('mismatch', self::NO_ADDRESS_DIGEST, 'neither IP family');

        $this->replaceRequestFacts(array_replace($original, ['ipv4' => 0]));
        $this->assertResult('match', self::ZERO_IPV4_DIGEST, 'zero is a stored IPv4 address');
    }

    public function testAnIncompleteSecondRowStillCountsAsADuplicateAndReadsLeaveBothRowsInPlace(): void
    {
        $this->loadRequest();
        $this->assertResult('match');
        $this->loadRequest(ip: null, headers: []);

        Database::sql('SELECT * FROM `hilos_analytics_api_request` ORDER BY `id`');
        $before = Database::rows();
        self::assertCount(2, $before);
        self::assertNotNull($before[0]['request_key']);
        self::assertNotNull($before[1]['request_key']);
        self::assertNotSame($before[0]['request_key'], $before[1]['request_key']);

        $this->assertResult('duplicate');
        $this->assertResult('duplicate');

        Database::sql('SELECT * FROM `hilos_analytics_api_request` ORDER BY `id`');
        self::assertSame($before, Database::rows());
    }

    public function testADatabaseReadFailureProducesOneSafeErrorAndOneSafeLog(): void
    {
        $this->loadRequest();
        $this->assertResult('match');
        $agent = new AnalyticsSessionlessRequestProbeAgent();

        Database::sql('RENAME TABLE `hilos_analytics_api_request` TO `probe_api_request_unavailable`');
        try {
            $reply = $this->probe(self::IPV4_DIGEST, $agent);

            self::assertFalse($reply->isOk());
            self::assertSame(['message' => 'Cannot read analytics sessionless request'], $reply->payload);
            self::assertSame(['Cannot read analytics sessionless request'], $agent->errors);
        } finally {
            Database::sql('RENAME TABLE `probe_api_request_unavailable` TO `hilos_analytics_api_request`');
        }
    }

    public function testLostReadConnectionFailsOnceAndTheNextProbeReadsOnAReplacementLink(): void
    {
        $this->loadRequest();
        $primaryIndex = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $readerIndex = 2;
        $config = Database::getConnectionConfig($primaryIndex);
        Database::configure(
            index: $readerIndex,
            host: $config->host,
            user: $config->user,
            password: $config->password,
            database: $config->database,
            port: $config->port,
            charset: $config->charset,
            socket: $config->socket,
        );
        Database::connect($readerIndex);
        $connectionId = (int) Database::sql('SELECT CONNECTION_ID() AS id', index: $readerIndex)->field('id');
        Database::sql('KILL ?', [$connectionId], index: $primaryIndex);

        Database::useConnection($readerIndex);
        try {
            $agent = new AnalyticsSessionlessRequestProbeAgent();
            $reply = $this->probe(self::IPV4_DIGEST, $agent);

            self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
            self::assertSame(['message' => 'Cannot read analytics sessionless request'], $reply->payload);
            self::assertSame(['Cannot read analytics sessionless request'], $agent->errors);
            self::assertFalse(Database::isConnected($readerIndex));

            $this->assertResult('match');
            self::assertNotSame($connectionId, (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));
        } finally {
            Database::useConnection($primaryIndex);
        }
    }

    /**
     * @param string $path Unregistered request path
     * @param ?string $ip Originating address, null when unavailable
     * @param array<string, string> $headers Headers of the anonymous request
     */
    private function loadRequest(string $path = self::PATH, ?string $ip = self::IPV4, array $headers = self::HEADERS): void
    {
        $previousCollector = Hilos::$ac;
        $collector = new AnalyticsCollector();
        Hilos::$ac = $collector;
        try {
            $response = new HttpRouter()->route([
                HttpConstants::REQUEST_KEY_METHOD => HttpConstants::METHOD_GET,
                HttpConstants::REQUEST_KEY_PATH => $path,
                HttpConstants::REQUEST_KEY_HEADERS => $headers,
            ], $ip);
            self::assertIsArray($response);
            self::assertSame(HttpConstants::HTTP_NOT_FOUND, $response[HttpConstants::RESPONSE_KEY_STATUS]);
            $this->loadJournal($collector);
        } finally {
            Hilos::$ac = $previousCollector;
        }
    }

    /** @param array<string, mixed> $facts Column-keyed values for the request fixture */
    private function replaceRequestFacts(array $facts): void
    {
        Database::sql(
            'UPDATE `hilos_analytics_api_request`
             SET `method` = ?, `status_code` = ?, `browser_session_id` = ?, `ipv4` = ?, `ipv6` = UNHEX(?),
                 `user_agent_id` = ?, `accept_language_id` = ?
             WHERE `path` = ?',
            [
                $facts['method'], $facts['status_code'], $facts['browser_session_id'], $facts['ipv4'], $facts['ipv6_hex'],
                $facts['user_agent_id'], $facts['accept_language_id'], self::PATH,
            ],
        );
    }

    /**
     * @param string $result Expected result as it appears on the wire
     * @param string $digest Expected source address digest supplied to the probe
     * @param string $case Optional label for a fixture variation
     */
    private function assertResult(string $result, string $digest = self::IPV4_DIGEST, string $case = ''): void
    {
        $reply = $this->probe($digest);

        self::assertTrue($reply->isOk(), $case);
        self::assertSame(['result' => $result], $reply->payload, $case);
    }

    /**
     * @param string $digest Expected source address digest supplied to the probe
     * @param ?AnalyticsSessionlessRequestProbeAgent $agent Agent whose errors the case may inspect
     * @return CommandReplyDTO The only reply, correlated with the command request
     */
    private function probe(string $digest, ?AnalyticsSessionlessRequestProbeAgent $agent = null): CommandReplyDTO
    {
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        $payload = ['probeId' => self::PROBE_ID, 'expectedIpSha256' => $digest];
        $request = new CommandRequestDTO(
            'sessionless-probe',
            CliCommands::ANALYTICS_TEST_SESSIONLESS_REQUEST,
            $payload,
            parsedPayload: AnalyticsSessionlessRequestCommandData::fromArray($payload),
        );
        ($agent ?? new AnalyticsSessionlessRequestProbeAgent())->onSignalCommand($request, '', '');

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::COMMAND_REPLY, $signal->signalType->getType());
        self::assertSame($request->correlationId, $signal->signalName->getName());
        self::assertInstanceOf(CommandReplyDTO::class, $signal->data);
        self::assertSame($request->correlationId, $signal->data->correlationId);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $signal->data;
    }
}

/** The reply uses the real queue and the test captures the agent's log entries. */
final class AnalyticsSessionlessRequestProbeAgent extends AbstractHilosAnalyticsAgent
{
    /** @var list<string> Read failures logged during the probe */
    public array $errors = [];

    /** @param string $message Error text to capture */
    protected function logAgentError(string $message): void
    {
        $this->errors[] = $message;
    }
}
