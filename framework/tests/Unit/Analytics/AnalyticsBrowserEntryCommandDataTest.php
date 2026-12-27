<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Exception\InvalidCommandPayloadException;
use Hilos\Core\Agent\Hilos\AbstractHilosAnalyticsAgent;
use Hilos\Core\Analytics\DTO\AnalyticsBrowserEntryCommandData;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnalyticsBrowserEntryCommandDataTest extends TestCase
{
    private const array PROBE = [
        'entryKeys' => ['0123456789abcdef0123456789abcdef'],
        'referrerDomain' => 'news.example',
        'utmSource' => 'Newsletter',
        'utmMedium' => 'Email',
        'utmCampaign' => 'Café',
        'utmTerm' => null,
        'utmContent' => 'Sidebar',
    ];

    public function testTheInheritedRouteHydratesAProbeWithoutAReceiptAddress(): void
    {
        $command = CliCommands::ANALYTICS_TEST_BROWSER_ENTRY;
        self::assertSame(HilosAgentType::HILOS_ANALYTICS, AnalyticsBrowserEntryCommandTestHilos::getCommandAgentRoutes()[$command]);
        self::assertSame(AnalyticsBrowserEntryCommandData::class, AnalyticsBrowserEntryCommandTestHilos::getCommandDtoRoutes()[$command]);
        self::assertArrayNotHasKey($command, AnalyticsBrowserEntryCommandTestHilos::getCommandAddressRoutes());

        $payload = self::PROBE;
        $payload['entryKeys'][] = 'fedcba9876543210fedcba9876543210';
        $payload['entryKeys'][] = $payload['entryKeys'][0];
        $request = new CommandRequestDTO('entry-probe', $command, array_reverse($payload, true));
        $router = new AnalyticsBrowserEntryCommandTestRouter();
        self::assertSame([], $router->commandReceiptAddress($command, $request));
        $parsed = $router->createCommandPayloadDTO($command, CommandRequestDTO::fromJson($request->toJson()));
        self::assertSame($request->correlationId, $parsed->correlationId);
        self::assertInstanceOf(AnalyticsBrowserEntryCommandData::class, $parsed->parsedPayload);
        self::assertSame($payload, $parsed->parsedPayload->toArray());
        self::assertSame($payload, AnalyticsBrowserEntryCommandData::fromJson($parsed->parsedPayload->toJson())->toArray());
    }

    public function testAcceptsOneOrSixteenKeysWithAllSixSourceFieldsNull(): void
    {
        foreach ([1, 16] as $count) {
            $payload = [
                'entryKeys' => array_fill(0, $count, self::PROBE['entryKeys'][0]),
                'referrerDomain' => null,
                'utmSource' => null,
                'utmMedium' => null,
                'utmCampaign' => null,
                'utmTerm' => null,
                'utmContent' => null,
            ];
            self::assertSame($payload, AnalyticsBrowserEntryCommandData::fromArray($payload)->toArray());
        }
    }

    /** @return iterable<string, array{array<string, mixed>|string}> Invalid examples for the two parsing paths */
    public static function malformed(): iterable
    {
        yield 'empty list' => [['entryKeys' => []] + self::PROBE];
        yield 'seventeen entries before counting repeats' => [['entryKeys' => array_fill(0, 17, self::PROBE['entryKeys'][0])] + self::PROBE];
        yield 'array with a missing list index' => [['entryKeys' => [1 => self::PROBE['entryKeys'][0]]] + self::PROBE];
        yield 'short key' => [['entryKeys' => ['abc']] + self::PROBE];
        yield 'second key copied incompletely' => [['entryKeys' => [self::PROBE['entryKeys'][0], 'fedcba9876543210fedcba987654321']] + self::PROBE];
        yield 'uppercase key' => [['entryKeys' => [strtoupper(self::PROBE['entryKeys'][0])]] + self::PROBE];
        yield 'numeric key' => [['entryKeys' => [123]] + self::PROBE];
        yield 'omitted nullable field' => [array_diff_key(self::PROBE, ['utmTerm' => null])];
        yield 'extra field' => [self::PROBE + ['unexpectedFixtureField' => 'unexpected fixture value']];
        yield 'renamed nullable field' => [array_diff_key(self::PROBE, ['utmTerm' => null]) + ['unexpectedFixtureField' => null]];
        yield 'non-string source' => [['utmTerm' => true] + self::PROBE];
        yield 'empty label' => [['utmCampaign' => ''] + self::PROBE];
        yield 'untrimmed label' => [['utmMedium' => ' Email '] + self::PROBE];
        yield 'long label' => [['utmContent' => str_repeat('é', 256)] + self::PROBE];
        yield 'invalid domain' => [['referrerDomain' => 'news .example'] + self::PROBE];
        yield 'noncanonical domain' => [['referrerDomain' => 'News.example'] + self::PROBE];
        yield 'object instead of JSON list' => [json_encode(['entryKeys' => (object)self::PROBE['entryKeys']] + self::PROBE)];
        yield 'JSON list instead of a command object' => ['[]'];
    }

    /** @param array<string, mixed>|string $payload Invalid probe */
    #[DataProvider('malformed')]
    public function testRefusesInvalidProbesWithoutEchoingTheExample(array|string $payload): void
    {
        try {
            if (is_string($payload)) {
                AnalyticsBrowserEntryCommandData::fromJson($payload);
            } else {
                $request = new CommandRequestDTO('bad-entry-probe', CliCommands::ANALYTICS_TEST_BROWSER_ENTRY, $payload);
                new AnalyticsBrowserEntryCommandTestRouter()->createCommandPayloadDTO($request->command, $request);
            }
        } catch (InvalidCommandPayloadException | InvalidFormatException $e) {
            if (is_array($payload)) {
                self::assertInstanceOf(InvalidCommandPayloadException::class, $e);
                self::assertInstanceOf(InvalidFormatException::class, $e->getPrevious());
            }
            foreach ([...self::PROBE['entryKeys'], 'ABCDEF', 'Newsletter', 'Café', 'Sidebar', 'Email', 'example', 'unexpectedFixtureField',
                'unexpected fixture value', 'ééé'] as $example) {
                self::assertStringNotContainsString($example, $e->getMessage());
            }

            return;
        }

        self::fail('An invalid browser entry example was accepted');
    }
}

final class AnalyticsBrowserEntryCommandTestAgent extends AbstractHilosAnalyticsAgent
{
}

abstract class AnalyticsBrowserEntryCommandTestHilos extends Hilos
{
    public const array AGENTS = [HilosAgentType::HILOS_ANALYTICS => [AgentRegistryKey::WORKER => AnalyticsBrowserEntryCommandTestAgent::class]];
}

final class AnalyticsBrowserEntryCommandTestRouter extends SignalRouter
{
    /** @return class-string<Hilos> Facade with the inherited analytics command declaration */
    protected function hilosClass(): string
    {
        return AnalyticsBrowserEntryCommandTestHilos::class;
    }
}
