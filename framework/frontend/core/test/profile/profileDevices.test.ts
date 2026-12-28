import { describe, expect, it, onTestFinished, vi } from 'vitest'

import {
  ActionError,
  createHilosConnection,
  createHilosProfileDeviceActions,
  createHilosProfileDeviceRemove,
  createSignal,
  HILOS_PROFILE_DEVICE_REMOVE_COPY,
  hilosProfileDeviceKind,
  notificationPreferencesSectionSchema,
  profilePushChannel,
  PROFILE_DEVICE_REMOVE_ACTION,
  PROFILE_NOTIFICATION_PREFERENCES_SECTION,
  resolveHilosProfileDevices,
  type ActionHandle,
  type HilosProfileDevice,
  type HilosProfileDeviceKind,
} from '../../src/base/index.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { type ScopeManager } from '../../src/state/ScopeManager.js'
import { deferred, Socket } from '../status/fixtures.js'
import { readWireContract } from '../wireContract/wireContract.js'
import { profilePageWireProof } from './profilePageWireProof.js'

describe('profile devices', () => {
  it('reads the devices page answers from its wire contract', async () => {
    const page = HilosPages.PROFILE_DEVICES
    const label = 'Devices'
    const lead =
      'Where push notifications are delivered. Not the same as sessions.'
    const readsPushChannel =
      (userId: number, hasAddress: boolean) => (scopes: ScopeManager) => {
        const section = notificationPreferencesSectionSchema.parse(
          scopes.pageDataSignal(PROFILE_NOTIFICATION_PREFERENCES_SECTION).get(),
        )
        expect(section.userId).toBe(userId)
        expect(section.mandatoryNote).toBe(true)
        expect(
          section.channels.map((row) => [
            row.channel,
            row.allowed,
            row.hasAddress,
          ]),
        ).toStrictEqual([['push', true, hasAddress]])
        expect(profilePushChannel(section.channels)).toStrictEqual({
          channel: 'push',
          label: 'Push',
          vapidPublicKey: 'profile-devices-vapid-public',
        })
      }
    await readWireContract('page/hilos_profile_devices.json').prove({
      'without-factor': profilePageWireProof(
        page,
        label,
        lead,
        false,
        readsPushChannel(1, true),
      ),
      'with-factor': profilePageWireProof(
        page,
        label,
        lead,
        true,
        readsPushChannel(2, false),
      ),
    })
  })

  it('marks the current and expired push destinations', () => {
    const devices = resolveHilosProfileDevices(
      [
        {
          id: 1,
          deviceName: 'Current browser',
          endpointHash: 'own-hash',
          createdAt: 1790330400000,
          goneAt: null,
        },
        {
          id: 2,
          deviceName: null,
          endpointHash: 'other-hash',
          createdAt: 1789898400000,
          goneAt: 1790244000000,
        },
      ],
      'own-hash',
    )

    expect(devices).toEqual([
      {
        id: 1,
        deviceName: 'Current browser',
        createdAt: 1790330400000,
        expired: false,
        current: true,
      },
      {
        id: 2,
        deviceName: null,
        createdAt: 1789898400000,
        expired: true,
        current: false,
      },
    ])
  })

  it('finds the push channel by its public VAPID config', () => {
    expect(
      profilePushChannel([
        {
          channel: 'email',
          label: 'Email',
          allowed: true,
          hasAddress: true,
        },
        {
          channel: 'push',
          label: 'Push',
          allowed: true,
          hasAddress: true,
          config: { vapid_public: 'public-key' },
        },
      ]),
    ).toEqual({
      channel: 'push',
      label: 'Push',
      vapidPublicKey: 'public-key',
    })
  })

  it('uses the wire contract for the tracked device removal', async () => {
    const device = { id: 1 }
    function removeFromNewConnection() {
      const socket = new Socket()
      const { connection, actions } = createHilosConnection({
        url: 'ws://test/ws',
        webSocketFactory: () => socket,
      })
      const success = vi.fn()
      const failure = vi.fn()
      connection.on('actionSuccess', success)
      connection.on('actionError', failure)
      connection.connect()
      socket.emit('open')
      const handle = createHilosProfileDeviceActions({ actions }).removeDevice(
        device.id,
      )

      return { handle, socket, connection, success, failure }
    }

    await readWireContract('action/push_remove.json').prove({
      request: async (contractCase) => {
        const { handle, socket, connection } = removeFromNewConnection()
        try {
          expect(handle.requestId).toBe('1')
          contractCase.expectSent(String(socket.send.mock.lastCall?.[0]))
        } finally {
          connection.close()
          await expect(handle.done).rejects.toBeInstanceOf(ActionError)
        }
      },
      removed: async ({ text }) => {
        const { handle, socket, connection, success } =
          removeFromNewConnection()
        try {
          socket.emit('message', { data: text })
          expect(success).toHaveBeenCalledExactlyOnceWith(
            expect.objectContaining({
              action: PROFILE_DEVICE_REMOVE_ACTION,
              requestId: '1',
              envelope: expect.objectContaining({
                data: {
                  action: PROFILE_DEVICE_REMOVE_ACTION,
                  requestId: '1',
                  message: 'Device removed',
                },
                outcome: 'success',
              }),
            }),
          )
          await expect(handle.done).resolves.toStrictEqual({
            message: 'Device removed',
            reply: undefined,
          })
        } finally {
          connection.close()
          await handle.done.catch(() => undefined)
        }
      },
      'already-gone': async ({ text }) => {
        const { handle, socket, connection, failure } =
          removeFromNewConnection()
        try {
          socket.emit('message', { data: text })
          expect(failure).toHaveBeenCalledExactlyOnceWith(
            expect.objectContaining({
              action: PROFILE_DEVICE_REMOVE_ACTION,
              requestId: '1',
              envelope: expect.objectContaining({
                data: {
                  action: PROFILE_DEVICE_REMOVE_ACTION,
                  requestId: '1',
                  reason: 'This device is already gone',
                },
                outcome: 'fail',
              }),
            }),
          )
          await expect(handle.done).rejects.toMatchObject({
            action: PROFILE_DEVICE_REMOVE_ACTION,
            message: 'This device is already gone',
            outcome: 'fail',
          })
        } finally {
          connection.close()
          await handle.done.catch(() => undefined)
        }
      },
    })
  })

  it.each<[string | null, HilosProfileDeviceKind]>([
    // Seven canonical platforms
    ['Safari on iPhone', 'phone'],
    ['Chrome on Android', 'phone'],
    ['Safari on iPad', 'tablet'],
    ['Chrome on macOS', 'laptop'],
    ['Chrome on ChromeOS', 'laptop'],
    ['Firefox on Windows', 'display'],
    ['Firefox on Linux', 'display'],

    // Both/different browsers on the same platform
    ['Firefox on Android', 'phone'],
    ['Samsung Internet on Android', 'phone'],
    ['Opera on iPhone', 'phone'],
    ['Chrome on iPhone', 'phone'],
    ['Chrome on iPad', 'tablet'],
    ['Firefox on iPad', 'tablet'],
    ['Safari on macOS', 'laptop'],
    ['Firefox on macOS', 'laptop'],
    ['Edge on macOS', 'laptop'],
    ['Opera on ChromeOS', 'laptop'],
    ['Edge on Windows', 'display'],
    ['Chrome on Windows', 'display'],
    ['Chrome on Linux', 'display'],
    ['Opera on Linux', 'display'],

    // Trim and case variation
    ['  Safari on iPhone  ', 'phone'],
    ['chrome ON MACOS', 'laptop'],
    ['FIREFOX ON WINDOWS', 'display'],
    ['opera ON iPad', 'tablet'],
    ['  edge on chromeos  ', 'laptop'],
    ['\tFirefox on Linux\n', 'display'],
    ['Browser on ANDROID', 'phone'],
    ['  Browser on iPhone  ', 'phone'],
    ['  Browser on iPad  ', 'tablet'],
    ['  Browser on macOS  ', 'laptop'],
    ['  Browser on ChromeOS  ', 'laptop'],
    ['  Browser on Windows  ', 'display'],
    ['  Browser on Linux  ', 'display'],

    // Null, empty, whitespace and unknown names
    [null, 'display'],
    ['', 'display'],
    ['   ', 'display'],
    ['\t\n', 'display'],
    ['Unknown device', 'display'],
    ['Safari on FreeBSD', 'display'],
    ['Some browser', 'display'],

    // False substrings
    ['My iPhone backup', 'display'],
    ['MacBook', 'display'],
    ['Phone on Desk', 'display'],
    ['iPhone', 'display'],
    ['iPad', 'display'],
    ['macOS', 'display'],
    ['Android', 'display'],
    ['Windows', 'display'],
    ['Linux', 'display'],
    ['ChromeOS', 'display'],
    ['Safari on iPhone (work)', 'display'],
    ['Chrome on Windows extra', 'display'],
    ['Chrome on macOS 14', 'display'],
    ['iPad on table', 'display'],
    ['Android phone', 'display'],
  ])('determines device kind for %j as %s', (deviceName, expectedKind) => {
    expect(hilosProfileDeviceKind(deviceName)).toBe(expectedKind)
  })

  it('does not mutate input strings or source device models', () => {
    const originalLabel = 'Safari on iPhone'
    const frozenDevice: HilosProfileDevice = Object.freeze({
      id: 1,
      deviceName: originalLabel,
      createdAt: 1790330400000,
      expired: false,
      current: true,
    })

    expect(hilosProfileDeviceKind(frozenDevice.deviceName)).toBe('phone')
    expect(frozenDevice.deviceName).toBe(originalLabel)
  })
})

