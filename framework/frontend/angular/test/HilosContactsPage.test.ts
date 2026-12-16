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
} from '@hilos/core/admin/contacts'
import {
  ActionLifecycle,
  bindAdminAccess,
  createAppPageRouter,
  createSignal,
  HilosConnection,
  hilosAdminAccess,
  HilosPages,
  ingest,
  pageIdentity,
  ScopeManager,
  type Scope,
} from '@hilos/core/base'
import { afterEach, describe, expect, it } from 'vitest'

import { readTextWithoutAriaHidden } from '../../test/breadcrumb.js'

const page = HilosPages.CONTACTS
const routes = createAppPageRouter({})
const SECTION_LEAD =
  'The public contacts page: blocks, contacts and their order.'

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

/**
 * A block row with the fields a test does not care about filled in.
 *
 * @param overrides The fields the test sets, the id among them.
 */
function blockRow(overrides: Partial<BlockRow> & { id: number }): BlockRow {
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

/** What one page answer carries. */
interface Answer {
  introLine?: string
  blocks?: readonly BlockRow[]
  contacts?: readonly ContactRow[]
}

/**
 * Answer the section subscription with its head, intro line and both lists.
 *
 * @param scope The section's page scope.
 * @param answer The intro line and rows the server sends.
 */
function answerSection(
  scope: Scope,
  { introLine = '', blocks = [], contacts = [] }: Answer = {},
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
  })
}

/**
 * Mount the section over a fresh page scope, as an admin or a view-mode viewer.
 *
 * @param viewer Whether the session is in admin view mode.
 */
function harness(viewer = false) {
  const scopes = new ScopeManager()
  const scope = scopes.openPage(page)
  scopes.session.data.set('adminViewMode', viewer)
  if (!viewer) {
    const user = { type: 'users', id: '1' }
    scopes.session.entities.upsert(user, { admin: true })
    scopes.session.data.set('currentUser', user)
  }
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
  fixture.componentRef.setInput('context', {
    scopes,
    actions: new ActionLifecycle(new HilosConnection({ url: 'ws://test/ws' })),
  })
  fixture.detectChanges()
  const root = fixture.nativeElement as HTMLElement

  return {
    fixture,
    scope,
    root,
    answer(answer?: Answer): void {
      answerSection(scope, answer)
      fixture.detectChanges()
    },
  }
}

/**
 * Find one node of the mounted section by its stable test id.
 *
 * @param root The section's root element.
 * @param id The `data-id` the section renders on the node.
 */
function byId(root: ParentNode, id: string): HTMLElement | null {
  return root.querySelector<HTMLElement>(`[data-id="${id}"]`)
}

/**
 * The block cards in document order.
 *
 * @param root The section's root element.
 */
function blockCards(root: HTMLElement): HTMLElement[] {
  return [
    ...root.querySelectorAll<HTMLElement>(
      'section[data-id^="contacts-admin-block-"]',
    ),
  ]
}

/**
 * The texts a reader hears from a contact row's spans, the badge excluded.
 *
 * @param row The contact row.
 */
function secondaryTexts(row: HTMLElement): string[] {
  return [...row.querySelectorAll('span')]
    .filter(
      (span) =>
        span.closest('[data-id="contacts-admin-contact-hidden"]') === null,
    )
    .map((span) => span.textContent?.trim() ?? '')
}

const GENERAL = blockRow({
  id: 1,
  title: 'General',
  description: 'Direct lines for the team.',
  position: 1,
})
const PROJECT = blockRow({ id: 2, title: 'Project', position: 1 })
const EMPTY = blockRow({
  id: 3,
  title: 'Empty block',
  description: '',
  position: 2,
})
const SUPPORT = contactRow({
  id: 10,
  blockId: 1,
  label: 'Support',
  value: 'support@example.com',
  href: 'mailto:support@example.com',
  position: 1,
})
const PRIVATE_LINE = contactRow({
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
})
const WEBSITE = contactRow({
  id: 11,
  blockId: 1,
  type: 'website',
  typeLabel: 'Website',
  label: '',
  value: 'https://example.com',
  icon: 'bi-globe',
  href: 'https://example.com',
  position: 2,
})
const REPOSITORY = contactRow({
  id: 20,
  blockId: 2,
  type: 'github',
  typeLabel: 'GitHub',
  value: 'hilos-dev/hilos',
  icon: 'bi-github',
  href: 'https://github.com/hilos-dev/hilos',
  position: 1,
})

/**
 * Check the full read surface of the sample section.
 *
 * @param root The section's root element.
 */
