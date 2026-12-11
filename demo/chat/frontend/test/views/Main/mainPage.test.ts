import { describe, expect, it, vi } from 'vitest'
import { bindPageScope, createHilosConnection } from '@hilos/core/base'

import { Socket } from '../../../../../../framework/frontend/core/test/status/fixtures.js'
import {
  readWireContract,
  type WireJsonObject,
} from '../../../../../../framework/frontend/core/test/wireContract/wireContract.js'
import { pageEntityTypes } from '../../../src/pages/entityTypes.js'
import { PAGE_MAIN } from '../../../src/pages/keys.js'
import {
  isUnlinkedRename,
  mainBots,
  mainEvents,
  mainParticipants,
  selfConnection,
} from '../../../src/views/Main/mainPage.js'

// The chat's page stores, swapped for a manager of the test's own: the main page
// selectors read them, and the page scope bound below writes them.
const inputs = await vi.hoisted(async () => {
  const { ScopeManager } =
    await vi.importActual<typeof import('@hilos/core/base')>('@hilos/core/base')
  return { scopes: new ScopeManager() }
})
vi.mock('../../../src/bootstrap/session.js', () => ({ scopes: inputs.scopes }))

// The test's own address goes through a local: under a DOM environment Vite rewrites
// `new URL('<literal>', import.meta.url)` into the address its server serves the file
// at, and the sample reader opens file URLs only.
const testFile = import.meta.url

/** Home of the chat's wire contract samples. */
const SAMPLES = new URL('../../../../tests/wire-contracts/', testFile)

/**
 * Read the items of one list of a page answer.
 *
 * @param payload The answer's payload.
 * @param list The list key.
 */
function itemsOf(payload: WireJsonObject, list: string): WireJsonObject[] {
  const lists = payload.lists as WireJsonObject

  return (lists[list] as WireJsonObject).items as WireJsonObject[]
}

/**
 * Read one slot of a list item as a record, or undefined when the item has none.
 *
 * @param item The list item.
 * @param slot The slot key.
 */
function slotOf(
  item: WireJsonObject,
  slot: string,
): WireJsonObject | undefined {
  return (item.slots as WireJsonObject)[slot] as WireJsonObject | undefined
}

describe('unlinked rename events', () => {
  it('waits for either rename type to receive a journal row', () => {
    expect(isUnlinkedRename('user_renamed', null)).toBe(true)
    expect(isUnlinkedRename('user_renamed_by_admin', null)).toBe(true)
  })

  it('keeps other events and linked rename events', () => {
    const rename = {
      userId: 7,
      renamedByUserId: null,
      oldName: 'Ada',
      newName: 'Grace',
    }

    expect(isUnlinkedRename('chat_started', null)).toBe(false)
    expect(isUnlinkedRename('user_renamed', rename)).toBe(false)
    expect(isUnlinkedRename('user_renamed_by_admin', rename)).toBe(false)
  })
})

describe('main page answer', () => {
  it('reads the people, the bots, the feed and the own connection from its wire contract sample', async () => {
    await readWireContract('page/main.json', SAMPLES).prove({
      'signed-in': (contractCase) => {
        const socket = new Socket()
        const { connection } = createHilosConnection({
          url: 'ws://test/ws',
          webSocketFactory: () => socket,
        })
        const pages = bindPageScope(connection, inputs.scopes, {
          entityTypes: pageEntityTypes,
        })
        const answer = contractCase.frame.data as WireJsonObject
        const payload = answer.payload as WireJsonObject
        const own = (payload.data as WireJsonObject)
          .selfConnection as WireJsonObject
        const people = itemsOf(payload, 'mainUsers')
        const nameOf = (userId: unknown) =>
          slotOf(
            people.find((item) => slotOf(item, 'users')?.id === userId) ?? {
              slots: {},
            },
            'users',
          )?.name ?? ''

        try {
          connection.connect()
          socket.emit('open')
          pages.releaseOnSession()
          pages.subscribe(PAGE_MAIN)
          socket.emit('message', { data: contractCase.text })

          expect(mainParticipants.get()).toEqual(
            people.map((item) => ({
              key: String(item.itemKey),
              name: slotOf(item, 'users')?.name,
              presence: slotOf(item, 'connections')?.presence,
              // The sample's person has neither a photo nor a merged account.
              photo: null,
              merged: false,
            })),
          )
          expect(mainBots.get()).toEqual(
            itemsOf(payload, 'mainBots').map((item) => ({
              key: String(item.itemKey),
              name: slotOf(item, 'bots')?.name,
              description: slotOf(item, 'bots')?.description,
              // The sample's bot has no agent status yet.
              status: '',
            })),
          )
          expect(
            mainEvents
              .get()
              .map(({ key, type, timestamp, authorName, text }) => ({
                key,
                type,
                timestamp,
                authorName,
                text,
              })),
          ).toEqual(
            itemsOf(payload, 'mainEvents').map((item) => {
              const message = slotOf(item, 'eventMessages')

              return {
                key: String(item.itemKey),
                type: slotOf(item, 'events')?.type,
                timestamp: slotOf(item, 'events')?.timestamp,
                authorName: message ? nameOf(message.authorUserId) : '',
                text: message?.message ?? '',
              }
            }),
          )
          expect(selfConnection.get()).toEqual({
            messageRateLimitSecondsRemaining:
              own.messageRateLimitSecondsRemaining,
            moderation: own.outboundModerationState,
          })
        } finally {
          pages.unsubscribe()
          connection.close()
        }
      },
    })
  })
})
