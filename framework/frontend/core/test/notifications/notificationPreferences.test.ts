import { type HilosConnection } from '../../src/connection/HilosConnection.js'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import { createHilosProfileHeadStore } from '../../src/profile/profileHead.js'
import {
  PROFILE_SECOND_FACTOR_SECTION,
  readHilosSecondFactorState,
} from '../../src/profile/secondFactor.js'
import { type ProjectSignal } from '../../src/protocol/parseSignal.js'
import { pageIdentity } from '../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { notificationChannelIcon } from '../../src/base/index.js'
import { describe, expect, it, vi } from 'vitest'
import { bindPageScope } from '../../src/subscription/bindPageScope.js'
import { Socket } from '../status/fixtures.js'
import { readWireContract } from '../wireContract/wireContract.js'
import {
  createHilosNotificationPreferencesStore,
  startHilosNotificationPreferences,
  describeHilosNotificationChannels,
  hilosNotificationAddressSection,
  NOTIFICATION_SIGNAL_PREFERENCES_CHANGED,
  notificationPreferencesSectionSchema,
  PROFILE_NOTIFICATION_PREFERENCES_SECTION,
  type HilosNotificationPreferencesSection,
} from '../../src/notifications/notificationPreferences.js'

/** A two-channel section: email (allowed, addressed) and sms (muted, no address). */
function sampleSection(): HilosNotificationPreferencesSection {
  return {
    channels: [
      { channel: 'email', label: 'Email', allowed: true, hasAddress: true },
      { channel: 'sms', label: 'SMS', allowed: false, hasAddress: false },
    ],
    mandatoryNote: true,
  }
}

describe('notification channel icons', () => {
  it.each([
    ['email', 'bi-envelope'],
    ['push', 'bi-broadcast'],
    ['sms', 'bi-phone'],
    ['custom', 'bi-bell'],
    ['', 'bi-bell'],
    ['toString', 'bi-bell'],
    ['constructor', 'bi-bell'],
    ['__proto__', 'bi-bell'],
  ])('maps %s to %s', (channel, icon) => {
    expect(notificationChannelIcon(channel)).toBe(icon)
  })
})

