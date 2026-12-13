import { enableAutoUnmount, mount } from '@vue/test-utils'
import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACTS_LIST,
} from '@hilos/core/admin/contacts'
import {
  bindAdminAccess,
  createAppPageRouter,
  createSignal,
  HILOS_VIEW_MODE_COPY,
  HilosPages,
  ingest,
  pageIdentity,
  PROTECTED_MODE_INACTIVE,
  RT_STALENESS_FRESH,
  ScopeManager,
  type HilosConnection,
  type HilosRouter,
  type PageRouteMatch,
} from '@hilos/core/base'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { h, markRaw, nextTick } from 'vue'

import { readTextWithoutAriaHidden } from '../../../../test/breadcrumb.js'
import HilosLayout from '../../HilosLayout.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import HilosContactsPage from './HilosContactsPage.vue'

const SECTION_LEAD =
  'The public contacts page: blocks, contacts and their order.'

enableAutoUnmount(afterEach)
const releases: Array<() => void> = []
afterEach(() => {
  for (const release of releases.splice(0)) release()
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
  }: {
    introLine?: string
    blocks?: readonly BlockRow[]
    contacts?: readonly ContactRow[]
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

  const connection = {
    state: 'connected',
    protectedMode: PROTECTED_MODE_INACTIVE,
    rtStaleness: RT_STALENESS_FRESH,
    reconnectDragging: false,
    on: () => () => {},
  } as unknown as HilosConnection

  const view = options.withLayout
    ? mount(HilosLayout, {
        props: { connection: markRaw(connection) },
        slots: {
          default: () => h(HilosContactsPage, { context: markRaw({ scopes }) }),
        },
        attachTo: document.body,
        global: { provide: { [hilosRouterKey as symbol]: navigation } },
      })
    : mount(HilosContactsPage, {
        props: { context: { scopes } },
        attachTo: document.body,
        global: { provide: { [hilosRouterKey as symbol]: navigation } },
      })

  return { scopes, scope, view, answer }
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

  it('renders the empty intro placeholder and empty section state when unset', async () => {
    const { view, answer } = harness()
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

    expect(view.get('[data-id="contacts-admin-empty"]').text()).toBe(
      'No contact blocks yet.',
    )
    expect(view.findAll('[data-id^="contacts-admin-block-"]')).toHaveLength(0)
    expect(view.findAll('button')).toHaveLength(0)
  })

  it('renders intro line, ordered blocks with and without description, empty blocks, and visible/hidden contacts with accessible markup and no actions', async () => {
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

    // Blocks ordered by (position, id): 1 (pos 1, id 1), 2 (pos 1, id 2), 4 (pos 2), 3 (pos 3).
    const blocks = view.findAll('section[data-id^="contacts-admin-block-"]')
    expect(blocks.map((block) => block.attributes('data-id'))).toEqual([
      'contacts-admin-block-1',
      'contacts-admin-block-2',
      'contacts-admin-block-4',
      'contacts-admin-block-3',
    ])
    expect(blocks.map((block) => block.get('h2').text())).toEqual([
      'General',
      'Project',
      'Hidden-only block',
      'Empty block',
    ])

    // Block 1 has description; blocks 2 (null) and 4 (empty string) omit description.
    expect(blocks[0]!.get('p').text()).toBe('Direct lines for the team.')
    expect(blocks[1]!.find('p').exists()).toBe(false)
    expect(blocks[2]!.find('p').exists()).toBe(false)

    // Block 3 is empty and stays visible with the empty-block message.
    expect(blocks[3]!.find('ul').exists()).toBe(false)
    expect(
      blocks[3]!.get('[data-id="contacts-admin-block-empty"]').text(),
    ).toBe('No contacts in this block yet.')

    // Contacts inside block 1 ordered by (position, id): 10 (pos 1, id 10), 12 (pos 1, id 12), 11 (pos 2).
    const generalItems = blocks[0]!
      .findAll('[data-id^="contacts-admin-contact-"]')
      .filter((node) => node.element.tagName === 'LI')
    expect(generalItems.map((item) => item.attributes('data-id'))).toEqual([
      'contacts-admin-contact-10',
      'contacts-admin-contact-12',
      'contacts-admin-contact-11',
    ])

    // Visible contact with custom label shows link as label, secondary value, typeLabel, and no Hidden badge.
    const supportRow = generalItems[0]!
    const supportLink = supportRow.get('a')
    expect(supportLink.text()).toBe('Support')
    expect(supportLink.attributes('href')).toBe('mailto:support@example.com')
    expect(supportLink.attributes('target')).toBeUndefined()
    expect(supportRow.get('i').attributes('aria-hidden')).toBe('true')
    expect(supportRow.findAll('span').map((span) => span.text())).toEqual([
      'support@example.com',
      'Email',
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
    expect(websiteRow.findAll('span').map((span) => span.text())).toEqual([
      'Website',
    ])

    // Contact with null label shows value as link text and does not repeat value as secondary text.
    const githubRow = blocks[1]!.get('[data-id="contacts-admin-contact-20"]')
    const githubLink = githubRow.get('a')
    expect(githubLink.text()).toBe('hilos-dev/hilos')
    expect(githubLink.attributes('href')).toBe(
      'https://github.com/hilos-dev/hilos',
    )
    expect(githubLink.attributes('target')).toBeUndefined()
    expect(githubRow.findAll('span').map((span) => span.text())).toEqual([
      'GitHub',
    ])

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

    // Read-only view exposes no action controls or form fields.
    expect(view.findAll('button, form, input, select, textarea')).toHaveLength(
      0,
    )
    expect(view.find('[data-id="hilos-hidden"]').exists()).toBe(false)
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
        .findAll('section[data-id^="contacts-admin-block-"] h2')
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

  it('renders under admin view mode with the View mode banner, unhidden introLine, all blocks, and hidden contacts', async () => {
    const { view, answer } = harness({ viewer: true, withLayout: true })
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
        .findAll('section[data-id^="contacts-admin-block-"] h2')
        .map((heading) => heading.text()),
    ).toEqual(['General', 'Empty block'])
    expect(
      adminPage
        .get('[data-id="contacts-admin-contact-1"]')
        .get('[data-id="contacts-admin-contact-hidden"]')
        .text(),
    ).toBe('Hidden')
    expect(adminPage.find('[data-id="hilos-hidden"]').exists()).toBe(false)
    expect(adminPage.findAll('button')).toHaveLength(0)
  })
})
