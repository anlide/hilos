<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

/** The native values of a freeze record before any of its descendants are serialized. */
final class FreezeWireFields
{
    /**
     * @param FreezePayload $payload Pinned freeze value
     * @return array<string, mixed> Immediate fields, with lazy views for owned collections
     */
    public static function of(FreezePayload $payload): array
    {
        return match (true) {
            $payload instanceof FreezePicture => [
                FreezePicture::FIELD_INTENT => $payload->intent,
                FreezePicture::FIELD_APPLIED => $payload->applied,
                FreezePicture::FIELD_WINDOW_INPUT => $payload->windowInput,
            ],
            $payload instanceof FreezeChange => [
                FreezeChange::FIELD_KIND => $payload->kind,
                FreezeChange::FIELD_VALUE => $payload->value,
            ],
            $payload instanceof FreezeIntent => [
                FreezeIntent::FIELD_TERM => $payload->term,
                FreezeIntent::FIELD_TARGET => $payload->target,
                FreezeIntent::FIELD_RELEASED_THROUGH => new FreezeJsonContainer($payload->releases->issuerOrdinals(), true),
                FreezeIntent::FIELD_RELEASED_LEGACY_IDS => new FreezeJsonContainer($payload->releases->legacyGenerations(), false),
            ],
            $payload instanceof FreezeTarget => [
                FreezeTarget::FIELD_PHASE => $payload->phase,
                FreezeTarget::FIELD_ENTRY_MODE => $payload->entryMode,
                FreezeTarget::FIELD_BARRIER_CLOSED => $payload->barrierClosed,
                FreezeTarget::FIELD_BARRIER_NODE_IDS => new FreezeJsonContainer($payload->roster->participants(), false),
                FreezeTarget::FIELD_DESCRIPTOR => $payload->descriptor->toArray(),
                FreezeTarget::FIELD_WINDOW => $payload->window,
                FreezeTarget::FIELD_PROGRESS_EPOCH => $payload->progressEpoch,
                FreezeTarget::FIELD_PROGRESS_SEEN => new FreezeJsonContainer($payload->progressPositions->entries(), false),
            ],
            $payload instanceof FreezeWindowInput => [
                FreezeWindowInput::FIELD_FREEZE_ID => $payload->freezeId,
                FreezeWindowInput::FIELD_INITIATOR => $payload->initiator,
                FreezeWindowInput::FIELD_ADMISSIONS => new FreezeJsonContainer($payload->admissionEntries(), false),
            ],
            $payload instanceof FreezeWindowInitiator => [
                FreezeWindowInitiator::FIELD_AGENT_TYPE => $payload->agentType,
                FreezeWindowInitiator::FIELD_AGENT_INDEX => $payload->agentIndex,
                FreezeWindowInitiator::FIELD_VERIFY => $payload->verify,
                FreezeWindowInitiator::FIELD_REFREEZE => $payload->refreeze,
                FreezeWindowInitiator::FIELD_PASS_HASHES => new FreezeJsonContainer($payload->passes(), false),
                FreezeWindowInitiator::FIELD_CIRCLE => $payload->circle,
                FreezeWindowInitiator::FIELD_PROGRESS => $payload->progress,
            ],
            default => $payload->toArray(),
        };
    }
}
