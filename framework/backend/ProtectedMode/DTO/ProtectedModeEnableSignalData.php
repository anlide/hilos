<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;

/**
 * ProtectedModeEnableSignalData - initiator -> leader payload for PROTECTED_MODE_ENABLE.
 *
 * The initiator (the backup restore agent today, other operations later) is passive: it
 * asks the leader to freeze the cluster and identifies itself so the leader can leave it
 * running and recognize its browser again when the verification window opens. The
 * connection itself is frozen out meanwhile, like every other. The leader records these fields on
 * {@see ProtectedModeRuntime}, drives the two-phase freeze, and answers the original
 * request once the required nodes have quiesced.
 *
 * The initiator is named twice over, and both are needed: the accept key is the socket that asked,
 * and the session token hash is the browser it asked from. A reload or a second tab arrives with a
 * new accept key and the same cookie, so the hash is the half that still knows the person who
 * started the operation once the window lets them back in (HIL-655, HIL-718). Only the hash
 * travels - the token itself opens the account.
 */
final class ProtectedModeEnableSignalData extends BaseDTO implements SignalDataInterface
{
    /** Payload key: the operation name the initiator will run. */
    public const string operation = 'operation';

    /** Payload key: how the protected mode is entered. */
    public const string entryMode = 'entryMode';

    /** Payload key: the initiator connection's accept key. */
    public const string initiatorAcceptKey = 'initiatorAcceptKey';

    /** Payload key: the hash of the initiator browser's session token. */
    public const string initiatorSessionTokenHash = 'initiatorSessionTokenHash';

    /** Payload key: the initiator agent type left running during the freeze. */
    public const string initiatorAgentType = 'initiatorAgentType';

    /** Payload key: the initiator agent index left running during the freeze. */
    public const string initiatorAgentIndex = 'initiatorAgentIndex';

    /** Payload key: the node id that hosts the initiator agent, or null off-cluster. */
    public const string initiatorNodeId = 'initiatorNodeId';

    /** Payload key: the attempt this enable represents, or null in older payloads. */
    public const string freezeAttemptId = 'freezeAttemptId';

    /** Payload key: the standing generation a conditional enable can confirm. */
    public const string expectedFreezeId = 'expectedFreezeId';

    /**
     * @param string $operation Operation the initiator will run under the freeze
     * @param ?string $initiatorAcceptKey Accept key of the initiator connection, or null when the
     *                                    freeze was asked for by something without a connection
     * @param ?string $initiatorSessionTokenHash Hash of the session token behind that connection, or null
     *                                           when the asker has no browser session - the accept key
     *                                           names one socket, this names every tab of one browser
     * @param string $initiatorAgentType Agent type left running during the freeze
     * @param ?int $initiatorAgentIndex Agent index, or null for a singleton agent
     * @param ?string $initiatorNodeId Node id that hosts the initiator agent, or null on a
     *                                 single-node installation, which has no node ids at all
     * @param string $entryMode Freeze or direct verification-window entry
     * @param ?string $freezeAttemptId ID minted for this enable, or null in older payloads
     * @param ?string $expectedFreezeId Closed generation observed by the legacy full-freeze hook's caller
     */
    public function __construct(
        public readonly string $operation,
        public readonly ?string $initiatorAcceptKey,
        public readonly ?string $initiatorSessionTokenHash,
        public readonly string $initiatorAgentType,
        public readonly ?int $initiatorAgentIndex,
        public readonly ?string $initiatorNodeId,
        public readonly string $entryMode = ProtectedModeRuntime::ENTRY_MODE_FREEZE,
        public readonly ?string $freezeAttemptId = null,
        public readonly ?string $expectedFreezeId = null,
    ) {
    }

    /**
     * @param string $freezeId Closed generation observed before this request leaves the worker
     * @return self The same enable conditioned on the observed freeze
     */
    public function withExpectedFreezeId(string $freezeId): self
    {
        return new self(
            $this->operation,
            $this->initiatorAcceptKey,
            $this->initiatorSessionTokenHash,
            $this->initiatorAgentType,
            $this->initiatorAgentIndex,
            $this->initiatorNodeId,
            $this->entryMode,
            $this->freezeAttemptId,
            $freezeId,
        );
    }

    /**
     * @return array<string, mixed> DTO data as array
     */
    public function toArray(): array
    {
        return [
            self::operation => $this->operation,
            self::entryMode => $this->entryMode,
            self::initiatorAcceptKey => $this->initiatorAcceptKey,
            self::initiatorSessionTokenHash => $this->initiatorSessionTokenHash,
            self::initiatorAgentType => $this->initiatorAgentType,
            self::initiatorAgentIndex => $this->initiatorAgentIndex,
            self::initiatorNodeId => $this->initiatorNodeId,
            self::freezeAttemptId => $this->freezeAttemptId,
            ...($this->expectedFreezeId === null ? [] : [self::expectedFreezeId => $this->expectedFreezeId]),
        ];
    }

    /**
     * @param array<string, mixed> $data Source data
     * @return static DTO instance
     * @throws InvalidFormatException When a payload field is malformed, a required field is missing or the entry mode is unknown
     */
    public static function fromArray(array $data): static
    {
        $entryMode = array_key_exists(self::entryMode, $data)
            ? self::requireString($data, self::entryMode)
            : ProtectedModeRuntime::ENTRY_MODE_FREEZE;
        if (!in_array($entryMode, [
            ProtectedModeRuntime::ENTRY_MODE_FREEZE,
            ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
        ], true)) {
            throw new InvalidFormatException("Unknown protected-mode entry mode '{$entryMode}'");
        }
        $expectedFreezeId = array_key_exists(self::expectedFreezeId, $data) ? self::requireString($data, self::expectedFreezeId) : null;
        if ($expectedFreezeId !== null && trim($expectedFreezeId) === '') {
            throw new InvalidFormatException('Protected-mode repeat requires a nonempty expected freeze ID');
        }

        return new static(
            operation: self::requireString($data, self::operation),
            initiatorAcceptKey: self::optionalString($data, self::initiatorAcceptKey),
            initiatorSessionTokenHash: self::optionalString($data, self::initiatorSessionTokenHash),
            initiatorAgentType: self::requireString($data, self::initiatorAgentType),
            initiatorAgentIndex: self::optionalInt($data, self::initiatorAgentIndex),
            initiatorNodeId: self::optionalString($data, self::initiatorNodeId),
            entryMode: $entryMode,
            freezeAttemptId: self::optionalString($data, self::freezeAttemptId),
            expectedFreezeId: $expectedFreezeId,
        );
    }
}
