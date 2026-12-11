<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Hilos\AdminViewMode\AdminViewModeLatchTable;
use Hilos\Backup\Exception\RestoreFailedException;
use Hilos\Backup\FullRestore\DependencyProof;
use Hilos\Backup\FullRestore\DumpObjectType;
use Hilos\Backup\FullRestore\MigrationOperation;
use Hilos\Backup\FullRestore\MigrationOperationKind;
use Hilos\Backup\FullRestore\MigrationOperationReader;
use Hilos\Backup\FullRestore\MigrationStep;
use Hilos\Backup\FullRestore\MigrationTargetEvidence;
use Hilos\Backup\FullRestore\PreparedTarget;
use Hilos\Backup\FullRestore\ProjectedObject;
use Hilos\Backup\FullRestore\ServerMetadata;
use Hilos\Backup\FullRestore\SqlTokens;
use Hilos\Backup\FullRestore\StructureDefaults;
use Hilos\Backup\FullRestore\TableDrop;
use Hilos\Backup\FullRestore\TableName;
use Hilos\Backup\FullRestore\TableStructure;
use Hilos\Backup\FullRestore\TriggerRecreationProof;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseMarker;
use Hilos\Database\MigrationClaim;
use Hilos\Database\MigrationUpTrack;

/**
 * Proven cleanup and its read-only evidence, owned by one cold command or hot restore child.
 * BackupRestorer rechecks this evidence immediately before executing the ordered cleanup or first import.
 */
