<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Generator;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\DTO\ProtectedModeStateSignalData;
use Hilos\Runtime\RtRowValues;
use LogicException;

/** Local presentation of an installed freeze, held in its original browser delivery position. */
final readonly class ProtectedModeBrowserState
{
    /** Short operations can use the existing registry lookup in the notification call. */
    private const int SHORT_OPERATION_BYTES = 128;

    /** @var ProtectedModeStateSignalData Fixed fields captured at the effect */
    public ProtectedModeStateSignalData $status;

    /**
     * @param ?RtRowValues $operation Immutable operation of the installed freeze
     * @param bool $active Whether this audience sees the lockout surface
     * @param bool $acceptsPass Whether the verification window is open
     * @param bool $passIssued Whether that window already has a code
     */
    private function __construct(private ?RtRowValues $operation, bool $active, bool $acceptsPass = false, bool $passIssued = false)
    {
        $this->status = new ProtectedModeStateSignalData(active: $active, acceptsPass: $acceptsPass, passIssued: $passIssued);
    }

    /**
     * @param ?RtRowValues $operation Immutable operation of the installed freeze
     * @param bool $active Whether this audience sees the lockout surface
     * @param bool $acceptsPass Whether the verification window is open
     * @param bool $passIssued Whether that window already has a code
     * @return self|ProtectedModeStateSignalData Ready scalars or a retained presentation for a long operation
     */
    public static function forOperation(
        ?RtRowValues $operation, bool $active, bool $acceptsPass = false, bool $passIssued = false,
    ): self|ProtectedModeStateSignalData {
        $state = new self($operation, $active, $acceptsPass, $passIssued);
        $name = $operation?->shortText(self::SHORT_OPERATION_BYTES);

        return $operation !== null && $name === null ? $state : $state->withCopy($name, ProtectedModeStubCopy::forOperation($name));
    }

    /**
     * @return Generator<int, int, mixed, ProtectedModeStateSignalData> Original scalars in the usual signal payload
     * @throws InvalidFormatException When an installed operation is not text
     * @throws LogicException When an immutable row lease has closed
     */
    public function prepare(): Generator
    {
        [$operation, $copy] = yield from ProtectedModeStubCopy::prepare($this->operation);

        return $this->withCopy($operation, $copy);
    }

    /**
     * @param ?string $operation Operation's public name
     * @param ProtectedModeStubCopy $copy Selected text for the original operation
     * @return ProtectedModeStateSignalData Existing browser payload
     */
    private function withCopy(?string $operation, ProtectedModeStubCopy $copy): ProtectedModeStateSignalData
    {
        return new ProtectedModeStateSignalData(
            active: $this->status->active,
            operation: $operation,
            title: $this->status->active ? $copy->title : null,
            message: $this->status->active ? $copy->message : null,
            acceptsPass: $this->status->acceptsPass,
            passIssued: $this->status->passIssued,
            bannerMessage: $this->status->active ? null : $copy->bannerMessage,
        );
    }

    /**
     * @return ProtectedModeStateSignalData Original payload without a native dispatch owner
     * @throws InvalidFormatException When an installed operation is not text
     * @throws LogicException When an immutable row lease has closed
     */
    public function materialize(): ProtectedModeStateSignalData
    {
        $frame = $this->prepare();
        while ($frame->valid()) {
            $frame->next();
        }

        return $frame->getReturn();
    }
}
