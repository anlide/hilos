import { TestBed, type ComponentFixture } from '@angular/core/testing'
import { HilosContactsPage } from '@hilos/angular/base'
import {
  HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY,
  HILOS_PUBLIC_CONTACTS_LIST,
  HilosPages,
  ingest,
  ScopeManager,
  type HilosStaticPageNavigation,
  type Scope,
} from '@hilos/core/base'
import { describe, expect, it } from 'vitest'

/** One public contact row as the server lists it, with its block. */
interface ContactFixture {
  id: number
  blockId: number
  type: string
  label: string | null
  value: string
  position: number
  icon: string
  href: string
  block: { title: string; description: string | null; position: number }
}

/**
 * Mount the page over a scope manager.
 *
 * @param scopes The scope manager the page reads.
 * @returns The mounted page.
 */
function mountPage(scopes: ScopeManager): ComponentFixture<HilosContactsPage> {
  const fixture = TestBed.createComponent(HilosContactsPage)
  fixture.componentRef.setInput('scopes', scopes)
  fixture.detectChanges()

  return fixture
}

/**
 * The mounted page's root element.
 *
 * @param fixture The mounted page.
 */
function rootOf(fixture: ComponentFixture<HilosContactsPage>): HTMLElement {
  return fixture.nativeElement as HTMLElement
}

/**
 * Find a node of the mounted page by its stable test id.
 *
 * @param fixture The mounted page to search.
 * @param id The `data-id` the page renders on the node.
 * @returns The matching node, or null when this state does not render it.
 */
function byId(
  fixture: ComponentFixture<HilosContactsPage>,
  id: string,
): HTMLElement | null {
  return rootOf(fixture).querySelector(`[data-id="${id}"]`)
}

/**
 * Every node of the mounted page carrying one stable test id.
 *
 * @param fixture The mounted page to search.
 * @param id The `data-id` the page renders on the nodes.
 */
function allById(
  fixture: ComponentFixture<HilosContactsPage>,
  id: string,
): HTMLElement[] {
  return [...rootOf(fixture).querySelectorAll<HTMLElement>(`[data-id="${id}"]`)]
}

/**
 * Answer the page subscription with an intro line and optional contact rows.
 *
 * @param page The public contacts page scope.
 * @param introLine The intro line the server sends.
 * @param contacts The visible contacts the server lists.
 */
function answer(
  page: Scope,
  introLine: string,
  contacts: readonly ContactFixture[] = [],
): void {
  ingest(page, {
    data: { [HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY]: introLine },
    lists: {
      [HILOS_PUBLIC_CONTACTS_LIST]: {
        items: contacts.map(({ block, ...contact }) => ({
          itemKey: contact.id,
          slots: {
            contacts: contact,
            contactBlocks: { id: contact.blockId, ...block },
          },
        })),
      },
    },
  })
}

const GENERAL = {
  title: 'General',
  description: 'Direct lines for the team.',
  position: 1,
}
const PROJECT = { title: 'Project', description: null, position: 2 }

const SUPPORT: ContactFixture = {
  id: 1,
  blockId: 1,
  type: 'email',
  label: 'Support',
  value: 'support@example.com',
  position: 1,
  icon: 'bi-envelope',
  href: 'mailto:support@example.com',
  block: GENERAL,
}
const PHONE: ContactFixture = {
  id: 3,
  blockId: 1,
  type: 'phone',
  label: '',
  value: '+1 555 0100',
  position: 2,
  icon: 'bi-telephone',
  href: 'tel:+15550100',
  block: GENERAL,
}
const REPOSITORY: ContactFixture = {
  id: 2,
  blockId: 2,
  type: 'github',
  label: null,
  value: 'hilos-dev/hilos',
  position: 1,
  icon: 'bi-github',
  href: 'https://github.com/hilos-dev/hilos',
  block: PROJECT,
}

