import { expect, it } from 'vitest'
import {
  HilosPages,
  PROFILE_NOTIFICATION_PREFERENCES_SECTION,
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_PAGE_RESPONSE,
  bindPageScope,
  bindSessionScope,
  createHilosConnection,
} from '@hilos/core/base'
import { Socket } from '../../../../../framework/frontend/core/test/status/fixtures.js'
import { scopes } from '../../src/bootstrap/session.js'
import { pageEntityTypes } from '../../src/pages/entityTypes.js'
import {
  PROFILE_DEVICES_LIST,
  profileDevices,
} from '../../src/profile/profileLists.js'

it('offers only the confirmed device list and its own push configuration', () => {
  const socket = new Socket()
  const { connection } = createHilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  bindSessionScope(connection, scopes)
  const pages = bindPageScope(connection, scopes, {
    entityTypes: pageEntityTypes,
  })
  const page = HilosPages.PROFILE_DEVICES
  const push = {
    channel: 'push',
    label: 'Push',
    allowed: true,
    hasAddress: true,
    config: { vapid_public: 'public' },
  }
  function session(id: number) {
    socket.push(SIGNAL_HANDSHAKE_RESPONSE, {
      data: { accessLossReason: null, accountStanding: null },
      entities: { currentUser: { id } },
    })
  }
  function answer(userId: number, id: number, channels?: (typeof push)[]) {
    socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
      page,
      payload: {
        data: channels && {
          [PROFILE_NOTIFICATION_PREFERENCES_SECTION]: {
            userId,
            channels,
            mandatoryNote: false,
          },
        },
        lists: {
          [PROFILE_DEVICES_LIST]: {
            items: [
              {
                itemKey: userId,
                slots: {
                  pushSubscriptions: [
                    {
                      id,
                      deviceName: 'Laptop',
                      endpointHash: 'other',
                      createdAt: 1767225600000,
                      goneAt: null,
                    },
                  ],
                },
              },
            ],
          },
        },
      },
    })
  }
  try {
    connection.connect()
    socket.emit('open')
    session(1)
    pages.releaseOnSession()
    pages.subscribe(page)
    answer(1, 21, [push])
    expect(profileDevices.get()?.pushChannel?.vapidPublicKey).toBe('public')
    expect(profileDevices.get()?.devices.map(({ id }) => id)).toEqual([21])
    answer(2, 32, [])
    expect(profileDevices.get()).toBeNull()
    session(2)
    expect(scopes.pageListSignal(PROFILE_DEVICES_LIST).get()).toHaveLength(2)
    expect(profileDevices.get()?.devices.map(({ id }) => id)).toEqual([32])
    expect(profileDevices.get()?.pushChannel).toBeNull()
    session(1)
    answer(1, 21)
    expect(profileDevices.get()).toBeNull()
    answer(1, 21, [push])
    expect(profileDevices.get()?.devices.map(({ id }) => id)).toEqual([21])
    expect(profileDevices.get()?.pushChannel?.vapidPublicKey).toBe('public')
  } finally {
    pages.unsubscribe()
    connection.close()
  }
})
