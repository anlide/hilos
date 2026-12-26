// The normalizer — the ONE ingest boundary of the data model. The backend
// prepares, per subscription, the exact structure the frontend receives, and
// exactly this layer may touch that raw payload: entity fragments are upserted
// into the scope's entity store and replaced by EntityRef references; plain
// data lands in the data store as-is; list items land in the list store, their
// entity-bearing slots upserted and referenced exactly like an entity slot, so
// an entity update fans out through the entity store and is never re-streamed
// per list. Everything downstream reads selectors only — reshaping or spreading
// a raw payload into ad-hoc local state is a gross Hilos violation. Table rows,
// the remaining payload kind, arrive with the table-subscription step.
//
// The payload shape is the SDK-side contract derived from data-model.md; the
// wire form is confirmed against it at the page-subscription contract gate.

import { type EntityId, type EntityRef } from './EntityStore.js'
import { type Scope } from './ScopeManager.js'
import { createSignal, type WritableSignal } from './signal.js'
import { type TableRow } from './TableRowsStore.js'

const applyingPayloads = new WeakMap<Scope, WritableSignal<boolean>>()

function applyingPayload(scope: Scope): WritableSignal<boolean> {
  let applying = applyingPayloads.get(scope)
  if (applying === undefined) {
    applying = createSignal(false)
    applyingPayloads.set(scope, applying)
  }

  return applying
}

/**
 * Whether the scope is between writes of one payload. A reader combining
 * sections can wait for the final state while the stores still publish each
 * write synchronously.
 *
 * @param scope The scope whose data the reader combines.
 */
export function scopePayloadIsApplying(scope: Scope): boolean {
  return applyingPayload(scope).get()
}

/**
 * One entity's curated projection inside a payload slot. The stable `id` is
 * what makes the slot an entity by convention; the fragment is stored as-is,
 * `id` included.
 */
export type EntityFragment = { id: EntityId } & Record<string, unknown>

/**
 * One list item on the wire: its identity/order key plus its slots. A slot is
 * an entity fragment (or list of them) or a plain value, told apart the same
 * way an entity slot is — see {@link normalizeSlot}.
 */
export interface ListItemFragment {
  itemKey: EntityId
  slots: Record<string, unknown>
}

/**
 * One list collection on the wire: an incremental delivery of items and the
 * keys removed since the last one. A snapshot upserts every item with no
 * deletes; a delta carries only the changed items and the removed keys. When
 * `cleared` is set the whole list is truncated first — the source collection was
 * cleared backend-side (a deleteAll/DB_SYNC_CLEARED) — and any `items` in the
 * same section then apply on top of the empty list.
 */
export interface ListSection {
  cleared?: boolean
  items?: ListItemFragment[]
  deleted?: EntityId[]
}

/**
 * One table row on the wire: its identity key plus its slots, the twin of
 * {@link ListItemFragment} with a `rowKey` in place of an `itemKey`. A slot is
 * an entity fragment (or list of them) or a plain value, told apart the same
 * way an entity slot is — see {@link normalizeSlot}.
 */
export interface TableRowFragment {
  rowKey: EntityId
  slots: Record<string, unknown>

  /**
   * Slot keys whose values have stopped being kept up to date, absent on a row
   * that is entirely current. Carried through untouched: these are the row's own
   * slot keys, not entities, and there is nothing in them to normalize.
   */
  staleSources?: readonly string[]
}

/**
 * One table collection on the wire, the twin of {@link ListSection}: an
 * incremental delivery of rows and the keys removed since the last one. A
 * snapshot upserts every row with no deletes; a delta carries only the changed
 * rows and the removed keys. When `cleared` is set the whole table is truncated
 * first — the source collection was cleared backend-side — and any `rows` in
 * the same section then apply on top of the empty table.
 */
export interface TableSection {
  cleared?: boolean
  rows?: TableRowFragment[]
  deleted?: EntityId[]
}

/** A scope-shaped payload: entity slots, the scope's own data, and its lists. */
export interface ScopePayload {
  /**
   * Entity fragments by source slot. A slot's `sourceKey` is a binding-local
   * alias, not a type — see {@link NormalizerOptions.entityTypes}.
   */
  entities?: Record<string, EntityFragment | EntityFragment[] | null>

  /** The scope's non-table, non-entity data: scalars and blobs by name. */
  data?: Record<string, unknown>

  /** Ordered list collections by list key. */
  lists?: Record<string, ListSection>

  /** Table row collections by table key (the heavy windowed primitive). */
  tables?: Record<string, TableSection>

  /**
   * The first window of each viewport table, by table key (HIL-642).
   *
   * Declared so the wire schema and this type stay one shape, and ignored here on purpose:
   * a window is held by the table's own controller, which normalizes its rows without
   * storing them in the scope. A copy in the scope would be a second holder of one window,
   * and the two would part company on the first delta.
   */
  windows?: Record<string, unknown>