describe('HilosContactsPage (public)', () => {
  it('renders its head with one h1, no subtitle, and optional navigation', () => {
    const fixture = mountPage(new ScopeManager())

    expect(rootOf(fixture).querySelectorAll('h1')).toHaveLength(1)
    expect(byId(fixture, 'hilos-page-head-title')?.textContent?.trim()).toBe(
      'Contacts',
    )
    const head = byId(fixture, 'hilos-page-head-block')
    expect(
      head
        ?.querySelector('i.bi-person-lines-fill')
        ?.parentElement?.getAttribute('aria-hidden'),
    ).toBe('true')
    expect(head?.querySelector('p')).toBeNull()
    expect(byId(fixture, 'hilos-page-tabs')).toBeNull()

    const navigation: HilosStaticPageNavigation = {
      page: 'fixture_contacts',
      tabs: [
        { page: 'fixture_contacts', label: 'Contacts' },
        { page: 'fixture_about', label: 'About' },
      ],
      resolvePath: (target) => `/${target}`,
      label: 'Public pages',
    }
    fixture.componentRef.setInput('navigation', navigation)
    fixture.detectChanges()
    const tabs = byId(fixture, 'hilos-page-tabs')
    expect(tabs?.getAttribute('aria-label')).toBe('Public pages')
    expect(
      tabs?.querySelector('[aria-current="page"]')?.getAttribute('data-id'),
    ).toBe('hilos-page-tab-fixture_contacts')
  })

  it('shows the loading notice until the first page answer arrives', () => {
    const scopes = new ScopeManager()
    scopes.openPage(HilosPages.PUBLIC_CONTACTS)
    const fixture = mountPage(scopes)

    expect(byId(fixture, 'contacts-loading')?.textContent?.trim()).toBe(
      'Loading contacts…',
    )
    expect(byId(fixture, 'contacts-intro-line')).toBeNull()
    expect(byId(fixture, 'contacts-empty')).toBeNull()
    expect(byId(fixture, 'contacts-block')).toBeNull()
  })

  it('renders the empty state without and with an intro line above it', () => {
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.PUBLIC_CONTACTS)
    const fixture = mountPage(scopes)

    answer(page, '')
    fixture.detectChanges()
    expect(byId(fixture, 'contacts-loading')).toBeNull()
    expect(byId(fixture, 'contacts-intro-line')).toBeNull()
    expect(byId(fixture, 'contacts-empty')?.textContent?.trim()).toBe(
      'No contacts yet.',
    )

    answer(page, 'Reach out any time.')
    fixture.detectChanges()
    const intro = byId(fixture, 'contacts-intro-line')
    const empty = byId(fixture, 'contacts-empty')
    expect(intro?.textContent?.trim()).toBe('Reach out any time.')
    expect(empty?.textContent?.trim()).toBe('No contacts yet.')
    expect(
      intro!.compareDocumentPosition(empty!) & Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy()
  })

  it('renders ordered blocks with optional descriptions and links named by their text alone', () => {
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.PUBLIC_CONTACTS)
    const fixture = mountPage(scopes)

    answer(page, 'Questions or ideas — reach out directly.', [
      REPOSITORY,
      SUPPORT,
      PHONE,
    ])
    fixture.detectChanges()

    const intro = byId(fixture, 'contacts-intro-line')
    expect(intro?.textContent?.trim()).toBe(
      'Questions or ideas — reach out directly.',
    )
    expect(byId(fixture, 'contacts-empty')).toBeNull()
    const blocks = allById(fixture, 'contacts-block')
    expect(blocks.map((block) => block.tagName)).toEqual(['SECTION', 'SECTION'])
    expect(
      intro!.compareDocumentPosition(blocks[0]!) &
        Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy()
    expect(
      blocks.map((block) => block.querySelector('h2')?.textContent?.trim()),
    ).toEqual(['General', 'Project'])
    expect(blocks[0]!.querySelector('p')?.textContent?.trim()).toBe(
      'Direct lines for the team.',
    )
    expect(blocks[1]!.querySelector('p')).toBeNull()

    const links = blocks.map((block) => [
      ...block.querySelectorAll<HTMLAnchorElement>('[data-id="contacts-link"]'),
    ])
    expect(
      links.map((list) =>
        list.map((link) => [
          link.textContent?.trim(),
          link.getAttribute('href'),
        ]),
      ),
    ).toEqual([
      [
        ['Support', 'mailto:support@example.com'],
        ['+1 555 0100', 'tel:+15550100'],
      ],
      [['hilos-dev/hilos', 'https://github.com/hilos-dev/hilos']],
    ])
    for (const link of links.flat()) {
      expect(link.closest('li')?.parentElement?.tagName).toBe('UL')
      expect(link.getAttribute('target')).toBeNull()
      expect(link.getAttribute('aria-label')).toBeNull()
      const icon = link.querySelector('i')
      expect(icon?.getAttribute('aria-hidden')).toBe('true')
      expect(icon?.textContent).toBe('')
    }
    expect(links[0]![0]!.querySelector('i')?.classList).toContain('bi-envelope')
    expect(links[1]![0]!.querySelector('i')?.classList).toContain('bi-github')
  })

  it('follows live list changes and drops a block whose last contact leaves', () => {
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.PUBLIC_CONTACTS)
    const fixture = mountPage(scopes)
    answer(page, '', [REPOSITORY, SUPPORT, PHONE])
    fixture.detectChanges()

    ingest(page, {
      lists: { [HILOS_PUBLIC_CONTACTS_LIST]: { deleted: [1, 3] } },
    })
    fixture.detectChanges()
    expect(
      allById(fixture, 'contacts-block').map((block) =>
        block.querySelector('h2')?.textContent?.trim(),
      ),
    ).toEqual(['Project'])

    ingest(page, {
      data: { [HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY]: 'Write to us.' },
      lists: { [HILOS_PUBLIC_CONTACTS_LIST]: { deleted: [2] } },
    })
    fixture.detectChanges()
    expect(allById(fixture, 'contacts-block')).toHaveLength(0)
    expect(byId(fixture, 'contacts-intro-line')?.textContent?.trim()).toBe(
      'Write to us.',
    )
    expect(byId(fixture, 'contacts-empty')?.textContent?.trim()).toBe(
      'No contacts yet.',
    )
  })

  it('reads the new scope manager when the input changes and ignores the old one', () => {
    const first = new ScopeManager()
    const firstPage = first.openPage(HilosPages.PUBLIC_CONTACTS)
    answer(firstPage, 'First project.', [SUPPORT])
    const fixture = mountPage(first)
    expect(byId(fixture, 'contacts-intro-line')?.textContent?.trim()).toBe(
      'First project.',
    )

    const second = new ScopeManager()
    const secondPage = second.openPage(HilosPages.PUBLIC_CONTACTS)
    fixture.componentRef.setInput('scopes', second)
    fixture.detectChanges()
    expect(byId(fixture, 'contacts-loading')).not.toBeNull()
    expect(byId(fixture, 'contacts-block')).toBeNull()

    answer(secondPage, 'Second project.', [REPOSITORY])
    answer(firstPage, 'Stale project.', [SUPPORT, PHONE])
    fixture.detectChanges()
    expect(byId(fixture, 'contacts-intro-line')?.textContent?.trim()).toBe(
      'Second project.',
    )
    expect(
      allById(fixture, 'contacts-link').map((link) => link.textContent?.trim()),
    ).toEqual(['hilos-dev/hilos'])
  })
})
