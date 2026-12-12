import { describe, expect, it } from 'vitest'
import { HilosConnection } from '../../src/connection/HilosConnection.js'
import {
  createHilosPublicContacts,
  groupPublicContacts,
  HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY,
  HILOS_PUBLIC_CONTACTS_LIST,
} from '../../src/public/publicContacts.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { ingest } from '../../src/state/normalizer.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../src/subscription/bindPageScope.js'
import { Socket } from '../status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
  type WireJsonObject,
} from '../wireContract/wireContract.js'

function contactRow(
  contactOverrides: Record<string, unknown> = {},
  blockOverrides: Record<string, unknown> = {},
): {
  contact: Record<string, unknown>
  block: Record<string, unknown>
} {
  return {
    contact: {
      id: 1,
      blockId: 1,
      type: 'email',
      label: 'Support',
      value: 'support@example.com',
      position: 1,
      icon: 'bi-envelope',
      href: 'mailto:support@example.com',
      ...contactOverrides,
    },
    block: {
      id: 1,
      title: 'General',
      description: 'Direct lines for the team.',
      position: 1,
      ...blockOverrides,
    },
  }
}

describe('groupPublicContacts', () => {
  it('returns an empty list when given no rows', () => {
    expect(groupPublicContacts([])).toEqual([])
  })

  it('groups by block id, orders blocks and contacts by (position, id), and resolves displayText', () => {
    const blocks = groupPublicContacts([
      contactRow(
        {
          id: 12,
          blockId: 20,
          type: 'github',
          label: null,
          value: 'hilos-dev/hilos',
          position: 2,
          icon: 'bi-github',
          href: 'https://github.com/hilos-dev/hilos',
        },
        {
          id: 20,
          title: 'Project',
          description: null,
          position: 2,
        },
      ),
      contactRow(
        {
          id: 11,
          blockId: 10,
          type: 'phone',
          label: '',
          value: '+1 555 0100',
          position: 1,
          icon: 'bi-telephone',
          href: 'tel:+15550100',
        },
        {
          id: 10,
          title: 'General',
          description: 'Direct lines.',
          position: 1,
        },
      ),
      contactRow(
        {
          id: 9,
          blockId: 10,
          type: 'email',
          label: 'Support',
          value: 'support@example.com',
          position: 1,
          icon: 'bi-envelope',
          href: 'mailto:support@example.com',
        },
        {
          id: 10,
          title: 'General',
          description: 'Direct lines.',
          position: 1,
        },
      ),
      contactRow(
        {
          id: 15,
          blockId: 5,
          type: 'website',
          label: 'Docs',
          value: 'https://example.com/docs',
          position: 1,
          icon: 'bi-globe',
          href: 'https://example.com/docs',
        },
        {
          id: 5,
          title: 'Early',
          description: null,
          position: 1,
        },
      ),
    ])

    expect(blocks).toEqual([
      {
        id: 5,
        title: 'Early',
        description: null,
        position: 1,
        contacts: [
          {
            id: 15,
            blockId: 5,
            type: 'website',
            label: 'Docs',
            value: 'https://example.com/docs',
            displayText: 'Docs',
            icon: 'bi-globe',
            href: 'https://example.com/docs',
            position: 1,
          },
        ],
      },
      {
        id: 10,
        title: 'General',
        description: 'Direct lines.',
        position: 1,
        contacts: [
          {
            id: 9,
            blockId: 10,
            type: 'email',
            label: 'Support',
            value: 'support@example.com',
            displayText: 'Support',
            icon: 'bi-envelope',
            href: 'mailto:support@example.com',
            position: 1,
          },
          {
            id: 11,
            blockId: 10,
            type: 'phone',
            label: '',
            value: '+1 555 0100',
            displayText: '+1 555 0100',
            icon: 'bi-telephone',
            href: 'tel:+15550100',
            position: 1,
          },
        ],
      },
      {
        id: 20,
        title: 'Project',
        description: null,
        position: 2,
        contacts: [
          {
            id: 12,
            blockId: 20,
            type: 'github',
            label: null,
            value: 'hilos-dev/hilos',
            displayText: 'hilos-dev/hilos',
            icon: 'bi-github',
            href: 'https://github.com/hilos-dev/hilos',
            position: 2,
          },
        ],
      },
    ])
  })
})

