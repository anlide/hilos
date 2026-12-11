import { describe, expect, it, vi } from 'vitest'
import { bindPageScope, createHilosConnection } from '@hilos/core/base'

import { Socket } from '../../../../../../framework/frontend/core/test/status/fixtures.js'
import {
  readWireContract,
  type WireJsonObject,
} from '../../../../../../framework/frontend/core/test/wireContract/wireContract.js'
import { pageEntityTypes } from '../../../src/pages/entityTypes.js'
import { PAGE_BOT } from '../../../src/pages/keys.js'
import { botDetail } from '../../../src/views/Bot/botPage.js'

// The chat's page stores, swapped for a manager of the test's own: the card reads
// them, and the page scope bound below writes them.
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

describe('bot page answer', () => {
  it('reads the card of an existing bot from its wire contract sample', async () => {
    await readWireContract('page/bot.json', SAMPLES).prove({
      existing: (contractCase) => {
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
        const bot = (payload.entities as WireJsonObject).bot as WireJsonObject
        const status = (payload.data as WireJsonObject)
          .botStatus as WireJsonObject

        try {
          connection.connect()
          socket.emit('open')
          pages.releaseOnSession()
          pages.subscribe(PAGE_BOT, { id: String(bot.id) })
          socket.emit('message', { data: contractCase.text })

          expect(botDetail.get()).toEqual({
            name: bot.name,
            description: bot.description,
            style: bot.style,
            topics: bot.topics,
            personality: bot.personality,
            active: bot.active,
            // The card is online while the bot's agent has joined the chat.
            online: status.status === 'joined',
          })
        } finally {
          pages.unsubscribe()
          connection.close()
        }
      },
    })
  })
})
