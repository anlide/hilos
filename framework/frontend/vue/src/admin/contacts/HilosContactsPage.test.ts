import {
  enableAutoUnmount,
  flushPromises,
  mount,
  type DOMWrapper,
} from '@vue/test-utils'
import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACT_TYPES_KEY,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACTS_LIST,
  HILOS_CONTACT_ADD_ACTION,
  HILOS_CONTACTS_BLOCK_ADD_ACTION,
  HILOS_CONTACTS_BLOCK_DELETE_ACTION,
  HILOS_CONTACTS_CONTACT_DELETE_ACTION,
  HILOS_CONTACTS_CONTACT_UPDATE_ACTION,
  HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION,
  type HilosContactTypeOption,
} from '@hilos/core/admin/contacts'
import {
  ActionLifecycle,
  bindAdminAccess,
  createAppPageRouter,
  createSignal,
  HILOS_VIEW_MODE_COPY,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosConnection,
  HilosPages,
  hilosToasts,
  ingest,
  pageIdentity,
  ScopeManager,
  type HilosRouter,
  type PageRouteMatch,
  type WebSocketLike,
} from '@hilos/core/base'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { h, markRaw, nextTick } from 'vue'

import { readTextWithoutAriaHidden } from '../../../../test/breadcrumb.js'
import HilosLayout from '../../HilosLayout.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import HilosContactsPage from './HilosContactsPage.vue'

const SECTION_LEAD =
  'The public contacts page: blocks, contacts and their order.'

const CONTACT_TYPES: readonly HilosContactTypeOption[] = [
  {
    key: 'email',
    label: 'Email',
    icon: 'bi-envelope',
    hint: 'Email address, e.g. support@example.com',
  },
  {
    key: 'phone',
    label: 'Phone',
    icon: 'bi-telephone',
    hint: 'Phone number with 8 to 15 digits, e.g. +1 555 123 4567',
  },
  {
    key: 'website',
    label: 'Website',
    icon: 'bi-globe',
    hint: 'Full https:// address, e.g. https://example.com',
  },
  {
    key: 'telegram',
    label: 'Telegram',
    icon: 'bi-telegram',
    hint: 'Username or t.me link, e.g. @username or t.me/username',
  },
  {
    key: 'linkedin',
    label: 'LinkedIn',
    icon: 'bi-linkedin',
    hint: 'Full https://linkedin.com/in/... or /company/... URL',
  },
  {
    key: 'github',
    label: 'GitHub',
    icon: 'bi-github',
    hint: 'Owner, owner/repo, or github.com link, e.g. octocat or owner/repo',
  },
]

