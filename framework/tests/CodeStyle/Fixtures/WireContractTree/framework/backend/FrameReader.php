<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend;

use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\Socket\WebSocket\WebSocketFrameDTO;

/**
 * Stands in for the production reader of JSON, text and binary frames from the browser.
 */
class FrameReader
{
    private const int OPCODE_BINARY = 2;

    private string $fragmentedPayload = '';

    /**
     * @param string $type Type of the frame read off the socket
     */
    protected function onFrame(string $type): void
    {
        switch ($type) {
            case WireNames::PING:
                $this->accept();
                break;
            case WireNames::PONG: {
                $this->accept();
                break;
            }
            case 'raw':
                break;
            default:
                $this->onUnknownFrame($type);
        }
    }

    /**
     * @param string $type Type no label read
     */
    protected function onUnknownFrame(string $type): void
    {
    }

    /**
     * @param WebSocketFrameDTO $frame Frame read off the socket
     * @param string $fragment Text already buffered elsewhere
     * @param object $preview An independent payload used by the preview
     */
    private function handleFrame(WebSocketFrameDTO $frame, string $fragment, object $preview): void
    {
        $opcode = $frame->opcode;
        switch ($opcode) {
            case self::OPCODE_BINARY:
                $this->onFrameBinary($frame->payload);
                return;
        }

        if (($frame->payload) === (WireNames::BEAT)) {
            $this->sendPong('');
        } elseif (WireNames::KNOCK === $frame->payload) {
            $this->accept();
        } elseif ($frame->payload === 'hello' || $frame->payload !== WireNames::BLANK) {
            $this->accept();
        } elseif ($frame->payload == WireNames::TAP) {
            $this->accept();
        } elseif (WireNames::NUDGE != $frame->payload) {
            $this->accept();
        } else {
            $this->onFrame($frame->payload);
        }

        if (!$frame->fin) {
            $this->fragmentedPayload = ($frame->payload);
        } else {
            $this->fragmentedPayload .= $frame->payload;
            $payload = $this->fragmentedPayload;
            $this->fragmentedPayload = '';
            $this->onFrame($payload);
            $this->onFrameBinary($payload);
        }
        $this->sendPong($frame->payload);
        if (in_array($preview->payload, [WireNames::BEAT], true)) {
            $this->accept();
        }

        switch (
            $frame->payload
        ) {
            case WireNames::KNOCK:
                $this->accept();
                break;
        }
        $known = match (trim($frame->payload)) {
            WireNames::TAP => true,
            default => false,
        };
        if ($known && in_array($frame->payload, [WireNames::BEAT], true)) {
            $this->accept();
        }
        if (trim($frame->payload) === WireNames::NUDGE) {
            $this->accept();
        }

        $text = $frame->payload;
        switch ($text) {
            case WireNames::KNOCK:
                $this->accept();
                break;
        }
        $this->readPreview($frame);
        $reference = &$frame->payload;
        $buffer = $fragment . $frame->payload;

        $loopText = $fragment;
        for ($i = 0; $i < 2; $i++) {
            if (in_array($loopText, [WireNames::TAP], true)) {
                $this->accept();
            }
            $loopText = $frame->payload;
        }

        $final = (int) $frame->fin;
        $prefix = $final ? 'previous fragment' : '';
        $reader = $this;
        $reader->refreshFinal($final);
        $part = $final ? $frame->payload : $fragment;
        $received = $prefix . $part;
        if (in_array($received, [WireNames::TAP], true)) {
            $this->accept();
        }

        $final = (int) $frame->fin;
        $prefix = $final ? 'previous fragment' : '';
        $part = $final ? $frame->payload : $this->refreshFinalAndReturnFragment($final, $fragment);
        $received = $prefix . $part;
        if (in_array($received, [WireNames::TAP], true)) {
            $this->accept();
        }

        $a = 'a';
        $b = 'b';
        [$first, $second, $third, $fourth] = $preview->fragmentChoices;
        $prefix = ($first ? $a : $b) . ($second ? $a : $b) . ($third ? $a : $b) . ($fourth ? $a : $b);
        $combined = $prefix . $frame->payload;
        if (in_array($combined, [WireNames::TAP], true)) {
            $this->accept();
        }

        $part = ($final ? $frame->payload : $fragment) ?: 'buffered text';
        if (in_array($part, [WireNames::TAP], true)) {
            $this->accept();
        }

        $describe = static fn(object $frame): string => $frame->label;
        if ($describe($preview) === WireNames::KNOCK) {
            $this->accept();
        }

        if (($this->fragmentedPayload =
            $frame->payload
        ) === WireNames::KNOCK) {
            $this->accept();
        }
    }

    /** @param string $payload Payload carried by a browser frame */
    private function sendPong(string $payload): void
    {
    }

    /** @param object $preview Value presented in a preview */
    private function readPreview(object $preview): void
    {
    }

    /** @param string $payload Bytes carried by a browser frame */
    protected function onFrameBinary(string $payload): void
    {
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(WireNames::FRAME_BINARY),
            new SignalName(WireNames::FRAME_BINARY),
            new WebSocketFrameBinarySignalDTO(acceptKey: 'fixture', payload: $payload),
        );
    }

    /** @param int $final Flag updated after reading the next piece */
    private function refreshFinal(int &$final): void
    {
        $final = 1;
    }

    /**
     * @param int $final Flag updated after reading the next piece
     * @param string $fragment Piece returned to the caller
     * @return string The fragment read
     */
    private function refreshFinalAndReturnFragment(int &$final, string $fragment): string
    {
        $this->refreshFinal($final);
        return $fragment;
    }

    private function accept(): void
    {
    }
}