describe('device removal confirmation', () => {
  function setup() {
    const device = {
      id: 2,
      deviceName: 'Laptop',
      createdAt: 0,
      expired: false,
      current: false,
    }
    const devices = createSignal([device])
    const hasPushChannel = createSignal(false)
    const refreshed = createSignal(true)
    const removeDevice = vi.fn<(id: number) => ActionHandle>()
    const remove = createHilosProfileDeviceRemove(
      { removeDevice },
      { devices, hasPushChannel, refreshed },
    )
    remove.start()
    onTestFinished(remove.dispose)
    return { device, devices, hasPushChannel, refreshed, removeDevice, remove }
  }

  it('holds the opening name and keeps a change sticky until reopened', async () => {
    const { device, devices, removeDevice, remove } = setup()

    expect(remove.open(device.id)).toBe(true)
    devices.set([{ ...device, deviceName: 'Desktop' }])
    expect(remove.target.get()).toEqual({ id: device.id, deviceName: 'Laptop' })
    expect(remove.notice.get()).toEqual({
      kind: 'conflict',
      text: HILOS_PROFILE_DEVICE_REMOVE_COPY.changed,
    })
    devices.set([device])
    expect(remove.submitAvailable.get()).toBe(false)
    await remove.submit(vi.fn())
    expect(removeDevice).not.toHaveBeenCalled()
    remove.close()
    expect(remove.open(device.id)).toBe(true)
    expect(remove.submitAvailable.get()).toBe(true)
  })

  it('waits for the push refresh before judging a missing device', () => {
    const { device, devices, refreshed, remove } = setup()

    refreshed.set(false)
    expect(remove.open(device.id)).toBe(false)
    refreshed.set(true)
    expect(remove.open(device.id)).toBe(true)
    refreshed.set(false)
    devices.set([])
    expect(remove.submitAvailable.get()).toBe(false)
    expect(remove.notice.get()).toBeNull()
    refreshed.set(true)
    expect(remove.openState.get()).toBe(true)
    expect(remove.notice.get()).toEqual({
      kind: 'deleted',
      text: HILOS_PROFILE_DEVICE_REMOVE_COPY.deleted,
    })
  })

  it('withdraws removal of the current device when a push channel becomes available', () => {
    const { device, devices, hasPushChannel, remove } = setup()

    devices.set([{ ...device, current: true }])
    expect(remove.open(device.id)).toBe(true)
    hasPushChannel.set(true)
    expect(remove.notice.get()?.kind).toBe('deleted')
    hasPushChannel.set(false)
    expect(remove.submitAvailable.get()).toBe(false)
    hasPushChannel.set(true)
    expect(remove.open(device.id)).toBe(false)
    devices.set([device])
    expect(remove.open(device.id)).toBe(true)
  })

  it.each([true, false])(
    'holds its own removal echo through success=%s',
    async (success) => {
      const { device, devices, removeDevice, remove } = setup()
      const answer = deferred<boolean>()
      const refusal = new ActionError(
        PROFILE_DEVICE_REMOVE_ACTION,
        'fail',
        'The device could not be removed.',
      )
      removeDevice.mockReturnValue({
        requestId: 'remove',
        loading: createSignal(false),
        done: answer.promise.then((accepted) => {
          if (!accepted) throw refusal
          return {}
        }),
      })
      const run = (handle: ActionHandle) =>
        handle.done.then(
          () => true,
          (error: unknown) => {
            expect(error).toBe(refusal)
            return false
          },
        )

      remove.open(device.id)
      const submission = remove.submit(run)
      expect(removeDevice).toHaveBeenCalledExactlyOnceWith(device.id)
      devices.set([])
      remove.close()
      expect(remove.openState.get()).toBe(true)
      expect(remove.saving.get()).toBe(true)
      expect(remove.submitAvailable.get()).toBe(true)
      expect(remove.notice.get()).toBeNull()

      answer.resolve(success)
      await submission
      expect(remove.saving.get()).toBe(false)
      expect(remove.openState.get()).toBe(!success)
      expect(remove.notice.get()?.kind).toBe(success ? undefined : 'deleted')
    },
  )
})