describe('notification preferences store', () => {
  it('applies a section snapshot to the reactive rows and note', () => {
    const store = createHilosNotificationPreferencesStore()

    store.applySection(sampleSection())

    expect(store.channels.get().map((row) => row.channel)).toEqual([
      'email',
      'sms',
    ])
    expect(store.mandatoryNote.get()).toBe(true)
    expect(store.channels.get()[0].allowed).toBe(true)
    expect(store.channels.get()[1].hasAddress).toBe(false)
  })

  it('flips allowed for listed channels and leaves the rest and the note untouched', () => {
    const store = createHilosNotificationPreferencesStore()
    store.applySection(sampleSection())

    // Only email is togglable (sms has no address), so the fanned map carries it alone.
    store.applyChangedMap({ email: false })

    const byChannel = new Map(
      store.channels.get().map((row) => [row.channel, row]),
    )
    expect(byChannel.get('email')?.allowed).toBe(false)
    // sms is absent from the map: its state and the section shape are preserved.
    expect(byChannel.get('sms')?.allowed).toBe(false)
    expect(store.channels.get()).toHaveLength(2)
    expect(store.mandatoryNote.get()).toBe(true)
  })

  it('ignores a changed-map key with no matching row', () => {
    const store = createHilosNotificationPreferencesStore()
    store.applySection(sampleSection())

    store.applyChangedMap({ push: true })

    expect(store.channels.get().map((row) => row.channel)).toEqual([
      'email',
      'sms',
    ])
  })

  it('tracks a per-channel pending toggle and settles it on the changed map', () => {
    const store = createHilosNotificationPreferencesStore()
    store.applySection(sampleSection())

    store.markPending('email')
    expect(store.pending.get().has('email')).toBe(true)

    store.applyChangedMap({ email: false })
    expect(store.pending.get().has('email')).toBe(false)
  })

  it('markPending is idempotent and applySection clears every pending toggle', () => {
    const store = createHilosNotificationPreferencesStore()
    store.applySection(sampleSection())

    store.markPending('email')
    store.markPending('email')
    expect(store.pending.get().size).toBe(1)

    store.applySection(sampleSection())
    expect(store.pending.get().size).toBe(0)
  })

  it('clearPending settles a rejected toggle without changing the channel state', () => {
    const store = createHilosNotificationPreferencesStore()
    store.applySection(sampleSection())

    store.markPending('email')
    store.clearPending('email')

    expect(store.pending.get().has('email')).toBe(false)
    expect(store.channels.get()[0].allowed).toBe(true)
  })

  it('clear resets the rows, note and pending', () => {
    const store = createHilosNotificationPreferencesStore()
    store.applySection(sampleSection())
    store.markPending('email')

    store.clear()

    expect(store.channels.get()).toEqual([])
    expect(store.mandatoryNote.get()).toBe(false)
    expect(store.pending.get().size).toBe(0)
  })

  it('parses a wire section payload with the exported schema', () => {
    const parsed = notificationPreferencesSectionSchema.parse({
      channels: [
        { channel: 'email', label: 'Email', allowed: true, hasAddress: true },
      ],
      mandatoryNote: false,
    })

    expect(parsed.channels).toHaveLength(1)
    expect(parsed.channels[0].channel).toBe('email')
    expect(parsed.channels[0].config).toBeUndefined()
    expect(parsed.channels[0].icon).toBeUndefined()
    expect(parsed.channels[0].address).toBeUndefined()
    expect(parsed.mandatoryNote).toBe(false)
  })

  it('parses optional address metadata, including a null address', () => {
    const parsed = notificationPreferencesSectionSchema.parse({
      channels: [
        {
          channel: 'email',
          label: 'Email',
          allowed: true,
          hasAddress: true,
          address: null,
        },
      ],
      mandatoryNote: false,
    })

    expect(parsed.channels[0].address).toBeNull()
    expect(parsed.channels[0].hasAddress).toBe(true)
  })

  it.each(['bi-server', 7, null])(
    'preserves a legacy icon %j as an extra channel field',
    (icon) => {
      const parsed = notificationPreferencesSectionSchema.parse({
        channels: [
          {
            channel: 'email',
            label: 'Email',
            allowed: true,
            hasAddress: true,
            icon,
          },
        ],
        mandatoryNote: false,
      })

      expect(parsed.channels[0].icon).toBe(icon)
    },
  )

  it('rejects non-string non-null address metadata', () => {
    expect(
      notificationPreferencesSectionSchema.safeParse({
        channels: [
          {
            channel: 'email',
            label: 'Email',
            allowed: true,
            hasAddress: true,
            address: 7,
          },
        ],
        mandatoryNote: false,
      }).success,
    ).toBe(false)
  })

  it('preserves metadata through section application and changed-map updates', () => {
    const store = createHilosNotificationPreferencesStore()
    const section = notificationPreferencesSectionSchema.parse({
      channels: [
        {
          channel: 'email',
          label: 'Email',
          allowed: true,
          hasAddress: true,
          address: 'person@example.test',
        },
      ],
      mandatoryNote: true,
    })

    store.applySection(section)
    store.applyChangedMap({ email: false })

    expect(store.channels.get()).toEqual([
      {
        channel: 'email',
        label: 'Email',
        allowed: false,
        hasAddress: true,
        address: 'person@example.test',
      },
    ])
  })

  it('parses a channel row carrying frontend opt-in config', () => {
    const parsed = notificationPreferencesSectionSchema.parse({
      channels: [
        {
          channel: 'push',
          label: 'Push',
          allowed: true,
          hasAddress: false,
          config: { vapid_public: 'BPk...' },
        },
      ],
      mandatoryNote: false,
    })

    expect(parsed.channels[0].config).toEqual({ vapid_public: 'BPk...' })
  })
})

