<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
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
                $request = WireContractServer::receiveAction($case->json(), $acceptKey, [$action]);
                Assert::assertSame($action, $request->action);
                Assert::assertSame('1', $request->requestId);
                Assert::assertSame($expected->toArray(), $request->data);
                $dto = $factory->createActionPayloadDTO($request->action, $request->data);
                Assert::assertInstanceOf($expected::class, $dto);
                Assert::assertEquals($expected, $dto);

                $answer = $execute($request, $name === 'saved');
                $replies[$name] = WireContractServer::addressed($answer, $acceptKey);
            };
            $proofs[$name] = static function (WireContractCase $case) use ($name, &$replies): void {
                Assert::assertArrayHasKey($name, $replies, 'The reply follows its request in the sample');
                $case->assertSent($replies[$name]);
            };
        }
        $contract->prove($proofs);
    }
}
