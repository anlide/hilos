<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Generator;
use Hilos\Cluster\Peer\Topic\FreezeScannedText;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Hilos;
use Hilos\Runtime\RtRowValues;
use Hilos\Socket\Worker\WorkerCircleWork;
use LogicException;

/**
 * The words one operation is announced with, resolved from the stub registry.
 *
 * Both audiences are worded here: {@see $title} and {@see $message} belong to the maintenance
 * surface a locked-out browser stands on, {@see $bannerMessage} to the banner an admitted one
 * carries over the running application. A resolved copy holds all three because resolution is
 * keyed by the operation and not by the reader; which of them a frame carries is decided where
 * the frame is composed, and no frame carries both kinds - locked out and admitted are exclusive.
 *
 * Both protected-mode frames carry copy — the welcome frame a fresh connection gets and the
 * frame pushed to connections that were already open — and both compose it here, on the daemon
 * side, so the sentence travels the wire and the frontend never authors it (the Hilos i18n model:
 * user-facing text is a backend stage). Resolution is exact operation first, then
 * {@see ProtectedModeStubConstants::DEFAULT_OPERATION}; a registry that carries neither yields
 * nulls and the frontend falls back to its last-resort copy, which is the only case where the
 * screen is worded by the client.
 */
final class ProtectedModeStubCopy
{
    /**
     * @param ?string $title Heading of the surface, or null when the registry names none
     * @param ?string $message Sentence under the heading, or null when the registry names none
     * @param ?string $bannerMessage Sentence of the banner an admitted browser carries, or null
     *                               when the registry names none
     */
    private function __construct(
        public readonly ?string $title,
        public readonly ?string $message,
        public readonly ?string $bannerMessage,
    ) {
    }

    /**
     * Resolves the copy registered for an operation, falling back to the default entry.
     *
     * @param ?string $operation Operation name recorded on the freeze row, or null when none is
     *                           recorded — which resolves to the default entry, same as an
     *                           operation nobody registered
     * @return self Copy for that operation; every field null when the registry answers nothing
     */
    public static function forOperation(?string $operation): self
    {
        return self::fromRegistry(Hilos::protectedModeStubRegistry(), $operation);
    }

    /**
     * Resolves the copy an explicit registry holds for an operation.
     *
     * The rule itself, separated from where the registry comes from: {@see forOperation()} reads
     * the project's, while a caller holding one of its own - a test pinning the fallbacks, a
     * future operation carrying its own catalog - resolves against that instead.
     *
     * @param array<string, mixed> $registry Stub entries keyed by operation name
     * @param ?string $operation Operation to resolve, or null for the default entry
     * @return self Copy for that operation; every field null when the registry answers nothing
     */
    public static function fromRegistry(array $registry, ?string $operation): self
    {
        $entry = $operation === null ? null : ($registry[$operation] ?? null);

        return self::fromEntry($entry ?? $registry[ProtectedModeStubConstants::DEFAULT_OPERATION] ?? null);
    }

    /**
     * @internal Reads the installed operation and resolves its copy under the master dispatch allowance.
     * @param ?RtRowValues $value Immutable operation from the local row
     * @return Generator<int, int, mixed, array{?string, self}> Original operation and the selected copy
     * @throws InvalidFormatException When an installed operation is not text
     * @throws LogicException When an immutable row lease has closed
     */
    public static function prepare(?RtRowValues $value): Generator
    {
        $operation = null;
        if ($value !== null) {
            $operation = '';
            $cursor = $value->reader()->text();
            while (($part = yield from WorkerCircleWork::paidRtSteps($cursor->advance())) !== null) {
                $operation .= $part;
            }
        }
        $registry = Hilos::protectedModeStubRegistry();
        if ($operation !== null) {
            foreach ($registry as $key => $entry) {
                yield 0;
                if (yield from FreezeScannedText::equal((string)$key, $operation)) {
                    return [$operation, self::fromEntry($entry ?? $registry[ProtectedModeStubConstants::DEFAULT_OPERATION] ?? null)];
                }
            }
        }

        return [$operation, self::fromEntry($registry[ProtectedModeStubConstants::DEFAULT_OPERATION] ?? null)];
    }

    /**
     * @param mixed $entry Selected registry entry
     * @return self The configured text fields or empty copy when the entry supplies none
     */
    private static function fromEntry(mixed $entry): self
    {
        if (!is_array($entry)) {
            return new self(null, null, null);
        }

        return new self(
            self::text($entry, ProtectedModeStubConstants::TITLE),
            self::text($entry, ProtectedModeStubConstants::MESSAGE),
            self::text($entry, ProtectedModeStubConstants::BANNER_MESSAGE),
        );
    }

    /**
     * Reads one copy field off a registry entry.
     *
     * @param array<string, mixed> $entry Registry entry to read
     * @param string $field Entry field to read
     * @return ?string Field value, or null when the entry does not carry it as text
     */
    private static function text(array $entry, string $field): ?string
    {
        $value = $entry[$field] ?? null;

        return is_string($value) ? $value : null;
    }
}
