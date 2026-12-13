<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use PHPUnit\Framework\Assert;

/** Drives the request reader and checks the corresponding frame queued by the gatekeeper. */
final class ModerationRuleActionWireContract
{
    /**
     * @param WireContract $contract The cases for this action
     * @param HilosPageFactory $factory The fixture's real action DTO factory
     * @param string $acceptKey Acting administrator's connection
     * @param ActionPayloadDTO $saved Expected request that commits
     * @param ActionPayloadDTO $refused Expected request the writer refuses
     * @param callable(WebSocketActionSignalDTO, bool): SignalDTO $execute Runs the writer and verifies the persisted result
     */
    public static function prove(
        WireContract $contract,
        HilosPageFactory $factory,
        string $acceptKey,
        ActionPayloadDTO $saved,
        ActionPayloadDTO $refused,
        callable $execute,
    ): void {
        $proofs = [];
        $replies = [];
        foreach (['refused' => $refused, 'saved' => $saved] as $name => $expected) {
            $proofs[$name . '-request'] = static function (WireContractCase $case) use (
                $factory, $acceptKey, $expected, $execute, $name, &$replies,
            ): void {
                $action = $expected->getAction();
                $client = WebSocketClientTestProbe::createSocketless();
                $client->acceptKey = $acceptKey;
                $client->acceptedActions = [$action];
                $client->acceptJson($case->json());

                $signal = Hilos::$sr->getNextQueuedSignal();
                Assert::assertNotNull($signal);
                Assert::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
                Assert::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
                $request = $signal->data;
                Assert::assertSame($acceptKey, $request->acceptKey);
                Assert::assertSame($action, $request->action);
                Assert::assertSame('1', $request->requestId);
                Assert::assertNull(Hilos::$sr->getNextQueuedSignal());
                Assert::assertSame($expected->toArray(), $request->data);
                $dto = $factory->createActionPayloadDTO($request->action, $request->data);
                Assert::assertInstanceOf($expected::class, $dto);
                Assert::assertEquals($expected, $dto);

                $answer = $execute($request, $name === 'saved');
                Assert::assertInstanceOf(WebSocketSignalData::class, $answer->data);
                Assert::assertSame($acceptKey, $answer->data->targetAcceptKey);
                $replies[$name] = WireContractServer::frame($answer);
            };
            $proofs[$name] = static function (WireContractCase $case) use ($name, &$replies): void {
                Assert::assertArrayHasKey($name, $replies, 'The reply follows its request in the sample');
                $case->assertSent($replies[$name]);
            };
        }
        $contract->prove($proofs);
    }
}
