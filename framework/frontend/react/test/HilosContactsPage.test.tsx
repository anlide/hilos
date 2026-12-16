// The admin /hilos/contacts section in React: the real page, the real core
// selector, the real admin shell and its shared head; only the page answer is
// fed by hand, along with the tracked action's reply.
import {
  act,
  cleanup,
  fireEvent,
  render,
  screen,
  within,
} from '@testing-library/react'
import { StrictMode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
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
  HILOS_CONTACTS_BLOCK_MOVE_ACTION,
  HILOS_CONTACTS_BLOCK_UPDATE_ACTION,
  HILOS_CONTACTS_CONTACT_DELETE_ACTION,
  HILOS_CONTACTS_CONTACT_MOVE_ACTION,
  HILOS_CONTACTS_CONTACT_UPDATE_ACTION,
  HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION,
  HILOS_CONTACTS_INTRO_LINE_UPDATE_ACTION,
} from '@hilos/core/admin/contacts'
import {
  ActionError,
  ActionLifecycle,
  bindAdminAccess,
  createSignal,
  HilosConnection,
  HilosPages,
  hilosAdminAccess,
  hilosToasts,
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

function deferredReply() {
  let resolve!: (result: { message?: string }) => void
  let reject!: (error: ActionError) => void
  const done = new Promise<{ message?: string }>((yes, no) => {
    resolve = yes
    reject = no
  })
  return { done, resolve, reject }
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
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => ({
      send: () => {},
      close: () => {},
      addEventListener: () => {},
    }),
  })
  const context = { scopes, actions: new ActionLifecycle(connection) }
  const replies: ReturnType<typeof deferredReply>[] = []
  const dispatch = vi
    .spyOn(context.actions, 'dispatch')
    .mockImplementation(() => {
      const reply = deferredReply()
      replies.push(reply)
      return {
        requestId: String(replies.length),
        loading: createSignal(false),
        done: reply.done,
      }
    })

  const answer = ({
    introLine = '',
    blocks = [],
    contacts = [],
    deletedBlocks = [],
  }: {
    introLine?: string
    blocks?: readonly BlockRow[]
    contacts?: readonly ContactRow[]
    deletedBlocks?: readonly number[]
  } = {}): void => {
    act(() =>
      ingest(scopes.page()!, {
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
          [HILOS_ADMIN_CONTACT_TYPES_KEY]: [
            {
              key: 'email',
              label: 'Email',
              icon: 'bi-envelope',
              hint: 'Email address',
            },
            {
              key: 'phone',
              label: 'Phone',
              icon: 'bi-telephone',
              hint: 'Phone number',
            },
          ],
        },
        lists: {
          [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
            items: blocks.map((row) => ({
              itemKey: row.id,
              slots: { [CONTACT_BLOCKS_SLOT]: { ...row } },
            })),
            deleted: [...deletedBlocks],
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

  return { scope, scopes, view, answer, dispatch, replies }
}

function byId<T extends HTMLElement = HTMLElement>(id: string): T | null {
  return document.querySelector(`[data-id="${id}"]`)
}

function leaveFocusOnText(text: HTMLElement, held?: HTMLElement) {
  fireEvent.pointerDown(text)
  // jsdom does not apply the pointer's default focus change.
  held?.blur()
  fireEvent.pointerUp(text)
  expect(document.activeElement).toBe(document.body)
}

function openDialog(opener: string, name: string) {
  const button = byId<HTMLButtonElement>(opener)!
  button.focus()
  fireEvent.click(button)
  return screen.getByRole('dialog', { name })
}

function typeField(field: HTMLInputElement, value: string): void {
  fireEvent.change(field, { target: { value } })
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

describe('HilosContactsPage block and intro line dialogs', () => {
  it('creates a block through one submit path, keeps a refused draft and confirms discard', async () => {
    const { answer, dispatch, replies } = harness()
    answer()

    const opener = byId('contacts-admin-block-add-open')
    const dialog = openDialog('contacts-admin-block-add-open', 'Add block')
    const title = within(dialog).getByRole<HTMLInputElement>('textbox', {
      name: 'Title',
    })
    const description = within(dialog).getByRole<HTMLInputElement>('textbox', {
      name: 'Description',
    })
    const save = within(dialog).getByRole<HTMLButtonElement>('button', {
      name: 'Save',
    })
    const cancel = within(dialog).getByRole<HTMLButtonElement>('button', {
      name: 'Cancel',
    })

    expect(document.activeElement).toBe(title)
    expect(title.value).toBe('')
    expect(description.value).toBe('')
    expect(save.disabled).toBe(true)
    fireEvent.submit(title.form!)
    expect(dispatch).not.toHaveBeenCalled()

    typeField(title, 'Support')
    fireEvent.submit(title.form!)
    expect(dispatch).toHaveBeenCalledExactlyOnceWith(
      HILOS_CONTACTS_BLOCK_ADD_ACTION,
      {
        title: 'Support',
        description: null,
      },
    )
    expect(title.matches(':disabled')).toBe(true)
    expect(cancel.disabled).toBe(true)
    expect(save.getAttribute('aria-busy')).toBe('true')
    fireEvent.submit(title.form!)
    fireEvent.click(save)
    fireEvent.keyDown(dialog, { key: 'Escape' })
    fireEvent.click(byId('modal-close')!)
    expect(dispatch).toHaveBeenCalledTimes(1)
    expect(screen.getByRole('dialog', { name: 'Add block' })).toBe(dialog)

    await act(async () =>
      replies[0]!.reject(
        new ActionError(
          HILOS_CONTACTS_BLOCK_ADD_ACTION,
          'fail',
          'The title was refused.',
        ),
      ),
    )
    expect(byId('contacts-admin-block-add-error')?.textContent).toContain(
      'The title was refused.',
    )
    expect(title.value).toBe('Support')
    expect(save.disabled).toBe(false)
    expect(hilosToasts.toasts.get()).toEqual([])

    fireEvent.click(cancel)
    expect(
      screen.getByRole('alertdialog', { name: 'Discard changes?' }),
    ).toBeTruthy()
    fireEvent.click(byId('modal-confirm-cancel')!)
    expect(document.activeElement).toBe(title)
    expect(title.value).toBe('Support')
    fireEvent.click(cancel)
    fireEvent.click(byId('modal-confirm-discard')!)
    expect(screen.queryByRole('dialog', { name: 'Add block' })).toBeNull()
    expect(document.activeElement).toBe(opener)
  })

  it('binds the live block draft and conflict choices to the edit session', async () => {
    const { answer, scope, dispatch, replies } = harness()
    answer({
      blocks: [
        blockRow({ id: 1, title: 'Support', description: 'First description' }),
      ],
    })

    const opener = screen.getByRole('button', { name: 'Edit block Support' })
    const dialog = openDialog('contacts-block-edit-open-1', 'Edit block')
    const title = within(dialog).getByRole<HTMLInputElement>('textbox', {
      name: 'Title',
    })
    const description = within(dialog).getByRole<HTMLInputElement>('textbox', {
      name: 'Description',
    })
    const save = within(dialog).getByRole<HTMLButtonElement>('button', {
      name: 'Save',
    })
    expect(document.activeElement).toBe(title)
    expect(title.value).toBe('Support')
    expect(description.value).toBe('First description')
    expect(save.disabled).toBe(true)

    typeField(title, 'My title')
    act(() =>
      ingest(scope, {
        entities: {
          [CONTACT_BLOCKS_SLOT]: {
            id: 1,
            title: 'Their title',
            description: 'Their description',
          },
        },
      }),
    )
    expect(description.value).toBe('Their description')
    expect(byId('contacts-block-edit-notice')?.textContent).toContain(
      'Their title',
    )
    expect(save.disabled).toBe(true)
    fireEvent.submit(title.form!)
    expect(dispatch).not.toHaveBeenCalled()

    fireEvent.click(within(dialog).getByRole('button', { name: 'Keep mine' }))
    expect(save.disabled).toBe(false)
    fireEvent.click(save)
    expect(dispatch).toHaveBeenCalledExactlyOnceWith(
      HILOS_CONTACTS_BLOCK_UPDATE_ACTION,
      {
        id: 1,
        title: 'My title',
        description: 'Their description',
        expectedTitle: 'Their title',
        expectedDescription: 'Their description',
      },
    )
    expect(blockTitles()).toEqual(['Their title'])
    await act(async () =>
      replies[0]!.resolve({ message: 'Contact block saved.' }),
    )
    expect(screen.queryByRole('dialog', { name: 'Edit block' })).toBeNull()
    expect(document.activeElement).toBe(opener)
    expect(hilosToasts.toasts.get().map((toast) => toast.message)).toEqual([
      'Contact block saved.',
    ])
  })

  it('keeps a removed block draft readable with Save and form submit blocked', () => {
    const { answer, scope, dispatch } = harness()
    answer({ blocks: [blockRow({ id: 1 })] })
    const dialog = openDialog('contacts-block-edit-open-1', 'Edit block')
    const title = within(dialog).getByRole<HTMLInputElement>('textbox', {
      name: 'Title',
    })
    typeField(title, 'Draft to keep')
    act(() =>
      ingest(scope, {
        lists: { [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [1] } },
      }),
    )

    expect(title.value).toBe('Draft to keep')
    expect(title.readOnly).toBe(false)
    expect(
      within(dialog).getByRole<HTMLButtonElement>('button', { name: 'Deleted' })
        .disabled,
    ).toBe(true)
    fireEvent.submit(title.form!)
    expect(dispatch).not.toHaveBeenCalled()
  })

  it('requires explicit deletion, allows cancel and invalidates a changed block count', () => {
    const { answer, scope, dispatch } = harness()
    answer({
      blocks: [blockRow({ id: 1, title: 'Support' })],
      contacts: [contactRow({ id: 2, blockId: 1 })],
    })

    let dialog = openDialog('contacts-block-delete-open-1', 'Delete block')
    expect(document.activeElement).toBe(dialog)
    expect(byId('contacts-block-delete-summary')?.textContent).toBe(
      'Block "Support" and its 1 contact will be deleted.',
    )
    fireEvent.keyDown(dialog, { key: 'Enter' })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }))
    expect(screen.queryByRole('dialog', { name: 'Delete block' })).toBeNull()
    expect(document.activeElement).toBe(byId('contacts-block-delete-open-1'))

    dialog = openDialog('contacts-block-delete-open-1', 'Delete block')
    const confirm = within(dialog).getByRole<HTMLButtonElement>('button', {
      name: 'Delete',
    })
    const cancel = within(dialog).getByRole<HTMLButtonElement>('button', {
      name: 'Cancel',
    })
    confirm.focus()
    act(() =>
      ingest(scope, {
        lists: { [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [2] } },
      }),
    )
    expect(byId('contacts-block-delete-notice')?.textContent).toContain(
      'Close this window and confirm again.',
    )
    expect(confirm.disabled).toBe(true)
    expect(document.activeElement).toBe(cancel)
    fireEvent.click(confirm)
    fireEvent.keyDown(dialog, { key: 'Escape' })
    expect(screen.queryByRole('dialog', { name: 'Delete block' })).toBeNull()
    expect(dispatch).not.toHaveBeenCalled()
    expect(blockTitles()).toEqual(['Support'])
  })

  it.each(['before', 'after'] as const)(
    'returns focus to the section when the block delta arrives %s the acknowledgement',
    async (order) => {
      const { answer, scope, dispatch, replies } = harness()
      answer({ blocks: [blockRow({ id: 1, title: 'Support' })] })
      const opener = screen.getByRole('button', {
        name: 'Delete block Support',
      })
      const dialog = openDialog('contacts-block-delete-open-1', 'Delete block')
      const confirm = within(dialog).getByRole<HTMLButtonElement>('button', {
        name: 'Delete',
      })
      confirm.focus()
      fireEvent.click(confirm)
      expect(dispatch).toHaveBeenCalledExactlyOnceWith(
        HILOS_CONTACTS_BLOCK_DELETE_ACTION,
        {
          id: 1,
          expectedTitle: 'Support',
          expectedContactCount: 0,
        },
      )
      expect(confirm.getAttribute('aria-busy')).toBe('true')

      const removeBlock = () =>
        act(() =>
          ingest(scope, {
            lists: { [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [1] } },
          }),
        )
      if (order === 'before') {
        removeBlock()
        expect(screen.getByRole('dialog', { name: 'Delete block' })).toBe(
          dialog,
        )
      }
      await act(async () =>
        replies[0]!.resolve({ message: 'Block "Support" deleted.' }),
      )
      expect(screen.queryByRole('dialog', { name: 'Delete block' })).toBeNull()
      if (order === 'after') {
        expect(document.activeElement).toBe(opener)
        removeBlock()
      }
      expect(document.activeElement).toBe(byId('contacts-admin-content'))
    },
  )

  it('keeps the intro dialog and its opener through temporary loading and accepts the live line', async () => {
    const { answer, scope, dispatch, replies } = harness()
    answer({ introLine: 'First line' })
    const opener = byId('contacts-intro-line-edit-open')
    const root = byId('contacts-admin-content')
    const dialog = openDialog(
      'contacts-intro-line-edit-open',
      'Edit intro line',
    )
    const input = within(dialog).getByRole<HTMLInputElement>('textbox', {
      name: 'Intro line',
    })
    const save = within(dialog).getByRole<HTMLButtonElement>('button', {
      name: 'Save',
    })
    expect(document.activeElement).toBe(input)

    act(() => scope.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, undefined))
    expect(byId('hilos-skeleton')).not.toBeNull()
    expect(byId('contacts-admin-content')).toBe(root)
    expect(screen.getByRole('dialog', { name: 'Edit intro line' })).toBe(dialog)
    expect(input.value).toBe('First line')
    typeField(input, 'While loading')
    expect(save.disabled).toBe(true)
    fireEvent.submit(input.form!)
    expect(dispatch).not.toHaveBeenCalled()

    act(() =>
      scope.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, 'Incoming line'),
    )
    expect(byId('contacts-intro-line-edit-open')).toBe(opener)
    expect(input.value).toBe('While loading')
    expect(byId('contacts-intro-line-edit-notice')?.textContent).toContain(
      'Incoming line',
    )
    fireEvent.click(within(dialog).getByRole('button', { name: 'Take theirs' }))
    expect(input.value).toBe('Incoming line')
    expect(save.disabled).toBe(true)

    typeField(input, '  Keep my spaces  ')
    fireEvent.submit(input.form!)
    expect(dispatch).toHaveBeenCalledExactlyOnceWith(
      HILOS_CONTACTS_INTRO_LINE_UPDATE_ACTION,
      {
        introLine: '  Keep my spaces  ',
        expectedIntroLine: 'Incoming line',
      },
    )
    await act(async () => replies[0]!.resolve({}))
    expect(screen.queryByRole('dialog', { name: 'Edit intro line' })).toBeNull()
    expect(document.activeElement).toBe(opener)
  })

  it('restarts the dialog after a page scope change and ignores the earlier reply', async () => {
    const { answer, scopes, dispatch, replies } = harness()
    answer()
    const first = openDialog('contacts-admin-block-add-open', 'Add block')
    typeField(
      within(first).getByRole('textbox', { name: 'Title' }),
      'First scope',
    )
    fireEvent.click(within(first).getByRole('button', { name: 'Save' }))

    act(() => {
      scopes.openPage(HilosPages.CONTACTS)
    })
    expect(screen.queryByRole('dialog', { name: 'Add block' })).toBeNull()
    answer()
    const second = openDialog('contacts-admin-block-add-open', 'Add block')
    const title = within(second).getByRole<HTMLInputElement>('textbox', {
      name: 'Title',
    })
    expect(title.value).toBe('')
    typeField(title, 'Second scope')
    fireEvent.click(within(second).getByRole('button', { name: 'Save' }))
    expect(dispatch).toHaveBeenCalledTimes(2)
    await act(async () => replies[0]!.resolve({ message: 'First reply' }))
    expect(screen.getByRole('dialog', { name: 'Add block' })).toBe(second)
    expect(title.value).toBe('Second scope')
    expect(title.matches(':disabled')).toBe(true)

    await act(async () => replies[1]!.resolve({ message: 'Second reply' }))
    expect(screen.queryByRole('dialog', { name: 'Add block' })).toBeNull()
    expect(hilosToasts.toasts.get().map((toast) => toast.message)).toEqual([
      'Second reply',
    ])
  })

  it.each([
    ['contacts-admin-block-add-open', 'Add block', 'Save'],
    ['contacts-block-edit-open-1', 'Edit block', 'Save'],
    ['contacts-block-delete-open-1', 'Delete block', 'Delete'],
    ['contacts-intro-line-edit-open', 'Edit intro line', 'Save'],
  ])(
    'allows viewers to open %s while blocking mutations',
    (opener, name, submit) => {
      const { answer, dispatch } = harness({ viewer: true })
      answer({ introLine: 'Read this.', blocks: [blockRow({ id: 1 })] })
      const dialog = openDialog(opener, name)
      const field =
        within(dialog).queryAllByRole<HTMLInputElement>('textbox')[0]
      if (field) {
        expect(field.disabled).toBe(false)
        typeField(field, 'Attempted edit')
        fireEvent.submit(field.form!)
      }
      const button = within(dialog).getByRole<HTMLButtonElement>('button', {
        name: submit,
      })
      expect(button.disabled).toBe(true)
      expect(button.getAttribute('aria-describedby')).toBeTruthy()
      fireEvent.click(button)
      expect(dispatch).not.toHaveBeenCalled()
      expect(
        within(dialog).getByRole<HTMLButtonElement>('button', {
          name: 'Cancel',
        }).disabled,
      ).toBe(false)
    },
  )
})