enableAutoUnmount(afterEach)
const releases: Array<() => void> = []
afterEach(() => {
  for (const release of releases.splice(0)) release()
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

function blockRow(overrides: Partial<BlockRow> & { id: number }): BlockRow {
  return {
    title: `Block ${overrides.id}`,
    description: null,
    position: overrides.id,
    ...overrides,
  }
}

function contactRow(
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

function harness(options: { viewer?: boolean; withLayout?: boolean } = {}) {
  const viewer = options.viewer ?? false
  const page = HilosPages.CONTACTS
  const scopes = new ScopeManager()
  const scope = scopes.openPage(page)
  scopes.session.data.set('adminViewMode', viewer)
  if (!viewer) {
    const user = { type: 'users', id: '1' }
    scopes.session.entities.upsert(user, { admin: true })
    scopes.session.data.set('currentUser', user)
  }
  releases.push(bindAdminAccess(scopes))
  const routes = createAppPageRouter({})
  const navigation: HilosRouter = {
    currentRoute: createSignal<PageRouteMatch>({
      page,
      params: {},
      admin: true,
    }),
    currentPath: createSignal(routes.path(page, {}) ?? '/hilos/contacts'),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: pageIdentity(scopes),
    dashboardSections: createSignal(undefined),
    resolvePath: (key, params) => routes.path(key, params),
    clearPageError: () => {},
    denyCurrentPage: () => {},
    awaitPageAnswer: () => {},
    onLeave: () => () => {},
    navigate: vi.fn(),
    replacePath: () => {},
    start: () => {},
    stop: () => {},
  }

  const answer = ({
    introLine = '',
    blocks = [],
    contacts = [],
    contactTypes = CONTACT_TYPES,
  }: {
    introLine?: string
    blocks?: readonly BlockRow[]
    contacts?: readonly ContactRow[]
    contactTypes?: readonly HilosContactTypeOption[]
  } = {}): void => {
    ingest(scope, {
      data: {
        pageLabel: 'Contacts',
        pageLead: SECTION_LEAD,
        pageHeadOwner: {
          page,
          label: 'Contacts',
          lead: SECTION_LEAD,
        },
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

  const listeners = new Map<string, (event: { data?: unknown }) => void>()
  const sent: Array<Record<string, unknown>> = []
  const socket: WebSocketLike = {
    send: (text) => sent.push(JSON.parse(String(text))),
    close: () => {},
    addEventListener: (name, listener) => listeners.set(name, listener),
  }
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  connection.connect()
  listeners.get('open')?.({})
  releases.push(() => connection.close())
  const actions = new ActionLifecycle(connection)

  const reply = (
    requestId = String(sent.at(-1)?.requestId),
    success = true,
    message = 'Contact added.',
  ): void => {
    listeners.get('message')?.({
      data: JSON.stringify({
        type: success ? 'action_success' : 'action_error',
        requestId,
        outcome: success ? 'success' : 'fail',
        data: {
          action: HILOS_CONTACT_ADD_ACTION,
          ...(success
            ? { message }
            : { reason: 'Enter a valid email address.' }),
        },
      }),
    })
  }

  const replyBlockAdd = (
    requestId = String(sent.at(-1)?.requestId),
    message = 'Contact block added.',
  ): void => {
    listeners.get('message')?.({
      data: JSON.stringify({
        type: 'action_success',
        requestId,
        outcome: 'success',
        data: {
          action: HILOS_CONTACTS_BLOCK_ADD_ACTION,
          message,
        },
      }),
    })
  }

  const context = { scopes, actions }
  const view = options.withLayout
    ? mount(HilosLayout, {
        props: { connection: markRaw(connection) },
        slots: {
          default: () => h(HilosContactsPage, { context: markRaw(context) }),
        },
        attachTo: document.body,
        global: { provide: { [hilosRouterKey as symbol]: navigation } },
      })
    : mount(HilosContactsPage, {
        props: { context },
        attachTo: document.body,
        global: { provide: { [hilosRouterKey as symbol]: navigation } },
      })

  const requests = () => sent.filter((frame) => frame.type === 'action')
  const replyBlockDelete = (
    message: string | null = 'Block "General" deleted.',
    requestId = String(requests().at(-1)?.requestId),
  ): void => {
    listeners.get('message')?.({
      data: JSON.stringify({
        type: 'action_success',
        requestId,
        outcome: 'success',
        data: {
          action: HILOS_CONTACTS_BLOCK_DELETE_ACTION,
          ...(message === null ? {} : { message }),
        },
      }),
    })
  }

  const replyContact = (
    action: string,
    message: string,
    requestId = String(requests().at(-1)?.requestId),
  ): void => {
    listeners.get('message')?.({
      data: JSON.stringify({
        type: 'action_success',
        requestId,
        outcome: 'success',
        data: {
          action,
          requestId,
          message,
        },
      }),
    })
  }
  const replyContactDelete = (
    requestId?: string,
    message = 'Contact deleted.',
  ) => replyContact(HILOS_CONTACTS_CONTACT_DELETE_ACTION, message, requestId)
  const replyContactUpdate = () =>
    replyContact(HILOS_CONTACTS_CONTACT_UPDATE_ACTION, 'Contact saved.')

  const replyContactVisibility = (requestId: string, reason?: string): void => {
    listeners.get('message')?.({
      data: JSON.stringify({
        type: reason === undefined ? 'action_success' : 'action_error',
        outcome: reason === undefined ? 'success' : 'fail',
        requestId,
        data: {
          action: HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION,
          requestId,
          ...(reason === undefined ? {} : { reason }),
        },
      }),
    })
  }

  return {
    scopes,
    scope,
    sent,
    view,
    answer,
    requests,
    reply,
    replyBlockAdd,
    replyBlockDelete,
    replyContactDelete,
    replyContactUpdate,
    replyContactVisibility,
  }
}

describe('HilosContactsPage (admin)', () => {
  it('shows a skeleton until the first server answer arrives', async () => {
    const { view, answer } = harness()

    expect(view.find('[data-id="hilos-skeleton"]').exists()).toBe(true)
    expect(view.find('[data-id="contacts-admin-content"]').exists()).toBe(false)

    answer()
    await nextTick()

    expect(view.find('[data-id="hilos-skeleton"]').exists()).toBe(false)
    expect(view.find('[data-id="contacts-admin-content"]').exists()).toBe(true)
  })

  it('renders the section head with one h1, breadcrumb, and no tab row', async () => {
    const { view, answer } = harness()
    answer()
    await nextTick()

    expect(view.findAll('h1').map((heading) => heading.text())).toEqual([
      'Contacts',
    ])
    expect(view.get('[data-id="hilos-page-head-title"]').text()).toBe(
      'Contacts',
    )
    expect(view.get('[data-id="hilos-page-head-block"]').text()).toContain(
      SECTION_LEAD,
    )
    const breadcrumb = view.get('nav[aria-label="Breadcrumb"]')
    expect(
      breadcrumb
        .findAll('li')
        .map((crumb) => readTextWithoutAriaHidden(crumb.element)),
    ).toEqual(['Hilos', 'Contacts'])
    expect(breadcrumb.get('a').text()).toBe('Hilos')
    const currentCrumb = breadcrumb.get('[aria-current="page"]')
    expect(readTextWithoutAriaHidden(currentCrumb.element)).toBe('Contacts')
    expect(view.find('[data-id="hilos-page-tabs"]').exists()).toBe(false)
  })

  it('opens the empty intro line and retains its opener during a temporary load', async () => {
    const { view, answer, scope } = harness()
    answer({ introLine: '', blocks: [], contacts: [] })
    await nextTick()

    const intro = view.get('[data-id="contacts-admin-intro"]')
    expect(intro.get('h2').text()).toBe('Intro line')
    expect(intro.find('[data-id="contacts-admin-intro-line"]').exists()).toBe(
      false,
    )
    expect(intro.get('[data-id="contacts-admin-intro-empty"]').text()).toBe(
      'No intro line set.',
    )

    expect(
      view
        .get('[data-id="contacts-admin-content"]')
        .findAll('h2')
        .map((heading) => heading.text()),
    ).toEqual(['Intro line', 'Blocks'])

    const addButton = view.get('[data-id="contacts-admin-block-add-open"]')
    expect(addButton.text().trim()).toBe('Add block')
    expect((addButton.element as HTMLButtonElement).disabled).toBe(false)
    expect(addButton.get('i').attributes('aria-hidden')).toBe('true')

    expect(view.get('[data-id="contacts-admin-empty"]').text()).toBe(
      'No contact blocks yet.',
    )
    expect(
      view.findAll('section[data-id^="contacts-admin-block-"]'),
    ).toHaveLength(0)
    expect(
      view.findAll('button').map((button) => button.attributes('data-id')),
    ).toEqual([
      'contacts-intro-line-edit-open',
      'contacts-admin-block-add-open',
    ])

    const edit = intro.get<HTMLButtonElement>(
      '[data-id="contacts-intro-line-edit-open"]',
    )
    expect(edit.text()).toBe('Edit')
    expect(edit.attributes('aria-label')).toBe('Edit intro line')
    edit.element.focus()
    await edit.trigger('click')
    expect(
      document.querySelector<HTMLInputElement>(
        '[data-id="contacts-intro-line-edit-input"]',
      )?.value,
    ).toBe('')
    await flushPromises()

    scope.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, undefined)
    await nextTick()
    expect(view.find('[data-id="hilos-skeleton"]').exists()).toBe(true)
    answer()
    await nextTick()
    document
      .querySelector<HTMLButtonElement>(
        '[data-id="contacts-intro-line-edit-cancel"]',
      )!
      .click()
    await flushPromises()
    expect(document.activeElement).toBe(edit.element)
  })

  it('renders intro line, Blocks heading with Add block button, ordered blocks with Add contact and accessible block delete buttons, empty blocks, and visible/hidden contacts with accessible markup and contact delete buttons', async () => {
    const { view, answer } = harness()
    answer({
      introLine: 'Questions or ideas — reach out directly.',
      blocks: [
        blockRow({
          id: 3,
          title: 'Empty block',
          description: 'No contacts yet.',
          position: 3,
        }),
        blockRow({
          id: 2,
          title: 'Project',
          description: null,
          position: 1,
        }),
        blockRow({
          id: 1,
          title: 'General',
          description: 'Direct lines for the team.',
          position: 1,
        }),
        blockRow({
          id: 4,
          title: 'Hidden-only block',
          description: '',
          position: 2,
        }),
      ],
      contacts: [
        contactRow({
          id: 12,
          blockId: 1,
          type: 'phone',
          typeLabel: 'Phone',
          label: 'Private line',
          value: '+1 555 123 4567',
          icon: 'bi-telephone',
          href: 'tel:+15551234567',
          position: 1,
          visible: false,
        }),
        contactRow({
          id: 10,
          blockId: 1,
          type: 'email',
          typeLabel: 'Email',
          label: 'Support',
          value: 'support@example.com',
          icon: 'bi-envelope',
          href: 'mailto:support@example.com',
          position: 1,
          visible: true,
        }),
        contactRow({
          id: 11,
          blockId: 1,
          type: 'website',
          typeLabel: 'Website',
          label: '',
          value: 'https://example.com',
          icon: 'bi-globe',
          href: 'https://example.com',
          position: 2,
          visible: true,
        }),
        contactRow({
          id: 20,
          blockId: 2,
          type: 'github',
          typeLabel: 'GitHub',
          label: null,
          value: 'hilos-dev/hilos',
          icon: 'bi-github',
          href: 'https://github.com/hilos-dev/hilos',
          position: 1,
          visible: true,
        }),
        contactRow({
          id: 40,
          blockId: 4,
          type: 'telegram',
          typeLabel: 'Telegram',
          label: 'Ops desk',
          value: '@hilos_ops',
          icon: 'bi-telegram',
          href: 'https://t.me/hilos_ops',
          position: 1,
          visible: false,
        }),
      ],
    })
    await nextTick()

    const intro = view.get('[data-id="contacts-admin-intro"]')
    expect(intro.get('h2').text()).toBe('Intro line')
    expect(intro.get('[data-id="contacts-admin-intro-line"]').text()).toBe(
      'Questions or ideas — reach out directly.',
    )
    expect(intro.find('[data-id="contacts-admin-intro-empty"]').exists()).toBe(
      false,
    )
    expect(view.find('[data-id="contacts-admin-empty"]').exists()).toBe(false)
    expect(
      view
        .get('[data-id="contacts-admin-content"]')
        .findAll('h2')
        .map((heading) => heading.text()),
    ).toEqual(['Intro line', 'Blocks'])
    const addButton = view.get('[data-id="contacts-admin-block-add-open"]')
    expect(addButton.text().trim()).toBe('Add block')
    expect((addButton.element as HTMLButtonElement).disabled).toBe(false)

    // Blocks ordered by (position, id): 1 (pos 1, id 1), 2 (pos 1, id 2), 4 (pos 2), 3 (pos 3).
    const blocks = view.findAll('section[data-id^="contacts-admin-block-"]')
    expect(blocks.map((block) => block.attributes('data-id'))).toEqual([
      'contacts-admin-block-1',
      'contacts-admin-block-2',
      'contacts-admin-block-4',
      'contacts-admin-block-3',
    ])
    expect(blocks.map((block) => block.get('h3').text())).toEqual([
      'General',
      'Project',
      'Hidden-only block',
      'Empty block',
    ])

    // Block 1 has description; blocks 2 (null) and 4 (empty string) omit description.
    expect(blocks[0]!.get('p').text()).toBe('Direct lines for the team.')
    expect(blocks[1]!.find('p').exists()).toBe(false)
    expect(blocks[2]!.find('p').exists()).toBe(false)

    // Block 3 is empty and stays visible with the empty-block message and its header buttons.
    expect(blocks[3]!.find('ul').exists()).toBe(false)
    expect(
      blocks[3]!.get('[data-id="contacts-admin-block-empty"]').text(),
    ).toBe('No contacts in this block yet.')
    expect(
      blocks[3]!
        .findAll('button')
        .map((button) => button.attributes('data-id')),
    ).toEqual([
      'contacts-admin-add-contact-3',
      'contacts-admin-block-move-up-3',
      'contacts-admin-block-move-down-3',
      'contacts-block-edit-open-3',
      'contacts-block-delete-open-3',
    ])

    // Contacts inside block 1 ordered by (position, id): 10 (pos 1, id 10), 12 (pos 1, id 12), 11 (pos 2).
    const generalItems = blocks[0]!
      .findAll('[data-id^="contacts-admin-contact-"]')
      .filter((node) => node.element.tagName === 'LI')
    expect(generalItems.map((item) => item.attributes('data-id'))).toEqual([
      'contacts-admin-contact-10',
      'contacts-admin-contact-12',
      'contacts-admin-contact-11',
    ])

    const readableSpanTexts = (row: Pick<DOMWrapper<Element>, 'findAll'>) =>
      row
        .findAll('span')
        .filter(
          (span) =>
            span.element.closest('[data-id="hilos-action-error-idle"]') ===
            null,
        )
        .map((span) => span.text())

    // Visible contact with custom label shows link as label, secondary value, typeLabel, and no Hidden badge.
    const supportRow = generalItems[0]!
    const supportLink = supportRow.get('a')
    expect(supportLink.text()).toBe('Support')
    expect(supportLink.attributes('href')).toBe('mailto:support@example.com')
    expect(supportLink.attributes('target')).toBeUndefined()
    expect(supportRow.get('i').attributes('aria-hidden')).toBe('true')
    expect(readableSpanTexts(supportRow)).toEqual([
      'support@example.com',
      'Email',
      '',
      '',
      'Delete',
    ])
    expect(
      supportRow.find('[data-id="contacts-admin-contact-hidden"]').exists(),
    ).toBe(false)

    // Hidden contact shows Hidden badge (separate from HilosHiddenMark) with decorative eye-slash icon.
    const privateRow = generalItems[1]!
    const privateLink = privateRow.get('a')
    expect(privateLink.text()).toBe('Private line')
    expect(privateLink.attributes('href')).toBe('tel:+15551234567')
    expect(privateLink.attributes('target')).toBeUndefined()
    const hiddenBadge = privateRow.get(
      '[data-id="contacts-admin-contact-hidden"]',
    )
    expect(hiddenBadge.text()).toBe('Hidden')
    expect(hiddenBadge.get('i').attributes('aria-hidden')).toBe('true')
    expect(privateRow.find('[data-id="hilos-hidden"]').exists()).toBe(false)

    // Contact with empty-string label shows value as link text and does not repeat value as secondary text.
    const websiteRow = generalItems[2]!
    const websiteLink = websiteRow.get('a')
    expect(websiteLink.text()).toBe('https://example.com')
    expect(websiteLink.attributes('href')).toBe('https://example.com')
    expect(websiteLink.attributes('target')).toBeUndefined()
    expect(readableSpanTexts(websiteRow)).toEqual(['Website', '', '', 'Delete'])

    // Contact with null label shows value as link text and does not repeat value as secondary text.
    const githubRow = blocks[1]!.get('[data-id="contacts-admin-contact-20"]')
    const githubLink = githubRow.get('a')
    expect(githubLink.text()).toBe('hilos-dev/hilos')
    expect(githubLink.attributes('href')).toBe(
      'https://github.com/hilos-dev/hilos',
    )
    expect(githubLink.attributes('target')).toBeUndefined()
    expect(readableSpanTexts(githubRow)).toEqual(['GitHub', '', '', 'Delete'])

    // Block with only hidden contacts remains visible.
    const hiddenOnlyContact = blocks[2]!.get(
      '[data-id="contacts-admin-contact-40"]',
    )
    expect(
      hiddenOnlyContact.get('[data-id="contacts-admin-contact-hidden"]').text(),
    ).toBe('Hidden')

    // Every decorative icon on the page carries aria-hidden="true".
    const icons = view.get('[data-id="contacts-admin-content"]').findAll('i')
    expect(icons.length).toBeGreaterThan(0)
    for (const icon of icons) {
      expect(icon.attributes('aria-hidden')).toBe('true')
    }

    // Every contact row carries a trash button with a unique accessible name and decorative icon.
    const expectedDeleteButtons = [
      { id: 10, displayText: 'Support' },
      { id: 12, displayText: 'Private line' },
      { id: 11, displayText: 'https://example.com' },
      { id: 20, displayText: 'hilos-dev/hilos' },
      { id: 40, displayText: 'Ops desk' },
    ]
    for (const { id, displayText } of expectedDeleteButtons) {
      const row = view.get(`[data-id="contacts-admin-contact-${id}"]`)
      const deleteButton = row.get(
        `[data-id="contacts-admin-contact-delete-${id}"]`,
      )
      expect(deleteButton.attributes('type')).toBe('button')
      expect(deleteButton.attributes('aria-label')).toBe(
        `Delete contact ${displayText}`,
      )
      expect(deleteButton.get('i.bi-trash').attributes('aria-hidden')).toBe(
        'true',
      )
      expect(deleteButton.text().trim()).toBe('Delete')
    }
    expect(
      view.findAll(
        'form, input:not([type="checkbox"][role="switch"]), select, textarea',
      ),
    ).toHaveLength(0)
    expect(
      view
        .findAll('input[type="checkbox"][role="switch"]')
        .map((input) => input.attributes('data-id')),
    ).toEqual([
      'contacts-admin-contact-visibility-10',
      'contacts-admin-contact-visibility-12',
      'contacts-admin-contact-visibility-11',
      'contacts-admin-contact-visibility-20',
      'contacts-admin-contact-visibility-40',
    ])
    const expectedBlockButtons = [
      { id: 1, title: 'General' },
      { id: 2, title: 'Project' },
      { id: 4, title: 'Hidden-only block' },
      { id: 3, title: 'Empty block' },
    ]
    const buttons = view.findAll('button')
    expect(buttons.map((btn) => btn.attributes('data-id'))).toEqual([
      'contacts-intro-line-edit-open',
      'contacts-admin-block-add-open',
      'contacts-admin-add-contact-1',
      'contacts-admin-block-move-up-1',
      'contacts-admin-block-move-down-1',
      'contacts-block-edit-open-1',
      'contacts-block-delete-open-1',
      'contacts-admin-contact-move-up-10',
      'contacts-admin-contact-move-down-10',
      'contacts-admin-contact-edit-10',
      'contacts-admin-contact-delete-10',
      'contacts-admin-contact-move-up-12',
      'contacts-admin-contact-move-down-12',
      'contacts-admin-contact-edit-12',
      'contacts-admin-contact-delete-12',
      'contacts-admin-contact-move-up-11',
      'contacts-admin-contact-move-down-11',
      'contacts-admin-contact-edit-11',
      'contacts-admin-contact-delete-11',
      'contacts-admin-add-contact-2',
      'contacts-admin-block-move-up-2',
      'contacts-admin-block-move-down-2',
      'contacts-block-edit-open-2',
      'contacts-block-delete-open-2',
      'contacts-admin-contact-move-up-20',
      'contacts-admin-contact-move-down-20',
      'contacts-admin-contact-edit-20',
      'contacts-admin-contact-delete-20',
      'contacts-admin-add-contact-4',
      'contacts-admin-block-move-up-4',
      'contacts-admin-block-move-down-4',
      'contacts-block-edit-open-4',
      'contacts-block-delete-open-4',
      'contacts-admin-contact-move-up-40',
      'contacts-admin-contact-move-down-40',
      'contacts-admin-contact-edit-40',
      'contacts-admin-contact-delete-40',
      'contacts-admin-add-contact-3',
      'contacts-admin-block-move-up-3',
      'contacts-admin-block-move-down-3',
      'contacts-block-edit-open-3',
      'contacts-block-delete-open-3',
    ])
    for (const entry of expectedBlockButtons) {
      const addContactBtn = view.get(
        `[data-id="contacts-admin-add-contact-${entry.id}"]`,
      )
      expect(addContactBtn.attributes('type')).toBe('button')
      expect(addContactBtn.text().trim()).toBe('Add contact')

      const editBtn = view.get(
        `[data-id="contacts-block-edit-open-${entry.id}"]`,
      )
      expect(editBtn.attributes('type')).toBe('button')
      expect(editBtn.text().trim()).toBe('Edit')
      expect(editBtn.attributes('aria-label')).toBe(`Edit block ${entry.title}`)
      expect(editBtn.find('i').exists()).toBe(false)

      const deleteBtn = view.get(
        `[data-id="contacts-block-delete-open-${entry.id}"]`,
      )
      expect(deleteBtn.attributes('type')).toBe('button')
      expect(deleteBtn.attributes('title')).toBe('Delete block')
      expect(deleteBtn.attributes('aria-label')).toBe(
        `Delete block ${entry.title}`,
      )
      expect(deleteBtn.get('i').attributes('aria-hidden')).toBe('true')
    }
    expect(view.find('[data-id="hilos-hidden"]').exists()).toBe(false)

    const edit = intro.get('[data-id="contacts-intro-line-edit-open"]')
    expect(edit.attributes('aria-label')).toBe('Edit intro line')
    await edit.trigger('click')
    expect(
      document.querySelector<HTMLInputElement>(
        '[data-id="contacts-intro-line-edit-input"]',
      )?.value,
    ).toBe('Questions or ideas — reach out directly.')
  })

  it('opens the contact delete modal from a row button and removes the contact live after confirmation', async () => {
    const { view, scope, answer, requests, replyContactDelete } = harness()
    answer({
      introLine: 'Direct lines.',
      blocks: [blockRow({ id: 1, title: 'General', position: 1 })],
      contacts: [
        contactRow({
          id: 10,
          blockId: 1,
          type: 'email',
          typeLabel: 'Email',
          label: 'Support',
          value: 'support@example.com',
          position: 1,
          visible: true,
        }),
        contactRow({
          id: 11,
          blockId: 1,
          type: 'website',
          typeLabel: 'Website',
          label: null,
          value: 'https://example.com',
          icon: 'bi-globe',
          href: 'https://example.com',
          position: 2,
          visible: true,
        }),
      ],
    })
    await nextTick()

    await view
      .get('[data-id="contacts-admin-contact-delete-10"]')
      .trigger('click')
    await flushPromises()
    await nextTick()

    const dialog = document.querySelector<HTMLElement>(
      '[data-id="hilos-contacts-contact-delete"]',
    )
    expect(dialog).not.toBeNull()
    expect(dialog?.textContent).toContain(
      'This permanently removes the contact from General.',
    )
    expect(
      document.querySelector('[data-id="hilos-contacts-contact-delete-label"]')
        ?.textContent,
    ).toBe('Support')
    expect(
      document.querySelector('[data-id="hilos-contacts-contact-delete-value"]')
        ?.textContent,
    ).toBe('support@example.com · Email')

    document
      .querySelector<HTMLButtonElement>(
        '[data-id="hilos-contacts-contact-delete-confirm"]',
      )
      ?.click()
    await nextTick()

    expect(requests()).toEqual([
      {
        type: 'action',
        action: HILOS_CONTACTS_CONTACT_DELETE_ACTION,
        data: { id: 10 },
        requestId: expect.any(String),
      },
    ])

    ingest(scope, {
      lists: {
        [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [10] },
      },
    })
    replyContactDelete()
    await flushPromises()
    await nextTick()

    expect(
      document.querySelector('[data-id="hilos-contacts-contact-delete"]'),
    ).toBeNull()
    expect(view.find('[data-id="contacts-admin-contact-10"]').exists()).toBe(
      false,
    )
    expect(view.find('[data-id="contacts-admin-contact-11"]').exists()).toBe(
      true,
    )
    expect(
      hilosToasts.toasts
        .get()
        .map(({ severity, message }) => [severity, message]),
    ).toEqual([['success', 'Contact deleted.']])
  })

  it('opens the Add contact modal with the clicked block preselected and submits through the page lifecycle', async () => {
    const { view, answer, sent, reply } = harness()
    answer({
      blocks: [
        blockRow({ id: 1, title: 'General', position: 1 }),
        blockRow({ id: 2, title: 'Empty block', position: 2 }),
      ],
      contacts: [],
    })
    await nextTick()

    await view.get('[data-id="contacts-admin-add-contact-2"]').trigger('click')
    await flushPromises()
    await nextTick()

    const blockSelect = document.querySelector<HTMLSelectElement>(
      '[data-id="hilos-contact-modal-block"]',
    )
    expect(blockSelect).not.toBeNull()
    expect(blockSelect!.value).toBe('2')

    const valueInput = document.querySelector<HTMLInputElement>(
      '[data-id="hilos-contact-modal-value"]',
    )!
    valueInput.value = 'support@example.com'
    valueInput.dispatchEvent(new Event('input', { bubbles: true }))
    await nextTick()

    document
      .querySelector<HTMLButtonElement>(
        '[data-id="hilos-contact-modal-submit"]',
      )!
      .click()
    await nextTick()

    expect(sent).toEqual([
      {
        type: 'action',
        action: HILOS_CONTACT_ADD_ACTION,
        data: {
          blockId: 2,
          type: 'email',
          label: null,
          value: 'support@example.com',
        },
        requestId: expect.any(String),
      },
    ])

    reply()
    await flushPromises()
    await nextTick()
    expect(document.querySelector('[data-id="hilos-contact-modal"]')).toBeNull()
    expect(
      hilosToasts.toasts
        .get()
        .map(({ severity, message }) => [severity, message]),
    ).toEqual([['success', 'Contact added.']])
  })

  it('reacts live to introLine edits, block add/edit/delete, contact moves, and visibility flips', async () => {
    const { view, scope, answer } = harness()
    answer({
      introLine: 'Initial intro.',
      blocks: [
        blockRow({ id: 1, title: 'General', description: 'Desk', position: 1 }),
        blockRow({ id: 2, title: 'Second', description: null, position: 2 }),
      ],
      contacts: [
        contactRow({
          id: 1,
          blockId: 1,
          label: 'Support',
          value: 'support@example.com',
          position: 1,
          visible: true,
        }),
      ],
    })
    await nextTick()

    expect(view.get('[data-id="contacts-admin-intro-line"]').text()).toBe(
      'Initial intro.',
    )
    expect(
      view
        .get('[data-id="contacts-admin-block-2"]')
        .get('[data-id="contacts-admin-block-empty"]')
        .text(),
    ).toBe('No contacts in this block yet.')

    // Clear introLine, add a third block, edit & promote block 2 above block 1, move contact 1 to block 2, and hide it.
    ingest(scope, {
      data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: '' },
      entities: {
        [CONTACT_BLOCKS_SLOT]: {
          id: 2,
          title: 'Promoted',
          description: 'Moved to top.',
          position: 0,
        },
        [CONTACTS_SLOT]: {
          id: 1,
          blockId: 2,
          visible: false,
        },
      },
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          items: [
            {
              itemKey: 3,
              slots: {
                [CONTACT_BLOCKS_SLOT]: blockRow({
                  id: 3,
                  title: 'Third',
                  description: null,
                  position: 3,
                }),
              },
            },
          ],
        },
      },
    })
    await nextTick()

    expect(view.get('[data-id="contacts-admin-intro-empty"]').text()).toBe(
      'No intro line set.',
    )
    expect(
      view
        .findAll('section[data-id^="contacts-admin-block-"] h3')
        .map((heading) => heading.text()),
    ).toEqual(['Promoted', 'General', 'Third'])
    expect(view.get('[data-id="contacts-admin-block-2"] p').text()).toBe(
      'Moved to top.',
    )
    expect(
      view
        .get('[data-id="contacts-admin-block-2"]')
        .get('[data-id="contacts-admin-contact-1"]')
        .get('[data-id="contacts-admin-contact-hidden"]')
        .text(),
    ).toBe('Hidden')
    expect(
      view
        .get('[data-id="contacts-admin-block-1"]')
        .get('[data-id="contacts-admin-block-empty"]')
        .text(),
    ).toBe('No contacts in this block yet.')

    // Show contact again, restore introLine, and delete block 3.
    ingest(scope, {
      data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: 'Updated intro.' },
      entities: {
        [CONTACTS_SLOT]: {
          id: 1,
          visible: true,
        },
      },
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          deleted: [3],
        },
      },
    })
    await nextTick()

    expect(view.get('[data-id="contacts-admin-intro-line"]').text()).toBe(
      'Updated intro.',
    )
    expect(
      view
        .get('[data-id="contacts-admin-contact-1"]')
        .find('[data-id="contacts-admin-contact-hidden"]')
        .exists(),
    ).toBe(false)
    expect(view.find('[data-id="contacts-admin-block-3"]').exists()).toBe(false)

    // Deleting the remaining blocks transitions to the empty section state.
    ingest(scope, {
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          deleted: [1, 2],
        },
      },
    })
    await nextTick()

    expect(view.get('[data-id="contacts-admin-empty"]').text()).toBe(
      'No contact blocks yet.',
    )
  })

  it('puts order arrows on every block head and contact row, turns off the edges of the live order, and recounts them after a live swap', async () => {
    const { view, scope, answer } = harness()
    answer({
      blocks: [
        blockRow({ id: 1, title: 'General', position: 1 }),
        blockRow({ id: 2, title: 'Press', position: 2 }),
      ],
      contacts: [
        contactRow({ id: 10, blockId: 1, label: 'Support', position: 1 }),
        contactRow({ id: 11, blockId: 1, label: 'Sales', position: 2 }),
        contactRow({ id: 12, blockId: 1, label: 'Billing', position: 3 }),
        contactRow({ id: 20, blockId: 2, label: 'Editor', position: 1 }),
      ],
    })
    await nextTick()

    const arrows = () =>
      view
        .findAll('section[data-id^="contacts-admin-block-"] button')
        .filter((button) => button.attributes('aria-label')?.startsWith('Move'))
        .map((button) => [
          button.attributes('aria-label'),
          (button.element as HTMLButtonElement).disabled,
        ])
    expect(arrows()).toEqual([
      ['Move block General up', true],
      ['Move block General down', false],
      ['Move contact Support up', true],
      ['Move contact Support down', false],
      ['Move contact Sales up', false],
      ['Move contact Sales down', false],
      ['Move contact Billing up', false],
      ['Move contact Billing down', true],
      ['Move block Press up', false],
      ['Move block Press down', true],
      ['Move contact Editor up', true],
      ['Move contact Editor down', true],
    ])
    // The arrows stand right before Edit on the block head and on the row.
    expect(
      view
        .get('[data-id="contacts-admin-block-move-down-1"]')
        .element.nextElementSibling?.getAttribute('data-id'),
    ).toBe('contacts-block-edit-open-1')
    expect(
      view
        .get('[data-id="contacts-admin-contact-move-down-10"]')
        .element.nextElementSibling?.getAttribute('data-id'),
    ).toBe('contacts-admin-contact-edit-10')

    // Another administrator steps Press above General and Support to the end.
    ingest(scope, {
      entities: {
        [CONTACT_BLOCKS_SLOT]: [
          { id: 1, position: 2 },
          { id: 2, position: 1 },
        ],
        [CONTACTS_SLOT]: [
          { id: 10, position: 3 },
          { id: 11, position: 1 },
          { id: 12, position: 2 },
        ],
      },
    })
    await nextTick()

    expect(arrows()).toEqual([
      ['Move block Press up', true],
      ['Move block Press down', false],
      ['Move contact Editor up', true],
      ['Move contact Editor down', true],
      ['Move block General up', false],
      ['Move block General down', true],
      ['Move contact Sales up', true],
      ['Move contact Sales down', false],
      ['Move contact Billing up', false],
      ['Move contact Billing down', false],
      ['Move contact Support up', false],
      ['Move contact Support down', true],
    ])
  })

  it('renders under admin view mode with the View mode banner, unhidden introLine, all blocks, hidden contacts, and look-only block delete confirmation', async () => {
    const { view, answer, requests } = harness({
      viewer: true,
      withLayout: true,
    })
    answer({
      introLine: 'Reach out directly.',
      blocks: [
        blockRow({
          id: 1,
          title: 'General',
          description: 'Direct lines.',
          position: 1,
        }),
        blockRow({
          id: 2,
          title: 'Empty block',
          description: null,
          position: 2,
        }),
      ],
      contacts: [
        contactRow({
          id: 1,
          blockId: 1,
          type: 'phone',
          typeLabel: 'Phone',
          label: 'Private line',
          value: '+1 555 123 4567',
          icon: 'bi-telephone',
          href: 'tel:+15551234567',
          position: 1,
          visible: false,
        }),
      ],
    })
    await nextTick()

    const banner = view.get('[data-id="view-mode-banner"]')
    expect(banner.text()).toContain(HILOS_VIEW_MODE_COPY.mark)

    const adminPage = view.get('[data-id="hilos-admin-page"]')
    expect(adminPage.get('[data-id="contacts-admin-intro-line"]').text()).toBe(
      'Reach out directly.',
    )
    expect(
      adminPage
        .findAll('section[data-id^="contacts-admin-block-"] h3')
        .map((heading) => heading.text()),
    ).toEqual(['General', 'Empty block'])
    expect(
      adminPage
        .get('[data-id="contacts-admin-contact-1"]')
        .get('[data-id="contacts-admin-contact-hidden"]')
        .text(),
    ).toBe('Hidden')
    expect(adminPage.find('[data-id="hilos-hidden"]').exists()).toBe(false)
    // Viewers can open each modal and read it with submission disabled; the
    // order arrows send at once, so the mode turns them off.
    const openers = adminPage.findAll('button')
    expect(
      openers.map((button) => [
        button.attributes('data-id'),
        (button.element as HTMLButtonElement).disabled,
      ]),
    ).toEqual([
      ['contacts-intro-line-edit-open', false],
      ['contacts-admin-block-add-open', false],
      ['contacts-admin-add-contact-1', false],
      ['contacts-admin-block-move-up-1', true],
      ['contacts-admin-block-move-down-1', true],
      ['contacts-block-edit-open-1', false],
      ['contacts-block-delete-open-1', false],
      ['contacts-admin-contact-move-up-1', true],
      ['contacts-admin-contact-move-down-1', true],
      ['contacts-admin-contact-edit-1', false],
      ['contacts-admin-contact-delete-1', false],
      ['contacts-admin-add-contact-2', false],
      ['contacts-admin-block-move-up-2', true],
      ['contacts-admin-block-move-down-2', true],
      ['contacts-block-edit-open-2', false],
      ['contacts-block-delete-open-2', false],
    ])

    await adminPage
      .get('[data-id="contacts-block-delete-open-1"]')
      .trigger('click')
    await flushPromises()
    await nextTick()

    const summary = document.querySelector(
      '[data-id="contacts-block-delete-summary"]',
    )
    expect(summary?.textContent?.trim()).toBe(
      'Block "General" and its 1 contact will be deleted.',
    )
    const blockConfirmButton = document.querySelector<HTMLButtonElement>(
      '[data-id="contacts-block-delete-confirm"]',
    )
    expect(blockConfirmButton?.disabled).toBe(true)
    expect(blockConfirmButton?.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    const blockCancelButton = document.querySelector<HTMLButtonElement>(
      '[data-id="contacts-block-delete-cancel"]',
    )
    expect(blockCancelButton?.disabled).toBe(false)
    blockCancelButton?.click()
    await flushPromises()
    await nextTick()
    expect(
      document.querySelector('[data-id="contacts-block-delete"]'),
    ).toBeNull()

    const deleteOpener = adminPage.get<HTMLButtonElement>(
      '[data-id="contacts-admin-contact-delete-1"]',
    )
    expect(deleteOpener.attributes('aria-label')).toBe(
      'Delete contact Private line',
    )

    await deleteOpener.trigger('click')
    await flushPromises()
    await nextTick()

    const contactConfirmButton = document.querySelector<HTMLButtonElement>(
      '[data-id="hilos-contacts-contact-delete-confirm"]',
    )
    expect(contactConfirmButton).not.toBeNull()
    expect(contactConfirmButton?.disabled).toBe(true)
    expect(contactConfirmButton?.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    const contactCancelButton = document.querySelector<HTMLButtonElement>(
      '[data-id="hilos-contacts-contact-delete-cancel"]',
    )
    expect(contactCancelButton?.disabled).toBe(false)
    contactCancelButton?.click()
    await flushPromises()
    await nextTick()
    expect(
      document.querySelector('[data-id="hilos-contacts-contact-delete"]'),
    ).toBeNull()

    const addButton = adminPage.get('[data-id="contacts-admin-block-add-open"]')
    await addButton.trigger('click')
    await flushPromises()
    await nextTick()
    const saveButton = document.querySelector<HTMLButtonElement>(
      '[data-id="contacts-admin-block-add-submit"]',
    )
    expect(saveButton).not.toBeNull()
    expect(saveButton?.disabled).toBe(true)
    expect(saveButton?.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    document
      .querySelector<HTMLButtonElement>(
        '[data-id="contacts-admin-block-add-cancel"]',
      )!
      .click()
    await flushPromises()
    await nextTick()

    await adminPage
      .get('[data-id="contacts-admin-add-contact-2"]')
      .trigger('click')
    await flushPromises()
    await nextTick()

    const blockSelect = document.querySelector<HTMLSelectElement>(
      '[data-id="hilos-contact-modal-block"]',
    )
    expect(blockSelect?.value).toBe('2')
    const submit = document.querySelector<HTMLButtonElement>(
      '[data-id="hilos-contact-modal-submit"]',
    )
    expect(submit?.disabled).toBe(true)
    expect(submit?.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    expect(requests()).toEqual([])
  })

  it('opens Add block from the page and renders the new block live on action_success', async () => {
    const { view, scope, sent, answer, replyBlockAdd } = harness()
    answer({ introLine: '', blocks: [], contacts: [] })
    await nextTick()

    expect(view.get('[data-id="contacts-admin-empty"]').text()).toBe(
      'No contact blocks yet.',
    )

    await view.get('[data-id="contacts-admin-block-add-open"]').trigger('click')
    await flushPromises()
    await nextTick()

    const titleInput = document.querySelector<HTMLInputElement>(
      '[data-id="contacts-admin-block-add-title"]',
    )
    const descriptionInput = document.querySelector<HTMLInputElement>(
      '[data-id="contacts-admin-block-add-description"]',
    )
    const saveButton = document.querySelector<HTMLButtonElement>(
      '[data-id="contacts-admin-block-add-submit"]',
    )
    expect(titleInput).not.toBeNull()
    expect(descriptionInput).not.toBeNull()
    expect(saveButton).not.toBeNull()

    titleInput!.value = 'Press'
    titleInput!.dispatchEvent(new Event('input', { bubbles: true }))
    descriptionInput!.value = 'Media inquiries.'
    descriptionInput!.dispatchEvent(new Event('input', { bubbles: true }))
    await nextTick()

    saveButton!.click()
    expect(sent).toEqual([
      {
        type: 'action',
        action: 'hilos_contacts_block_add',
        data: {
          title: 'Press',
          description: 'Media inquiries.',
        },
        requestId: expect.any(String),
      },
    ])

    replyBlockAdd()
    ingest(scope, {
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          items: [
            {
              itemKey: 7,
              slots: {
                [CONTACT_BLOCKS_SLOT]: blockRow({
                  id: 7,
                  title: 'Press',
                  description: 'Media inquiries.',
                  position: 1,
                }),
              },
            },
          ],
        },
      },
    })
    await flushPromises()
    await nextTick()

    expect(
      document.querySelector('[data-id="contacts-admin-block-add"]'),
    ).toBeNull()
    expect(
      hilosToasts.toasts
        .get()
        .map(({ severity, message }) => [severity, message]),
    ).toEqual([['success', 'Contact block added.']])
    expect(view.find('[data-id="contacts-admin-empty"]').exists()).toBe(false)
    const created = view.get('[data-id="contacts-admin-block-7"]')
    expect(created.get('h3').text()).toBe('Press')
    expect(created.get('p').text()).toBe('Media inquiries.')
  })

  it('opens the block delete modal from a block card and restores focus to the trigger on Cancel', async () => {
    const { view, answer, requests } = harness()
    answer({
      blocks: [
        blockRow({ id: 1, title: 'General', position: 1 }),
        blockRow({ id: 2, title: 'Empty block', position: 2 }),
      ],
      contacts: [contactRow({ id: 10, blockId: 1, position: 1 })],
    })
    await nextTick()

    const trigger = view.get('[data-id="contacts-block-delete-open-1"]')
      .element as HTMLButtonElement
    trigger.focus()
    trigger.click()
    await flushPromises()
    await nextTick()

    const modal = document.querySelector<HTMLElement>('[data-id="modal"]')
    expect(modal?.getAttribute('role')).toBe('dialog')
    expect(document.activeElement).toBe(modal)
    expect(
      document
        .querySelector('[data-id="contacts-block-delete-summary"]')
        ?.textContent?.trim(),
    ).toBe('Block "General" and its 1 contact will be deleted.')

    document
      .querySelector<HTMLButtonElement>(
        '[data-id="contacts-block-delete-cancel"]',
      )
      ?.click()
    await flushPromises()
    await nextTick()

    expect(
      document.querySelector('[data-id="contacts-block-delete"]'),
    ).toBeNull()
    expect(document.activeElement).toBe(trigger)
    expect(requests()).toEqual([])
  })

  it('returns focus to contacts-admin-content via registerFocusReturnFallback when confirming deletion removes the block before action_success', async () => {
    const { view, scope, answer, requests, replyBlockDelete } = harness()
    answer({
      blocks: [
        blockRow({ id: 1, title: 'General', position: 1 }),
        blockRow({ id: 2, title: 'Support', position: 2 }),
      ],
      contacts: [contactRow({ id: 10, blockId: 1, position: 1 })],
    })
    await nextTick()

    const content = view.get('[data-id="contacts-admin-content"]')
      .element as HTMLElement
    const trigger = view.get('[data-id="contacts-block-delete-open-1"]')
      .element as HTMLButtonElement
    trigger.focus()
    trigger.click()
    await flushPromises()
    await nextTick()

    document
      .querySelector<HTMLButtonElement>(
        '[data-id="contacts-block-delete-confirm"]',
      )
      ?.click()
    await nextTick()

    expect(requests()).toEqual([
      {
        type: 'action',
        action: HILOS_CONTACTS_BLOCK_DELETE_ACTION,
        data: { id: 1, expectedTitle: 'General', expectedContactCount: 1 },
        requestId: expect.any(String),
      },
    ])

    // List deletion removes the block card before action_success closes the modal.
    ingest(scope, {
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [1] },
        [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [10] },
      },
    })
    await nextTick()
    expect(view.find('[data-id="contacts-admin-block-1"]').exists()).toBe(false)

    replyBlockDelete('Block "General" deleted.')
    await flushPromises()
    await nextTick()

    expect(
      document.querySelector('[data-id="contacts-block-delete"]'),
    ).toBeNull()
    expect(document.activeElement).toBe(content)
    expect(
      hilosToasts.toasts
        .get()
        .map(({ severity, message }) => [severity, message]),
    ).toEqual([['success', 'Block "General" deleted.']])
  })

  it('keeps focus in contacts-admin-content when the Edit opener leaves with its block', async () => {
    const { view, scope, answer } = harness()
    answer({
      blocks: [
        blockRow({
          id: 1,
          title: 'General',
          description: 'Main desk',
          position: 1,
        }),
        blockRow({ id: 2, title: 'Support', position: 2 }),
      ],
      contacts: [contactRow({ id: 10, blockId: 1, position: 1 })],
    })
    await nextTick()

    const content = view.get('[data-id="contacts-admin-content"]')
      .element as HTMLElement
    const trigger = view.get('[data-id="contacts-block-edit-open-1"]')
      .element as HTMLButtonElement
    const headerButtons = Array.from(
      trigger.parentElement?.querySelectorAll('button') ?? [],
      (button) => button.getAttribute('data-id'),
    )
    expect(headerButtons).toEqual([
      'contacts-admin-add-contact-1',
      'contacts-admin-block-move-up-1',
      'contacts-admin-block-move-down-1',
      'contacts-block-edit-open-1',
      'contacts-block-delete-open-1',
    ])
    expect(trigger.getAttribute('aria-label')).toBe('Edit block General')
    expect(trigger.textContent?.trim()).toBe('Edit')
    trigger.focus()
    trigger.click()
    await flushPromises()
    await nextTick()

    const title = document.querySelector<HTMLInputElement>(
      '[data-id="contacts-block-edit-title"]',
    )
    expect(title?.value).toBe('General')
    expect(
      document.querySelector<HTMLInputElement>(
        '[data-id="contacts-block-edit-description"]',
      )?.value,
    ).toBe('Main desk')
    expect(document.activeElement).toBe(title)
    expect(
      document.querySelector('[data-id="modal"]')?.getAttribute('aria-label'),
    ).toBe('Edit block')

    ingest(scope, {
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [1] },
        [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [10] },
      },
    })
    await nextTick()
    expect(view.find('[data-id="contacts-admin-block-1"]').exists()).toBe(false)
    expect(view.find('[data-id="contacts-block-edit-open-1"]').exists()).toBe(
      false,
    )
    expect(document.querySelector('[data-id="contacts-block-edit"]')).not.toBe(
      null,
    )

    document
      .querySelector<HTMLButtonElement>(
        '[data-id="contacts-block-edit-cancel"]',
      )
      ?.click()
    await flushPromises()
    await nextTick()

    expect(document.querySelector('[data-id="contacts-block-edit"]')).toBeNull()
    expect(document.activeElement).toBe(content)
  })

  it('keeps focus in contacts-admin-content when action_success closes the modal before the block leaves the DOM', async () => {
    const { view, scope, answer, replyBlockDelete } = harness()
    answer({
      blocks: [blockRow({ id: 1, title: 'General', position: 1 })],
      contacts: [],
    })
    await nextTick()

    const content = view.get('[data-id="contacts-admin-content"]')
      .element as HTMLElement
    const trigger = view.get('[data-id="contacts-block-delete-open-1"]')
      .element as HTMLButtonElement
    trigger.focus()
    trigger.click()
    await flushPromises()
    await nextTick()

    document
      .querySelector<HTMLButtonElement>(
        '[data-id="contacts-block-delete-confirm"]',
      )
      ?.click()
    await nextTick()

    // action_success arrives first, returning focus to the still-mounted trigger.
    replyBlockDelete('Block "General" deleted.')
    await flushPromises()
    await nextTick()
    expect(document.activeElement).toBe(trigger)

    // The list delta removes the deleted block next; focus moves to contacts-admin-content.
    ingest(scope, {
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [1] },
      },
    })
    await flushPromises()
    await nextTick()

    expect(view.find('[data-id="contacts-admin-block-1"]').exists()).toBe(false)
    expect(document.activeElement).toBe(content)
  })
})

