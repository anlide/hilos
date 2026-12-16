// The public /contacts page in React: the real page, the real core selector and
// the real static frame; only the page answer is fed by hand. Scenarios mirror
// framework/frontend/vue/src/public/HilosContactsPage.test.ts; the StrictMode
// case is React's own — the selector is made once per mount and its replay
// leaves nothing behind.
import { act, cleanup, render, within } from '@testing-library/react'
import { StrictMode } from 'react'
import { afterEach, describe, expect, it } from 'vitest'
import {
  HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY,
  HILOS_PUBLIC_CONTACTS_LIST,
  HilosPages,
  ingest,
  ScopeManager,
  type HilosStaticPageNavigation,
} from '@hilos/core/base'

import { HilosContactsPage } from '../src/public/HilosContactsPage.js'

afterEach(cleanup)

function byId(id: string): HTMLElement | null {
  return document.querySelector(`[data-id="${id}"]`)
}

function allById(id: string): HTMLElement[] {
  return [...document.querySelectorAll<HTMLElement>(`[data-id="${id}"]`)]
}

function publicNavigation(
  page = 'fixture_contacts',
): HilosStaticPageNavigation {
  return {
    page,
    tabs: [
      { page: 'fixture_contacts', label: 'Contacts' },
      { page: 'fixture_about', label: 'About' },
    ],
    resolvePath: (target) => `/${target}`,
    label: 'Public pages',
  }
}

/** Three visible contacts in two blocks, listed out of their order. */
const CONTACTS_ANSWER = {
  data: {
    [HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY]:
      'Questions or ideas — reach out directly.',
  },
  lists: {
    [HILOS_PUBLIC_CONTACTS_LIST]: {
      items: [
        {
          itemKey: 2,
          slots: {
            contacts: {
              id: 2,
              blockId: 2,
              type: 'github',
              label: null,
              value: 'hilos-dev/hilos',
              position: 1,
              icon: 'bi-github',
              href: 'https://github.com/hilos-dev/hilos',
            },
            contactBlocks: {
              id: 2,
              title: 'Project',
              description: null,
              position: 2,
            },
          },
        },
        {
          itemKey: 1,
          slots: {
            contacts: {
              id: 1,
              blockId: 1,
              type: 'email',
              label: 'Support',
              value: 'support@example.com',
              position: 1,
              icon: 'bi-envelope',
              href: 'mailto:support@example.com',
            },
            contactBlocks: {
              id: 1,
              title: 'General',
              description: 'Direct lines for the team.',
              position: 1,
            },
          },
        },
        {
          itemKey: 3,
          slots: {
            contacts: {
              id: 3,
              blockId: 1,
              type: 'phone',
              label: '',
              value: '+1 555 0100',
              position: 2,
              icon: 'bi-telephone',
              href: 'tel:+15550100',
            },
            contactBlocks: {
              id: 1,
              title: 'General',
              description: 'Direct lines for the team.',
              position: 1,
            },
          },
        },
      ],
    },
  },
}