describe('createHilosPublicContacts', () => {
  it('stays loading until introLine arrives and tracks live list and entity updates', () => {
    const scopes = new ScopeManager()
    const contacts = createHilosPublicContacts(scopes)

    expect(contacts.get()).toEqual({
      loading: true,
      introLine: '',
      blocks: [],
    })

    const page = scopes.openPage(HilosPages.PUBLIC_CONTACTS)
    expect(contacts.get()).toEqual({
      loading: true,
      introLine: '',
      blocks: [],
    })

    const first = contactRow(
      {
        id: 1,
        blockId: 1,
        label: 'Support',
        value: 'support@example.com',
        position: 1,
      },
      { id: 1, title: 'General', description: 'Main desk', position: 1 },
    )
    const second = contactRow(
      {
        id: 2,
        blockId: 2,
        type: 'github',
        label: null,
        value: 'hilos-dev/hilos',
        position: 1,
        icon: 'bi-github',
        href: 'https://github.com/hilos-dev/hilos',
      },
      { id: 2, title: 'Project', description: null, position: 2 },
    )

    ingest(page, {
      data: { [HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY]: 'Reach out directly.' },
      lists: {
        [HILOS_PUBLIC_CONTACTS_LIST]: {
          items: [
            {
              itemKey: 1,
              slots: { contacts: first.contact, contactBlocks: first.block },
            },
            {
              itemKey: 2,
              slots: { contacts: second.contact, contactBlocks: second.block },
            },
          ],
        },
      },
    })

    expect(contacts.get().loading).toBe(false)
    expect(contacts.get().introLine).toBe('Reach out directly.')
    expect(contacts.get().blocks.map((block) => block.title)).toEqual([
      'General',
      'Project',
    ])

    // Live introLine update and entity upsert in place.
    ingest(page, {
      data: { [HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY]: '' },
      entities: {
        contacts: {
          id: 2,
          label: 'Repository',
        },
        contactBlocks: {
          id: 2,
          title: 'Source',
          position: 0,
        },
      },
    })
    expect(contacts.get().introLine).toBe('')
    expect(contacts.get().blocks.map((block) => block.title)).toEqual([
      'Source',
      'General',
    ])
    expect(contacts.get().blocks[0].contacts[0].displayText).toBe('Repository')

    // Removing the last contact of block 2 removes block 2 immediately.
    ingest(page, {
      lists: {
        [HILOS_PUBLIC_CONTACTS_LIST]: {
          deleted: [2],
        },
      },
    })
    expect(contacts.get().blocks.map((block) => block.id)).toEqual([1])

    // Removing the final contact leaves an empty, non-loading page.
    ingest(page, {
      lists: {
        [HILOS_PUBLIC_CONTACTS_LIST]: {
          deleted: [1],
        },
      },
    })
    expect(contacts.get()).toEqual({
      loading: false,
      introLine: '',
      blocks: [],
    })

    // Dropping the page scope resets back to loading.
    scopes.dropPage()
    expect(contacts.get()).toEqual({
      loading: true,
      introLine: '',
      blocks: [],
    })
  })

  it('reads every case of its wire contract sample through bindPageScope', async () => {
    const readSample = (contractCase: WireContractCase) => {
      const socket = new Socket()
      const connection = new HilosConnection({
        url: 'ws://test/ws',
        webSocketFactory: () => socket,
        projectSchemas: PAGE_SIGNAL_SCHEMAS,
      })
      const scopes = new ScopeManager()
      const pages = bindPageScope(connection, scopes)
      const contacts = createHilosPublicContacts(scopes)

      try {
        connection.connect()
        socket.emit('open')
        pages.releaseOnSession()
        pages.subscribe(HilosPages.PUBLIC_CONTACTS)
        socket.emit('message', { data: contractCase.text })

        return contacts.get()
      } finally {
        pages.unsubscribe()
        connection.close()
      }
    }

    await readWireContract('page/hilos_public_contacts.json').prove({
      'guest-populated': (contractCase) => {
        const answer = contractCase.frame.data as WireJsonObject
        const payload = answer.payload as WireJsonObject
        const data = payload.data as WireJsonObject
        const lists = payload.lists as WireJsonObject
        const section = lists[HILOS_PUBLIC_CONTACTS_LIST] as WireJsonObject
        const items = section.items as WireJsonObject[]
        const expectedRows = items.map((item) => {
          const slots = item.slots as WireJsonObject
          return {
            contact: slots.contacts as WireJsonObject,
            block: slots.contactBlocks as WireJsonObject,
          }
        })

        expect(readSample(contractCase)).toEqual({
          loading: false,
          introLine: data[HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY],
          blocks: groupPublicContacts(expectedRows),
        })
      },
      'guest-empty': (contractCase) => {
        const answer = contractCase.frame.data as WireJsonObject
        const payload = answer.payload as WireJsonObject
        const data = payload.data as WireJsonObject

        expect(readSample(contractCase)).toEqual({
          loading: false,
          introLine: data[HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY],
          blocks: [],
        })
      },
    })
  })
})
