import { HilosConnection } from '@hilos/core/base'
import { expect, it } from 'vitest'

import { Socket } from '../../../../framework/frontend/core/test/status/fixtures.js'
import { readWireContract } from '../../../../framework/frontend/core/test/wireContract/wireContract.js'
import {
  bindGuestIdentity,
  currentGuestName,
  GUEST_SIGNAL_SCHEMAS,
} from '../src/app/bootstrap/guest.js'

const samples = new URL('../../tests/wire-contracts/', import.meta.url)

it('applies the guest name sent during an anonymous handshake', async () => {
  await readWireContract('frame/guest_identity.json', samples).prove({
    anonymous: (example) => {
      const socket = new Socket()
      const connection = new HilosConnection({
        url: 'ws://test/ws',
        webSocketFactory: () => socket,
        projectSchemas: GUEST_SIGNAL_SCHEMAS,
      })
      const unbind = bindGuestIdentity(connection)

      try {
        connection.connect()
        socket.emit('open')
        socket.emit('message', { data: example.text })

        expect(currentGuestName.get()).toBe('Guest2468')
      } finally {
        unbind()
        connection.close()
      }
    },
  })
})