describe('HilosContactsPage (public)', () => {
  it('renders its public head with one h1, no subtitle, and reactive navigation', () => {
    const scopes = new ScopeManager()
    const { rerender } = render(<HilosContactsPage scopes={scopes} />)

    expect(document.querySelectorAll('h1')).toHaveLength(1)
    expect(byId('hilos-page-head-title')?.textContent).toBe('Contacts')
    const icon = byId('hilos-page-head-block')?.querySelector(
      'i.bi-person-lines-fill',
    )
    expect(icon?.parentElement?.getAttribute('aria-hidden')).toBe('true')
    expect(byId('hilos-page-head-block')?.querySelector('p')).toBeNull()
    expect(byId('hilos-page-tabs')).toBeNull()

    rerender(
      <HilosContactsPage scopes={scopes} navigation={publicNavigation()} />,
    )
    const tabs = byId('hilos-page-tabs')
    expect(tabs?.getAttribute('aria-label')).toBe('Public pages')
    expect(
      tabs?.querySelector('[aria-current="page"]')?.getAttribute('data-id'),
    ).toBe('hilos-page-tab-fixture_contacts')
  })

  it('shows the loading notice until the first page answer arrives', () => {
    const scopes = new ScopeManager()
    scopes.openPage(HilosPages.PUBLIC_CONTACTS)
    render(<HilosContactsPage scopes={scopes} />)

    expect(byId('contacts-loading')?.textContent).toBe('Loading contacts…')
    expect(byId('contacts-intro-line')).toBeNull()
    expect(byId('contacts-empty')).toBeNull()
    expect(byId('contacts-block')).toBeNull()
  })

  it('renders the empty state without and with an intro line above it', () => {
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.PUBLIC_CONTACTS)
    render(<HilosContactsPage scopes={scopes} />)

    act(() =>
      ingest(page, {
        data: { [HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY]: '' },
        lists: { [HILOS_PUBLIC_CONTACTS_LIST]: {} },
      }),
    )

    expect(byId('contacts-loading')).toBeNull()
    expect(byId('contacts-intro-line')).toBeNull()
    expect(byId('contacts-empty')?.textContent).toBe('No contacts yet.')

    act(() =>
      ingest(page, {
        data: {
          [HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY]: 'Reach out any time.',
        },
      }),
    )

    const intro = byId('contacts-intro-line')!
    const empty = byId('contacts-empty')!
    expect(intro.textContent).toBe('Reach out any time.')
    expect(empty.textContent).toBe('No contacts yet.')
    expect(
      intro.compareDocumentPosition(empty) & Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy()
  })

  it('renders ordered blocks, optional descriptions, accessible links, and live updates', () => {
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.PUBLIC_CONTACTS)
    render(<HilosContactsPage scopes={scopes} />)

    act(() => ingest(page, CONTACTS_ANSWER))

    expect(byId('contacts-intro-line')?.textContent).toBe(
      'Questions or ideas — reach out directly.',
    )
    expect(byId('contacts-empty')).toBeNull()

    const blocks = allById('contacts-block')
    expect(blocks).toHaveLength(2)

    expect(blocks[0].tagName).toBe('SECTION')
    const general = within(blocks[0])
    expect(general.getByRole('heading', { level: 2 }).textContent).toBe(
      'General',
    )
    expect(blocks[0].querySelector('p')?.textContent).toBe(
      'Direct lines for the team.',
    )
    const generalLinks = general.getAllByRole('link')
    expect(generalLinks.map((link) => link.getAttribute('data-id'))).toEqual([
      'contacts-link',
      'contacts-link',
    ])
    // The label names the link; the type icon adds nothing to its name.
    expect(general.getByRole('link', { name: 'Support' })).toBe(generalLinks[0])
    expect(generalLinks[0].getAttribute('href')).toBe(
      'mailto:support@example.com',
    )
    expect(generalLinks[0].hasAttribute('target')).toBe(false)
    expect(
      generalLinks[0].querySelector('i')?.getAttribute('aria-hidden'),
    ).toBe('true')

    // An empty label falls back to the value.
    expect(general.getByRole('link', { name: '+1 555 0100' })).toBe(
      generalLinks[1],
    )
    expect(generalLinks[1].getAttribute('href')).toBe('tel:+15550100')
    expect(generalLinks[1].hasAttribute('target')).toBe(false)
    expect(
      generalLinks[1].querySelector('i')?.getAttribute('aria-hidden'),
    ).toBe('true')

    const project = within(blocks[1])
    expect(project.getByRole('heading', { level: 2 }).textContent).toBe(
      'Project',
    )
    expect(blocks[1].querySelector('p')).toBeNull()
    // A null label falls back to the value.
    const projectLinks = project.getAllByRole('link')
    expect(projectLinks).toHaveLength(1)
    expect(project.getByRole('link', { name: 'hilos-dev/hilos' })).toBe(
      projectLinks[0],
    )
    expect(projectLinks[0].getAttribute('href')).toBe(
      'https://github.com/hilos-dev/hilos',
    )
    expect(projectLinks[0].hasAttribute('target')).toBe(false)
    expect(
      projectLinks[0].querySelector('i')?.getAttribute('aria-hidden'),
    ).toBe('true')

    // Removing all contacts of block 1 drops block 1 immediately (even though it has a description).
    act(() =>
      ingest(page, {
        lists: { [HILOS_PUBLIC_CONTACTS_LIST]: { deleted: [1, 3] } },
      }),
    )

    expect(
      allById('contacts-block').map(
        (block) => block.querySelector('h2')?.textContent,
      ),
    ).toEqual(['Project'])

    // Removing the last remaining contact switches to the empty state.
    act(() =>
      ingest(page, {
        lists: { [HILOS_PUBLIC_CONTACTS_LIST]: { deleted: [2] } },
      }),
    )

    expect(allById('contacts-block')).toHaveLength(0)
    expect(byId('contacts-empty')?.textContent).toBe('No contacts yet.')
  })

  it('draws one page under StrictMode and keeps following live updates', () => {
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.PUBLIC_CONTACTS)
    render(
      <StrictMode>
        <HilosContactsPage scopes={scopes} />
      </StrictMode>,
    )

    expect(allById('contacts-loading')).toHaveLength(1)

    act(() => ingest(page, CONTACTS_ANSWER))

    expect(document.querySelectorAll('h1')).toHaveLength(1)
    expect(allById('contacts-intro-line')).toHaveLength(1)
    expect(
      allById('contacts-block').map(
        (block) => block.querySelector('h2')?.textContent,
      ),
    ).toEqual(['General', 'Project'])

    act(() =>
      ingest(page, {
        data: { [HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY]: '' },
        lists: { [HILOS_PUBLIC_CONTACTS_LIST]: { deleted: [2] } },
      }),
    )

    expect(byId('contacts-intro-line')).toBeNull()
    expect(
      allById('contacts-block').map(
        (block) => block.querySelector('h2')?.textContent,
      ),
    ).toEqual(['General'])
  })
})
