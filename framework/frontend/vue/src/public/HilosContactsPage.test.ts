import { mount } from '@vue/test-utils'
import {
  HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY,
  HILOS_PUBLIC_CONTACTS_LIST,
  HilosPages,
  ingest,
  ScopeManager,
  type HilosStaticPageNavigation,
} from '@hilos/core/base'
import { nextTick } from 'vue'
import { describe, expect, it } from 'vitest'

import HilosContactsPage from './HilosContactsPage.vue'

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

describe('HilosContactsPage', () => {
  it('renders its public head with one h1, no subtitle, and reactive navigation', async () => {
    const scopes = new ScopeManager()
    const wrapper = mount(HilosContactsPage, { props: { scopes } })

    expect(wrapper.findAll('h1')).toHaveLength(1)
    expect(wrapper.get('[data-id="hilos-page-head-title"]').text()).toBe(
      'Contacts',
    )
    const icon = wrapper.get(
      '[data-id="hilos-page-head-block"] i.bi-person-lines-fill',
    )
    expect(icon.element.parentElement?.getAttribute('aria-hidden')).toBe('true')
    expect(wrapper.find('[data-id="hilos-page-head-block"] p').exists()).toBe(
      false,
    )
    expect(wrapper.find('[data-id="hilos-page-tabs"]').exists()).toBe(false)

    await wrapper.setProps({ navigation: publicNavigation() })
    const tabs = wrapper.get('[data-id="hilos-page-tabs"]')
    expect(tabs.attributes('aria-label')).toBe('Public pages')
    expect(tabs.get('[aria-current="page"]').attributes('data-id')).toBe(
      'hilos-page-tab-fixture_contacts',
    )
  })

  it('shows the loading notice until the first page answer arrives', () => {
    const scopes = new ScopeManager()
    scopes.openPage(HilosPages.PUBLIC_CONTACTS)
    const wrapper = mount(HilosContactsPage, { props: { scopes } })

    expect(wrapper.get('[data-id="contacts-loading"]').text()).toBe(
      'Loading contacts…',
    )
    expect(wrapper.find('[data-id="contacts-intro-line"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="contacts-empty"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="contacts-block"]').exists()).toBe(false)
  })

  it('renders the empty state without and with an intro line above it', async () => {
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.PUBLIC_CONTACTS)
    const wrapper = mount(HilosContactsPage, { props: { scopes } })

    ingest(page, {
      data: { [HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY]: '' },
      lists: { [HILOS_PUBLIC_CONTACTS_LIST]: {} },
    })
    await nextTick()

    expect(wrapper.find('[data-id="contacts-loading"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="contacts-intro-line"]').exists()).toBe(false)
    expect(wrapper.get('[data-id="contacts-empty"]').text()).toBe(
      'No contacts yet.',
    )

    ingest(page, {
      data: {
        [HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY]: 'Reach out any time.',
      },
    })
    await nextTick()

    const intro = wrapper.get('[data-id="contacts-intro-line"]')
    const empty = wrapper.get('[data-id="contacts-empty"]')
    expect(intro.text()).toBe('Reach out any time.')
    expect(empty.text()).toBe('No contacts yet.')
    expect(
      intro.element.compareDocumentPosition(empty.element) &
        Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy()
  })

  it('renders ordered blocks, optional descriptions, accessible links, and live updates', async () => {
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.PUBLIC_CONTACTS)
    const wrapper = mount(HilosContactsPage, { props: { scopes } })

    ingest(page, {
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
    })
    await nextTick()

    expect(wrapper.get('[data-id="contacts-intro-line"]').text()).toBe(
      'Questions or ideas — reach out directly.',
    )
    expect(wrapper.find('[data-id="contacts-empty"]').exists()).toBe(false)

    const blocks = wrapper.findAll('[data-id="contacts-block"]')
    expect(blocks).toHaveLength(2)

    expect(blocks[0].element.tagName).toBe('SECTION')
    expect(blocks[0].get('h2').text()).toBe('General')
    expect(blocks[0].get('p').text()).toBe('Direct lines for the team.')
    const generalLinks = blocks[0].findAll('[data-id="contacts-link"]')
    expect(generalLinks).toHaveLength(2)
    expect(generalLinks[0].attributes('href')).toBe(
      'mailto:support@example.com',
    )
    expect(generalLinks[0].attributes('target')).toBeUndefined()
    expect(generalLinks[0].text()).toBe('Support')
    expect(generalLinks[0].get('i').attributes('aria-hidden')).toBe('true')
    expect(generalLinks[0].get('i').classes()).toContain('bi-envelope')

    expect(generalLinks[1].attributes('href')).toBe('tel:+15550100')
    expect(generalLinks[1].attributes('target')).toBeUndefined()
    expect(generalLinks[1].text()).toBe('+1 555 0100')
    expect(generalLinks[1].get('i').attributes('aria-hidden')).toBe('true')

    expect(blocks[1].get('h2').text()).toBe('Project')
    expect(blocks[1].find('p').exists()).toBe(false)
    const projectLinks = blocks[1].findAll('[data-id="contacts-link"]')
    expect(projectLinks).toHaveLength(1)
    expect(projectLinks[0].attributes('href')).toBe(
      'https://github.com/hilos-dev/hilos',
    )
    expect(projectLinks[0].attributes('target')).toBeUndefined()
    expect(projectLinks[0].text()).toBe('hilos-dev/hilos')
    expect(projectLinks[0].get('i').attributes('aria-hidden')).toBe('true')
    expect(projectLinks[0].get('i').classes()).toContain('bi-github')

    // Removing all contacts of block 1 drops block 1 immediately (even though it has a description).
    ingest(page, {
      lists: {
        [HILOS_PUBLIC_CONTACTS_LIST]: {
          deleted: [1, 3],
        },
      },
    })
    await nextTick()

    expect(
      wrapper.findAll('[data-id="contacts-block"] h2').map((h) => h.text()),
    ).toEqual(['Project'])

    // Removing the last remaining contact switches to the empty state.
    ingest(page, {
      lists: {
        [HILOS_PUBLIC_CONTACTS_LIST]: {
          deleted: [2],
        },
      },
    })
    await nextTick()

    expect(wrapper.findAll('[data-id="contacts-block"]')).toHaveLength(0)
    expect(wrapper.get('[data-id="contacts-empty"]').text()).toBe(
      'No contacts yet.',
    )
  })
})
