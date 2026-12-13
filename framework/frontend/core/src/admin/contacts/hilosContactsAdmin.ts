// Admin /hilos/contacts section state: reads the live `hilosContactBlocks` and
// `hilosAdminContacts` page lists alongside `introLine` and `contactTypes` page
// data from the active page scope, groups every contact into its owning block,
// keeps empty blocks and hidden contacts, and orders both blocks and contacts by
// `(position, id)`.
import { type ActionLifecycle } from '../../connection/actionLifecycle.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { type EntityRef } from '../../state/EntityStore.js'
import {
  readBoolean,
  readNumber,
  readString,
  readStringOrNull,
} from '../../state/fieldReaders.js'
import { type ScopeManager } from '../../state/ScopeManager.js'
import { computedSignal, type ReadonlySignal } from '../../state/signal.js'

/** Browser list key declared by HilosContactBlocksBrowserList::LIST. */
export const HILOS_ADMIN_CONTACT_BLOCKS_LIST = 'hilosContactBlocks'

/** Browser list key declared by HilosAdminContactsBrowserList::LIST. */
export const HILOS_ADMIN_CONTACTS_LIST = 'hilosAdminContacts'

/** Page data key declared by AbstractHilosContactsPage::DATA_INTRO_LINE. */
export const HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY = 'introLine'

/** Page data key declared by AbstractHilosContactsPage::DATA_CONTACT_TYPES. */
export const HILOS_ADMIN_CONTACT_TYPES_KEY = 'contactTypes'

/** List slot carrying the normalized contact block entity reference. */
export const CONTACT_BLOCKS_SLOT = 'contactBlocks'

/** List slot carrying the normalized contact entity reference. */
export const CONTACTS_SLOT = 'contacts'

/** Row payload keys of an admin contact slot. */
const AdminContactRowKey = {
  id: 'id',
  blockId: 'blockId',
  type: 'type',
  typeLabel: 'typeLabel',
  label: 'label',
  value: 'value',
  icon: 'icon',
  href: 'href',
  position: 'position',
  visible: 'visible',
} as const

/** Row payload keys of an admin contact block slot. */
const AdminContactBlockRowKey = {
  id: 'id',
  title: 'title',
  description: 'description',
  position: 'position',
} as const

/** Catalog keys of one contact type entry in page data. */
const ContactTypeCatalogRowKey = {
  key: 'key',
  label: 'label',
  icon: 'icon',
  hint: 'hint',
} as const

/** Context binding the active page scopes and action lifecycle to the admin Contacts section. */
export interface HilosContactsAdminContext {
  /** Application scope manager holding the active page scope and entities. */
  readonly scopes: ScopeManager
  /** Application action lifecycle used for tracked admin Contacts mutations. */
  readonly actions: ActionLifecycle
}

/** One closed contact type option delivered on `/hilos/contacts` for contact forms. */
export interface HilosContactTypeOption {
  /** Stable contact type key (`email`, `phone`, `github`, etc.). */
  readonly key: string
  /** Human-readable contact type label (`Email`, `Phone`, `GitHub`, etc.). */
  readonly label: string
  /** Decorative Bootstrap Icons class (`bi-envelope`, etc.). */
  readonly icon: string
  /** Server-supplied format hint shown beneath the value field. */
  readonly hint: string
}

/** One contact row ready for the admin /hilos/contacts view, visible or hidden. */
export interface HilosAdminContactItem {
  /** Stable contact row id. */
  readonly id: number
  /** Owning contact block id. */
  readonly blockId: number
  /** Closed contact type key (`email`, `phone`, `github`, etc.). */
  readonly type: string
  /** Human-readable contact type label computed on the server. */
  readonly typeLabel: string
  /** Optional custom label shown in place of the raw value. */
  readonly label: string | null
  /** Raw normalized contact value stored on the server. */
  readonly value: string
  /** Visible link label: `label` when non-empty, otherwise `value`. */
  readonly displayText: string
  /** Bootstrap icon class computed on the server (`bi-*`). */
  readonly icon: string
  /** Normalized link URI computed on the server (`mailto:`, `tel:`, `https://`). */
  readonly href: string
  /** Sort position inside the owning contact block. */
  readonly position: number
  /** Whether guests see this contact on the public /contacts page. */
  readonly visible: boolean
}

