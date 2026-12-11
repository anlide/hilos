import { describe, expect, it, vi } from 'vitest'
import {
  bindPageScope,
  createHilosConnection,
  pageIdentity,
  type HilosConnectionBundle,
} from '@hilos/core/base'

import { Socket } from '../../../../../../framework/frontend/core/test/status/fixtures.js'
import {
  readWireContract,
  type WireJsonObject,
} from '../../../../../../framework/frontend/core/test/wireContract/wireContract.js'
import { pageEntityTypes } from '../../../src/pages/entityTypes.js'
import { PAGE_ADMIN_BOTS } from '../../../src/pages/keys.js'
import { createBotsTable } from '../../../src/views/AdminBots/adminBotsPage.js'

// The chat's connection and page stores, swapped for a real connection over a test
// socket and a manager of the test's own: the bots table binds to both.
const inputs = await vi.hoisted(async () => {
  const { ScopeManager } =
    await vi.importActual<typeof import('@hilos/core/base')>('@hilos/core/base')
  return {
    scopes: new ScopeManager(),
    bundle: undefined as HilosConnectionBundle | undefined,
  }
})
vi.mock('../../../src/bootstrap/session.js', () => ({ scopes: inputs.scopes }))
vi.mock('../../../src/bootstrap/connection.js', () => ({
  get connection() {
    return inputs.bundle?.connection
  },
}))

// The test's own address goes through a local: under a DOM environment Vite rewrites
// `new URL('<literal>', import.meta.url)` into the address its server serves the file
// at, and the sample reader opens file URLs only.
const testFile = import.meta.url

/** Home of the chat's wire contract samples. */
const SAMPLES = new URL('../../../../tests/wire-contracts/', testFile)

describe('bots admin page answer', () => {
  it('reads the page identity and the first bots window from its wire contract sample', async () => {
    await readWireContract('page/admin_bots.json', SAMPLES).prove({
      admin: (contractCase) => {
        const socket = new Socket()
        inputs.bundle = createHilosConnection({
          url: 'ws://test/ws',
          webSocketFactory: () => socket,
        })
        const { connection } = inputs.bundle
        const pages = bindPageScope(connection, inputs.scopes, {
          entityTypes: pageEntityTypes,
        })
        const table = createBotsTable({ openAdd: () => undefined })
        const answer = contractCase.frame.data as WireJsonObject
        const payload = answer.payload as WireJsonObject
        const data = payload.data as WireJsonObject
        const windows = payload.windows as WireJsonObject
        const rows = (windows.bots as WireJsonObject).rows as WireJsonObject[]

        try {
          connection.connect()
          socket.emit('open')
          pages.releaseOnSession()
          pages.subscribe(PAGE_ADMIN_BOTS)
          table.start()
          socket.emit('message', { data: contractCase.text })

          expect(pageIdentity(inputs.scopes).get()).toEqual({
            label: data.pageLabel,
            lead: data.pageLead,
            breadcrumb: data.pageBreadcrumb,
            children: data.pageChildren,
            // The wire carries no icon: the reader leaves the owner without one.
            pageHeadOwner: {
              ...(data.pageHeadOwner as WireJsonObject),
              icon: null,
            },
            pageTabs: data.pageTabs,
          })
          expect(table.controller.rows.get().map(({ row }) => row)).toEqual(
            rows.map(({ slots }) => {
              const { bots, botAgentStatuses } = slots as WireJsonObject
              const bot = bots as WireJsonObject

              return {
                id: bot.id,
                name: bot.name,
                description: bot.description,
                style: bot.style,
                topics: bot.topics,
                personality: bot.personality,
                active: bot.active,
                messageCount: bot.messageCount,
                // A bot is online while its agent has joined the chat.
                status:
                  (botAgentStatuses as WireJsonObject).status === 'joined'
                    ? 'online'
                    : 'offline',
              }
            }),
          )
        } finally {
          table.dispose()
          pages.unsubscribe()
          connection.close()
        }
      },
    })
  })
})
