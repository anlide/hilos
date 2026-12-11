import { describe, expect, it, vi } from 'vitest'
import { bindPageScope, createHilosConnection } from '@hilos/core/base'

import { Socket } from '../../../../../../framework/frontend/core/test/status/fixtures.js'
import {
  readWireContract,
  type WireJsonObject,
} from '../../../../../../framework/frontend/core/test/wireContract/wireContract.js'
import { pageEntityTypes } from '../../../src/pages/entityTypes.js'
import { PAGE_USER } from '../../../src/pages/keys.js'
import { userDetail } from '../../../src/views/User/userPage.js'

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

describe('user page answer', () => {
  it('reads the card of an existing person from its wire contract sample', async () => {
    await readWireContract('page/user.json', SAMPLES).prove({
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
        const user = (payload.entities as WireJsonObject).user as WireJsonObject
        const presence = (payload.data as WireJsonObject)
          .userPresence as WireJsonObject

        try {
          connection.connect()
          socket.emit('open')
          pages.releaseOnSession()
          pages.subscribe(PAGE_USER, { id: String(user.id) })
          socket.emit('message', { data: contractCase.text })

          expect(userDetail.get()).toEqual({
            name: user.name,
            lastActivity: user.lastActivity,
            presence: presence.presence,
            onlineSessionCount: presence.onlineSessionCount,
            // The sample's person was never merged and has no photo: both slots are empty.
            merged: false,
            mergedInto: null,
            mergedIntoName: null,
            photo: null,
          })
        } finally {
          pages.unsubscribe()
          connection.close()
        }
      },
    })
  })
})