/** One contact block ready for the admin /hilos/contacts view, empty or populated. */
export interface HilosAdminContactBlock {
  /** Stable contact block row id. */
  readonly id: number
  /** Block heading rendered as `<h2>`. */
  readonly title: string
  /** Optional block description shown below the heading. */
  readonly description: string | null
  /** Sort position among contact blocks. */
  readonly position: number
  /** All contacts of this block (visible and hidden) ordered by `(position, id)`. */
  readonly contacts: readonly HilosAdminContactItem[]
}

/** Reactive view-model state of the admin /hilos/contacts page. */
export interface HilosAdminContactsState {
  /** True until the active `/hilos/contacts` subscription delivers `introLine`. */
  readonly loading: boolean
  /** Current section-level intro line; empty string when unset. */
  readonly introLine: string
  /** All contact blocks (including empty blocks) ordered by `(position, id)`. */
  readonly blocks: readonly HilosAdminContactBlock[]
  /** Ordered closed contact type catalog delivered on the page response. */
  readonly contactTypes: readonly HilosContactTypeOption[]
}

/**
 * The reference a list slot holds, or undefined for a slot that holds none.
 *
 * @param slot The normalized slot value.
 */
function referenceSlot(slot: unknown): EntityRef | undefined {
  if (typeof slot !== 'object' || slot === null || Array.isArray(slot)) {
    return undefined
  }
  const { type, id } = slot as Partial<EntityRef>

  return typeof type === 'string' &&
    (typeof id === 'string' || typeof id === 'number')
    ? { type, id }
    : undefined
}

/**
 * Order blocks or contacts by ascending `(position, id)`.
 *
 * @param left First entry to compare.
 * @param right Second entry to compare.
 */
function byPositionThenId(
  left: { readonly position: number; readonly id: number },
  right: { readonly position: number; readonly id: number },
): number {
  return left.position - right.position || left.id - right.id
}

/**
 * Group resolved admin contact blocks and contacts into ordered blocks, keeping
 * empty blocks and hidden contacts.
 *
 * @param blocks Resolved contact block field records.
 * @param contacts Resolved contact field records.
 */
export function groupAdminContacts(
  blocks: readonly Readonly<Record<string, unknown>>[],
  contacts: readonly Readonly<Record<string, unknown>>[],
): HilosAdminContactBlock[] {
  const grouped = new Map<
    number,
    {
      id: number
      title: string
      description: string | null
      position: number
      contacts: HilosAdminContactItem[]
    }
  >()

  for (const rawBlock of blocks) {
    const id = readNumber(rawBlock, AdminContactBlockRowKey.id)
    if (grouped.has(id)) {
      continue
    }
    grouped.set(id, {
      id,
      title: readString(rawBlock, AdminContactBlockRowKey.title),
      description: readStringOrNull(
        rawBlock,
        AdminContactBlockRowKey.description,
      ),
      position: readNumber(rawBlock, AdminContactBlockRowKey.position),
      contacts: [],
    })
  }

  for (const rawContact of contacts) {
    const blockId = readNumber(rawContact, AdminContactRowKey.blockId)
    const group = grouped.get(blockId)
    if (group === undefined) {
      continue
    }
    const label = readStringOrNull(rawContact, AdminContactRowKey.label)
    const value = readString(rawContact, AdminContactRowKey.value)
    group.contacts.push({
      id: readNumber(rawContact, AdminContactRowKey.id),
      blockId,
      type: readString(rawContact, AdminContactRowKey.type),
      typeLabel: readString(rawContact, AdminContactRowKey.typeLabel),
      label,
      value,
      displayText: label !== null && label !== '' ? label : value,
      icon: readString(rawContact, AdminContactRowKey.icon),
      href: readString(rawContact, AdminContactRowKey.href),
      position: readNumber(rawContact, AdminContactRowKey.position),
      visible: readBoolean(rawContact, AdminContactRowKey.visible),
    })
  }

  return [...grouped.values()]
    .map((group) => ({
      id: group.id,
      title: group.title,
      description: group.description,
      position: group.position,
      contacts: [...group.contacts].sort(byPositionThenId),
    }))
    .sort(byPositionThenId)
}

