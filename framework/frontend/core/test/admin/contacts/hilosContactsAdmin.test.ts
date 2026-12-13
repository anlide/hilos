import { describe, expect, it } from 'vitest'
import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
  createHilosContactsAdmin,
  groupAdminContacts,
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACT_TYPES_KEY,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACTS_LIST,
} from '../../../src/admin/contacts/index.js'
import { ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { ingest } from '../../../src/state/normalizer.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { Socket } from '../../status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
  type WireJsonObject,
} from '../../wireContract/wireContract.js'

function blockFields(
  overrides: Record<string, unknown> = {},
): Record<string, unknown> {
  return {
    id: 1,
    title: 'General',
    description: 'Direct lines for the team.',
    position: 1,
    ...overrides,
  }
}

function contactFields(
  overrides: Record<string, unknown> = {},
): Record<string, unknown> {
  return {
    id: 1,
    blockId: 1,
    type: 'email',
    typeLabel: 'Email',
    label: 'Support',
    value: 'support@example.com',
    icon: 'bi-envelope',
    href: 'mailto:support@example.com',
    position: 1,
    visible: true,
    ...overrides,
  }
}

describe('groupAdminContacts', () => {
  it('returns an empty list when given no blocks or contacts', () => {
    expect(groupAdminContacts([], [])).toEqual([])
  })

  it('keeps empty blocks and hidden contacts, orders by (position, id), and resolves displayText', () => {
    const blocks = groupAdminContacts(
      [
        blockFields({
          id: 20,
          title: 'Project',
          description: null,
          position: 2,
        }),
        blockFields({
          id: 10,
          title: 'General',
          description: 'Direct lines.',
          position: 1,
        }),
        blockFields({
          id: 5,
          title: 'Empty early',
          description: 'No contacts yet.',
          position: 1,
        }),
      ],
      [
        contactFields({
          id: 12,
          blockId: 20,
          type: 'github',
          typeLabel: 'GitHub',
          label: null,
          value: 'hilos-dev/hilos',
          icon: 'bi-github',
          href: 'https://github.com/hilos-dev/hilos',
          position: 1,
          visible: true,
        }),
        contactFields({
          id: 11,
          blockId: 10,
          type: 'phone',
          typeLabel: 'Phone',
          label: '',
          value: '+1 555 0100',
          icon: 'bi-telephone',
          href: 'tel:+15550100',
          position: 1,
          visible: false,
        }),
        contactFields({
          id: 9,
          blockId: 10,
          type: 'email',
          typeLabel: 'Email',
          label: 'Support',
          value: 'support@example.com',
          icon: 'bi-envelope',
          href: 'mailto:support@example.com',
          position: 1,
          visible: true,
        }),
        contactFields({
          id: 99,
          blockId: 999,
          type: 'website',
          typeLabel: 'Website',
          label: 'Orphan',
          value: 'https://example.com',
          icon: 'bi-globe',
          href: 'https://example.com',
          position: 1,
          visible: true,
        }),
      ],
    )

    expect(blocks).toEqual([
      {
        id: 5,
        title: 'Empty early',
        description: 'No contacts yet.',
        position: 1,
        contacts: [],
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
            typeLabel: 'Email',
            label: 'Support',
            value: 'support@example.com',
            displayText: 'Support',
            icon: 'bi-envelope',
            href: 'mailto:support@example.com',
            position: 1,
            visible: true,
          },
          {
            id: 11,
            blockId: 10,
            type: 'phone',
            typeLabel: 'Phone',
            label: '',
            value: '+1 555 0100',
            displayText: '+1 555 0100',
            icon: 'bi-telephone',
            href: 'tel:+15550100',
            position: 1,
            visible: false,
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
            typeLabel: 'GitHub',
            label: null,
            value: 'hilos-dev/hilos',
            displayText: 'hilos-dev/hilos',
            icon: 'bi-github',
            href: 'https://github.com/hilos-dev/hilos',
            position: 1,
            visible: true,
          },
        ],
      },
    ])
  })

  it('moves a contact between blocks when its blockId changes', () => {
    const blocks = [
      blockFields({ id: 1, title: 'First', position: 1 }),
      blockFields({ id: 2, title: 'Second', position: 2 }),
    ]
    const before = groupAdminContacts(blocks, [
      contactFields({ id: 7, blockId: 1, position: 1 }),
    ])
    expect(before[0]!.contacts.map((contact) => contact.id)).toEqual([7])
    expect(before[1]!.contacts).toEqual([])

    const after = groupAdminContacts(blocks, [
      contactFields({ id: 7, blockId: 2, position: 1 }),
    ])
    expect(after[0]!.contacts).toEqual([])
    expect(after[1]!.contacts.map((contact) => contact.id)).toEqual([7])
  })
})