final readonly class FullRestorePlanner
{
    private const string BASE_TABLE = 'BASE TABLE';

    /**
     * @param FullRestorePlan $inputs Original files, configuration, addresses, marker and rollout snapshot
     * @param FullRestoreMigrationEvidence $migrations Actual histories and shared UP source snapshot
     * @param FullRestoreSchemaSnapshot $schema Physical structures, privileges and dependencies
     * @param list<TableDrop> $cleanup Explicit child-before-parent removals; this class never executes them
     * @param TriggerRecreationProof $triggers Proven trigger recreation evidence and source snapshot
     */
    private function __construct(
        public FullRestorePlan $inputs,
        public FullRestoreMigrationEvidence $migrations,
        public FullRestoreSchemaSnapshot $schema,
        public array $cleanup,
        private TriggerRecreationProof $triggers,
    ) {
    }

    /**
     * @param FullRestorePlan $inputs Every FULL input and destination already admitted
     * @param bool $recreatesJournalTriggers Whether the restore reinstalls journal triggers after migrations
     * @return self Proven cleanup, bound to this invocation's exact inputs
     * @throws RestoreFailedException When provenance, structure, replay or dependency proof refuses
     * @throws DatabaseException When the caller's connection cannot be restored
     */
    public static function prepare(FullRestorePlan $inputs, bool $recreatesJournalTriggers = false): self
    {
        $inputs->assertUnchanged();
        $migrations = FullRestoreMigrationEvidence::prepare($inputs->targets);
        $schema = FullRestoreSchemaSnapshot::read($inputs->targets);
        $triggers = TriggerRecreationProof::prepare($inputs->targets, $schema, $recreatesJournalTriggers);
        $cleanup = self::prove($migrations->targets, $migrations->track, $schema, $triggers);
        return new self($inputs, $migrations, $schema, $cleanup, $triggers);
    }

    /**
     * Must be called immediately before the first DROP or importing mysql process, within
     * the existing hot exclusion or cold stopped-process window. No plan survives a retry.
     *
     * @throws RestoreFailedException When any input, binding, rollout, history, track, trigger source or catalog changed
     * @throws DatabaseException When the caller's connection cannot be restored
     */
    public function assertUnchanged(): void
    {
        $this->inputs->assertUnchanged();
        $this->schema->assertUnchanged($this->inputs->targets);
        $this->migrations->assertUnchanged();
        $this->triggers->assertUnchanged();
        // Catalog reads can be long on a server with many objects; close with a fresh rollout/configuration check.
        $this->inputs->assertUnchanged();
    }

    /**
     * Pure compiler of the read-only evidence. Array maps are the infrastructure catalog boundary.
     * A source queue is consumed once, including its qualified journal operations.
     *
     * @param array<int, MigrationTargetEvidence> $evidence Facts by configured destination
     * @param MigrationUpTrack $track Same complete UP files as the real migrator
     * @param FullRestoreSchemaSnapshot $schema Physical catalog evidence
     * @param ?TriggerRecreationProof $triggers Optional proof of triggers recreated on primary tables after restore
     * @return list<TableDrop> Only proven base tables, ordered across every FULL destination
     * @throws RestoreFailedException When any required proof is incomplete
     */
    public static function prove(
        array $evidence,
        MigrationUpTrack $track,
        FullRestoreSchemaSnapshot $schema,
        ?TriggerRecreationProof $triggers = null,
    ): array {
        // readUpTrack and codeMigrationIndex share Migration's UP enumerator. Use this exact rechecked snapshot.
        $compatibility = RestoreMigrationGuard::decide(
            array_map(static fn (MigrationTargetEvidence $facts): BackupConnectionMeta => new BackupConnectionMeta(
                $facts->binding->target->connection->index, $facts->binding->target->config->database, $facts->facts->archiveLevel,
            ), array_values($evidence)),
            $track->files === [] ? null : max(array_column($track->files, 'index')),
            false,
        );
        if ($compatibility->reason !== null) {
            throw RestoreFailedException::beforeDestructive($compatibility->reason);
        }
        foreach ($evidence as $index => $facts) {
            try {
                $schema->schemas[$index]->assertSupportedProof();
            } catch (RestoreFailedException $failure) {
                throw RestoreFailedException::beforeDestructive("Full restore metadata, connection {$index}: " . $failure->getMessage(), $failure);
            }
        }
        $sources = [];
        $candidates = [];
        foreach ($evidence as $facts) {
            $source = $facts->binding->source;
            $sourceIndex = $source->connection->index;
            if (isset($sources[$sourceIndex])) {
                continue;
            }
            $sources[$sourceIndex] = true;
            $group = array_filter($evidence,
                static fn (MigrationTargetEvidence $target): bool => $target->binding->source->connection->index === $sourceIndex);
            try {
                array_push($candidates, ...self::group($group, $schema));
            } catch (RestoreFailedException $failure) {
                throw RestoreFailedException::beforeDestructive("Full restore planner, connection {$sourceIndex}: "
                    . $failure->getMessage(), $failure);
            }
        }
        return self::dependencies($candidates, $evidence, $schema, $triggers ?? TriggerRecreationProof::none());
    }

    /**
     * @param array<int, MigrationTargetEvidence> $group Destinations sharing one physical execution source
     * @param FullRestoreSchemaSnapshot $schema Physical catalog
     * @return list<TableDrop> Proven candidates before dependency sorting
     * @throws RestoreFailedException When lineage or replay is ambiguous, or the source session does not prove
     *     the enforcement a named CHECK in cleanup or in a post-import CREATE relies on
     */
    private static function group(array $group, FullRestoreSchemaSnapshot $schema): array
    {
        $sourceFacts = reset($group);
        $pending = $sourceFacts->pending;
        $recorded = $sourceFacts->facts->current?->recordedIndices() ?? [];
        if (count($recorded) !== count(array_unique($recorded)) || ($recorded !== [] && min($recorded) < 0)) {
            throw new RestoreFailedException('The live migration history contains contradictory rows');
        }
        $targets = [];
        $extra = [];
        foreach ($group as $index => $facts) {
            $target = $facts->binding->target;
            $targets[$target->config->database] = $target;
            foreach ($schema->schemas[$index]->objects as $name => $object) {
                $table = new TableName($target->config->database, $name);
                if (!isset($target->dump->objects[$name]) && !$table->isBootstrap()) {
                    $extra[self::key($table)] = $table;
                }
            }
        }
        foreach ($pending as $step) {
            $operation = $step->operation;
            if ($operation->requiresArchiveLevel) {
                $up = basename($step->file->path);
                if ($sourceFacts->facts->archiveLevel === null) {
                    throw new RestoreFailedException("Counter migration in {$up} requires a proven archive migration level");
                }
                if ($operation->table?->isBootstrap()) {
                    throw new RestoreFailedException("Conditional ADD COLUMN in {$up} touches a bootstrap table");
                }
            }
            self::bootstrapEffects($operation, $targets, $schema);
        }
        $sourceIndex = $sourceFacts->binding->source->connection->index;
        $metadata = $schema->servers[$schema->schemas[$sourceIndex]->server];
        $sqlMode = $schema->schemas[$sourceIndex]->structureDefaults->sqlMode;
        $sourceDefaults = $schema->schemas[$sourceIndex]->structureDefaults;
        if ($sourceFacts->facts->archiveLevel === null) {
            foreach ($pending as $step) {
                $up = basename($step->file->path);
                $operation = $step->operation;
                if ($operation->kind === MigrationOperationKind::UNKNOWN) {
                    throw self::opaqueOperation($step);
                }
                DependencyProof::assertReplayCallsSupported($operation, $sqlMode, $metadata, $up);
                if ($operation->kind === MigrationOperationKind::DATA) {
                    foreach ($operation->references as $table) {
                        self::dataScope($table, $targets, $up);
                    }
                } elseif ($operation->kind === MigrationOperationKind::DROP_TRIGGER) {
                    self::dropTrigger($operation, self::archive($targets, $schema), $targets, $schema);
                }
                if (($operation->table !== null && isset($extra[self::key($operation->table)]))
                    || ($operation->renamedTo !== null && isset($extra[self::key($operation->renamedTo)]))
                    || array_any($operation->references, static fn (TableName $table): bool => isset($extra[self::key($table)]))) {
                    throw new RestoreFailedException('An unknown archive level overlaps target-only objects; cleanup is not proven');
                }
            }
            return [];
        }
        if ($sourceFacts->facts->archiveFailed !== [] || ($sourceFacts->facts->current?->failedIndices() ?? []) !== []) {
            throw new RestoreFailedException('Failed migration history cannot establish an unambiguous UP replay');
        }

        $current = self::archive($targets, $schema);
        $successful = $sourceFacts->facts->current?->successfulIndices() ?? [];
        foreach ($pending as $step) {
            if (in_array($step->file->index, $successful, true)) {
                self::replay($current, $step, $targets, $schema, $sourceDefaults, false);
            }
        }
        $cleanup = [];
        $origins = [];
        foreach ($extra as $key => $table) {
            $projected = $current[$key] ?? null;
            if ($projected?->origin === null) {
                continue;
            }
            $target = $targets[$table->database];
            $index = $target->connection->index;
            $group[$index]->facts->requireCleanupLevel();
            $live = $schema->schemas[$index]->objects[$table->table];
            if ($live->type !== self::BASE_TABLE || $projected->structure === null) {
                throw new RestoreFailedException("Object {$table->database}.{$table->table}: cleanup requires a proven base table");
            }
            $actual = TableStructure::read($live->createSql, $table->database, $schema->schemas[$index]->structureDefaults);
            if ($live->rowFormat !== null) {
                $actual->options['row_format'] = strtolower($live->rowFormat);
            }
            if ($actual->fingerprint() !== $projected->structure->fingerprint()) {
                throw new RestoreFailedException("Object {$table->database}.{$table->table}: "
                    . 'live structure differs from its successful CREATE/ALTER lineage');
            }
            if ($projected->structure->checks !== []) {
                // The UP that recreates this table runs in the source session, not in the session that read this target.
                $schema->schemas[$sourceIndex]->assertEnforcesChecks("Object {$table->database}.{$table->table}: cleanup"
                    . ' relying on named CHECK ' . implode(', ', array_keys($projected->structure->checks)));
            }
            $cleanup[$key] = new TableDrop($index, $table->table);
            $origins[self::origin($projected->origin)] = false;
        }
        $future = self::archive($targets, $schema);
        foreach ($extra as $key => $table) {
            if (!isset($cleanup[$key])) {
                $index = $targets[$table->database]->connection->index;
                $live = $schema->schemas[$index]->objects[$table->table];
                $structure = null;
                if ($live->type === self::BASE_TABLE) {
                    try {
                        $structure = TableStructure::read($live->createSql, $table->database, $schema->schemas[$index]->structureDefaults);
                    } catch (RestoreFailedException) {
                        // An independent table may remain opaque until a reference actually needs its structure.
                    }
                }
                $future[$key] = new ProjectedObject($table, $structure, null, true, $live->type === self::BASE_TABLE);
            }
        }
        self::archiveReferences($targets, $future);
        foreach ($pending as $step) {
            DependencyProof::assertReplayCallsSupported($step->operation, $sqlMode, $metadata, basename($step->file->path));
            self::replay($future, $step, $targets, $schema, $sourceDefaults);
            if ($step->operation->kind !== MigrationOperationKind::CREATE_TABLE) {
                continue;
            }
            $created = $future[self::key($step->operation->table)] ?? null;
            if ($created?->origin !== $step) {
                // A skipped IF NOT EXISTS creates nothing, so it neither relies on a CHECK nor recreates a lineage.
                continue;
            }
            if ($created->structure !== null && $created->structure->checks !== []) {
                $schema->schemas[$sourceIndex]->assertEnforcesChecks("Object {$created->name->database}.{$created->name->table}:"
                    . ' post-import CREATE in ' . basename($step->file->path) . ' carrying named CHECK '
                    . implode(', ', array_keys($created->structure->checks)));
            }
            if (isset($origins[self::origin($step)])) {
                $origins[self::origin($step)] = true;
            }
        }
        if (in_array(false, $origins, true)) {
            throw new RestoreFailedException('The post-import UP queue does not recreate every cleanup lineage');
        }
        return array_values($cleanup);
    }

    /**
     * @param array<string, PreparedTarget> $targets Destinations by physical schema on one source server
     * @param FullRestoreSchemaSnapshot $schema Effective structure defaults
     * @return array<string, ProjectedObject> Archive objects before UP
     */
    private static function archive(array $targets, FullRestoreSchemaSnapshot $schema): array
    {
        $objects = [];
        foreach ($targets as $target) {
            foreach ($target->dump->objects as $object) {
                $name = new TableName($target->config->database, $object->name);
                $structure = null;
                if ($object->type === DumpObjectType::TABLE) {
                    try {
                        $structure = TableStructure::read($object->createSql, $name->database,
                            $schema->schemas[$target->connection->index]->structureDefaults);
                    } catch (RestoreFailedException) {
                        // Archive admission is broader than provenance. No cleanup right is inferred here.
                    }
                }
                $objects[self::key($name)] = new ProjectedObject($name, $structure, null, baseTable: $object->type === DumpObjectType::TABLE);
            }
        }
        return $objects;
    }

    /**
     * Canonical bootstrap alterations can UPDATE their owner. Marker blocks never execute;
     * other owners lose old automatic writers and staging only with unconditional archive replacement.
     * Retained owners must have neither staging nor column ON UPDATE writers: either can cascade through FKs.
     * Trigger programs and incoming FK visibility do not establish safety for these automatic effects.
     *
     * @param MigrationOperation $operation Source effect before either replay branch
     * @param array<string, PreparedTarget> $targets Destinations of this execution source
     * @param FullRestoreSchemaSnapshot $schema Existing schema-local column, trigger and grant evidence
     * @throws RestoreFailedException When automatic effects on a retained bootstrap owner are unproven
     */
    private static function bootstrapEffects(MigrationOperation $operation, array $targets, FullRestoreSchemaSnapshot $schema): void
    {
        $table = $operation->table;
        if ($operation->kind !== MigrationOperationKind::ALTER_TABLE || $table === null || !$table->isBootstrap()) {
            return;
        }
        $target = $targets[$table->database] ?? null;
        if ($target === null) {
            throw new RestoreFailedException("Object {$table->database}.{$table->table}: bootstrap UP is outside prepared destinations");
        }
        if ($table->table !== DatabaseMarker::TABLE && isset($target->dump->objects[$table->table])) {
            $creation = MigrationOperationReader::read(rtrim($target->dump->objects[$table->table]->createSql, "; \t\r\n"), $table->database)[0];
            if ($creation->kind === MigrationOperationKind::CREATE_TABLE && !$creation->ifNotExists) {
                return;
            }
        }
        $metadata = $schema->schemas[$target->connection->index];
        $stagingColumn = match ($table->table) {
            MigrationClaim::TABLE => '__hil1918_claimed_at',
            AdminViewModeLatchTable::TABLE => '__hil1918_closed_at',
            DatabaseMarker::TABLE => '__hil1918_written_at',
            default => null,
        };
        foreach ($metadata->columns as $column) {
            if ($column['TABLE_SCHEMA'] !== $table->database || $column['TABLE_NAME'] !== $table->table) {
                continue;
            }
            if ($stagingColumn !== null && strcasecmp($column['COLUMN_NAME'], $stagingColumn) === 0) {
                throw new RestoreFailedException("Object {$table->database}.{$table->table}: existing bootstrap staging column "
                    . $stagingColumn . ' survives import; automatic UPDATE effects are not proven');
            }
            if (preg_match('/\bON\s+UPDATE\b/i', (string)$column['EXTRA']) === 1) {
                throw new RestoreFailedException("Object {$table->database}.{$table->table}: bootstrap column "
                    . $column['COLUMN_NAME'] . ' has automatic ON UPDATE effects that survive import');
            }
        }
        if (!$metadata->completeTriggerVisibility) {
            throw new RestoreFailedException("Object {$table->database}.{$table->table}: bootstrap trigger visibility is not proven");
        }
        foreach ($metadata->triggers as $trigger) {
            if ($trigger['EVENT_OBJECT_SCHEMA'] === $table->database && $trigger['EVENT_OBJECT_TABLE'] === $table->table) {
                throw new RestoreFailedException("Object {$table->database}.{$table->table}: bootstrap UPDATE effects are unsupported"
                    . ' while trigger ' . $trigger['TRIGGER_NAME'] . ' survives import');
            }
        }
    }

    /**
     * @param array<string, ProjectedObject> $objects Current replay state, mutated only in this invocation
     * @param MigrationStep $step One source effect in SQL order
     * @param array<string, PreparedTarget> $targets Destinations owned by this source
     * @param FullRestoreSchemaSnapshot $schema Structure defaults
     * @param StructureDefaults $sourceDefaults Source defaults for execution connection
     * @param bool $validateReferences Whether this is the complete future replay rather than current lineage reconstruction
     * @throws RestoreFailedException When an operation collides, touches preserved rows or has unknown effects
     */
    private static function replay(
        array &$objects,
        MigrationStep $step,
        array $targets,
        FullRestoreSchemaSnapshot $schema,
        StructureDefaults $sourceDefaults,
        bool $validateReferences = true,
    ): void
    {
        $operation = $step->operation;
        if ($operation->kind === MigrationOperationKind::OTHER) {
            return;
        }
        if ($operation->kind === MigrationOperationKind::DATA) {
            if ($validateReferences) {
                self::dataReferences($step, $objects, $targets);
            }
            return;
        }
        if ($operation->kind === MigrationOperationKind::DROP_TRIGGER) {
            self::dropTrigger($operation, $objects, $targets, $schema);
            return;
        }
        if ($operation->kind === MigrationOperationKind::UNKNOWN || $operation->table === null) {
            throw self::opaqueOperation($step);
        }
        $table = $operation->table;
        if ($table->isBootstrap()) {
            return;
        }
        $key = self::key($table);
        $up = basename($step->file->path);
        $context = "Object {$table->database}.{$table->table}";
        if (!isset($targets[$table->database])) {
            throw new RestoreFailedException("{$context}: UP writes outside its prepared source destinations in {$up}");
        }
        if (($objects[$key] ?? null)?->retained) {
            throw new RestoreFailedException("{$context}: UP intersects unproven target-only rows in {$up}");
        }
        if (isset($objects[$key]) && !$objects[$key]->baseTable) {
            throw new RestoreFailedException("{$context}: table UP intersects a view in {$up}");
        }
        if ($operation->kind === MigrationOperationKind::CREATE_TABLE) {
            if (isset($objects[$key])) {
                if ($operation->ifNotExists) {
                    // These are archive or earlier-UP rows; retained target-only rows were refused above.
                    return;
                }
                throw new RestoreFailedException("Object {$table->database}.{$table->table}: post-archive CREATE collides with existing lineage");
            }
            $target = $targets[$table->database];
            $targetDefaults = $schema->schemas[$target->connection->index]->structureDefaults;
            $defaults = new StructureDefaults(
                $sourceDefaults->engine,
                $targetDefaults->charset,
                $targetDefaults->collation,
                $sourceDefaults->collations,
                $sourceDefaults->sqlMode,
                $sourceDefaults->rowFormat,
                $sourceDefaults->charsetByCollation,
                $sourceDefaults->mariaDbJsonAlias,
            );
            $objects[$key] = new ProjectedObject($table,
                TableStructure::read($operation->sql, $table->database, $defaults), $step);
        } elseif ($operation->kind === MigrationOperationKind::DROP_TABLE) {
            // A normal DROP of an archived object is ordinary UP, never cleanup authority over its neighbours.
            if (!isset($objects[$key])) {
                $drop = new SqlTokens(TableStructure::tokens($operation->sql));
                $drop->expect('DROP');
                $drop->expect('TABLE');
                if (!$drop->takeIf('IF')) {
                    throw new RestoreFailedException("Object {$table->database}.{$table->table}: UP drops an absent table without IF EXISTS");
                }
            }
            unset($objects[$key]);
        } elseif (!isset($objects[$key])) {
            throw new RestoreFailedException("{$context}: UP expects an absent table in {$up}");
        } elseif ($operation->kind === MigrationOperationKind::RENAME_TABLE) {
            $new = $operation->renamedTo;
            if ($new === null || $new->database !== $table->database || $new->isBootstrap() || isset($objects[self::key($new)])) {
                throw new RestoreFailedException("Object {$table->database}.{$table->table}: ambiguous rename destination");
            }
            $previous = $objects[$key];
            unset($objects[$key]);
            $objects[self::key($new)] = new ProjectedObject($new, $previous->structure, $previous->origin);
            foreach ($objects as $object) {
                $object->structure?->renameReferences($table, $new);
            }
        } elseif ($operation->kind === MigrationOperationKind::ALTER_TABLE) {
            if ($objects[$key]->structure === null) {
                throw new RestoreFailedException("{$context}: ALTER structure is opaque in {$up}");
            }
            try {
                $objects[$key]->structure->alter($operation);
            } catch (RestoreFailedException $failure) {
                throw new RestoreFailedException("{$context}: ALTER in {$up}: " . $failure->getMessage(), previous: $failure);
            }
        }
        if ($validateReferences) {
            foreach ($objects as $object) {
                foreach ($object->structure?->foreignKeys ?? [] as $reference) {
                    $parent = $objects[self::key($reference->parent)] ?? null;
                    if ($parent === null || !$parent->baseTable) {
                        throw new RestoreFailedException("Object {$object->name->database}.{$object->name->table}: "
                            . 'UP references an absent parent table');
                    }
                    if ($parent->structure === null || array_diff($reference->parentColumns, array_keys($parent->structure->columns)) !== []) {
                        throw new RestoreFailedException("Object {$object->name->database}.{$object->name->table}: "
                            . 'UP parent columns cannot be established');
                    }
                    $indexed = false;
                    foreach ($parent->structure->keys as $index) {
                        if ($index->algorithm === 'BTREE'
                            && array_slice(array_keys($index->columns), 0, count($reference->parentColumns)) === $reference->parentColumns
                            && array_all(array_slice($index->columns, 0, count($reference->parentColumns)),
                                static fn (string $part): bool => json_decode($part, true)[0] === null)) {
                            $indexed = true;
                        }
                    }
                    if (!$indexed || $object->structure->options['engine'] !== 'innodb' || $parent->structure->options['engine'] !== 'innodb') {
                        throw new RestoreFailedException('UP foreign key parent has no proven supporting index');
                    }
                    foreach ($reference->columns as $position => $column) {
                        $childColumn = $object->structure->columns[$column];
                        $parentColumn = $parent->structure->columns[$reference->parentColumns[$position]];
                        if ($childColumn->type !== $parentColumn->type
                            || ($childColumn->attributes['charset'] ?? null) !== ($parentColumn->attributes['charset'] ?? null)
                            || ($childColumn->attributes['collation'] ?? null) !== ($parentColumn->attributes['collation'] ?? null)) {
                            throw new RestoreFailedException('UP foreign key column types or collations do not match');
                        }
                    }
                }
            }
        }
    }

    /**
     * @param MigrationStep $step Opaque operation and its UP file
     * @return RestoreFailedException Preparation refusal with the reader's reason when available
     */
    private static function opaqueOperation(MigrationStep $step): RestoreFailedException
    {
        $message = 'Opaque UP operation in ' . basename($step->file->path);
        $reason = $step->operation->refusalReason;
        if ($reason !== null) {
            $message .= ': ' . $reason;
        }
        return new RestoreFailedException($message);
    }

    /**
     * Current successful history proves structural provenance only. These requirements apply to
     * the complete future queue, after cleanup and import, rather than to the live target's rows.
     *
     * @param MigrationStep $step Complete direct DML effects and their UP file
     * @param array<string, ProjectedObject> $objects Tables available at this execution position
     * @param array<string, PreparedTarget> $targets Schemas prepared on this source
     * @throws RestoreFailedException When data access reaches unavailable or unproven rows
     */
    private static function dataReferences(MigrationStep $step, array $objects, array $targets): void
    {
        $up = basename($step->file->path);
        foreach ($step->operation->references as $table) {
            self::dataScope($table, $targets, $up);
            $context = "Object {$table->database}.{$table->table}: UP data access";
            $object = $objects[self::key($table)] ?? null;
            if ($object === null) {
                throw new RestoreFailedException("{$context} requires an absent table in {$up}");
            }
            if ($object->retained) {
                throw new RestoreFailedException("{$context} intersects unproven target-only rows in {$up}");
            }
            if (!$object->baseTable) {
                throw new RestoreFailedException("{$context} through a view is opaque in {$up}");
            }
        }
    }

    /**
     * @param TableName $table Direct data requirement, including the legacy unknown-level path
     * @param array<string, PreparedTarget> $targets Selected schemas on this execution source
     * @param string $up Basename of the UP file that requires the table
     * @throws RestoreFailedException When DML bypasses bootstrap ownership or prepared bindings
     */
    private static function dataScope(TableName $table, array $targets, string $up): void
    {
        $context = "Object {$table->database}.{$table->table}: UP data access";
        if ($table->isBootstrap()) {
            throw new RestoreFailedException("{$context} touches a bootstrap table in {$up}");
        }
        if (!isset($targets[$table->database])) {
            throw new RestoreFailedException("{$context} is outside prepared destinations in {$up}");
        }
    }

    /**
     * Dumps contain no triggers. Import drops those on archive tables; IF EXISTS also admits
     * an already absent service trigger, while the live catalog still protects retained owners.
     * No trigger removal supplies a table's CREATE provenance or weakens cleanup dependencies.
     *
     * @param MigrationOperation $operation One exact DROP TRIGGER IF EXISTS
     * @param array<string, ProjectedObject> $objects Structural state at this position
     * @param array<string, PreparedTarget> $targets Prepared schemas of this execution source
     * @param FullRestoreSchemaSnapshot $schema Existing physical trigger ownership catalog
     * @throws RestoreFailedException When trigger absence, visibility or owner independence is unproven
     */
    private static function dropTrigger(
        MigrationOperation $operation,
        array $objects,
        array $targets,
        FullRestoreSchemaSnapshot $schema,
    ): void {
        $name = $operation->trigger;
        if ($name === null || !isset($targets[$name->database]) || !$operation->ifExists) {
            throw new RestoreFailedException('UP trigger drop requires a prepared schema and IF EXISTS');
        }
        $index = $targets[$name->database]->connection->index;
        $metadata = $schema->schemas[$index];
        if (!$metadata->completeTriggerVisibility) {
            throw new RestoreFailedException('UP trigger ownership visibility is not proven');
        }
        foreach ($metadata->triggers as $trigger) {
            if (($trigger['TRIGGER_SCHEMA'] ?? null) !== $name->database || $trigger['TRIGGER_NAME'] !== $name->table) {
                continue;
            }
            $owner = new TableName((string)$trigger['EVENT_OBJECT_SCHEMA'], (string)$trigger['EVENT_OBJECT_TABLE']);
            $object = $objects[self::key($owner)] ?? null;
            if (!isset($targets[$owner->database]) || $owner->isBootstrap() || $object === null || $object->retained || !$object->baseTable) {
                throw new RestoreFailedException("Trigger {$name->database}.{$name->table}: UP drop intersects unproven target-only ownership");
            }
        }
    }

    /**
     * @param array<string, PreparedTarget> $targets Source's archive destinations
     * @param array<string, ProjectedObject> $objects Tables present before UP, after cleanup and import
     * @throws RestoreFailedException When an archive FK needs a table that cleanup removes
     */
    private static function archiveReferences(array $targets, array $objects): void
    {
        foreach ($targets as $target) {
            foreach ($target->dump->objects as $object) {
                foreach ($object->foreignKeys as $reference) {
                    $parent = new TableName($reference->referencedDatabase ?? $target->config->database, $reference->referencedTable);
                    if (!isset($objects[self::key($parent)])) {
                        throw new RestoreFailedException("Object {$target->config->database}.{$object->name}: "
                            . "archive references absent {$parent->database}.{$parent->table}");
                    }
                }
            }
        }
    }

    /**
     * @param list<TableDrop> $candidates Proven lineages before sorting
     * @param array<int, MigrationTargetEvidence> $evidence Physical bindings
     * @param FullRestoreSchemaSnapshot $schema Server-wide dependencies, including external schemas
     * @param TriggerRecreationProof $triggerProof Proof of triggers recreated on primary tables after restore
     * @return list<TableDrop> Children before parents, without disabling FK checks
     * @throws RestoreFailedException When visibility, external incoming links or cycles forbid cleanup
     */
    private static function dependencies(
        array $candidates,
        array $evidence,
        FullRestoreSchemaSnapshot $schema,
        TriggerRecreationProof $triggerProof,
    ): array {
        $nodes = [];
        $names = [];
        foreach ($candidates as $drop) {
            $server = $schema->schemas[$drop->index]->server;
            $table = new TableName($evidence[$drop->index]->binding->target->config->database, $drop->table);
            $nodes[$server . self::key($table)] = $drop;
            $names[$server][] = $table;
        }
        $edges = [];
        $incoming = array_fill_keys(array_keys($nodes), 0);
        foreach ($names as $server => $tables) {
            $metadata = $schema->servers[$server];
            $context = 'connection ' . $nodes[$server . self::key($tables[0])]->index . ', object '
                . $tables[0]->database . '.' . $tables[0]->table . ': ';
            if (!$metadata->completeVisibility) {
                throw RestoreFailedException::beforeDestructive($context . 'server-wide dependency visibility is not proven by direct global grants');
            }
            $proof = new DependencyProof($tables, $metadata->routines, array_column($metadata->functions, 'name'));
            $sqlMode = $schema->schemas[$nodes[$server . self::key($tables[0])]->index]->structureDefaults->sqlMode;
            foreach ($metadata->routines as $routine) {
                $proof->assertIndependent($routine[ServerMetadata::CREATE_SQL], (string)$routine['SQL_MODE'],
                    $context . 'routine ' . $routine['ROUTINE_SCHEMA'] . '.' . $routine['ROUTINE_NAME'], false);
            }
            foreach ($metadata->views as $view) {
                $proof->assertIndependent($view[ServerMetadata::CREATE_SQL], $sqlMode,
                    $context . 'view ' . $view['TABLE_SCHEMA'] . '.' . $view['TABLE_NAME']);
            }
            foreach ($metadata->events as $event) {
                $proof->assertIndependent($event[ServerMetadata::CREATE_SQL], (string)$event['SQL_MODE'],
                    $context . 'event ' . $event['EVENT_SCHEMA'] . '.' . $event['EVENT_NAME']);
            }
            foreach ($metadata->triggers as $trigger) {
                $recreated = false;
                foreach ($tables as $table) {
                    if ($trigger['EVENT_OBJECT_SCHEMA'] === $table->database && $trigger['EVENT_OBJECT_TABLE'] === $table->table) {
                        $triggerSchema = $trigger['TRIGGER_SCHEMA'] ?? null;
                        if (is_string($triggerSchema) && $triggerProof->proves(
                            $server,
                            $triggerSchema,
                            (string)$trigger['EVENT_OBJECT_SCHEMA'],
                            $table->table,
                            (string)$trigger['TRIGGER_NAME'],
                        )) {
                            $recreated = true;
                            break;
                        }
                        $message = $context . 'trigger ' . $trigger['TRIGGER_NAME'] . ' would be removed without a recreation proof';
                        if ($triggerProof->refusalReason !== null) {
                            $message .= ' (' . $triggerProof->refusalReason . ')';
                        }
                        throw RestoreFailedException::beforeDestructive($message);
                    }
                }
                if ($recreated) {
                    continue;
                }
                $proof->assertIndependent($trigger[ServerMetadata::CREATE_SQL], (string)$trigger['SQL_MODE'],
                    $context . 'trigger ' . $trigger['TRIGGER_NAME']);
            }
            foreach ($evidence as $facts) {
                $index = $facts->binding->target->connection->index;
                if ($schema->schemas[$index]->server !== $server) {
                    continue;
                }
                foreach ($facts->pending ?? [] as $step) {
                    $stepSqlMode = $schema->schemas[$facts->binding->source->connection->index]->structureDefaults->sqlMode;
                    $proof->assertCallsIndependent($step->operation->sql, $stepSqlMode, $context . basename($step->file->path));
                }
                foreach ($facts->binding->target->dump->objects as $object) {
                    if ($object->type === DumpObjectType::VIEW) {
                        $proof->assertIndependent($object->createSql, $sqlMode, $context . 'archived view ' . $object->name);
                    }
                }
            }
            foreach ($metadata->foreignKeys as $row) {
                $parent = $server . self::key(new TableName((string)$row['REFERENCED_TABLE_SCHEMA'], (string)$row['REFERENCED_TABLE_NAME']));
                if (!isset($nodes[$parent])) {
                    continue;
                }
                $child = $server . self::key(new TableName((string)$row['TABLE_SCHEMA'], (string)$row['TABLE_NAME']));
                if (!isset($nodes[$child])) {
                    throw RestoreFailedException::beforeDestructive($context . 'incoming FK ' . $row['TABLE_SCHEMA'] . '.'
                        . $row['TABLE_NAME'] . '.' . $row['CONSTRAINT_NAME'] . ' belongs to a preserved object (' . $row['DELETE_RULE'] . ')');
                }
                if (!isset($edges[$child][$parent])) {
                    $edges[$child][$parent] = true;
                    $incoming[$parent]++;
                }
            }
        }
        $ordered = [];
        while ($nodes !== []) {
            $progress = false;
            foreach ($nodes as $key => $drop) {
                if ($incoming[$key] !== 0) {
                    continue;
                }
                $ordered[] = $drop;
                unset($nodes[$key]);
                foreach ($edges[$key] ?? [] as $parent => $edge) {
                    $incoming[$parent]--;
                }
                $progress = true;
            }
            if (!$progress) {
                $drop = reset($nodes);
                throw RestoreFailedException::beforeDestructive("connection {$drop->index}, object {$drop->table}: "
                    . 'cleanup dependencies contain a cycle');
            }
        }
        return $ordered;
    }

    /**
     * @param TableName $table Schema and exact table
     * @return string Unambiguous invocation-local physical key, scoped by the caller's server
     */
    private static function key(TableName $table): string
    {
        return json_encode([$table->database, $table->table]);
    }

    /**
     * @param MigrationStep $step Exact direct CREATE source
     * @return string File and execution position, independent of later ALTER/RENAME names
     */
    private static function origin(MigrationStep $step): string
    {
        return json_encode([$step->file->path, $step->statementIndex]);
    }
}