/**
 * Parse the ordered contact-type catalog delivered in page data, skipping malformed entries.
 *
 * @param raw Raw page-data value under `contactTypes`.
 */
function readContactTypes(raw: unknown): HilosContactTypeOption[] {
  if (!Array.isArray(raw)) {
    return []
  }

  const options: HilosContactTypeOption[] = []
  for (const entry of raw) {
    if (typeof entry !== 'object' || entry === null || Array.isArray(entry)) {
      continue
    }
    const record = entry as Readonly<Record<string, unknown>>
    const key = record[ContactTypeCatalogRowKey.key]
    const label = record[ContactTypeCatalogRowKey.label]
    const icon = record[ContactTypeCatalogRowKey.icon]
    const hint = record[ContactTypeCatalogRowKey.hint]
    if (
      typeof key !== 'string' ||
      typeof label !== 'string' ||
      typeof icon !== 'string' ||
      typeof hint !== 'string'
    ) {
      continue
    }
    options.push({ key, label, icon, hint })
  }

  return options
}

/**
 * Resolve the admin /hilos/contacts page state reactively from the active page scope.
 *
 * @param context Context carrying the application's scope manager and action lifecycle.
 */
export function createHilosContactsAdmin(
  context: HilosContactsAdminContext,
): ReadonlySignal<HilosAdminContactsState> {
  const { scopes } = context
  const introLineSignal = scopes.pageDataSignal(
    HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  )
  const contactTypesSignal = scopes.pageDataSignal(
    HILOS_ADMIN_CONTACT_TYPES_KEY,
  )
  const blockItemsSignal = scopes.pageListSignal(
    HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  )
  const contactItemsSignal = scopes.pageListSignal(HILOS_ADMIN_CONTACTS_LIST)

  return computedSignal((): HilosAdminContactsState => {
    if (scopes.page()?.key !== HilosPages.CONTACTS) {
      return {
        loading: true,
        introLine: '',
        blocks: [],
        contactTypes: [],
      }
    }

    const rawIntroLine = introLineSignal.get()
    if (rawIntroLine === undefined) {
      return {
        loading: true,
        introLine: '',
        blocks: [],
        contactTypes: [],
      }
    }

    const blocks: Readonly<Record<string, unknown>>[] = []
    for (const item of blockItemsSignal.get()) {
      const ref = referenceSlot(item.slots[CONTACT_BLOCKS_SLOT])
      const fields = ref ? scopes.entitySignal(ref).get()?.fields : undefined
      if (fields !== undefined) {
        blocks.push(fields)
      }
    }

    const contacts: Readonly<Record<string, unknown>>[] = []
    for (const item of contactItemsSignal.get()) {
      const ref = referenceSlot(item.slots[CONTACTS_SLOT])
      const fields = ref ? scopes.entitySignal(ref).get()?.fields : undefined
      if (fields !== undefined) {
        contacts.push(fields)
      }
    }

    return {
      loading: false,
      introLine: typeof rawIntroLine === 'string' ? rawIntroLine : '',
      blocks: groupAdminContacts(blocks, contacts),
      contactTypes: readContactTypes(contactTypesSignal.get()),
    }
  })
}