  /**
   * The refusal of each viewport table whose first window could not be built, by
   * table key (HIL-943). Declared so the wire schema and this type stay one shape,
   * and ignored here on purpose: a refusal is held by the table's own controller,
   * the same way a window is.
   */
  refusedWindows?: Record<string, unknown>
}

export interface NormalizerOptions {
  /**
   * sourceKey → canonical entityType, for slots whose binding alias differs
   * from the type (e.g. `db_author` → `user`) or that share one type. A slot
   * without an override is its own entityType. The same map governs entity
   * slots inside list items, so a list's references dedupe against entities
   * delivered elsewhere.
   */
  entityTypes?: Record<string, string>
}

/**
 * Ingest a payload into its scope: upsert every entity slot's fragments and
 * leave references in the data store, store plain data as-is, and fold each
 * list's items and deletions into the list store. Entity-bearing list slots
 * are upserted and referenced just like top-level entity slots.
 *
 * @param scope The scope the subscription delivered this payload for.
 * @param payload The raw scope-shaped payload.
 * @param options Binding-local entity-type overrides for this payload's slots.
 */
export function ingest(
  scope: Scope,
  payload: ScopePayload,
  options: NormalizerOptions = {},
): void {
  ingestWhileCurrent(scope, payload, options)
}

/**
 * Keep normalizing only while the delivery owns the destination.
 *
 * @param scope The scope receiving the payload.
 * @param payload The raw scope-shaped payload.
 * @param options Binding-local entity-type overrides for the payload's slots.
 * @param isCurrent Whether the delivery can still write to the scope after each reactive write.
 * @param omitData Inline data keys to leave at their current values.
 * @param pageSubscriptionProof Proof accompanying the page response's plain data.
 */
export function ingestWhileCurrent(
  scope: Scope,
  payload: ScopePayload,
  options: NormalizerOptions,
  isCurrent?: () => boolean,
  omitData?: readonly string[],
  pageSubscriptionProof?: string,
): void {
  const slots = payload.entities ?? {}
  const data = payload.data ?? {}
  const lists = payload.lists ?? {}
  const tables = payload.tables ?? {}
  for (const key of Object.keys(data)) {
    if (key in slots) {
      throw new Error(
        `Payload key '${key}' is both an entity slot and a data key`,
      )
    }
  }
  for (const key of Object.keys(lists)) {
    if (key in slots) {
      throw new Error(`Payload key '${key}' is both a list and an entity slot`)
    }
    if (key in data) {
      throw new Error(`Payload key '${key}' is both a list and a data key`)
    }
  }
  for (const key of Object.keys(tables)) {
    if (key in slots) {
      throw new Error(`Payload key '${key}' is both a table and an entity slot`)
    }
    if (key in data) {
      throw new Error(`Payload key '${key}' is both a table and a data key`)
    }
    if (key in lists) {
      throw new Error(`Payload key '${key}' is both a table and a list`)
    }
  }

  const applying = applyingPayload(scope)
  const alreadyApplying = applying.get()
  try {
    applying.set(true)
    for (const [sourceKey, fragments] of Object.entries(slots)) {
      if (isCurrent && !isCurrent()) return
      if (fragments === null) {
        // A null slot is the downgrade signal: the entity left the slot (the
        // session user on logout). Clear the reference so the slot's selectors
        // read empty — the symmetric inverse of upserting a fragment.
        scope.data.set(sourceKey, undefined)

        continue
      }
      const type = entityTypeFor(sourceKey, options)
      const value = Array.isArray(fragments)
        ? fragments.map((fragment) =>
            ingestFragment(scope, type, sourceKey, fragment, isCurrent),
          )
        : ingestFragment(scope, type, sourceKey, fragments, isCurrent)
      if (isCurrent && !isCurrent()) return
      scope.data.set(sourceKey, value)
    }
    for (const [key, value] of Object.entries(data)) {
      if (isCurrent && !isCurrent()) return
      if (omitData?.includes(key)) continue
      scope.data.set(key, value, pageSubscriptionProof)
    }
    for (const [listKey, section] of Object.entries(lists)) {
      if (isCurrent && !isCurrent()) return
      ingestList(scope, listKey, section, options, isCurrent)
    }
    for (const [tableKey, section] of Object.entries(tables)) {
      if (isCurrent && !isCurrent()) return
      ingestTable(scope, tableKey, section, options, isCurrent)
    }
  } finally {
    applying.set(alreadyApplying)
  }
}

function ingestList(
  scope: Scope,
  listKey: string,
  section: ListSection,
  options: NormalizerOptions,
  isCurrent?: () => boolean,
): void {
  if (section.cleared) {
    scope.lists.clear(listKey)
  }
  for (const item of section.items ?? []) {
    const slots: Record<string, unknown> = {}
    for (const [sourceKey, value] of Object.entries(item.slots)) {
      slots[sourceKey] = normalizeSlot(
        scope,
        sourceKey,
        value,
        options,
        isCurrent,
      )
    }
    if (isCurrent && !isCurrent()) return
    scope.lists.upsert(listKey, item.itemKey, slots)
  }
  for (const itemKey of section.deleted ?? []) {
    if (isCurrent && !isCurrent()) return
    scope.lists.delete(listKey, itemKey)
  }
}

