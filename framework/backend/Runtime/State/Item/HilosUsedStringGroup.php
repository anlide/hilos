<?php

declare(strict_types=1);

namespace Hilos\Runtime\State\Item;

use Generator;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException as FrameworkLogicException;
use Hilos\Runtime\Row\HilosUsedStringGroupRowCodec;
use Hilos\Runtime\Row\RtRowKind;
use Hilos\Runtime\Row\RtRowRole;
use Hilos\Runtime\RtRowCodec;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use LogicException;

/** The presence of this row records use of a translation group for the lifetime of the runtime. */
final class HilosUsedStringGroup extends RtState
{
    public const string RT_COLLECTION = 'hilosUsedStringGroups';

    public const string groupKey = 'groupKey';

    private const array FIELD_TYPES = [self::groupKey => RtRowKind::Text];

    /** Both patch paths preserve the entire record because its only field is the id. */
    private const array PATCH_FIELDS = [];

    /** Descriptor defaults apply to a blank handle. Incoming rows must supply the key. */
    private const array FIELD_DEFAULTS = [self::groupKey => ''];

    /** Catalog key without the subscription prefix. */
    private(set) string $groupKey {
        get => isset($this->rowValues()[self::groupKey]) ? $this->rowValues()[self::groupKey]->toNative() : self::FIELD_DEFAULTS[self::groupKey];
        set {
            $this->setRowValue(self::groupKey, RtRowValues::fromNative($value));
        }
    }

    /**
     * @param string $groupKey Catalog group key
     * @return static First-use record with its initial sync baseline
     * @throws InvalidFormatException When the baseline cannot retain the row
     * @throws FrameworkLogicException When the snapshot selector is inconsistent
     * @throws InvalidArgumentException When the selector's retirement allowance is invalid
     */
    public static function create(string $groupKey): static
    {
        $instance = new static();
        $instance->groupKey = $groupKey;
        $instance->markRtSyncBaseline();

        return $instance;
    }

    /**
     * @param array<string, mixed> $row Full runtime sync row
     * @return static Restored first-use record
     * @throws InvalidFormatException When the key is missing or mistyped, or the baseline cannot retain the row
     * @throws FrameworkLogicException When the snapshot selector is inconsistent
     * @throws InvalidArgumentException When the selector's retirement allowance is invalid
     */
    public static function fromRow(array $row): static
    {
        return self::create(self::requireString($row, self::groupKey));
    }

    /** @return string Collection of groups used during this run */
    public static function getRtCollectionKey(): string
    {
        return self::RT_COLLECTION;
    }

    /**
     * Snapshot import establishes the baseline when it publishes the candidate.
     *
     * @param RtRowReader $in Full segmented row
     * @return Generator<int, RtWork, int, static> Unpublished first-use record
     * @throws InvalidFormatException When the group key is missing or mistyped
     * @throws LogicException When a segmented lease or writer has closed
     */
    public static function fromValues(RtRowReader $in): Generator
    {
        $reader = (yield from $in->field(self::groupKey))?->reader();
        if ($reader?->kind() !== self::FIELD_TYPES[self::groupKey]) {
            throw new InvalidFormatException('Runtime row carries no string under key ' . self::groupKey);
        }

        $groupKey = yield from RtRowWriter::copy($reader, $in->arena(), RtRowRole::Candidate);
        yield new RtWork();
        $instance = new static();
        $instance->setRowValue(self::groupKey, $groupKey);

        return $instance;
    }

    /** @return string Catalog group key */
    public function getId(): string
    {
        return $this->groupKey;
    }

    /** @return array{groupKey: string} Full runtime sync row */
    public function toArray(): array
    {
        return [self::groupKey => $this->groupKey];
    }

    /** @param array<string, mixed> $diff Ignored because the row has no mutable fields */
    public function applyDiff(array $diff): void
    {
    }

    /** @return RtRowCodec Segmented first-use record codec */
    public function rowCodec(): RtRowCodec
    {
        return new HilosUsedStringGroupRowCodec();
    }

    /**
     * @param RtRowReader $diff Ignored because {@see self::PATCH_FIELDS} is empty
     * @return Generator<int, RtWork, int, void> Leaves the draft unchanged
     */
    public function patchValues(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowWriter $out Unpublished output
     * @return Generator<int, RtWork, int, void> Export of the frozen group key
     * @throws InvalidFormatException When the stored value is malformed
     * @throws LogicException When a backing lease or the output has closed
     */
    public function exportValues(RtRowWriter $out): Generator
    {
        return $this->frozenValues()->export($out);
    }

    /** @return array<string, string> Fixed backing defaults in export order */
    protected function rowFieldDefaults(): array
    {
        return self::FIELD_DEFAULTS;
    }
}