describe('HilosContactsPage contact actions', () => {
  const block = blockRow({ id: 1, title: 'Support' })
  const destination = blockRow({ id: 2, title: 'Enquiries' })
  const contact = contactRow({ id: 3, blockId: block.id, label: 'Desk' })

  it('prefills the add form, keeps a refused draft and confirms discard', async () => {
    const { answer, dispatch, replies } = harness()
    answer({ blocks: [block, destination] })

    const opener = byId('contacts-admin-add-contact-2')
    const dialog = openDialog('contacts-admin-add-contact-2', 'Add contact')
    const form = within(dialog)
    const type = form.getByRole<HTMLSelectElement>('combobox', { name: 'Type' })
    const value = form.getByRole<HTMLInputElement>('textbox', { name: 'Value' })
    const blockSelect = form.getByRole<HTMLSelectElement>('combobox', {
      name: 'Block',
    })
    const submit = form.getByRole<HTMLButtonElement>('button', {
      name: 'Add contact',
    })
    const cancel = form.getByRole<HTMLButtonElement>('button', {
      name: 'Cancel',
    })

    expect(document.activeElement).toBe(type)
    expect(type.value).toBe('email')
    expect(blockSelect.value).toBe(String(destination.id))
    expect(submit.disabled).toBe(true)
    fireEvent.submit(value.form!)
    expect(dispatch).not.toHaveBeenCalled()

    fireEvent.change(type, { target: { value: 'phone' } })
    const hint = byId('hilos-contact-modal-value-hint')
    expect(hint?.textContent).toBe('Phone number')
    expect(value.getAttribute('aria-describedby')).toBe(hint?.id)
    const icon = byId('hilos-contact-modal-value-icon')
    expect(icon?.classList.contains('bi-telephone')).toBe(true)
    expect(icon?.getAttribute('aria-hidden')).toBe('true')

    typeField(value, 'not a number')
    fireEvent.submit(value.form!)
    expect(dispatch).toHaveBeenCalledExactlyOnceWith(HILOS_CONTACT_ADD_ACTION, {
      blockId: destination.id,
      type: 'phone',
      label: null,
      value: 'not a number',
    })
    expect(submit.getAttribute('aria-busy')).toBe('true')
    expect(value.matches(':disabled')).toBe(true)
    fireEvent.submit(value.form!)
    fireEvent.click(submit)
    fireEvent.click(cancel)
    fireEvent.keyDown(dialog, { key: 'Escape' })
    expect(dispatch).toHaveBeenCalledTimes(1)
    expect(screen.getByRole('dialog', { name: 'Add contact' })).toBe(dialog)

    await act(async () =>
      replies[0]!.reject(
        new ActionError(
          HILOS_CONTACT_ADD_ACTION,
          'fail',
          'Enter a valid phone number.',
        ),
      ),
    )
    expect(byId('hilos-contact-modal-error')?.textContent).toContain(
      'Enter a valid phone number.',
    )
    expect(value.value).toBe('not a number')
    expect(hilosToasts.toasts.get()).toEqual([])

    fireEvent.click(cancel)
    expect(
      screen.getByRole('alertdialog', { name: 'Discard changes?' }),
    ).toBeTruthy()
    fireEvent.click(byId('modal-confirm-cancel')!)
    expect(value.value).toBe('not a number')
    fireEvent.click(cancel)
    fireEvent.click(byId('modal-confirm-discard')!)
    expect(screen.queryByRole('dialog', { name: 'Add contact' })).toBeNull()
    expect(document.activeElement).toBe(opener)
  })

  it('follows a live contact between blocks and gates Save on a conflict choice', async () => {
    const { answer, scope, dispatch, replies } = harness()
    answer({ blocks: [block, destination], contacts: [contact] })
    const dialog = openDialog('contacts-admin-contact-edit-3', 'Edit contact')
    const form = within(dialog)
    const type = form.getByRole<HTMLSelectElement>('combobox', { name: 'Type' })
    const value = form.getByRole<HTMLInputElement>('textbox', { name: 'Value' })
    const label = form.getByRole<HTMLInputElement>('textbox', { name: 'Label' })
    const blockSelect = form.getByRole<HTMLSelectElement>('combobox', {
      name: 'Block',
    })
    const save = form.getByRole<HTMLButtonElement>('button', { name: 'Save' })

    expect(document.activeElement).toBe(type)
    expect(value.value).toBe(contact.value)
    expect(label.value).toBe(contact.label)
    expect(blockSelect.value).toBe(String(block.id))
    expect(save.disabled).toBe(true)
    typeField(value, 'mine@example.com')

    act(() =>
      ingest(scope, {
        entities: {
          [CONTACTS_SLOT]: {
            id: contact.id,
            blockId: destination.id,
            value: 'theirs@example.com',
          },
        },
      }),
    )
    expect(blockSelect.value).toBe(String(destination.id))
    const notice = byId('hilos-contact-modal-block-notice')?.textContent
    expect(notice).toContain('mine@example.com')
    expect(notice).toContain('theirs@example.com')
    expect(save.disabled).toBe(true)
    fireEvent.submit(value.form!)
    expect(dispatch).not.toHaveBeenCalled()

    fireEvent.click(form.getByRole('button', { name: 'Keep mine' }))
    expect(save.disabled).toBe(false)
    fireEvent.click(save)
    expect(dispatch).toHaveBeenCalledExactlyOnceWith(
      HILOS_CONTACTS_CONTACT_UPDATE_ACTION,
      {
        id: contact.id,
        blockId: destination.id,
        type: 'email',
        value: 'mine@example.com',
        label: contact.label,
        expectedBlockId: destination.id,
        expectedType: 'email',
        expectedValue: 'theirs@example.com',
        expectedLabel: contact.label,
      },
    )
    await act(async () => replies[0]!.resolve({ message: 'Contact saved.' }))
    expect(screen.queryByRole('dialog', { name: 'Edit contact' })).toBeNull()
    expect(document.activeElement).toBe(byId('contacts-admin-content'))
    expect(hilosToasts.toasts.get().map(({ message }) => message)).toEqual([
      'Contact saved.',
    ])
  })

  it('keeps a removed destination selected until the editor picks a live block', () => {
    const { answer, scope, dispatch } = harness()
    answer({ blocks: [block, destination], contacts: [contact] })
    const dialog = openDialog('contacts-admin-contact-edit-3', 'Edit contact')
    const form = within(dialog)
    const blockSelect = form.getByRole<HTMLSelectElement>('combobox', {
      name: 'Block',
    })
    const label = form.getByRole<HTMLInputElement>('textbox', { name: 'Label' })
    const save = form.getByRole<HTMLButtonElement>('button', { name: 'Save' })
    typeField(label, 'My draft')
    fireEvent.change(blockSelect, { target: { value: String(destination.id) } })

    act(() =>
      ingest(scope, {
        lists: {
          [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [destination.id] },
        },
      }),
    )
    expect(blockSelect.selectedOptions[0]?.textContent).toBe('Deleted block')
    expect(blockSelect.value).toBe(String(destination.id))
    expect(label.value).toBe('My draft')
    expect(save.disabled).toBe(true)
    fireEvent.submit(label.form!)
    expect(dispatch).not.toHaveBeenCalled()

    fireEvent.change(blockSelect, { target: { value: String(block.id) } })
    expect(save.disabled).toBe(false)
  })

  it('requires explicit contact deletion and keeps a refused or invalidated confirmation open', async () => {
    const { answer, scope, dispatch, replies } = harness()
    answer({ blocks: [block], contacts: [contact] })

    const opener = 'contacts-admin-contact-delete-3'
    let dialog = openDialog(opener, 'Delete contact')
    expect(document.activeElement).toBe(dialog)
    expect(byId('hilos-contacts-contact-delete-label')?.textContent).toBe(
      contact.label,
    )
    expect(byId('hilos-contacts-contact-delete-value')?.textContent).toContain(
      contact.value,
    )
    fireEvent.keyDown(dialog, { key: 'Enter' })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }))
    expect(screen.queryByRole('dialog', { name: 'Delete contact' })).toBeNull()
    expect(document.activeElement).toBe(byId(opener))
    expect(dispatch).not.toHaveBeenCalled()

    dialog = openDialog(opener, 'Delete contact')
    const confirm = within(dialog).getByRole<HTMLButtonElement>('button', {
      name: 'Delete',
    })
    const cancel = within(dialog).getByRole<HTMLButtonElement>('button', {
      name: 'Cancel',
    })
    act(() =>
      ingest(scope, {
        entities: { [CONTACTS_SLOT]: { id: contact.id, visible: false } },
      }),
    )
    expect(confirm.disabled).toBe(false)
    fireEvent.click(confirm)
    expect(dispatch).toHaveBeenCalledExactlyOnceWith(
      HILOS_CONTACTS_CONTACT_DELETE_ACTION,
      {
        id: contact.id,
      },
    )
    expect(confirm.getAttribute('aria-busy')).toBe('true')
    fireEvent.click(confirm)
    fireEvent.keyDown(dialog, { key: 'Escape' })
    expect(dispatch).toHaveBeenCalledTimes(1)
    expect(screen.getByRole('dialog', { name: 'Delete contact' })).toBe(dialog)

    await act(async () =>
      replies[0]!.reject(
        new ActionError(
          HILOS_CONTACTS_CONTACT_DELETE_ACTION,
          'fail',
          'Contact deletion refused.',
        ),
      ),
    )
    expect(byId('hilos-contacts-contact-delete-error')?.textContent).toContain(
      'Contact deletion refused.',
    )
    expect(cancel.disabled).toBe(false)
    confirm.focus()
    act(() =>
      ingest(scope, {
        entities: { [CONTACTS_SLOT]: { id: contact.id, label: 'New label' } },
      }),
    )
    expect(document.activeElement).toBe(cancel)
    expect(confirm.disabled).toBe(true)
    expect(byId('hilos-contacts-contact-delete-notice')?.textContent).toContain(
      'Close this window and confirm again.',
    )
  })

  it.each(['before', 'after'] as const)(
    'returns focus to Contacts when the deletion arrives %s its acknowledgement',
    async (order) => {
      const { answer, scope, replies } = harness()
      answer({ blocks: [block], contacts: [contact] })
      const opener = byId('contacts-admin-contact-delete-3')
      const dialog = openDialog(
        'contacts-admin-contact-delete-3',
        'Delete contact',
      )
      fireEvent.click(within(dialog).getByRole('button', { name: 'Delete' }))
      const removeContact = () =>
        act(() =>
          ingest(scope, {
            lists: { [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [contact.id] } },
          }),
        )
      if (order === 'before') {
        removeContact()
        expect(screen.getByRole('dialog', { name: 'Delete contact' })).toBe(
          dialog,
        )
      }
      await act(async () => replies[0]!.resolve({}))
      expect(
        screen.queryByRole('dialog', { name: 'Delete contact' }),
      ).toBeNull()
      if (order === 'after') {
        expect(document.activeElement).toBe(opener)
        removeContact()
      }
      expect(document.activeElement).toBe(byId('contacts-admin-content'))
    },
  )

  it('leaves focus on the body when the returned delete opener is later removed', async () => {
    const { answer, scope, replies } = harness()
    answer({ blocks: [block], contacts: [contact] })
    const opener = byId('contacts-admin-contact-delete-3')!
    const dialog = openDialog(
      'contacts-admin-contact-delete-3',
      'Delete contact',
    )
    fireEvent.click(within(dialog).getByRole('button', { name: 'Delete' }))
    await act(async () => replies[0]!.resolve({}))
    expect(document.activeElement).toBe(opener)
    leaveFocusOnText(byId('contacts-admin-intro-empty')!, opener)

    act(() =>
      ingest(scope, {
        lists: { [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [contact.id] } },
      }),
    )
    expect(opener.isConnected).toBe(false)
    expect(document.activeElement).toBe(document.body)
  })

  it('carries a pending visibility action and its refusal across a move and clears it on deletion', async () => {
    const { answer, scope, dispatch, replies } = harness()
    answer({ blocks: [block, destination], contacts: [contact] })
    const getSwitch = () =>
      screen.getByRole<HTMLInputElement>('switch', {
        name: 'Show on public page for Desk',
      })
    const row = () => byId('contacts-admin-contact-3')!
    const first = getSwitch()
    expect(first.checked).toBe(true)
    act(() => {
      fireEvent.click(first)
      fireEvent.click(first)
    })
    expect(dispatch).toHaveBeenCalledExactlyOnceWith(
      HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION,
      { id: contact.id, visible: false },
    )
    expect(first.checked).toBe(true)
    expect(first.disabled).toBe(true)

    act(() => scope.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, undefined))
    expect(byId('hilos-skeleton')).not.toBeNull()
    answer({
      blocks: [block, destination],
      contacts: [{ ...contact, blockId: destination.id }],
    })
    const moved = getSwitch()
    expect(moved).not.toBe(first)
    expect(byId('contacts-admin-block-2')?.contains(moved)).toBe(true)
    expect(moved.checked).toBe(true)
    expect(moved.disabled).toBe(true)
    fireEvent.click(moved)
    expect(dispatch).toHaveBeenCalledTimes(1)

    await act(async () =>
      replies[0]!.reject(
        new ActionError(
          HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION,
          'fail',
          'Visibility could not be changed.',
        ),
      ),
    )
    expect(row().textContent).toContain('Visibility could not be changed.')
    expect(getSwitch().disabled).toBe(false)
    expect(getSwitch().checked).toBe(true)
    expect(byId('contacts-admin-contact-hidden')).toBeNull()
    expect(hilosToasts.toasts.get()).toEqual([])

    act(() =>
      ingest(scope, {
        lists: { [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [contact.id] } },
      }),
    )
    expect(byId('contacts-admin-contact-3')).toBeNull()
    answer({
      blocks: [block, destination],
      contacts: [{ ...contact, visible: false }],
    })
    expect(row().textContent).not.toContain('Visibility could not be changed.')
    expect(getSwitch().disabled).toBe(false)
    expect(getSwitch().checked).toBe(false)
    expect(byId('contacts-admin-contact-hidden')?.textContent).toBe('Hidden')
  })

  it('resets contact controls with the page scope and ignores the former reply', async () => {
    const { answer, scopes, dispatch, replies } = harness()
    const snapshot = { blocks: [block], contacts: [contact] }
    answer(snapshot)
    fireEvent.click(byId('contacts-admin-contact-visibility-3')!)
    const first = openDialog('contacts-admin-add-contact-1', 'Add contact')
    const firstValue = within(first).getByRole<HTMLInputElement>('textbox', {
      name: 'Value',
    })
    typeField(firstValue, 'first@example.com')
    fireEvent.submit(firstValue.form!)

    act(() => {
      scopes.openPage(HilosPages.CONTACTS)
    })
    answer(snapshot)
    expect(
      byId<HTMLInputElement>('contacts-admin-contact-visibility-3')?.disabled,
    ).toBe(false)
    const second = openDialog('contacts-admin-add-contact-1', 'Add contact')
    const secondValue = within(second).getByRole<HTMLInputElement>('textbox', {
      name: 'Value',
    })
    expect(secondValue.value).toBe('')
    typeField(secondValue, 'second@example.com')
    fireEvent.submit(secondValue.form!)
    expect(dispatch).toHaveBeenCalledTimes(3)
    await act(async () => {
      replies[0]!.reject(
        new ActionError(
          HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION,
          'fail',
          'Previous visibility refusal.',
        ),
      )
      replies[1]!.resolve({ message: 'First contact saved.' })
    })
    expect(byId('contacts-admin-contact-3')?.textContent).not.toContain(
      'Previous visibility refusal.',
    )
    expect(screen.getByRole('dialog', { name: 'Add contact' })).toBe(second)
    expect(secondValue.value).toBe('second@example.com')

    await act(async () =>
      replies[2]!.resolve({ message: 'Second contact saved.' }),
    )
    expect(screen.queryByRole('dialog', { name: 'Add contact' })).toBeNull()
    expect(hilosToasts.toasts.get().map(({ message }) => message)).toEqual([
      'Second contact saved.',
    ])
  })

  it.each([
    ['contacts-admin-add-contact-1', 'Add contact', 'Add contact'],
    ['contacts-admin-contact-edit-3', 'Edit contact', 'Save'],
    ['contacts-admin-contact-delete-3', 'Delete contact', 'Delete'],
  ])(
    'allows viewers to open %s while blocking mutations',
    (opener, name, submit) => {
      const { answer, dispatch } = harness({ viewer: true })
      answer({ blocks: [block], contacts: [contact] })
      const visibility = screen.getByRole<HTMLInputElement>('switch', {
        name: 'Show on public page for Desk',
      })
      expect(visibility.disabled).toBe(true)
      expect(visibility.getAttribute('aria-describedby')).toBeTruthy()
      fireEvent.click(visibility)
      const dialog = openDialog(opener, name)
      const form = within(dialog)
      const value = form.queryByRole<HTMLInputElement>('textbox', {
        name: 'Value',
      })
      if (value) {
        expect(value.disabled).toBe(false)
        typeField(value, 'readable@example.com')
        fireEvent.submit(value.form!)
      }
      const button = form.getByRole<HTMLButtonElement>('button', {
        name: submit,
      })
      expect(button.disabled).toBe(true)
      expect(button.getAttribute('aria-describedby')).toBeTruthy()
      fireEvent.click(button)
      expect(dispatch).not.toHaveBeenCalled()
      fireEvent.click(form.getByRole('button', { name: 'Cancel' }))
      if (value) fireEvent.click(byId('modal-confirm-discard')!)
      expect(document.activeElement).toBe(byId(opener))
    },
  )
})