describe('HilosContactsPage contact visibility', () => {
  const support = contactRow({ id: 1, blockId: 1, label: 'Support' })
  const privateLine = contactRow({
    id: 2,
    blockId: 1,
    label: 'Private line',
    visible: false,
  })
  const blocks = [blockRow({ id: 1 })]
  const contacts = [support, privateLine]
  const hiddenBadge = '[data-id="contacts-admin-contact-hidden"]'
  const actionError = '[data-id="hilos-action-error"]'

  it('reflects server visibility in the named switch and Hidden badge', async () => {
    const { view, answer, scope } = harness()
    answer({ blocks, contacts })
    await nextTick()

    const row = view.get('[data-id="contacts-admin-contact-1"]')
    const toggle = row.get<HTMLInputElement>(
      '[data-id="contacts-admin-contact-visibility-1"]',
    )
    expect(toggle.attributes('role')).toBe('switch')
    expect(toggle.attributes('aria-label')).toBe(
      'Show on public page for Support',
    )
    expect(toggle.element.labels?.item(0)?.textContent?.trim()).toBe(
      'Show on public page',
    )
    expect(toggle.element.checked).toBe(true)
    expect(row.find(hiddenBadge).exists()).toBe(false)

    ingest(scope, { entities: { [CONTACTS_SLOT]: { id: 1, visible: false } } })
    await nextTick()

    expect(toggle.element.checked).toBe(false)
    expect(row.get(hiddenBadge).text()).toBe('Hidden')
  })

  it('tracks each switch independently and clears its refusal on retry', async () => {
    const { view, answer, requests, replyContactVisibility } = harness()
    answer({ blocks, contacts })
    await nextTick()

    const first = view.get('[data-id="contacts-admin-contact-1"]')
    const second = view.get('[data-id="contacts-admin-contact-2"]')
    const firstSwitch = first.get<HTMLInputElement>(
      '[data-id="contacts-admin-contact-visibility-1"]',
    )
    const secondSwitch = second.get<HTMLInputElement>(
      '[data-id="contacts-admin-contact-visibility-2"]',
    )
    await Promise.all([
      firstSwitch.trigger('click'),
      firstSwitch.trigger('click'),
    ])

    expect(requests()).toHaveLength(1)
    expect(requests()[0]).toMatchObject({
      action: HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION,
      data: { id: 1, visible: false },
    })
    expect(firstSwitch.element.disabled).toBe(true)
    expect(firstSwitch.attributes('aria-busy')).toBe('true')
    expect(firstSwitch.element.checked).toBe(true)
    expect(secondSwitch.element.disabled).toBe(false)
    expect(secondSwitch.attributes('aria-busy')).toBeUndefined()
    expect(document.querySelector('[role="dialog"]')).toBeNull()

    await secondSwitch.trigger('click')
    expect(requests()[1]).toMatchObject({
      action: HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION,
      data: { id: 2, visible: true },
    })
    replyContactVisibility(String(requests()[0]?.requestId))
    await flushPromises()

    expect(firstSwitch.element.disabled).toBe(false)
    expect(firstSwitch.attributes('aria-busy')).toBeUndefined()
    expect(firstSwitch.element.checked).toBe(true)
    expect(first.find(hiddenBadge).exists()).toBe(false)
    expect(secondSwitch.attributes('aria-busy')).toBe('true')

    const reason = 'This contact no longer exists.'
    replyContactVisibility(String(requests()[1]?.requestId), reason)
    await flushPromises()

    expect(secondSwitch.element.disabled).toBe(false)
    expect(secondSwitch.element.checked).toBe(false)
    expect(second.get(hiddenBadge).text()).toBe('Hidden')
    expect(second.get(actionError).text()).toContain(reason)
    expect(first.find(actionError).exists()).toBe(false)
    expect(hilosToasts.toasts.get()).toEqual([])

    await secondSwitch.trigger('click')
    expect(requests()).toHaveLength(3)
    expect(second.find(actionError).exists()).toBe(false)
    replyContactVisibility(String(requests()[2]?.requestId))
    await flushPromises()
  })

  it('keeps the visibility request and its refusal with a contact moved to another block', async () => {
    const { view, answer, scope, requests, replyContactVisibility } = harness()
    answer({ blocks: [...blocks, blockRow({ id: 2 })], contacts })
    await nextTick()

    const source = view.get('[data-id="contacts-admin-block-1"]')
    const rowSelector = '[data-id="contacts-admin-contact-1"]'
    const switchSelector = '[data-id="contacts-admin-contact-visibility-1"]'
    await source.get<HTMLInputElement>(switchSelector).trigger('click')
    expect(requests()).toHaveLength(1)
    const requestId = String(requests()[0]?.requestId)

    ingest(scope, { entities: { [CONTACTS_SLOT]: { id: 1, blockId: 2 } } })
    await nextTick()

    expect(source.find(rowSelector).exists()).toBe(false)
    const moved = view
      .get('[data-id="contacts-admin-block-2"]')
      .get(rowSelector)
    const toggle = moved.get<HTMLInputElement>(switchSelector)
    expect(toggle.attributes('aria-busy')).toBe('true')
    expect(toggle.element.disabled).toBe(true)
    await toggle.trigger('click')
    expect(requests()).toHaveLength(1)

    const other = source.get<HTMLInputElement>(
      '[data-id="contacts-admin-contact-visibility-2"]',
    )
    expect(other.element.disabled).toBe(false)
    await other.trigger('click')
    expect(requests()).toHaveLength(2)
    expect(requests()[1]).toMatchObject({
      action: HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION,
      data: { id: 2, visible: true },
    })

    const reason = 'This contact no longer exists.'
    replyContactVisibility(requestId, reason)
    await flushPromises()

    expect(toggle.element.disabled).toBe(false)
    expect(moved.get(actionError).text()).toContain(reason)
    expect(view.findAll(actionError)).toHaveLength(1)
    expect(other.attributes('aria-busy')).toBe('true')
    expect(hilosToasts.toasts.get()).toEqual([])

    await toggle.trigger('click')
    expect(requests()).toHaveLength(3)
    expect(requests()[2]).toMatchObject({
      action: HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION,
      data: { id: 1, visible: false },
    })
    expect(moved.find(actionError).exists()).toBe(false)
    replyContactVisibility(String(requests()[1]?.requestId))
    replyContactVisibility(String(requests()[2]?.requestId))
    await flushPromises()
  })

  it('keeps a refusal across a replacement snapshot only while its contact remains listed', async () => {
    const { view, answer, scope, requests, replyContactVisibility } = harness()
    answer({ blocks, contacts })
    await nextTick()

    const rowSelector = '[data-id="contacts-admin-contact-1"]'
    await view.get(rowSelector).get('input[role="switch"]').trigger('click')
    const reason = 'This contact no longer exists.'
    replyContactVisibility(String(requests()[0]?.requestId), reason)
    await flushPromises()

    ingest(scope, {
      lists: {
        [HILOS_ADMIN_CONTACTS_LIST]: {
          cleared: true,
          items: contacts.map((contact) => ({
            itemKey: contact.id,
            slots: { [CONTACTS_SLOT]: { ...contact } },
          })),
        },
      },
    })
    await nextTick()
    expect(view.get(rowSelector).get(actionError).text()).toContain(reason)

    ingest(scope, { lists: { [HILOS_ADMIN_CONTACTS_LIST]: { cleared: true } } })
    await nextTick()
    expect(view.find(rowSelector).exists()).toBe(false)

    answer({ blocks, contacts })
    await nextTick()
    expect(view.get(rowSelector).find(actionError).exists()).toBe(false)
  })

  it('shows the server positions and disables both switches in view mode', async () => {
    const { view, answer, requests } = harness({
      viewer: true,
      withLayout: true,
    })
    answer({ blocks, contacts })
    await nextTick()

    const first = view.get<HTMLInputElement>(
      '[data-id="contacts-admin-contact-visibility-1"]',
    )
    const second = view.get<HTMLInputElement>(
      '[data-id="contacts-admin-contact-visibility-2"]',
    )
    expect(first.element.checked).toBe(true)
    expect(second.element.checked).toBe(false)
    for (const toggle of [first, second]) {
      expect(toggle.element.disabled).toBe(true)
      expect(toggle.attributes('aria-describedby')).toBe(
        HILOS_VIEW_MODE_STRIP_TEXT_ID,
      )
      await toggle.trigger('click')
    }
    expect(requests()).toEqual([])
  })
})

