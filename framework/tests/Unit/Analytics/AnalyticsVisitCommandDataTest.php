<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Closure;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Exception\InvalidCommandPayloadException;
use Hilos\Core\Agent\Hilos\AbstractHilosAnalyticsAgent;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\Analytics\AnalyticsVisitExpectedAction;
use Hilos\Core\Analytics\AnalyticsVisitProbeResult;
use Hilos\Core\Analytics\AnalyticsVisitPublication;
use Hilos\Core\Analytics\DTO\AnalyticsVisitCommandData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalRouter;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Command\TestOnlyCommandRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnalyticsVisitCommandDataTest extends TestCase
{
    private const string ENTRY_KEY = '0123456789abcdef0123456789abcdef';
    private const string SECOND_ENTRY_KEY = 'fedcba9876543210fedcba9876543210';
    private const string EXPECTED_INVALID_PROBE = 'Invalid analytics visit probe';
    private const string EXPECTED_CANNOT_READ = 'Cannot read analytics visit';

    private const array ACTION = [
        'entryKey' => self::ENTRY_KEY,
        'actionName' => 'Save_Item: v2',
        'occurrence' => 1,
    ];

    private const array PROBE = [
        'afterGeneration' => 0,
        'actions' => [self::ACTION],
    ];

    public function testTheInheritedRouteHydratesAProbeWithoutAReceiptAddress(): void
    {
        $command = AnalyticsCommandConstants::TEST_VISIT;
        self::assertSame('test:analytics:visit', $command);
        self::assertTrue(TestOnlyCommandRegistry::isTestOnly($command));
        self::assertSame(HilosAgentType::HILOS_ANALYTICS, AnalyticsVisitCommandTestHilos::getCommandAgentRoutes()[$command]);
        self::assertSame(AnalyticsVisitCommandData::class, AnalyticsVisitCommandTestHilos::getCommandDtoRoutes()[$command]);
        self::assertArrayNotHasKey($command, AnalyticsVisitCommandTestHilos::getCommandAddressRoutes());
        self::assertSame([
            HilosDbContext::analyticsVisitHeads,
            HilosDbContext::analyticsVisitSnapshots,
            HilosDbContext::analyticsVisitEvents,
        ], AnalyticsVisitCommandTestAgent::readDbCollections());

        $payload = [
            'afterGeneration' => 7,
            'actions' => [
                self::ACTION,
                [
                    'entryKey' => self::SECOND_ENTRY_KEY,
                    'actionName' => 'Confirm_Item',
                    'occurrence' => 2,
                ],
            ],
        ];
        $request = new CommandRequestDTO('visit-probe', $command, array_reverse($payload, true));
        $router = new AnalyticsVisitCommandTestRouter();
        self::assertSame([], $router->commandReceiptAddress($command, $request));
        $parsed = $router->createCommandPayloadDTO($command, CommandRequestDTO::fromJson($request->toJson()));
        self::assertSame($request->correlationId, $parsed->correlationId);
        self::assertSame($request->toArray(), $parsed->toArray());
        self::assertInstanceOf(AnalyticsVisitCommandData::class, $parsed->parsedPayload);
        self::assertSame($payload, $parsed->parsedPayload->toArray());
        self::assertSame($payload, AnalyticsVisitCommandData::fromJson($parsed->parsedPayload->toJson())->toArray());

        try {
            $router->createCommandPayloadDTO($command, new CommandRequestDTO('bad-visit-probe', $command, [
                'afterGeneration' => 0,
                'actions' => [self::ACTION + ['unexpectedFixtureField' => 'unexpected fixture value']],
            ]));
            self::fail('A malformed visit probe passed router hydration');
        } catch (InvalidCommandPayloadException $e) {
            self::assertInstanceOf(InvalidFormatException::class, $e->getPrevious());
            self::assertSame(self::EXPECTED_INVALID_PROBE, $e->getPrevious()->getMessage());
            foreach ([self::ENTRY_KEY, 'Save_Item', 'unexpectedFixtureField', 'unexpected fixture value'] as $example) {
                self::assertStringNotContainsString($example, $e->getMessage());
            }
        }
    }

    public function testAcceptsBoundaryProbesRoundtripsAndProbeResults(): void
    {
        $minPayload = [
            'afterGeneration' => 0,
            'actions' => [[
                'entryKey' => self::ENTRY_KEY,
                'actionName' => 'a',
                'occurrence' => 1,
            ]],
        ];
        $minFromArray = AnalyticsVisitCommandData::fromArray(array_reverse($minPayload, true));
        self::assertSame(0, $minFromArray->afterGeneration);
        self::assertCount(1, $minFromArray->actions);
        self::assertSame($minPayload, $minFromArray->toArray());
        self::assertSame($minPayload, AnalyticsVisitCommandData::fromJson($minFromArray->toJson())->toArray());
        self::assertSame(
            $minPayload['actions'][0],
            AnalyticsVisitExpectedAction::fromJson($minFromArray->actions[0]->toJson())->toArray(),
        );

        $exactHundredChars = str_repeat('é', 100);
        $maxActions = [
            [
                'entryKey' => self::ENTRY_KEY,
                'actionName' => $exactHundredChars,
                'occurrence' => 500,
            ],
            [
                'entryKey' => self::SECOND_ENTRY_KEY,
                'actionName' => $exactHundredChars,
                'occurrence' => 500,
            ],
        ];
        for ($i = 1; $i <= 14; ++$i) {
            $maxActions[] = [
                'entryKey' => self::ENTRY_KEY,
                'actionName' => 'Action_' . $i . ':Case',
                'occurrence' => $i,
            ];
        }
        $maxPayload = [
            'afterGeneration' => 9007199254740991,
            'actions' => $maxActions,
        ];
        $maxFromJson = AnalyticsVisitCommandData::fromJson(json_encode($maxPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        self::assertSame(9007199254740991, $maxFromJson->afterGeneration);
        self::assertCount(16, $maxFromJson->actions);
        self::assertSame($maxPayload, $maxFromJson->toArray());
        self::assertSame($maxPayload, AnalyticsVisitCommandData::fromArray($maxFromJson->toArray())->toArray());

        $waiting = AnalyticsVisitProbeResult::waiting();
        self::assertSame([
            'state' => AnalyticsVisitPublication::WAITING,
            'browserSessionId' => null,
            'visitNo' => null,
            'publishedGeneration' => null,
            'matchedActionCount' => 0,
        ], $waiting->toArray());

        foreach ([
            [1, 1, 1, 1],
            [9007199254740991, 9007199254740991, 9007199254740991, 16],
        ] as [$sessionId, $visitNo, $publishedGeneration, $matchedActionCount]) {
            $ready = AnalyticsVisitProbeResult::ready($sessionId, $visitNo, $publishedGeneration, $matchedActionCount);
            self::assertSame([
                'state' => AnalyticsVisitPublication::READY,
                'browserSessionId' => $sessionId,
                'visitNo' => $visitNo,
                'publishedGeneration' => $publishedGeneration,
                'matchedActionCount' => $matchedActionCount,
            ], $ready->toArray());
        }

        foreach ([
            [0, 1, 1, 1],
            [-1, 1, 1, 1],
            [9007199254740992, 1, 1, 1],
            [1, 0, 1, 1],
            [1, -1, 1, 1],
            [1, 9007199254740992, 1, 1],
            [1, 1, 0, 1],
            [1, 1, -1, 1],
            [1, 1, 9007199254740992, 1],
            [1, 1, 1, 0],
            [1, 1, 1, -1],
            [1, 1, 1, 17],
        ] as [$sessionId, $visitNo, $publishedGeneration, $matchedActionCount]) {
            try {
                AnalyticsVisitProbeResult::ready($sessionId, $visitNo, $publishedGeneration, $matchedActionCount);
                self::fail('An impossible probe result boundary was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertSame(self::EXPECTED_CANNOT_READ, $e->getMessage());
            }
        }
    }

    /** @return iterable<string, array{array<string, mixed>|string|Closure(): mixed}> Invalid probe examples */
    public static function malformed(): iterable
    {
        yield 'missing afterGeneration' => [['actions' => [self::ACTION]]];
        yield 'missing actions' => [['afterGeneration' => 0]];
        yield 'extra root field' => [self::PROBE + ['unexpectedFixtureField' => 'unexpected fixture value']];
        yield 'renamed root field' => [['unexpectedFixtureField' => 0, 'actions' => [self::ACTION]]];
        yield 'negative afterGeneration' => [['afterGeneration' => -1, 'actions' => [self::ACTION]]];
        yield 'afterGeneration above safe integer' => [['afterGeneration' => 9007199254740992, 'actions' => [self::ACTION]]];
        yield 'string afterGeneration' => [['afterGeneration' => '0', 'actions' => [self::ACTION]]];
        yield 'float afterGeneration' => [['afterGeneration' => 0.0, 'actions' => [self::ACTION]]];
        yield 'fractional afterGeneration' => [['afterGeneration' => 1.5, 'actions' => [self::ACTION]]];
        yield 'boolean afterGeneration' => [['afterGeneration' => true, 'actions' => [self::ACTION]]];
        yield 'null afterGeneration' => [['afterGeneration' => null, 'actions' => [self::ACTION]]];
        yield 'empty actions list' => [['afterGeneration' => 0, 'actions' => []]];
        yield 'seventeen distinct actions' => [[
            'afterGeneration' => 0,
            'actions' => array_map(
                static fn (int $i): array => [
                    'entryKey' => self::ENTRY_KEY,
                    'actionName' => 'Save_Item_' . $i,
                    'occurrence' => 1,
                ],
                range(1, 17),
            ),
        ]];
        yield 'duplicate expected triple' => [['afterGeneration' => 0, 'actions' => [self::ACTION, self::ACTION]]];
        yield 'non-list actions array' => [['afterGeneration' => 0, 'actions' => [1 => self::ACTION]]];
        yield 'non-array actions value' => [['afterGeneration' => 0, 'actions' => 'Save_Item']];
        yield 'non-array action element' => [['afterGeneration' => 0, 'actions' => ['Save_Item']]];
        yield 'missing entryKey in action' => [['afterGeneration' => 0, 'actions' => [array_diff_key(self::ACTION, ['entryKey' => null])]]];
        yield 'missing actionName in action' => [['afterGeneration' => 0, 'actions' => [array_diff_key(self::ACTION, ['actionName' => null])]]];
        yield 'missing occurrence in action' => [['afterGeneration' => 0, 'actions' => [array_diff_key(self::ACTION, ['occurrence' => null])]]];
        yield 'extra action field' => [
            ['afterGeneration' => 0, 'actions' => [self::ACTION + ['unexpectedFixtureField' => 'unexpected fixture value']]],
        ];
        yield 'renamed action field' => [[
            'afterGeneration' => 0,
            'actions' => [array_diff_key(self::ACTION, ['occurrence' => null]) + ['unexpectedFixtureField' => 1]],
        ]];
        yield 'short entryKey' => [['afterGeneration' => 0, 'actions' => [['entryKey' => '0123456789abcdef0123456789abcde'] + self::ACTION]]];
        yield 'uppercase entryKey' => [['afterGeneration' => 0, 'actions' => [['entryKey' => strtoupper(self::ENTRY_KEY)] + self::ACTION]]];
        yield 'non-hex entryKey' => [['afterGeneration' => 0, 'actions' => [['entryKey' => str_repeat('g', 32)] + self::ACTION]]];
        yield 'numeric entryKey' => [['afterGeneration' => 0, 'actions' => [['entryKey' => 123] + self::ACTION]]];
        yield 'empty actionName' => [['afterGeneration' => 0, 'actions' => [['actionName' => ''] + self::ACTION]]];
        yield 'spaces-only actionName' => [['afterGeneration' => 0, 'actions' => [['actionName' => '   '] + self::ACTION]]];
        yield 'tab-and-newline actionName' => [['afterGeneration' => 0, 'actions' => [['actionName' => "\t\n"] + self::ACTION]]];
        yield 'unicode-whitespace actionName' => [['afterGeneration' => 0, 'actions' => [['actionName' => "\u{00A0}"] + self::ACTION]]];
        yield 'actionName above 100 chars' => [['afterGeneration' => 0, 'actions' => [['actionName' => str_repeat('é', 101)] + self::ACTION]]];
        yield 'invalid utf8 actionName' => [['afterGeneration' => 0, 'actions' => [['actionName' => "\xFF"] + self::ACTION]]];
        yield 'numeric actionName' => [['afterGeneration' => 0, 'actions' => [['actionName' => 42] + self::ACTION]]];
        yield 'zero occurrence' => [['afterGeneration' => 0, 'actions' => [['occurrence' => 0] + self::ACTION]]];
        yield 'negative occurrence' => [['afterGeneration' => 0, 'actions' => [['occurrence' => -1] + self::ACTION]]];
        yield 'occurrence above 500' => [['afterGeneration' => 0, 'actions' => [['occurrence' => 501] + self::ACTION]]];
        yield 'string occurrence' => [['afterGeneration' => 0, 'actions' => [['occurrence' => '1'] + self::ACTION]]];
        yield 'float occurrence' => [['afterGeneration' => 0, 'actions' => [['occurrence' => 1.0] + self::ACTION]]];
        yield 'fractional occurrence' => [['afterGeneration' => 0, 'actions' => [['occurrence' => 1.5] + self::ACTION]]];
        yield 'boolean occurrence' => [['afterGeneration' => 0, 'actions' => [['occurrence' => true] + self::ACTION]]];
        yield 'JSON list at root' => ['[]'];
        yield 'JSON null at root' => ['null'];
        yield 'malformed JSON' => ['{'];
        yield 'JSON object with numeric key instead of actions list' => [
            json_encode(['afterGeneration' => 0, 'actions' => (object)[self::ACTION]], JSON_THROW_ON_ERROR),
        ];
        yield 'JSON list instead of action object' => [
            '{"afterGeneration":0,"actions":[["' . self::ENTRY_KEY . '","Save_Item: v2",1]]}',
        ];
        yield 'JSON empty list as action element' => ['{"afterGeneration":0,"actions":[[]]}'];
        yield 'JSON whole float afterGeneration' => [
            '{"afterGeneration":0.0,"actions":[{"entryKey":"' . self::ENTRY_KEY . '","actionName":"Save_Item: v2","occurrence":1}]}',
        ];
        yield 'JSON whole float occurrence' => [
            '{"afterGeneration":0,"actions":[{"entryKey":"' . self::ENTRY_KEY . '","actionName":"Save_Item: v2","occurrence":1.0}]}',
        ];
        yield 'JSON extra root field' => [
            '{"afterGeneration":0,"actions":[{"entryKey":"' . self::ENTRY_KEY
            . '","actionName":"Save_Item: v2","occurrence":1}],"unexpectedFixtureField":"unexpected fixture value"}',
        ];
        yield 'JSON list passed to expected action reader' => [
            static fn (): AnalyticsVisitExpectedAction => AnalyticsVisitExpectedAction::fromJson('[]'),
        ];
        yield 'constructor rejects non-expected-action entry' => [
            static fn (): AnalyticsVisitCommandData => new AnalyticsVisitCommandData(0, ['not-an-action']),
        ];
    }

    /** @param array<string, mixed>|string|Closure(): mixed $payload Invalid probe input or constructor call */
    #[DataProvider('malformed')]
    public function testRefusesInvalidProbesWithoutEchoingTheExample(array|string|Closure $payload): void
    {
        try {
            if ($payload instanceof Closure) {
                $payload();
            } elseif (is_string($payload)) {
                AnalyticsVisitCommandData::fromJson($payload);
            } else {
                AnalyticsVisitCommandData::fromArray($payload);
            }
        } catch (InvalidFormatException $e) {
            self::assertSame(self::EXPECTED_INVALID_PROBE, $e->getMessage());
            foreach ([
                self::ENTRY_KEY,
                strtoupper(self::ENTRY_KEY),
                'Save_Item',
                'unexpectedFixtureField',
                'unexpected fixture value',
                'ééé',
                'gggg',
            ] as $example) {
                self::assertStringNotContainsString($example, $e->getMessage());
            }

            return;
        }

        self::fail('An invalid analytics visit probe example was accepted');
    }
}

final class AnalyticsVisitCommandTestAgent extends AbstractHilosAnalyticsAgent
{
}

abstract class AnalyticsVisitCommandTestHilos extends Hilos
{
    public const array AGENTS = [HilosAgentType::HILOS_ANALYTICS => [AgentRegistryKey::WORKER => AnalyticsVisitCommandTestAgent::class]];
}

final class AnalyticsVisitCommandTestRouter extends SignalRouter
{
    /** @return class-string<Hilos> Facade with the inherited analytics visit probe declaration */
    protected function hilosClass(): string
    {
        return AnalyticsVisitCommandTestHilos::class;
    }
}