describe('notification preferences page binding', () => {
  it('binds the profile notifications response from its wire contract', async () => {
    function assertPage(text: string, address: string | null) {
      const socket = new Socket()
      const { connection, actions } = createHilosConnection({
        url: 'ws://test/ws',
        webSocketFactory: () => socket,
      })
      const scopes = new ScopeManager()
      const pages = bindPageScope(connection, scopes)
      const head = createHilosProfileHeadStore({ connection, scopes, actions })
      const photoSection = scopes.pageDataSignal('profilePhoto')
      const secondFactorSection = scopes.pageDataSignal(
        PROFILE_SECOND_FACTOR_SECTION,
      )
      const store = createHilosNotificationPreferencesStore()
      const stop = startHilosNotificationPreferences(
        { connection, scopes },
        store,
      )
      const addressSection = hilosNotificationAddressSection(scopes)
      const identity = pageIdentity(scopes)
      const page = HilosPages.PROFILE_NOTIFICATIONS

      try {
        connection.connect()
        socket.emit('open')
        pages.releaseOnSession()
        pages.subscribe(page)
        socket.emit('message', { data: text })

        expect(scopes.page()?.key).toBe(page)
        expect(photoSection.get()).toBe(false)
        expect(head.photoEnabled.get()).toBe(false)
        expect(
          readHilosSecondFactorState(secondFactorSection.get()),
        ).toStrictEqual({
          enabled: true,
          authenticators: [],
          backupCodesLeft: 0,
          backupCodesTotal: 0,
          required: false,
          resetWait: {
            days: 8,
            pendingDays: null,
            pendingFrom: null,
            defaultDays: 8,
            minDays: 1,
            maxDays: 30,
          },
          reset: null,
        })
        expect(store.channels.get()).toStrictEqual([
          {
            channel: 'email',
            label: 'Email',
            allowed: true,
            hasAddress: address !== null,
            address,
          },
        ])
        expect(store.mandatoryNote.get()).toBe(true)
        expect(addressSection.get()).toStrictEqual({
          page: HilosPages.PROFILE_SIGN_IN,
          label: 'Ways to sign in',
        })
        expect(identity.get()).toStrictEqual({
          label: 'Notifications',
          lead: 'Which channels reach you.',
          breadcrumb: [{ page: HilosPages.PROFILE, label: 'Profile' }],
          children: [],
          pageHeadOwner: {
            page: HilosPages.PROFILE,
            label: 'Profile',
            lead: 'Your account and everything that belongs to it.',
            icon: null,
          },
          pageTabs: [
            { page: HilosPages.PROFILE_SIGN_IN, label: 'Ways to sign in' },
            { page, label: 'Notifications' },
          ],
        })
      } finally {
        stop()
        pages.unsubscribe()
        connection.close()
      }
    }

    await readWireContract('page/hilos_profile_notifications.json').prove({
      'with-email': ({ text }) => assertPage(text, 'person@example.test'),
      'without-email': ({ text }) => assertPage(text, null),
    })
  })

  it('delivers both changed channel maps from their wire contract', async () => {
    const socket = new Socket()
    const { connection } = createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
    })
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.PROFILE_NOTIFICATIONS)
    page.data.set(PROFILE_NOTIFICATION_PREFERENCES_SECTION, sampleSection())
    const store = createHilosNotificationPreferencesStore()
    const stop = startHilosNotificationPreferences(
      { connection, scopes },
      store,
    )
    const received = vi.fn()
    connection.on('projectSignal', received)
    connection.connect()
    socket.emit('open')

    try {
      await readWireContract(
        'frame/notification_preferences_changed.json',
      ).prove({
        'addressed-email': ({ text }) => {
          store.markPending('email')
          socket.emit('message', { data: text })
          expect(received).toHaveBeenCalledExactlyOnceWith(
            expect.objectContaining({
              type: NOTIFICATION_SIGNAL_PREFERENCES_CHANGED,
              data: { channels: { email: false } },
            }),
          )
          expect(store.channels.get()[0].allowed).toBe(false)
          expect(store.pending.get().has('email')).toBe(false)
        },
        'no-addresses': ({ text }) => {
          received.mockClear()
          const section = sampleSection()
          section.channels[0].hasAddress = false
          page.data.set(PROFILE_NOTIFICATION_PREFERENCES_SECTION, section)
          store.markPending('email')
          socket.emit('message', { data: text })
          expect(received).toHaveBeenCalledExactlyOnceWith(
            expect.objectContaining({
              type: NOTIFICATION_SIGNAL_PREFERENCES_CHANGED,
              data: { channels: {} },
            }),
          )
          expect(store.channels.get()).toStrictEqual(section.channels)
          expect(store.pending.get().has('email')).toBe(true)
        },
      })
    } finally {
      stop()
      connection.close()
    }
  })

  it.each([
    { channels: [false] },
    { channels: null },
    { channels: { email: 'off' } },
  ])('rejects a changed signal with an invalid channel map (%j)', (data) => {
    const socket = new Socket()
    const { connection } = createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
    })
    const received = vi.fn()
    const failure = vi.fn()
    connection.on('projectSignal', received)
    connection.on('parseFailure', failure)
    connection.connect()
    socket.emit('open')

    try {
      socket.push('notification_preferences_changed', data)
      expect(failure).toHaveBeenCalledOnce()
      expect(received).not.toHaveBeenCalled()
    } finally {
      connection.close()
    }
  })

  it('takes the initial section, follows changes and stops cleanly', () => {
    const listeners = new Set<(signal: ProjectSignal) => void>()
    const scopes = new ScopeManager()
    const page = scopes.openPage('hilos_profile_notifications')
    page.data.set('notificationPreferences', sampleSection())
    const store = createHilosNotificationPreferencesStore()
    const stop = startHilosNotificationPreferences(
      {
        scopes,
        connection: {
          on: (_: string, handler: (signal: ProjectSignal) => void) => {
            listeners.add(handler)
            return () => listeners.delete(handler)
          },
        } as unknown as HilosConnection,
      },
      store,
    )
    expect(describeHilosNotificationChannels(store.channels.get())).toBe(
      'Email is on',
    )
    for (const handler of listeners)
      handler({
        kind: 'project',
        type: 'notification_preferences_changed',
        data: { channels: { email: false } },
      } as ProjectSignal)
    expect(describeHilosNotificationChannels(store.channels.get())).toBe(
      'All channels are off',
    )
    page.data.set('notificationPreferences', sampleSection())
    expect(store.channels.get()[0].allowed).toBe(true)
    stop()
    expect(listeners.size).toBe(0)
    expect(store.channels.get()).toEqual([])
    page.data.set('notificationPreferences', sampleSection())
    expect(store.channels.get()).toEqual([])
  })

  it('applies updated metadata from the existing page data binding', () => {
    const listeners = new Set<(signal: ProjectSignal) => void>()
    const scopes = new ScopeManager()
    const page = scopes.openPage('hilos_profile_notifications')
    const store = createHilosNotificationPreferencesStore()
    const stop = startHilosNotificationPreferences(
      {
        scopes,
        connection: {
          on: (_: string, handler: (signal: ProjectSignal) => void) => {
            listeners.add(handler)
            return () => listeners.delete(handler)
          },
        } as unknown as HilosConnection,
      },
      store,
    )

    page.data.set('notificationPreferences', {
      channels: [
        {
          channel: 'email',
          label: 'Email',
          allowed: true,
          hasAddress: true,
          address: 'new@example.test',
        },
      ],
      mandatoryNote: false,
    })

    expect(store.channels.get()[0]).toEqual({
      channel: 'email',
      label: 'Email',
      allowed: true,
      hasAddress: true,
      address: 'new@example.test',
    })
    stop()
  })
  it('joins the enabled channel labels and excludes channels with no address', () => {
    expect(
      describeHilosNotificationChannels([
        ...sampleSection().channels,
        { channel: 'push', label: 'Push', allowed: true, hasAddress: true },
      ]),
    ).toBe('Email and push are on')
  })
})

describe('notification address section', () => {
  it('reads the section card from the page data, and none when it is null or malformed', () => {
    const scopes = new ScopeManager()
    const page = scopes.openPage('hilos_profile_notifications')
    const section = hilosNotificationAddressSection(scopes)
    expect(section.get()).toBeNull()
    page.data.set('addressSection', {
      page: 'hilos_profile_sign_in',
      label: 'Ways to sign in',
      lead: 'Every way into this account.',
    })
    expect(section.get()).toEqual({
      page: 'hilos_profile_sign_in',
      label: 'Ways to sign in',
    })
    page.data.set('addressSection', null)
    expect(section.get()).toBeNull()
    page.data.set('addressSection', { page: 7 })
    expect(section.get()).toBeNull()
  })
})