describe('HilosContactsPage contact editing', () => {
  it('opens the visible and hidden contacts by their named Edit buttons and returns focus on Cancel', async () => {
    const { view, answer } = harness({ viewer: true })
    answer({
      blocks: [blockRow({ id: 1 })],
      contacts: [
        contactRow({ id: 10, blockId: 1, label: 'General desk' }),
        contactRow({
          id: 11,
          blockId: 1,
          label: 'Private desk',
          visible: false,
        }),
      ],
    })
    await nextTick()

    for (const [id, label] of [
      [10, 'General desk'],
      [11, 'Private desk'],
    ] as const) {
      const row = view.get(`[data-id="contacts-admin-contact-${id}"]`)
      expect(
        row.findAll('button').map((button) => button.attributes('aria-label')),
      ).toEqual([
        `Move contact ${label} up`,
        `Move contact ${label} down`,
        `Edit contact ${label}`,
        `Delete contact ${label}`,
      ])
      const opener = row.get(`[data-id="contacts-admin-contact-edit-${id}"]`)
        .element as HTMLButtonElement
      expect(opener.textContent?.trim()).toBe('Edit')
      opener.focus()
      opener.click()
      await flushPromises()
      expect(
        document.querySelector('[data-id="modal"]')?.getAttribute('aria-label'),
      ).toBe('Edit contact')
      expect(
        document.querySelector<HTMLInputElement>(
          '[data-id="hilos-contact-modal-label"]',
        )?.value,
      ).toBe(label)
      expect(
        document.querySelector<HTMLButtonElement>(
          '[data-id="hilos-contact-modal-submit"]',
        )?.disabled,
      ).toBe(true)

      document
        .querySelector<HTMLButtonElement>(
          '[data-id="hilos-contact-modal-cancel"]',
        )!
        .click()
      await flushPromises()
      expect(
        document.querySelector('[data-id="hilos-contact-modal"]'),
      ).toBeNull()
      expect(document.activeElement).toBe(opener)
    }
  })

  it.each(['delta first', 'reply first'] as const)(
    'returns focus to the page when a saved contact moves (%s)',
    async (order) => {
      const { view, scope, answer, requests, replyContactUpdate } = harness()
      answer({
        blocks: [blockRow({ id: 1 }), blockRow({ id: 2 })],
        contacts: [contactRow({ id: 10, blockId: 1 })],
      })
      await nextTick()

      const root = view.get('[data-id="contacts-admin-content"]').element
      const opener = view.get('[data-id="contacts-admin-contact-edit-10"]')
        .element as HTMLButtonElement
      opener.focus()
      opener.click()
      await flushPromises()

      const blockSelect = document.querySelector<HTMLSelectElement>(
        '[data-id="hilos-contact-modal-block"]',
      )!
      blockSelect.value = '2'
      blockSelect.dispatchEvent(new Event('change', { bubbles: true }))
      await nextTick()
      document
        .querySelector<HTMLButtonElement>(
          '[data-id="hilos-contact-modal-submit"]',
        )!
        .click()
      await nextTick()
      expect(requests()).toHaveLength(1)
      expect(requests()[0]).toMatchObject({
        action: HILOS_CONTACTS_CONTACT_UPDATE_ACTION,
        data: { id: 10, blockId: 2, expectedBlockId: 1 },
      })

      const delta = async () => {
        ingest(scope, { entities: { [CONTACTS_SLOT]: { id: 10, blockId: 2 } } })
        await flushPromises()
        expect(opener.isConnected).toBe(false)
        expect(
          view
            .get('[data-id="contacts-admin-block-2"]')
            .find('[data-id="contacts-admin-contact-10"]')
            .exists(),
        ).toBe(true)
      }
      const reply = async () => {
        replyContactUpdate()
        await flushPromises()
        expect(
          document.querySelector('[data-id="hilos-contact-modal"]'),
        ).toBeNull()
      }

      if (order === 'delta first') {
        await delta()
        expect(
          document.querySelector('[data-id="hilos-contact-modal"]'),
        ).not.toBeNull()
        await reply()
      } else {
        await reply()
        expect(document.activeElement).toBe(opener)
        await delta()
      }
      expect(document.activeElement).toBe(root)
    },
  )
})