function expectSampleSection(root: HTMLElement): void {
  const intro = byId(root, 'contacts-admin-intro')
  expect(intro?.querySelector('h2')?.textContent?.trim()).toBe('Intro line')
  expect(byId(root, 'contacts-admin-intro-line')?.textContent?.trim()).toBe(
    'Questions or ideas — reach out directly.',
  )
  expect(byId(root, 'contacts-admin-intro-empty')).toBeNull()
  expect(byId(root, 'contacts-admin-empty')).toBeNull()
  const content = byId(root, 'contacts-admin-content')
  expect(content?.getAttribute('tabindex')).toBe('-1')
  expect(
    [...(content?.querySelectorAll('h2') ?? [])].map((heading) =>
      heading.textContent?.trim(),
    ),
  ).toEqual(['Intro line', 'Blocks'])

  // Blocks by (position, id): General (1, 1), Project (1, 2), Empty block (2).
  const blocks = blockCards(root)
  expect(blocks.map((block) => block.getAttribute('data-id'))).toEqual([
    'contacts-admin-block-1',
    'contacts-admin-block-2',
    'contacts-admin-block-3',
  ])
  expect(
    blocks.map((block) => block.querySelector('h3')?.textContent?.trim()),
  ).toEqual(['General', 'Project', 'Empty block'])
  expect(blocks[0]!.querySelector('p')?.textContent?.trim()).toBe(
    'Direct lines for the team.',
  )
  expect(blocks[1]!.querySelector('p')).toBeNull()
  expect(blocks[2]!.querySelector('ul')).toBeNull()
  expect(
    byId(blocks[2]!, 'contacts-admin-block-empty')?.textContent?.trim(),
  ).toBe('No contacts in this block yet.')

  // Contacts by (position, id): Support (1, 10), Private line (1, 12), Website (2).
  const rows = [
    ...blocks[0]!.querySelectorAll<HTMLElement>(
      'ul > li[data-id^="contacts-admin-contact-"]',
    ),
  ]
  expect(rows.map((row) => row.getAttribute('data-id'))).toEqual([
    'contacts-admin-contact-10',
    'contacts-admin-contact-12',
    'contacts-admin-contact-11',
  ])
  for (const row of rows) {
    expect(row.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')
    expect(row.querySelector('a')?.getAttribute('target')).toBeNull()
  }
  const [support, privateLine, website] = rows
  expect(support!.querySelector('a')?.textContent?.trim()).toBe('Support')
  expect(support!.querySelector('a')?.getAttribute('href')).toBe(
    'mailto:support@example.com',
  )
  expect(secondaryTexts(support!)).toEqual(['support@example.com', 'Email'])
  expect(byId(support!, 'contacts-admin-contact-hidden')).toBeNull()

  expect(privateLine!.querySelector('a')?.textContent?.trim()).toBe(
    'Private line',
  )
  expect(secondaryTexts(privateLine!)).toEqual(['+1 555 123 4567', 'Phone'])
  const badge = byId(privateLine!, 'contacts-admin-contact-hidden')
  expect(badge?.textContent?.trim()).toBe('Hidden')
  expect(badge?.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')

  expect(website!.querySelector('a')?.textContent?.trim()).toBe(
    'https://example.com',
  )
  expect(secondaryTexts(website!)).toEqual(['Website'])

  const repository = byId(blocks[1]!, 'contacts-admin-contact-20')
  expect(repository?.querySelector('a')?.textContent?.trim()).toBe(
    'hilos-dev/hilos',
  )
  expect(secondaryTexts(repository!)).toEqual(['GitHub'])
}

const SAMPLE: Answer = {
  introLine: 'Questions or ideas — reach out directly.',
  blocks: [EMPTY, PROJECT, GENERAL],
  contacts: [PRIVATE_LINE, SUPPORT, WEBSITE, REPOSITORY],
}

describe('HilosContactsPage (admin)', () => {
  it('shows a skeleton until the first server answer arrives', () => {
    const { root, answer } = harness()
    expect(byId(root, 'hilos-skeleton')).not.toBeNull()
    expect(byId(root, 'contacts-admin-content')).toBeNull()

    answer()
    expect(byId(root, 'hilos-skeleton')).toBeNull()
    expect(byId(root, 'contacts-admin-content')).not.toBeNull()
  })

  it('renders the section head with one h1, breadcrumb, and no tab row', () => {
    const { root, answer } = harness()
    answer()

    expect(
      [...root.querySelectorAll('h1')].map((heading) =>
        heading.textContent?.trim(),
      ),
    ).toEqual(['Contacts'])
    expect(byId(root, 'hilos-page-head-block')?.textContent).toContain(
      SECTION_LEAD,
    )
    const breadcrumb = root.querySelector('nav[aria-label="Breadcrumb"]')
    expect(
      [...(breadcrumb?.querySelectorAll('li') ?? [])].map((crumb) =>
        readTextWithoutAriaHidden(crumb),
      ),
    ).toEqual(['Hilos', 'Contacts'])
    expect(breadcrumb?.querySelector('a')?.textContent?.trim()).toBe('Hilos')
    expect(
      readTextWithoutAriaHidden(
        breadcrumb!.querySelector('[aria-current="page"]')!,
      ),
    ).toBe('Contacts')
    expect(byId(root, 'hilos-page-tabs')).toBeNull()
  })

  it('renders an empty section: no intro line and no blocks', () => {
    const { root, answer } = harness()
    answer()

    expect(byId(root, 'contacts-admin-intro-empty')?.textContent?.trim()).toBe(
      'No intro line set.',
    )
    expect(byId(root, 'contacts-admin-intro-line')).toBeNull()
    expect(byId(root, 'contacts-admin-empty')?.textContent?.trim()).toBe(
      'No contact blocks yet.',
    )
    expect(blockCards(root)).toHaveLength(0)
    expect(
      [
        ...(byId(root, 'contacts-admin-content')?.querySelectorAll('h2') ?? []),
      ].map((heading) => heading.textContent?.trim()),
    ).toEqual(['Intro line', 'Blocks'])
  })

  it('renders the intro line, ordered blocks, empty blocks, and visible and hidden contacts', () => {
    const { root, answer } = harness()
    answer(SAMPLE)

    expectSampleSection(root)
  })

  it('follows live changes of the intro line and of both lists', () => {
    const { root, scope, answer, fixture } = harness()
    answer(SAMPLE)

    ingest(scope, {
      data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: '' },
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          items: [
            {
              itemKey: 4,
              slots: {
                [CONTACT_BLOCKS_SLOT]: blockRow({
                  id: 4,
                  title: 'Press',
                  position: 0,
                }),
              },
            },
          ],
          deleted: [3],
        },
        [HILOS_ADMIN_CONTACTS_LIST]: {
          items: [
            {
              itemKey: 12,
              slots: {
                [CONTACTS_SLOT]: { ...PRIVATE_LINE, blockId: 2, visible: true },
              },
            },
          ],
          deleted: [11],
        },
      },
    })
    fixture.detectChanges()

    expect(byId(root, 'contacts-admin-intro-line')).toBeNull()
    expect(byId(root, 'contacts-admin-intro-empty')?.textContent?.trim()).toBe(
      'No intro line set.',
    )
    const blocks = blockCards(root)
    expect(
      blocks.map((block) => block.querySelector('h3')?.textContent?.trim()),
    ).toEqual(['Press', 'General', 'Project'])
    expect(
      byId(blocks[0]!, 'contacts-admin-block-empty')?.textContent?.trim(),
    ).toBe('No contacts in this block yet.')
    expect(
      [...blocks[1]!.querySelectorAll('li')].map((row) =>
        row.getAttribute('data-id'),
      ),
    ).toEqual(['contacts-admin-contact-10'])
    const moved = byId(blocks[2]!, 'contacts-admin-contact-12')
    expect(moved?.querySelector('a')?.textContent?.trim()).toBe('Private line')
    expect(byId(moved!, 'contacts-admin-contact-hidden')).toBeNull()
  })

  it('reads the new context when the input changes and ignores the old one', () => {
    const { root, fixture, scope } = harness()
    answerSection(scope, { introLine: 'First project.' })
    fixture.detectChanges()

    const replacement = new ScopeManager()
    const replacementScope = replacement.openPage(page)
    fixture.componentRef.setInput('context', {
      scopes: replacement,
      actions: new ActionLifecycle(
        new HilosConnection({ url: 'ws://test/ws' }),
      ),
    })
    fixture.detectChanges()
    expect(byId(root, 'hilos-skeleton')).not.toBeNull()

    answerSection(replacementScope, { introLine: 'Second project.' })
    answerSection(scope, { introLine: 'Stale project.' })
    fixture.detectChanges()
    expect(byId(root, 'contacts-admin-intro-line')?.textContent?.trim()).toBe(
      'Second project.',
    )
  })

  it('shows a view-mode viewer the same section, hidden contacts included', () => {
    const { root, answer } = harness(true)
    expect(hilosAdminAccess.get()).toBe('view')
    answer(SAMPLE)

    expectSampleSection(root)
  })
})
