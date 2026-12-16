import { TestBed } from '@angular/core/testing'
import { HilosContactsPage } from '@hilos/angular/admin/contacts'
import { HILOS_ROUTER } from '@hilos/angular/base'
import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACT_TYPES_KEY,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACTS_LIST,
  type HilosContactTypeOption,
} from '@hilos/core/admin/contacts'
import {
  ActionLifecycle,
  bindAdminAccess,
  createAppPageRouter,
  createSignal,
  HilosConnection,
  HilosPages,
  hilosToasts,
  ingest,
  pageIdentity,
  ScopeManager,
  type Scope,
  type WebSocketLike,
} from '@hilos/core/base'
import { afterEach } from 'vitest'

const page = HilosPages.CONTACTS
const routes = createAppPageRouter({})
export const SECTION_LEAD =
  'The public contacts page: blocks, contacts and their order.'

const releases: Array<() => void> = []
afterEach(() => {
  for (const release of releases.splice(0).reverse()) release()
  hilosToasts.clear()
})

interface BlockRow {
  id: number
  title: string
  description: string | null
  position: number
}

interface ContactRow {
  id: number
  blockId: number
  type: string
  typeLabel: string
  label: string | null
  value: string
  icon: string
  href: string
  position: number
  visible: boolean
}

/**
 * A block row with the fields a test does not care about filled in.
 *
 * @param overrides The fields the test sets, the id among them.
 */
export function blockRow(
  overrides: Partial<BlockRow> & { id: number },
): BlockRow {
  return {
    title: `Block ${overrides.id}`,
    description: null,
    position: overrides.id,
    ...overrides,
  }
}

/**
 * A contact row with the fields a test does not care about filled in.
 *
 * @param overrides The fields the test sets, the id and block among them.
 */
export function contactRow(
  overrides: Partial<ContactRow> & { id: number; blockId: number },
): ContactRow {
  return {
    type: 'email',
    typeLabel: 'Email',
    label: null,
    value: `contact-${overrides.id}@example.com`,
    icon: 'bi-envelope',
    href: `mailto:contact-${overrides.id}@example.com`,
    position: overrides.id,
    visible: true,
    ...overrides,
  }
}

/** What one page answer carries. */
export interface Answer {
  introLine?: string
  blocks?: readonly BlockRow[]
  contacts?: readonly ContactRow[]
  contactTypes?: readonly HilosContactTypeOption[]
}

/**
 * Answer the section subscription with its head, intro line and both lists.
 *
 * @param scope The section's page scope.
 * @param answer The intro line and rows the server sends.
 */
