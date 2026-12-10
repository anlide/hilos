<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\Library;

use Hilos\Auth\Library\DTO\AuthRegistrationHoldMovedSignalData;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\HilosException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The moved hold survives transport, and a frame missing what it names is refused (HIL-2560). */
final class AuthRegistrationHoldMovedSignalDataTest extends TestCase
{
    /** @throws HilosException When a valid transport payload is refused */
    public function testTheMovedHoldSurvivesTransport(): void
    {
        $frame = new AuthRegistrationHoldMovedSignalData('session-token', '+380501234567', 'initiator-ak');

        self::assertEquals($frame, AuthRegistrationHoldMovedSignalData::fromArray($frame->toArray()));
    }

    /**
     * @param string $missing Wire key left out of the payload
     * @throws HilosException The expected refusal
     */
    #[DataProvider('missingKeys')]
    public function testAFrameMissingAKeyIsRefused(string $missing): void
    {
        $payload = new AuthRegistrationHoldMovedSignalData('session-token', 'person@example.test', 'initiator-ak')->toArray();
        unset($payload[$missing]);

        $this->expectException(InvalidFormatException::class);
        AuthRegistrationHoldMovedSignalData::fromArray($payload);
    }

    /** @return array<string, array{string}> Every key the frame cannot mean anything without */
    public static function missingKeys(): array
    {
        return [
            'session' => ['sessionToken'],
            'address' => ['identifier'],
            'connection' => ['initiatorAcceptKey'],
        ];
    }
}