describe('HilosContactsPage ordering', () => {
  const firstBlock = blockRow({ id: 1, title: 'Help' })
  const secondBlock = blockRow({ id: 2, title: 'Sales' })
  const firstContact = contactRow({ id: 3, blockId: 1, label: 'Desk' })
  const secondContact = contactRow({ id: 4, blockId: 1, label: 'Team' })
  const thirdContact = contactRow({ id: 5, blockId: 1, label: 'Office' })
  const snapshot = {
    blocks: [firstBlock, secondBlock],
    contacts: [firstContact, secondContact, thirdContact],
  }
  const reorderedBlocks = [
    { ...firstBlock, position: secondBlock.position },
    { ...secondBlock, position: firstBlock.position },
  ]
  const reorderedContacts = [
    { ...firstContact, position: secondContact.position },
    { ...secondContact, position: firstContact.position },
    thirdContact,
  ]
  const contactsAfterTwoSteps = [
    { ...firstContact, position: thirdContact.position },
    { ...secondContact, position: firstContact.position },
    { ...thirdContact, position: secondContact.position },
  ]
  const pastFormerPositionWaitMs = 2500

  it.each(['before', 'after'] as const)(
    'focuses the opposite block arrow and the same contact arrow when delivery comes %s the replies',
    async (delivery) => {
      const { answer, dispatch, replies } = harness()
      answer(snapshot)

      const blockUp = screen.getByRole<HTMLButtonElement>('button', {
        name: 'Move block Sales up',
      })
      const blockDown = screen.getByRole<HTMLButtonElement>('button', {
        name: 'Move block Sales down',
      })
      const contactUp = screen.getByRole<HTMLButtonElement>('button', {
        name: 'Move contact Desk up',
      })
      const contactDown = screen.getByRole<HTMLButtonElement>('button', {
        name: 'Move contact Desk down',
      })
      // These dynamic hooks are consumed by the browser specs.
      expect(byId('contacts-admin-block-move-up-2')).toBe(blockUp)
      expect(byId('contacts-admin-block-move-down-2')).toBe(blockDown)
      expect(byId('contacts-admin-contact-move-up-3')).toBe(contactUp)
      expect(byId('contacts-admin-contact-move-down-3')).toBe(contactDown)
      expect(blockUp.disabled).toBe(false)
      expect(blockDown.disabled).toBe(true)
      expect(contactUp.disabled).toBe(true)
      expect(contactDown.disabled).toBe(false)

      blockUp.focus()
      act(() => {
        fireEvent.click(blockUp)
        fireEvent.click(blockUp)
      })
      expect(dispatch).toHaveBeenCalledExactlyOnceWith(
        HILOS_CONTACTS_BLOCK_MOVE_ACTION,
        { id: 2, direction: 'up' },
      )
      expect(blockUp.getAttribute('aria-busy')).toBe('true')
      expect(blockDown.getAttribute('aria-busy')).toBe('true')
      expect(contactDown.getAttribute('aria-busy')).toBeNull()
      expect(blockTitles()).toEqual(['Help', 'Sales'])
      if (delivery === 'before')
        answer({ ...snapshot, blocks: reorderedBlocks })
      await act(async () => replies[0]!.resolve({ message: 'Block moved.' }))
      if (delivery === 'after') answer({ ...snapshot, blocks: reorderedBlocks })

      expect(blockTitles()).toEqual(['Sales', 'Help'])
      expect(blockUp.disabled).toBe(true)
      expect(blockDown.disabled).toBe(false)
      expect(document.activeElement).toBe(blockDown)

      contactDown.focus()
      fireEvent.click(contactDown)
      expect(dispatch).toHaveBeenNthCalledWith(
        2,
        HILOS_CONTACTS_CONTACT_MOVE_ACTION,
        { id: 3, direction: 'down' },
      )
      const deliverContacts = () =>
        answer({ blocks: reorderedBlocks, contacts: reorderedContacts })
      if (delivery === 'before') deliverContacts()
      await act(async () => replies[1]!.resolve({ message: 'Contact moved.' }))
      if (delivery === 'after') deliverContacts()

      const links = within(byId('contacts-admin-block-1')!).getAllByRole('link')
      expect(links.map((link) => link.textContent)).toEqual([
        'Team',
        'Desk',
        'Office',
      ])
      expect(contactUp.disabled).toBe(false)
      expect(contactDown.disabled).toBe(false)
      expect(document.activeElement).toBe(contactDown)
      expect(hilosToasts.toasts.get()).toEqual([])
    },
  )

  it.each(['a delayed snapshot', 'temporary loading'] as const)(
    'keeps focus through both live steps after %s',
    async (delivery) => {
      const { answer, scope, dispatch, replies } = harness()
      answer(snapshot)
      const up = () =>
        byId<HTMLButtonElement>('contacts-admin-contact-move-up-3')!
      const down = () =>
        byId<HTMLButtonElement>('contacts-admin-contact-move-down-3')!
      const pressEnter = () => {
        const button = down()
        expect(document.activeElement).toBe(button)
        // jsdom needs the button's native Enter activation delivered as a click.
        if (fireEvent.keyDown(button, { key: 'Enter' })) fireEvent.click(button)
      }

      down().focus()
      pressEnter()
      if (delivery === 'temporary loading') {
        act(() =>
          scope.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, undefined),
        )
        expect(down()).toBeNull()
        act(() => scope.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, ''))
        expect(document.activeElement).toBe(down())
      }
      expect(up().disabled).toBe(true)
      expect(down().getAttribute('aria-busy')).toBe('true')
      pressEnter()
      expect(dispatch).toHaveBeenCalledExactlyOnceWith(
        HILOS_CONTACTS_CONTACT_MOVE_ACTION,
        { id: firstContact.id, direction: 'down' },
      )

      if (delivery === 'a delayed snapshot') {
        vi.useFakeTimers()
        try {
          await act(async () => replies[0]!.resolve({}))
          // Cross the old position timeout with the live list still unchanged.
          await act(async () =>
            vi.advanceTimersByTimeAsync(pastFormerPositionWaitMs),
          )
        } finally {
          vi.useRealTimers()
        }
      } else {
        await act(async () => replies[0]!.resolve({}))
      }
      expect(up().disabled).toBe(true)
      pressEnter()
      expect(dispatch).toHaveBeenCalledTimes(2)
      expect(dispatch).toHaveBeenLastCalledWith(
        HILOS_CONTACTS_CONTACT_MOVE_ACTION,
        { id: firstContact.id, direction: 'down' },
      )
      await act(async () => replies[1]!.resolve({}))

      answer({ ...snapshot, contacts: reorderedContacts })
      expect(up().disabled).toBe(false)
      expect(down().disabled).toBe(false)
      expect(document.activeElement).toBe(down())

      answer({ ...snapshot, contacts: contactsAfterTwoSteps })
      expect(down().disabled).toBe(true)
      expect(up().disabled).toBe(false)
      expect(document.activeElement).toBe(up())
    },
  )

  it('focuses the opposite arrow when a single acknowledged step reaches its edge late', async () => {
    vi.useFakeTimers()
    try {
      const { answer, replies } = harness()
      answer(snapshot)
      const up = byId<HTMLButtonElement>('contacts-admin-block-move-up-2')!
      const down = byId<HTMLButtonElement>('contacts-admin-block-move-down-2')!
      up.focus()
      fireEvent.click(up)
      await act(async () => replies[0]!.resolve({}))
      await act(async () =>
        vi.advanceTimersByTimeAsync(pastFormerPositionWaitMs),
      )
      expect(document.activeElement).toBe(up)

      answer({ ...snapshot, blocks: reorderedBlocks })
      expect(up.disabled).toBe(true)
      expect(down.disabled).toBe(false)
      expect(document.activeElement).toBe(down)
    } finally {
      vi.useRealTimers()
    }
  })

  it.each(['before loading', 'during loading', 'never'] as const)(
    'restores through loading only if the user did not leave %s',
    async (leave) => {
      const { answer, scope, replies } = harness()
      answer(snapshot)
      const up = byId<HTMLButtonElement>('contacts-admin-block-move-up-2')!
      up.focus()
      fireEvent.click(up)
      if (leave === 'before loading') {
        leaveFocusOnText(byId('contacts-admin-intro-empty')!, up)
      }
      act(() => scope.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, undefined))
      expect(up.isConnected).toBe(false)
      expect(document.activeElement).toBe(document.body)
      if (leave === 'during loading') {
        leaveFocusOnText(byId('hilos-skeleton')!)
      }
      await act(async () => replies[0]!.resolve({}))

      answer({ ...snapshot, blocks: reorderedBlocks })
      const down = byId<HTMLButtonElement>('contacts-admin-block-move-down-2')!
      expect(down.disabled).toBe(false)
      expect(document.activeElement).toBe(
        leave === 'never' ? down : document.body,
      )
    },
  )

  it.each([
    ['completed pointer gesture', 'returns'],
    ['completed pointer gesture', 'is removed'],
    ['DOM focus loss', 'returns'],
  ] as const)(
    'honors %s from a disabled arrow when its row %s',
    (departure, outcome) => {
      const { answer, scope } = harness()
      answer({ blocks: snapshot.blocks })
      const up = byId<HTMLButtonElement>('contacts-admin-block-move-up-2')!
      const down = byId<HTMLButtonElement>('contacts-admin-block-move-down-2')!
      up.focus()
      expect(document.activeElement).toBe(up)

      const removeBlock = (id: number) =>
        act(() =>
          ingest(scope, {
            lists: { [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [id] } },
          }),
        )
      removeBlock(firstBlock.id)
      expect(up.isConnected).toBe(true)
      expect(up.disabled).toBe(true)
      expect(down.disabled).toBe(true)
      // jsdom keeps focus on a newly disabled button and ignores its blur().
      document.body.tabIndex = -1
      document.body.focus()
      document.body.removeAttribute('tabindex')
      expect(document.activeElement).toBe(document.body)
      if (departure === 'completed pointer gesture') {
        leaveFocusOnText(screen.getByRole('heading', { level: 1 }))
      }

      if (outcome === 'returns') {
        answer({ blocks: snapshot.blocks })
        expect(up.disabled).toBe(false)
      } else {
        removeBlock(secondBlock.id)
        expect(up.isConnected).toBe(false)
      }
      expect(document.activeElement).toBe(
        departure === 'DOM focus loss' ? up : document.body,
      )
    },
  )

  it.each([
    ['pointerup', 'returns'],
    ['pointerup', 'is removed'],
    ['pointercancel', 'returns'],
    ['pointercancel', 'is removed'],
  ] as const)(
    'waits for %s when a ready snapshot arrives and the focused row %s',
    (ending, outcome) => {
      const { answer, scope } = harness()
      answer(snapshot)
      const up = byId<HTMLButtonElement>('contacts-admin-block-move-up-2')!
      const text = screen.getByRole('heading', { level: 1 })
      up.focus()
      act(() => scope.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, undefined))
      expect(up.isConnected).toBe(false)
      expect(document.activeElement).toBe(document.body)

      fireEvent.pointerDown(text)
      answer({
        ...snapshot,
        blocks: outcome === 'returns' ? reorderedBlocks : [firstBlock],
        deletedBlocks: outcome === 'returns' ? [] : [secondBlock.id],
      })
      const down = byId<HTMLButtonElement>('contacts-admin-block-move-down-2')
      if (outcome === 'returns') expect(down?.disabled).toBe(false)
      else expect(down).toBeNull()
      expect(document.activeElement).toBe(document.body)

      if (ending === 'pointerup') {
        fireEvent.pointerUp(text)
        expect(document.activeElement).toBe(document.body)
      } else {
        fireEvent.pointerCancel(text)
        expect(document.activeElement).toBe(
          outcome === 'returns' ? down : byId('contacts-admin-content'),
        )
      }
    },
  )

  it.each(['another arrow', 'the dialog'] as const)(
    'keeps focus on %s chosen before the pointer gesture is canceled',
    (choice) => {
      const { answer, scope } = harness()
      answer(snapshot)
      const up = byId<HTMLButtonElement>('contacts-admin-block-move-up-2')!
      const text = screen.getByRole('heading', { level: 1 })
      up.focus()
      act(() => scope.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, undefined))
      expect(up.isConnected).toBe(false)
      expect(document.activeElement).toBe(document.body)

      fireEvent.pointerDown(text)
      answer({
        ...snapshot,
        blocks: [firstBlock],
        deletedBlocks: [secondBlock.id],
      })
      expect(byId('contacts-admin-block-move-up-2')).toBeNull()
      expect(document.activeElement).toBe(document.body)
      const other = byId<HTMLButtonElement>('contacts-admin-contact-move-up-4')!
      if (choice === 'another arrow') {
        other.focus()
        expect(document.activeElement).toBe(other)
      } else {
        const dialog = openDialog('contacts-admin-block-add-open', 'Add block')
        expect(dialog.contains(document.activeElement)).toBe(true)
      }
      const selected = document.activeElement

      fireEvent.pointerCancel(text)
      expect(document.activeElement).toBe(selected)
    },
  )

  it.each(['leave on text', 'keep arrow focus'] as const)(
    'handles a transfer at the same row position when the user chooses to %s',
    (choice) => {
      const { answer, dispatch } = harness()
      answer(snapshot)
      const original = byId<HTMLButtonElement>(
        'contacts-admin-contact-move-up-4',
      )!
      original.focus()
      if (choice === 'leave on text') {
        leaveFocusOnText(byId('contacts-admin-intro-empty')!, original)
      }

      answer({
        ...snapshot,
        contacts: snapshot.contacts.map((contact) => ({
          ...contact,
          blockId: secondBlock.id,
        })),
      })
      const up = byId<HTMLButtonElement>('contacts-admin-contact-move-up-4')!
      expect(original.isConnected).toBe(false)
      expect(up.disabled).toBe(false)
      expect(document.activeElement).toBe(
        choice === 'leave on text' ? document.body : up,
      )
      expect(dispatch).not.toHaveBeenCalled()
    },
  )

  it('keeps a contact move locked across blocks and shows its refusal on the new row', async () => {
    const { answer, dispatch, replies } = harness()
    answer(snapshot)
    const original = byId<HTMLButtonElement>(
      'contacts-admin-contact-move-up-4',
    )!
    original.focus()
    fireEvent.click(original)
    const outside = byId<HTMLButtonElement>('contacts-admin-block-add-open')!
    outside.focus()

    answer({
      ...snapshot,
      contacts: [
        { ...firstContact, blockId: secondBlock.id },
        { ...secondContact, blockId: secondBlock.id },
        { ...thirdContact, blockId: secondBlock.id },
      ],
    })
    const row = within(byId('contacts-admin-contact-4')!)
    const up = row.getByRole<HTMLButtonElement>('button', {
      name: 'Move contact Team up',
    })
    const down = row.getByRole<HTMLButtonElement>('button', {
      name: 'Move contact Team down',
    })
    expect(up).not.toBe(original)
    fireEvent.click(up)
    fireEvent.click(down)
    expect(dispatch).toHaveBeenCalledExactlyOnceWith(
      HILOS_CONTACTS_CONTACT_MOVE_ACTION,
      { id: secondContact.id, direction: 'up' },
    )
    expect(up.getAttribute('aria-busy')).toBe('true')
    expect(down.getAttribute('aria-busy')).toBe('true')

    await act(async () =>
      replies[0]!.reject(
        new ActionError(
          HILOS_CONTACTS_CONTACT_MOVE_ACTION,
          'fail',
          'The contact could not be moved.',
        ),
      ),
    )
    expect(
      row.getAllByRole('alert').map((alert) => alert.textContent?.trim()),
    ).toContain('The contact could not be moved.')
    expect(up.getAttribute('aria-busy')).toBeNull()
    expect(down.getAttribute('aria-busy')).toBeNull()
    expect(document.activeElement).toBe(outside)
  })

  it('keeps block and contact attempts independent through temporary loading', async () => {
    const { answer, scope, dispatch, replies } = harness()
    const contactWithBlockId = { ...secondContact, id: secondBlock.id }
    answer({
      ...snapshot,
      contacts: [firstContact, contactWithBlockId, thirdContact],
    })
    const blockUp = () =>
      byId<HTMLButtonElement>('contacts-admin-block-move-up-2')!
    const contactUp = () =>
      byId<HTMLButtonElement>('contacts-admin-contact-move-up-2')!
    fireEvent.click(blockUp())
    fireEvent.click(contactUp())
    expect(dispatch).toHaveBeenNthCalledWith(
      1,
      HILOS_CONTACTS_BLOCK_MOVE_ACTION,
      { id: secondBlock.id, direction: 'up' },
    )
    expect(dispatch).toHaveBeenNthCalledWith(
      2,
      HILOS_CONTACTS_CONTACT_MOVE_ACTION,
      { id: contactWithBlockId.id, direction: 'up' },
    )

    act(() => scope.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, undefined))
    expect(blockUp()).toBeNull()
    expect(contactUp()).toBeNull()
    act(() => scope.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, ''))
    fireEvent.click(blockUp())
    fireEvent.click(contactUp())
    expect(dispatch).toHaveBeenCalledTimes(2)
    expect(blockUp().getAttribute('aria-busy')).toBe('true')
    expect(contactUp().getAttribute('aria-busy')).toBe('true')

    await act(async () => {
      replies[0]!.reject(
        new ActionError(
          HILOS_CONTACTS_BLOCK_MOVE_ACTION,
          'fail',
          'The block could not be moved.',
        ),
      )
      replies[1]!.reject(
        new ActionError(
          HILOS_CONTACTS_CONTACT_MOVE_ACTION,
          'fail',
          'The contact could not be moved.',
        ),
      )
    })
    expect(
      within(byId('contacts-admin-block-2')!)
        .getByRole('alert')
        .textContent?.trim(),
    ).toBe('The block could not be moved.')
    expect(
      within(byId('contacts-admin-contact-2')!)
        .getAllByRole('alert')
        .map((alert) => alert.textContent?.trim()),
    ).toContain('The contact could not be moved.')
  })

  it('unlocks an acknowledged move when no position update arrives', async () => {
    const { answer, dispatch, replies } = harness()
    answer(snapshot)
    const up = byId<HTMLButtonElement>('contacts-admin-block-move-up-2')!
    up.focus()
    fireEvent.click(up)
    expect(up.getAttribute('aria-busy')).toBe('true')
    await act(async () => replies[0]!.resolve({}))

    expect(up.getAttribute('aria-busy')).toBeNull()
    expect(document.activeElement).toBe(up)
    fireEvent.click(up)
    expect(dispatch).toHaveBeenCalledTimes(2)
  })

  it.each(['acknowledgement', 'refusal'] as const)(
    'leaves focus on the body through %s and a ready snapshot at the same position',
    async (reply) => {
      const { answer, replies } = harness()
      answer(snapshot)
      const up = byId<HTMLButtonElement>('contacts-admin-block-move-up-2')!
      up.focus()
      fireEvent.click(up)
      const text = byId('contacts-admin-intro-empty')!
      fireEvent.pointerDown(text)
      up.blur()
      expect(document.activeElement).toBe(document.body)
      expect(up.isConnected).toBe(true)
      expect(up.disabled).toBe(false)

      await act(async () => {
        if (reply === 'acknowledgement') replies[0]!.resolve({})
        else
          replies[0]!.reject(
            new ActionError(
              HILOS_CONTACTS_BLOCK_MOVE_ACTION,
              'fail',
              'The block could not be moved.',
            ),
          )
      })
      expect(up.getAttribute('aria-busy')).toBeNull()
      expect(document.activeElement).toBe(document.body)
      fireEvent.pointerUp(text)
      answer({ ...snapshot, introLine: 'A new introduction.' })
      expect(document.activeElement).toBe(document.body)
      answer({ ...snapshot, blocks: reorderedBlocks })
      expect(document.activeElement).toBe(document.body)
    },
  )

  it('keeps focus on the body when the user leaves after the acknowledgement but before the edge arrives', async () => {
    const { answer, replies } = harness()
    answer(snapshot)
    const up = byId<HTMLButtonElement>('contacts-admin-block-move-up-2')!
    up.focus()
    fireEvent.click(up)
    await act(async () => replies[0]!.resolve({}))
    expect(document.activeElement).toBe(up)
    leaveFocusOnText(byId('contacts-admin-intro-empty')!, up)

    answer({ ...snapshot, blocks: reorderedBlocks })
    expect(up.disabled).toBe(true)
    expect(document.activeElement).toBe(document.body)
  })

  it('leaves body focus alone on an acknowledgement without a position change', async () => {
    const { answer, replies } = harness()
    answer(snapshot)
    const up = byId<HTMLButtonElement>('contacts-admin-block-move-up-2')!
    up.focus()
    fireEvent.click(up)
    up.blur()
    await act(async () => replies[0]!.resolve({}))
    expect(document.activeElement).toBe(document.body)

    answer({ ...snapshot, blocks: reorderedBlocks })
    expect(document.activeElement).toBe(
      byId('contacts-admin-block-move-down-2'),
    )
  })

  it('focuses the available arrow at a live edge without dispatching from this page', () => {
    const { answer, dispatch } = harness()
    answer(snapshot)
    const up = byId<HTMLButtonElement>('contacts-admin-block-move-up-2')!
    const down = byId<HTMLButtonElement>('contacts-admin-block-move-down-2')!
    up.focus()
    const text = byId('contacts-admin-intro-empty')!
    // An outside pointer gesture that leaves the button focused keeps ownership.
    fireEvent.pointerDown(text)
    fireEvent.pointerUp(text)
    expect(document.activeElement).toBe(up)

    answer({ ...snapshot, blocks: reorderedBlocks })
    expect(up.disabled).toBe(true)
    expect(document.activeElement).toBe(down)
    expect(dispatch).not.toHaveBeenCalled()
  })

  it('keeps the contact arrow when its containing block changes position', () => {
    const { answer, dispatch } = harness()
    answer(snapshot)
    const down = byId<HTMLButtonElement>('contacts-admin-contact-move-down-3')!
    down.focus()

    answer({ ...snapshot, blocks: reorderedBlocks })
    expect(document.activeElement).toBe(down)
    expect(dispatch).not.toHaveBeenCalled()
  })

  it('drops the move attempt when the live list deletes its contact', async () => {
    const { answer, scope, dispatch, replies } = harness()
    answer(snapshot)
    const up = () =>
      byId<HTMLButtonElement>('contacts-admin-contact-move-up-4')!
    fireEvent.click(up())
    act(() =>
      ingest(scope, {
        lists: { [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [secondContact.id] } },
      }),
    )
    expect(up()).toBeNull()
    answer(snapshot)
    expect(up().getAttribute('aria-busy')).toBeNull()
    fireEvent.click(up())
    expect(dispatch).toHaveBeenCalledTimes(2)
    await act(async () =>
      replies[0]!.reject(
        new ActionError(
          HILOS_CONTACTS_CONTACT_MOVE_ACTION,
          'fail',
          'The removed contact could not be moved.',
        ),
      ),
    )
    expect(up().getAttribute('aria-busy')).toBe('true')
    expect(byId('contacts-admin-contact-4')!.textContent).not.toContain(
      'The removed contact could not be moved.',
    )
  })

  it('keeps focus elsewhere and discards a refused step on its own row', async () => {
    const { answer, dispatch, replies } = harness()
    answer(snapshot)
    const contactDown = byId<HTMLButtonElement>(
      'contacts-admin-contact-move-down-4',
    )!
    const contactUp = byId<HTMLButtonElement>(
      'contacts-admin-contact-move-up-4',
    )!
    contactDown.focus()
    fireEvent.click(contactDown)
    fireEvent.click(contactUp)
    expect(dispatch).toHaveBeenCalledExactlyOnceWith(
      HILOS_CONTACTS_CONTACT_MOVE_ACTION,
      { id: 4, direction: 'down' },
    )
    await act(async () =>
      replies[0]!.reject(
        new ActionError(
          HILOS_CONTACTS_CONTACT_MOVE_ACTION,
          'fail',
          'The contact could not be moved.',
        ),
      ),
    )
    expect(
      within(byId('contacts-admin-contact-4')!)
        .getAllByRole('alert')
        .map((alert) => alert.textContent?.trim()),
    ).toContain('The contact could not be moved.')
    expect(contactUp.getAttribute('aria-busy')).toBeNull()
    expect(contactDown.getAttribute('aria-busy')).toBeNull()
    expect(hilosToasts.toasts.get()).toEqual([])

    contactUp.focus()
    fireEvent.click(contactUp)
    const outside = byId<HTMLButtonElement>('contacts-admin-block-add-open')!
    outside.focus()
    await act(async () => replies[1]!.resolve({}))
    answer({ ...snapshot, contacts: reorderedContacts })
    expect(document.activeElement).toBe(outside)
  })

  it('does not claim focus for an unfocused arrow or carry a pending move into another scope', async () => {
    const { answer, dispatch, replies, scopes } = harness()
    answer(snapshot)
    const blockUp = () =>
      byId<HTMLButtonElement>('contacts-admin-block-move-up-2')!
    fireEvent.click(blockUp())
    await act(async () => replies[0]!.resolve({}))
    answer({ ...snapshot, blocks: reorderedBlocks })
    expect(document.activeElement).toBe(document.body)

    answer(snapshot)
    blockUp().focus()
    fireEvent.click(blockUp())
    leaveFocusOnText(byId('contacts-admin-intro-empty')!, blockUp())
    act(() => {
      scopes.openPage(HilosPages.CONTACTS)
      answer(snapshot)
    })
    expect(document.activeElement).toBe(document.body)
    expect(blockUp().getAttribute('aria-busy')).toBeNull()
    fireEvent.click(blockUp())
    expect(dispatch).toHaveBeenCalledTimes(3)
    await act(async () =>
      replies[1]!.reject(
        new ActionError(HILOS_CONTACTS_BLOCK_MOVE_ACTION, 'fail', 'Old reply.'),
      ),
    )
    expect(blockUp().getAttribute('aria-busy')).toBe('true')
    expect(byId('contacts-admin-block-2')!.textContent).not.toContain(
      'Old reply.',
    )
    await act(async () => replies[2]!.resolve({}))
  })

  it('disables the arrows in view mode and describes the lock', () => {
    const { answer, dispatch } = harness({ viewer: true })
    answer(snapshot)
    const arrows = screen.getAllByRole<HTMLButtonElement>('button', {
      name: /^Move (block|contact) /,
    })
    expect(arrows).toHaveLength(10)
    for (const arrow of arrows) {
      expect(arrow.disabled).toBe(true)
      expect(arrow.getAttribute('aria-describedby')).toBeTruthy()
      fireEvent.click(arrow)
    }
    expect(dispatch).not.toHaveBeenCalled()
  })
})
