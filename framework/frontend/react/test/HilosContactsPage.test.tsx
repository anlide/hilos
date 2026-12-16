// The admin /hilos/contacts section in React: the real page, the real core
// selector, the real admin shell and its shared head; only the page answer is
// fed by hand. Scenarios mirror the reading half of
// framework/frontend/vue/src/admin/contacts/HilosContactsPage.test.ts.
import { act, cleanup, render, within } from '@testing-library/react'
import { StrictMode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACT_TYPES_KEY,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACTS_LIST,
} from '@hilos/core/admin/contacts'
import {
  ActionLifecycle,
  bindAdminAccess,
  createSignal,
  HilosConnection,
  HilosPages,
  hilosAdminAccess,
  ingest,
  pageIdentity,
  resolveHilosPath,
  ScopeManager,
  type HilosPageKey,
  type HilosRouter,
  type PageRouteMatch,
} from '@hilos/core/base'

import { HilosContactsPage } from '../src/admin/contacts/HilosContactsPage.js'
import { HilosRouterContext } from '../src/hilosRouterContext.js'
import { readTextWithoutAriaHidden } from '../../test/breadcrumb.js'

const SECTION_LEAD =
  'The public contacts page: blocks, contacts and their order.'

const releases: Array<() => void> = []
afterEach(() => {
  cleanup()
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

/** Mount the section for an administrator or a viewer of the admin view mode. */
function harness(options: { viewer?: boolean } = {}) {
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
  const router: HilosRouter = {
    currentRoute: createSignal<PageRouteMatch>({
      page,
      params: {},
      admin: true,
    }),
    currentPath: createSignal(resolveHilosPath(page) ?? ''),
    currentTitle: createSignal('Contacts'),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: pageIdentity(scopes),
    dashboardSections: createSignal(undefined),
    resolvePath(key: string, params?: Record<string, string>) {
      return resolveHilosPath(key as HilosPageKey, params)
    },
    navigate: vi.fn(),
    clearPageError() {},
    denyCurrentPage() {},
    awaitPageAnswer() {},
    onLeave: () => () => {},
    replacePath() {},
    start() {},
    stop() {},
  }
  // The section only reads: its lifecycle is handed over and never used.
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => ({
      send: () => {},
      close: () => {},
      addEventListener: () => {},
    }),
  })
  const context = { scopes, actions: new ActionLifecycle(connection) }

  const answer = ({
    introLine = '',
    blocks = [],
    contacts = [],
  }: {
    introLine?: string
    blocks?: readonly BlockRow[]
    contacts?: readonly ContactRow[]
  } = {}): void => {
    act(() =>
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
          [HILOS_ADMIN_CONTACT_TYPES_KEY]: [],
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
      }),
    )
  }

  const view = render(
    <StrictMode>
      <HilosRouterContext.Provider value={router}>
        <HilosContactsPage context={context} />
      </HilosRouterContext.Provider>
    </StrictMode>,
  )

  return { scope, view, answer }
}

function byId(id: string): HTMLElement | null {
  return document.querySelector(`[data-id="${id}"]`)
}

function blockSections(): HTMLElement[] {
  return [
    ...document.querySelectorAll<HTMLElement>(
      'section[data-id^="contacts-admin-block-"]',
    ),
  ]
}

function blockTitles(): (string | null)[] {
  return blockSections().map(
    (block) => within(block).getByRole('heading', { level: 3 }).textContent,
  )
}

function spanTexts(row: HTMLElement): (string | null)[] {
  return [...row.querySelectorAll('span')].map((span) => span.textContent)
}

