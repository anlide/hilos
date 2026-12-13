<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\Flow;

use Hilos\Auth\Flow\DTO\AuthConvergeSignalData;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuthConvergeSignalDataTest extends TestCase
{
    public function testRoundtripKeepsTheServerWordsAndTarget(): void
    {
        $frame = new AuthConvergeSignalData(
            'waiting-tab',
            'ada@example.com',
            'identifier',
            'login',
            'A notice chosen by the server, including Unicode: déjà vu.',
            'identifier_taken',
        );

        self::assertSame('waiting-tab', $frame->getAcceptKey());
        self::assertSame([
            'acceptKey' => 'waiting-tab',
            'identifier' => 'ada@example.com',
            'step' => 'identifier',
            'intent' => 'login',
            'message' => 'A notice chosen by the server, including Unicode: déjà vu.',
            'code' => 'identifier_taken',
        ], $frame->toArray());
        self::assertEquals($frame, AuthConvergeSignalData::fromArray($frame->toArray()));
    }

    /** Encodes the addressed notice and the quiet move through the daemon. */
    public function testSendsTheConvergeWireContract(): void
    {
        WireContract::read('frame/hilos_auth_converge.json')->prove([
            'with-message' => static fn (WireContractCase $case) => $case->assertSent(self::convergeFrame(new AuthConvergeSignalData(
                'waiting-tab',
                'ada@example.com',
                'identifier',
                'login',
                'A notice chosen by the server, including Unicode: déjà vu.',
                'identifier_taken',
            ))),
            'quiet-move' => static fn (WireContractCase $case) => $case->assertSent(self::convergeFrame(
                new AuthConvergeSignalData('waiting-tab', 'ada@example.com', 'done', 'register', null),
            )),
        ]);
    }

    public function testQuietMovementWritesNullWordsAndStillOmitsCode(): void
    {
        $frame = new AuthConvergeSignalData('waiting-tab', 'ada@example.com', 'done', 'register', null);

        self::assertSame([
            'acceptKey' => 'waiting-tab',
            'identifier' => 'ada@example.com',
            'step' => 'done',
            'intent' => 'register',
            'message' => null,
        ], $frame->toArray());
        self::assertEquals($frame, AuthConvergeSignalData::fromArray($frame->toArray()));
    }

    /**
     * @param array<string, mixed> $messageField Missing or mistyped required message
     */
    #[DataProvider('malformedMessages')]
    public function testMalformedMessageIsRefused(array $messageField): void
    {
        $this->expectException(InvalidFormatException::class);

        AuthConvergeSignalData::fromArray([
            'acceptKey' => 'waiting-tab',
            'identifier' => 'ada@example.com',
            'step' => 'identifier',
            'intent' => 'login',
            'code' => 'identifier_taken',
        ] + $messageField);
    }

    /** @return array<string, array{array<string, mixed>}> Invalid message fields */
    public static function malformedMessages(): array
    {
        return [
            'missing' => [[]],
            'integer' => [['message' => 42]],
            'boolean' => [['message' => false]],
            'array' => [['message' => []]],
        ];
    }

    /**
     * @param AuthConvergeSignalData $data Notice addressed to a waiting tab
     * @return string The daemon's text for the session holder's browser signal
     */
    private static function convergeFrame(AuthConvergeSignalData $data): string
    {
        return WireContractServer::frame(new SignalDTO(
            new SignalSource(SignalSource::AGENT, type: HilosAgentType::HILOS_SESSIONS_LIBRARY),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(HilosSignalConstants::HILOS_AUTH_CONVERGE),
            new WebSocketSignalData(data: $data, targetAcceptKey: $data->getAcceptKey()),
        ));
    }
}