export function answerSection(
  scope: Scope,
  {
    introLine = '',
    blocks = [],
    contacts = [],
    contactTypes = [],
  }: Answer = {},
): void {
  ingest(scope, {
    data: {
      pageLabel: 'Contacts',
      pageLead: SECTION_LEAD,
      pageHeadOwner: { page, label: 'Contacts', lead: SECTION_LEAD },
      pageBreadcrumb: [
        { page: HilosPages.DASHBOARD, label: 'Hilos' },
        { page, label: 'Contacts' },
      ],
      pageTabs: [{ page, label: 'Overview' }],
      pageChildren: [],
      [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: introLine,
      [HILOS_ADMIN_CONTACT_TYPES_KEY]: contactTypes,
    },
    lists: {
      [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
        items: blocks.map((row) => ({
          itemKey: row.id,
          slots: { [CONTACT_BLOCKS_SLOT]: { ...row } },
        })),
      },
      [HILOS_ADMIN_CONTACTS_LIST]: {
        items: contacts.map((row) => ({
          itemKey: row.id,
          slots: { [CONTACTS_SLOT]: { ...row } },
        })),
      },
    },
  })
}

/**
 * Deliver one changed contact row through the normal list subscription.
 *
 * @param scope The section's page scope.
 * @param row The complete contact row the server sends.
 */
export function updateContact(scope: Scope, row: ContactRow): void {
  ingest(scope, {
    lists: {
      [HILOS_ADMIN_CONTACTS_LIST]: {
        items: [{ itemKey: row.id, slots: { [CONTACTS_SLOT]: { ...row } } }],
      },
    },
  })
}

/**
 * Find one node of the mounted section by its stable test id.
 *
 * @param root The section's root element.
 * @param id The `data-id` the section renders on the node.
 */
export function byId<T extends HTMLElement = HTMLElement>(
  root: ParentNode,
  id: string,
): T | null {
  return root.querySelector<T>(`[data-id="${id}"]`)
}

/** Create a Contacts context whose action replies are supplied by the test. */
export function contactsContext(viewer = false) {
  const scopes = new ScopeManager()
  const scope = scopes.openPage(page)
  scopes.session.data.set('adminViewMode', viewer)
  if (!viewer) {
    const user = { type: 'users', id: '1' }
    scopes.session.entities.upsert(user, { admin: true })
    scopes.session.data.set('currentUser', user)
  }

  type ActionFrame = {
    type: string
    requestId: string
    action: string
    data: unknown
  }
  const writes: ActionFrame[] = []
  const listeners = new Map<string, (event: { data?: unknown }) => void>()
  const socket: WebSocketLike = {
    send: (text) => {
      const frame = JSON.parse(String(text)) as ActionFrame
      if (frame.type === 'action') writes.push(frame)
    },
    close: () => {},
    addEventListener: (event, listener) => listeners.set(event, listener),
  }
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const actions = new ActionLifecycle(connection)
  connection.connect()
  listeners.get('open')?.({})
  releases.push(() => connection.close())

  return {
    context: { scopes, actions },
    scope,
    writes,
    reply(reason?: string, message: string | null = 'Saved.'): void {
      const request = writes.at(-1)
      if (!request) throw new Error('No action to answer')
      listeners.get('message')?.({
        data: JSON.stringify({
          type: reason === undefined ? 'action_success' : 'action_error',
          requestId: request.requestId,
          outcome: reason === undefined ? 'success' : 'fail',
          data: {
            action: request.action,
            ...(reason === undefined
              ? message === null
                ? {}
                : { message }
              : { reason }),
          },
        }),
      })
    },
  }
}

/** Mount the real page, its controllers, and its dialogs on a connected DOM. */
export function harness(viewer = false) {
  const server = contactsContext(viewer)
  const { scopes } = server.context
  releases.push(bindAdminAccess(scopes))
  TestBed.configureTestingModule({
    providers: [
      {
        provide: HILOS_ROUTER,
        useValue: {
          currentRoute: createSignal({ page, params: {}, admin: true }),
          currentPath: createSignal(routes.path(page, {})),
          pageIdentity: pageIdentity(scopes),
          resolvePath: routes.path,
        },
      },
    ],
  })
  const fixture = TestBed.createComponent(HilosContactsPage)
  fixture.componentRef.setInput('context', server.context)
  const root = fixture.nativeElement as HTMLElement
  document.body.append(root)
  fixture.detectChanges()
  releases.push(() => {
    fixture.destroy()
    root.remove()
  })

  return {
    ...server,
    fixture,
    root,
    answer(answer?: Answer): void {
      answerSection(server.scope, answer)
      fixture.detectChanges()
    },
    async settle(): Promise<void> {
      // Action replies settle through core promises outside Angular's scheduler.
      await new Promise<void>((resolve) => setTimeout(resolve, 0))
      fixture.detectChanges()
    },
  }
}

/** Find a rendered node by its stable test id and fail if it is missing. */
export function element<T extends HTMLElement = HTMLElement>(
  root: ParentNode,
  id: string,
): T {
  const node = byId<T>(root, id)
  if (!node) throw new Error(`Missing ${id}`)
  return node
}

/** Set the value of a rendered input through its normal input event. */
export function typeInto(field: HTMLInputElement, value: string): void {
  field.value = value
  field.dispatchEvent(new Event('input', { bubbles: true }))
}
