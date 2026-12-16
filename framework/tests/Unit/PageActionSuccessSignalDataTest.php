<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Router\WebSocketEnvelopeAware;
use PHPUnit\Framework\TestCase;

final class PageActionSuccessSignalDataTest extends TestCase
{
    public function testRoundtripPreservesTheSuccessMessage(): void
    {
        $original = new PageActionSuccessSignalData('moderator_piece_update', 'req-3', 'Piece approved.');
        $restored = PageActionSuccessSignalData::fromArray($original->toArray());

        $this->assertSame('Piece approved.', $restored->message);
    }

    public function testRoundtripPreservesSuccessMarkerAndRequestId(): void
    {
        $original = new PageActionSuccessSignalData('moderator_piece_update', 'req-3');
        $restored = PageActionSuccessSignalData::fromArray($original->toArray());

        $this->assertInstanceOf(WebSocketEnvelopeAware::class, $restored);
        $this->assertSame('success', $restored->getEnvelopeOutcome());
        $this->assertSame('req-3', $restored->getEnvelopeRequestId());
        $this->assertNull($restored->getEnvelopeTime());
    }

    public function testMessageAndReplyCoexist(): void
    {
        $data = new PageActionSuccessSignalData(
            'moderator_piece_update',
            'req-3',
            'Piece approved.',
            ['token' => 'abc'],
        );

        $this->assertSame([
            'action' => 'moderator_piece_update',
            'requestId' => 'req-3',
            'message' => 'Piece approved.',
            'reply' => ['token' => 'abc'],
        ], $data->toArray());
    }

    public function testRoundtripPreservesTheDomainReply(): void
    {
        $original = new PageActionSuccessSignalData(
            'moderator_piece_update',
            'req-3',
            'Piece approved.',
            ['token' => 'abc'],
        );
        $restored = PageActionSuccessSignalData::fromArray($original->toArray());

        $this->assertSame(['token' => 'abc'], $restored->reply);
        $this->assertSame('Piece approved.', $restored->message);
    }
}
