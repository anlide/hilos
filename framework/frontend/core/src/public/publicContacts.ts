// Public /contacts page state: reads the live `hilosPublicContacts` page list
// and `introLine` page data from the normalized page scope, groups visible
// contacts by their block, and orders both blocks and contacts by `(position, id)`.
// Hidden contacts and empty blocks never arrive on the wire, so when the last
// visible contact of a block disappears from the list, the block disappears here too.
import { type EntityRef } from '../state/EntityStore.js'
import {
  readNumber,
  readString,
  readStringOrNull,
} from '../state/fieldReaders.js'
import { type ScopeManager } from '../state/ScopeManager.js'
import { computedSignal, type ReadonlySignal } from '../state/signal.js'

/** Browser list key declared by HilosPublicContactsBrowserList::LIST. */
export const HILOS_PUBLIC_CONTACTS_LIST = 'hilosPublicContacts'

/** Page data key declared by AbstractHilosPublicContactsPage::DATA_INTRO_LINE. */
export const HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY = 'introLine'

/** List slot carrying the normalized contact entity reference. */
const CONTACTS_SLOT = 'contacts'

/** List slot carrying the normalized contact block entity reference. */
const CONTACT_BLOCKS_SLOT = 'contactBlocks'

/** Row payload keys of a public contact slot. */
const PublicContactRowKey = {
  id: 'id',
  blockId: 'blockId',
  type: 'type',
  label: 'label',
  value: 'value',
  position: 'position',
  icon: 'icon',
  href: 'href',
} as const

/** Row payload keys of a public contact block slot. */
const PublicContactBlockRowKey = {
  id: 'id',
  title: 'title',
  description: 'description',
  position: 'position',
} as const

/** One resolved list row pairing a public contact slot with its block slot. */
export interface HilosPublicContactRow {
  /** Raw fields of the contact slot. */
  readonly contact: Readonly<Record<string, unknown>>
  /** Raw fields of the contact block slot. */
  readonly block: Readonly<Record<string, unknown>>
}

/** One visible contact entry ready for the public /contacts view. */
export interface HilosPublicContactItem {
  /** Stable contact row id. */
  readonly id: number
  /** Owning contact block id. */
  readonly blockId: number
  /** Closed contact type key (`email`, `phone`, `github`, etc.). */
  readonly type: string
  /** Optional custom label shown in place of the raw value. */
  readonly label: string | null
  /** Raw contact value as stored on the server. */
  readonly value: string
  /** Visible link label: `label` when non-empty, otherwise `value`. */
  readonly displayText: string
  /** Bootstrap icon class computed on the server (`bi-*`). */
  readonly icon: string
  /** Normalized link URI computed on the server (`mailto:`, `tel:`, `https://`). */
  readonly href: string
  /** Sort position inside the contact block. */
  readonly position: number
}

/** One visible contact block containing at least one visible contact. */
export interface HilosPublicContactBlock {
  /** Stable contact block row id. */
  readonly id: number
  /** Block heading rendered as `<h2>`. */
  readonly title: string
  /** Optional block description shown below the heading. */
  readonly description: string | null
  /** Sort position among public contact blocks. */
  readonly position: number
  /** Visible contacts of this block ordered by `(position, id)`. */
  readonly contacts: readonly HilosPublicContactItem[]
}

/** Reactive view-model state of the public /contacts page. */
export interface HilosPublicContactsState {
  /** True until the page subscription delivers the first `introLine` answer. */
  readonly loading: boolean
  /** Optional intro line shown above the blocks or empty state; empty string when unset. */
  readonly introLine: string
  /** Visible contact blocks ordered by `(position, id)`. */
  readonly blocks: readonly HilosPublicContactBlock[]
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
 * Group resolved public contact rows into ordered blocks and contacts.
 *
 * @param rows Resolved contact and contact-block slot pairs.
 */
export function groupPublicContacts(
  rows: readonly HilosPublicContactRow[],
): HilosPublicContactBlock[] {
  const blocks = new Map<
    number,
    {
      id: number
      title: string
      description: string | null
      position: number
      contacts: HilosPublicContactItem[]
    }
  >()

  for (const row of rows) {
    const label = readStringOrNull(row.contact, PublicContactRowKey.label)
    const value = readString(row.contact, PublicContactRowKey.value)
    const contact: HilosPublicContactItem = {
      id: readNumber(row.contact, PublicContactRowKey.id),
      blockId: readNumber(row.contact, PublicContactRowKey.blockId),
      type: readString(row.contact, PublicContactRowKey.type),
      label,
      value,
      displayText: label !== null && label !== '' ? label : value,
      icon: readString(row.contact, PublicContactRowKey.icon),
      href: readString(row.contact, PublicContactRowKey.href),
      position: readNumber(row.contact, PublicContactRowKey.position),
    }

    const blockId = readNumber(row.block, PublicContactBlockRowKey.id)
    let group = blocks.get(blockId)
    if (group === undefined) {
      group = {
        id: blockId,
        title: readString(row.block, PublicContactBlockRowKey.title),
        description: readStringOrNull(
          row.block,
          PublicContactBlockRowKey.description,
        ),
        position: readNumber(row.block, PublicContactBlockRowKey.position),
        contacts: [],
      }
      blocks.set(blockId, group)
    }
    group.contacts.push(contact)
  }

  return [...blocks.values()]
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
 * Resolve the public /contacts page state reactively from the current page scope.
 *
 * @param scopes The application's scope manager holding the current page scope.
 */
export function createHilosPublicContacts(
  scopes: ScopeManager,
): ReadonlySignal<HilosPublicContactsState> {
  const introLineSignal = scopes.pageDataSignal(
    HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY,
  )
  const itemsSignal = scopes.pageListSignal(HILOS_PUBLIC_CONTACTS_LIST)

  return computedSignal((): HilosPublicContactsState => {
    const rawIntroLine = introLineSignal.get()
    if (rawIntroLine === undefined) {
      return {
        loading: true,
        introLine: '',
        blocks: [],
      }
    }

    const rows: HilosPublicContactRow[] = []
    for (const item of itemsSignal.get()) {
      const contactRef = referenceSlot(item.slots[CONTACTS_SLOT])
      const blockRef = referenceSlot(item.slots[CONTACT_BLOCKS_SLOT])
      const contact = contactRef
        ? scopes.entitySignal(contactRef).get()?.fields
        : undefined
      const block = blockRef
        ? scopes.entitySignal(blockRef).get()?.fields
        : undefined
      if (contact !== undefined && block !== undefined) {
        rows.push({ contact, block })
      }
    }

    return {
      loading: false,
      introLine: typeof rawIntroLine === 'string' ? rawIntroLine : '',
      blocks: groupPublicContacts(rows),
    }
  })
}