/**
 * Ingest one table section — the twin of {@link ingestList}: truncate first
 * when cleared, upsert each row with its slots normalized (entity slots reduced
 * to references exactly like list-item slots), then drop the deleted row keys.
 */
function ingestTable(
  scope: Scope,
  tableKey: string,
  section: TableSection,
  options: NormalizerOptions,
  isCurrent?: () => boolean,
): void {
  if (section.cleared) {
    scope.tables.clear(tableKey)
  }
  for (const row of section.rows ?? []) {
    const slots: Record<string, unknown> = {}
    for (const [sourceKey, value] of Object.entries(row.slots)) {
      slots[sourceKey] = normalizeSlot(
        scope,
        sourceKey,
        value,
        options,
        isCurrent,
      )
    }
    if (isCurrent && !isCurrent()) return
    scope.tables.upsert(tableKey, row.rowKey, slots, row.staleSources)
  }
  for (const rowKey of section.deleted ?? []) {
    if (isCurrent && !isCurrent()) return
    scope.tables.delete(tableKey, rowKey)
  }
}

/**
 * Normalize one table row fragment to a store row — entity-bearing slots reduced
 * to references — WITHOUT writing it to a store. The server-windowed table
 * controller holds its own window, so the subscription wiring normalizes
 * `table_window` / `table_viewport_delta` rows through this and hands them to the
 * controller (the normalizer stays the only code touching the raw payload).
 *
 * @param scope The scope whose entity store the row's entity slots upsert into.
 * @param fragment The raw table row fragment (`{rowKey, slots}`).
 * @param options Binding-local entity-type overrides for the row's slots.
 * @return The store row with entity slots reduced to references.
 */
export function normalizeTableRow(
  scope: Scope,
  fragment: TableRowFragment,
  options: NormalizerOptions = {},
): TableRow {
  return normalizeTableRowWhileCurrent(scope, fragment, options)
}

/**
 * @param scope The scope receiving the row's entity fragments.
 * @param fragment The raw table row fragment.
 * @param options Binding-local entity-type overrides for the row's slots.
 * @param isCurrent Whether the page response still owns the scope.
 */
export function normalizeTableRowWhileCurrent(
  scope: Scope,
  fragment: TableRowFragment,
  options: NormalizerOptions,
  isCurrent?: () => boolean,
): TableRow {
  const slots: Record<string, unknown> = {}
  for (const [sourceKey, value] of Object.entries(fragment.slots)) {
    slots[sourceKey] = normalizeSlot(
      scope,
      sourceKey,
      value,
      options,
      isCurrent,
    )
  }

  return fragment.staleSources
    ? {
        rowKey: String(fragment.rowKey),
        slots,
        staleSources: fragment.staleSources,
      }
    : { rowKey: String(fragment.rowKey), slots }
}

/**
 * Normalize one list-item slot: an entity fragment (or array of them) is
 * upserted and reduced to an `EntityRef` (or `EntityRef[]`); anything without a
 * stable `id` — a scalar, a blob, a foreign-key value — is kept as-is. This is
 * the permissive sibling of the entity-section rule, where every slot must be
 * an entity.
 */
function normalizeSlot(
  scope: Scope,
  sourceKey: string,
  value: unknown,
  options: NormalizerOptions,
  isCurrent?: () => boolean,
): unknown {
  const type = entityTypeFor(sourceKey, options)
  if (Array.isArray(value)) {
    return value.map((element) =>
      isEntityFragment(element)
        ? ingestFragment(scope, type, sourceKey, element, isCurrent)
        : element,
    )
  }
  if (isEntityFragment(value)) {
    return ingestFragment(scope, type, sourceKey, value, isCurrent)
  }

  return value
}

/** A slot value is an entity iff it is an object bearing a non-null `id`. */
function isEntityFragment(value: unknown): value is EntityFragment {
  return (
    typeof value === 'object' &&
    value !== null &&
    !Array.isArray(value) &&
    (value as { id?: unknown }).id != null
  )
}

function entityTypeFor(sourceKey: string, options: NormalizerOptions): string {
  return options.entityTypes?.[sourceKey] ?? sourceKey
}

function ingestFragment(
  scope: Scope,
  type: string,
  sourceKey: string,
  fragment: EntityFragment,
  isCurrent?: () => boolean,
): EntityRef {
  // Runtime guard for payloads that reach the boundary untyped.
  const { id } = fragment as { id?: EntityId | null }
  if (id == null) {
    throw new Error(`Entity fragment in slot '${sourceKey}' has no stable id`)
  }
  const ref: EntityRef = { type, id }
  if (!isCurrent || isCurrent()) scope.entities.upsert(ref, fragment)

  return ref
}