describe('createHilosContactsAdmin', () => {
  it('stays loading on inactive pages and tracks live updates to blocks, contacts, introLine, and contactTypes', () => {
    const connection = new HilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => new Socket(),
    })
    const actions = new ActionLifecycle(connection)
    const scopes = new ScopeManager()
    const admin = createHilosContactsAdmin({ scopes, actions })

    expect(admin.get()).toEqual({
      loading: true,
      introLine: '',
      blocks: [],
      contactTypes: [],
    })

    // Opening another page that also carries `introLine` must not leak into admin Contacts.
    const publicPage = scopes.openPage(HilosPages.PUBLIC_CONTACTS)
    ingest(publicPage, {
      data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: 'Public intro' },
    })
    expect(admin.get()).toEqual({
      loading: true,
      introLine: '',
      blocks: [],
      contactTypes: [],
    })

    // Opening admin Contacts stays loading until `introLine` arrives.
    const page = scopes.openPage(HilosPages.CONTACTS)
    expect(admin.get()).toEqual({
      loading: true,
      introLine: '',
      blocks: [],
      contactTypes: [],
    })

    const general = blockFields({
      id: 1,
      title: 'General',
      description: 'Main desk',
      position: 1,
    })
    const emptyBlock = blockFields({
      id: 2,
      title: 'Empty block',
      description: null,
      position: 2,
    })
    const hiddenContact = contactFields({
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
    })
    const contactTypes = [
      {
        key: 'email',
        label: 'Email',
        icon: 'bi-envelope',
        hint: 'Email address, e.g. support@example.com',
      },
      {
        key: 'github',
        label: 'GitHub',
        icon: 'bi-github',
        hint: 'Owner, owner/repo, or github.com link, e.g. octocat or owner/repo',
      },
    ]

    ingest(page, {
      data: {
        [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: 'Reach out directly.',
        [HILOS_ADMIN_CONTACT_TYPES_KEY]: [
          ...contactTypes,
          { key: 'broken', label: 123 },
          null,
        ],
      },
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          items: [
            { itemKey: 1, slots: { [CONTACT_BLOCKS_SLOT]: general } },
            { itemKey: 2, slots: { [CONTACT_BLOCKS_SLOT]: emptyBlock } },
          ],
        },
        [HILOS_ADMIN_CONTACTS_LIST]: {
          items: [{ itemKey: 1, slots: { [CONTACTS_SLOT]: hiddenContact } }],
        },
      },
    })

    expect(admin.get().loading).toBe(false)
    expect(admin.get().introLine).toBe('Reach out directly.')
    expect(admin.get().contactTypes).toEqual(contactTypes)
    expect(admin.get().blocks.map((block) => block.title)).toEqual([
      'General',
      'Empty block',
    ])
    expect(admin.get().blocks[0]!.contacts[0]!.visible).toBe(false)
    expect(admin.get().blocks[1]!.contacts).toEqual([])

    // Live introLine change, contact move to block 2, visibility flip, and block reorder.
    ingest(page, {
      data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: '' },
      entities: {
        [CONTACTS_SLOT]: {
          id: 1,
          blockId: 2,
          visible: true,
        },
        [CONTACT_BLOCKS_SLOT]: {
          id: 2,
          title: 'Promoted block',
          position: 0,
        },
      },
    })
    expect(admin.get().introLine).toBe('')
    expect(admin.get().contactTypes).toEqual(contactTypes)
    expect(admin.get().blocks.map((block) => block.title)).toEqual([
      'Promoted block',
      'General',
    ])
    expect(admin.get().blocks[0]!.contacts).toHaveLength(1)
    expect(admin.get().blocks[0]!.contacts[0]!.visible).toBe(true)
    expect(admin.get().blocks[1]!.contacts).toEqual([])

    // Deleting the contact leaves both blocks present and empty.
    ingest(page, {
      lists: {
        [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [1] },
      },
    })
    expect(admin.get().blocks.map((block) => block.id)).toEqual([2, 1])
    expect(admin.get().blocks[0]!.contacts).toEqual([])

    // Deleting both blocks leaves an empty, non-loading page.
    ingest(page, {
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [1, 2] },
      },
    })
    expect(admin.get()).toEqual({
      loading: false,
      introLine: '',
      blocks: [],
      contactTypes,
    })

    // Switching away to another page resets to loading.
    scopes.openPage(HilosPages.DASHBOARD)
    expect(admin.get()).toEqual({
      loading: true,
      introLine: '',
      blocks: [],
      contactTypes: [],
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
      const actions = new ActionLifecycle(connection)
      const pages = bindPageScope(connection, scopes)
      const admin = createHilosContactsAdmin({ scopes, actions })

      try {
        connection.connect()
        socket.emit('open')
        pages.releaseOnSession()
        pages.subscribe(HilosPages.CONTACTS)
        socket.emit('message', { data: contractCase.text })

        return admin.get()
      } finally {
        pages.unsubscribe()
        connection.close()
      }
    }

    const expectedFromFrame = (contractCase: WireContractCase) => {
      const answer = contractCase.frame.data as WireJsonObject
      const payload = answer.payload as WireJsonObject
      const data = payload.data as WireJsonObject
      const lists = payload.lists as WireJsonObject
      const blockSection = lists[HILOS_ADMIN_CONTACT_BLOCKS_LIST]
      const contactSection = lists[HILOS_ADMIN_CONTACTS_LIST]
      const blocks = Array.isArray(blockSection)
        ? []
        : ((blockSection as WireJsonObject).items as WireJsonObject[]).map(
            (item) =>
              (item.slots as WireJsonObject)[
                CONTACT_BLOCKS_SLOT
              ] as WireJsonObject,
          )
      const contacts = Array.isArray(contactSection)
        ? []
        : ((contactSection as WireJsonObject).items as WireJsonObject[]).map(
            (item) =>
              (item.slots as WireJsonObject)[CONTACTS_SLOT] as WireJsonObject,
          )

      return {
        loading: false,
        introLine: data[HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY],
        blocks: groupAdminContacts(blocks, contacts),
        contactTypes: data[HILOS_ADMIN_CONTACT_TYPES_KEY],
      }
    }

    await readWireContract('page/hilos_contacts.json').prove({
      'admin-populated': (contractCase) => {
        expect(readSample(contractCase)).toEqual(
          expectedFromFrame(contractCase),
        )
      },
      'admin-empty': (contractCase) => {
        expect(readSample(contractCase)).toEqual(
          expectedFromFrame(contractCase),
        )
      },
      'viewer-populated': (contractCase) => {
        expect(readSample(contractCase)).toEqual(
          expectedFromFrame(contractCase),
        )
      },
    })
  })
})