describe('HilosContactsPage (admin)', () => {
  it('shows a skeleton until the first server answer arrives', () => {
    const { answer } = harness()

    expect(byId('hilos-skeleton')).not.toBeNull()
    expect(byId('contacts-admin-content')).toBeNull()

    answer()

    expect(byId('hilos-skeleton')).toBeNull()
    expect(byId('contacts-admin-content')).not.toBeNull()
  })

  it('renders the section head with one h1, breadcrumb, and no tab row', () => {
    const { view, answer } = harness()
    answer()

    expect(
      view
        .getAllByRole('heading', { level: 1 })
        .map((heading) => heading.textContent),
    ).toEqual(['Contacts'])
    expect(byId('hilos-page-head-block')?.textContent).toContain(SECTION_LEAD)
    const breadcrumb = view.getByRole('navigation', { name: 'Breadcrumb' })
    expect(
      [...breadcrumb.querySelectorAll('li')].map((crumb) =>
        readTextWithoutAriaHidden(crumb),
      ),
    ).toEqual(['Hilos', 'Contacts'])
    expect(within(breadcrumb).getByRole('link').textContent).toBe('Hilos')
    expect(
      readTextWithoutAriaHidden(
        breadcrumb.querySelector<HTMLElement>('[aria-current="page"]')!,
      ),
    ).toBe('Contacts')
    expect(byId('hilos-page-tabs')).toBeNull()
  })

  it('shows the unset intro line and the empty section', () => {
    const { answer } = harness()
    answer()

    const intro = byId('contacts-admin-intro')!
    expect(within(intro).getByRole('heading', { level: 2 }).textContent).toBe(
      'Intro line',
    )
    expect(byId('contacts-admin-intro-line')).toBeNull()
    expect(byId('contacts-admin-intro-empty')?.textContent).toBe(
      'No intro line set.',
    )
    expect(
      within(byId('contacts-admin-content')!)
        .getAllByRole('heading', { level: 2 })
        .map((heading) => heading.textContent),
    ).toEqual(['Intro line', 'Blocks'])
    expect(byId('contacts-admin-empty')?.textContent).toBe(
      'No contact blocks yet.',
    )
    expect(blockSections()).toHaveLength(0)
  })

  it('renders the intro line, ordered blocks, empty blocks, and visible and hidden contacts with accessible markup', () => {
    const { answer } = harness()
    answer({
      introLine: 'Questions or ideas — reach out directly.',
      blocks: [
        blockRow({
          id: 3,
          title: 'Empty block',
          description: 'No contacts yet.',
          position: 3,
        }),
        blockRow({ id: 2, title: 'Project', description: null, position: 1 }),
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
          label: 'Support',
          value: 'support@example.com',
          href: 'mailto:support@example.com',
          position: 1,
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

    expect(byId('contacts-admin-intro-line')?.textContent).toBe(
      'Questions or ideas — reach out directly.',
    )
    expect(byId('contacts-admin-intro-empty')).toBeNull()
    expect(byId('contacts-admin-empty')).toBeNull()

    // Blocks ordered by (position, id): 1 (pos 1, id 1), 2 (pos 1, id 2), 4 (pos 2), 3 (pos 3).
    const blocks = blockSections()
    expect(blocks.map((block) => block.getAttribute('data-id'))).toEqual([
      'contacts-admin-block-1',
      'contacts-admin-block-2',
      'contacts-admin-block-4',
      'contacts-admin-block-3',
    ])
    expect(blockTitles()).toEqual([
      'General',
      'Project',
      'Hidden-only block',
      'Empty block',
    ])

    // Block 1 has a description; blocks 2 (null) and 4 (empty string) omit it.
    expect(blocks[0].querySelector('p')?.textContent).toBe(
      'Direct lines for the team.',
    )
    expect(blocks[1].querySelector('p')).toBeNull()
    expect(blocks[2].querySelector('p')).toBeNull()

    // Block 3 is empty and stays with the empty-block message.
    expect(blocks[3].querySelector('ul')).toBeNull()
    expect(
      within(blocks[3]).getByText('No contacts in this block yet.').dataset.id,
    ).toBe('contacts-admin-block-empty')

    // Contacts inside block 1 ordered by (position, id): 10 (pos 1, id 10), 12 (pos 1, id 12), 11 (pos 2).
    const generalItems = within(blocks[0]).getAllByRole('listitem')
    expect(generalItems.map((item) => item.getAttribute('data-id'))).toEqual([
      'contacts-admin-contact-10',
      'contacts-admin-contact-12',
      'contacts-admin-contact-11',
    ])

    // A visible contact with a label: the label names the link, the value and
    // the type label follow as secondary text, and no Hidden badge.
    const [supportRow, privateRow, websiteRow] = generalItems
    const supportLink = within(supportRow).getByRole('link', {
      name: 'Support',
    })
    expect(supportLink.getAttribute('href')).toBe('mailto:support@example.com')
    expect(supportLink.hasAttribute('target')).toBe(false)
    expect(spanTexts(supportRow)).toEqual(
      expect.arrayContaining(['support@example.com', 'Email']),
    )
    expect(
      supportRow.querySelector('[data-id="contacts-admin-contact-hidden"]'),
    ).toBeNull()

    // A hidden contact carries the Hidden badge in words, its icon decorative.
    const privateLink = within(privateRow).getByRole('link', {
      name: 'Private line',
    })
    expect(privateLink.getAttribute('href')).toBe('tel:+15551234567')
    expect(spanTexts(privateRow)).toEqual(
      expect.arrayContaining(['+1 555 123 4567', 'Phone']),
    )
    const hiddenBadge = privateRow.querySelector<HTMLElement>(
      '[data-id="contacts-admin-contact-hidden"]',
    )!
    expect(hiddenBadge.textContent).toBe('Hidden')
    expect(hiddenBadge.querySelector('i')?.getAttribute('aria-hidden')).toBe(
      'true',
    )

    // An empty label: the value names the link and is not repeated beside it.
    const websiteLink = within(websiteRow).getByRole('link', {
      name: 'https://example.com',
    })
    expect(websiteLink.getAttribute('href')).toBe('https://example.com')
    expect(spanTexts(websiteRow)).toContain('Website')
    expect(spanTexts(websiteRow)).not.toContain('https://example.com')

    // A null label: the value names the link and is not repeated beside it.
    const githubRow = byId('contacts-admin-contact-20')!
    expect(
      within(githubRow)
        .getByRole('link', { name: 'hilos-dev/hilos' })
        .getAttribute('href'),
    ).toBe('https://github.com/hilos-dev/hilos')
    expect(spanTexts(githubRow)).toContain('GitHub')
    expect(spanTexts(githubRow)).not.toContain('hilos-dev/hilos')

    // A block with only hidden contacts remains visible.
    expect(
      byId('contacts-admin-contact-40')?.querySelector(
        '[data-id="contacts-admin-contact-hidden"]',
      )?.textContent,
    ).toBe('Hidden')

    // Every decorative icon on the page carries aria-hidden="true".
    const icons = byId('contacts-admin-content')!.querySelectorAll('i')
    expect(icons.length).toBeGreaterThan(0)
    for (const icon of icons) {
      expect(icon.getAttribute('aria-hidden')).toBe('true')
    }
  })

  it('reacts live to introLine edits, block add/edit/delete, contact moves, and visibility flips', () => {
    const { scope, answer } = harness()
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
        }),
      ],
    })

    expect(byId('contacts-admin-intro-line')?.textContent).toBe(
      'Initial intro.',
    )
    expect(
      byId('contacts-admin-block-2')?.querySelector(
        '[data-id="contacts-admin-block-empty"]',
      )?.textContent,
    ).toBe('No contacts in this block yet.')

    // Clear introLine, add a third block, edit & promote block 2 above block 1,
    // move contact 1 to block 2, and hide it.
    act(() =>
      ingest(scope, {
        data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: '' },
        entities: {
          [CONTACT_BLOCKS_SLOT]: {
            id: 2,
            title: 'Promoted',
            description: 'Moved to top.',
            position: 0,
          },
          [CONTACTS_SLOT]: { id: 1, blockId: 2, visible: false },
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
                    position: 3,
                  }),
                },
              },
            ],
          },
        },
      }),
    )

    expect(byId('contacts-admin-intro-empty')?.textContent).toBe(
      'No intro line set.',
    )
    expect(blockTitles()).toEqual(['Promoted', 'General', 'Third'])
    expect(
      byId('contacts-admin-block-2')?.querySelector('p')?.textContent,
    ).toBe('Moved to top.')
    expect(
      byId('contacts-admin-block-2')
        ?.querySelector('[data-id="contacts-admin-contact-1"]')
        ?.querySelector('[data-id="contacts-admin-contact-hidden"]')
        ?.textContent,
    ).toBe('Hidden')
    expect(
      byId('contacts-admin-block-1')?.querySelector(
        '[data-id="contacts-admin-block-empty"]',
      )?.textContent,
    ).toBe('No contacts in this block yet.')

    // Show the contact again, restore introLine, and delete block 3.
    act(() =>
      ingest(scope, {
        data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: 'Updated intro.' },
        entities: { [CONTACTS_SLOT]: { id: 1, visible: true } },
        lists: { [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [3] } },
      }),
    )

    expect(byId('contacts-admin-intro-line')?.textContent).toBe(
      'Updated intro.',
    )
    expect(
      byId('contacts-admin-contact-1')?.querySelector(
        '[data-id="contacts-admin-contact-hidden"]',
      ),
    ).toBeNull()
    expect(byId('contacts-admin-block-3')).toBeNull()

    // Deleting the remaining blocks turns to the empty section state.
    act(() =>
      ingest(scope, {
        lists: { [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [1, 2] } },
      }),
    )

    expect(byId('contacts-admin-empty')?.textContent).toBe(
      'No contact blocks yet.',
    )
  })

  it('renders under admin view mode with the intro line, all blocks, and hidden contacts', () => {
    const { answer } = harness({ viewer: true })
    expect(hilosAdminAccess.get()).toBe('view')
    answer({
      introLine: 'Reach out directly.',
      blocks: [
        blockRow({
          id: 1,
          title: 'General',
          description: 'Direct lines.',
          position: 1,
        }),
        blockRow({ id: 2, title: 'Empty block', position: 2 }),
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

    expect(byId('contacts-admin-intro-line')?.textContent).toBe(
      'Reach out directly.',
    )
    expect(blockTitles()).toEqual(['General', 'Empty block'])
    expect(
      byId('contacts-admin-contact-1')?.querySelector(
        '[data-id="contacts-admin-contact-hidden"]',
      )?.textContent,
    ).toBe('Hidden')
    expect(
      byId('contacts-admin-block-2')?.querySelector(
        '[data-id="contacts-admin-block-empty"]',
      )?.textContent,
    ).toBe('No contacts in this block yet.')
  })
})
