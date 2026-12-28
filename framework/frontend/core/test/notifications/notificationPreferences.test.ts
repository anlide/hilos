import { DEFAULT_RECONNECT_OPTIONS } from '../../src/connection/backoff.js'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import { createHilosProfileHeadStore } from '../../src/profile/profileHead.js'
import { HILOS_PROFILE_IDENTITIES_LIST } from '../../src/profile/profileIdentities.js'
import {
  PROFILE_SECOND_FACTOR_SECTION,
  readHilosSecondFactorState,
} from '../../src/profile/secondFactor.js'
import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_HANDSHAKE,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_SUBSCRIBE,
  SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
  SIGNAL_TYPE_SESSION_ROTATE,
} from '../../src/protocol/constants.js'
import { type HilosRouter } from '../../src/routing/HilosRouter.js'
import { pageIdentity } from '../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { bindPageTurn } from '../../src/routing/pageTurn.js'
import {
  bindSessionScope,
  sessionUserId,
} from '../../src/session/sessionScope.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import {
  hilosNotificationPreferencesSnapshot,
  notificationChannelIcon,
  profilePushChannel,
} from '../../src/base/index.js'
import { describe, expect, it, vi } from 'vitest'
import { bindPageScope } from '../../src/subscription/bindPageScope.js'
import { Socket } from '../status/fixtures.js'
import { readWireContract } from '../wireContract/wireContract.js'
import {
  createHilosNotificationPreferencesStore,
  startHilosNotificationPreferences,
  describeHilosNotificationChannels,
  hilosNotificationAddressSection,
  NOTIFICATION_ACTION_CHANNEL_SET,
  NOTIFICATION_SIGNAL_PREFERENCES_CHANGED,
  notificationPreferencesSectionSchema,
  PROFILE_NOTIFICATION_PREFERENCES_SECTION,
  type HilosNotificationPreferencesSection,
} from '../../src/notifications/notificationPreferences.js'

/** A two-channel section: email (allowed, addressed) and sms (muted, no address). */
function sampleSection(userId = 1): HilosNotificationPreferencesSection {
  return {
    userId,
    channels: [
      { channel: 'email', label: 'Email', allowed: true, hasAddress: true },
      { channel: 'sms', label: 'SMS', allowed: false, hasAddress: false },
    ],
    mandatoryNote: true,
  }
}

/** Bind the session and the page in the same order as the shell. */
function bindPreferencesPage(webSocketFactory: () => Socket) {
  const { connection, actions } = createHilosConnection({
    url: 'ws://test/ws',
    webSocketFactory,
    onSessionRotate: () => {},
  })
  const scopes = new ScopeManager()
  bindSessionScope(connection, scopes)
  const pages = bindPageScope(connection, scopes)
  const router = { onLeave: () => () => {} } as unknown as HilosRouter
  const stopTurns = bindPageTurn(router, scopes, connection)
  const stopSession = connection.on('projectSignal', (signal) => {
    if (signal.type === SIGNAL_HANDSHAKE_RESPONSE) pages.releaseOnSession()
  })
  const store = createHilosNotificationPreferencesStore()
  const stopPreferences = startHilosNotificationPreferences(
    { connection, scopes },
    store,
  )
  connection.connect()
  const page = HilosPages.PROFILE_NOTIFICATIONS
  pages.subscribe(page)

  return {
    scopes,
    connection,
    actions,
    store,
    stopPreferences,
    pages,
    snapshot: hilosNotificationPreferencesSnapshot(scopes),
    session(socket: Socket, id: number): void {
      socket.push(SIGNAL_HANDSHAKE_RESPONSE, {
        data: { accessLossReason: null, accountStanding: null },
        entities: { currentUser: { id } },
      })
      expect(sessionUserId(scopes).get()).toBe(id)
    },
    answer(
      socket: Socket,
      person: number,
      section?: HilosNotificationPreferencesSection,
    ): void {
      socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
        page,
        payload: {
          data: section && {
            [PROFILE_NOTIFICATION_PREFERENCES_SECTION]: section,
          },
          lists: {
            [HILOS_PROFILE_IDENTITIES_LIST]: {
              items: [{ itemKey: person, slots: {} }],
            },
          },
        },
      })
    },
    stop(): void {
      stopPreferences()
      stopSession()
      stopTurns()
      pages.unsubscribe()
      connection.close()
    },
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
      userId: 1,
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

  it.each([undefined, null, 0, -1, 1.5, '1'])(
    'requires a positive integer owner instead of %j',
    (userId) => {
      expect(
        notificationPreferencesSectionSchema.safeParse({
          ...sampleSection(),
          userId,
        }).success,
      ).toBe(false)
    },
  )

  it('parses optional address metadata, including a null address', () => {
    const parsed = notificationPreferencesSectionSchema.parse({
      userId: 1,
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
        userId: 1,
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
        userId: 1,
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
      userId: 1,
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
      userId: 1,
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
    function assertPage(text: string, userId: number, address: string | null) {
      const socket = new Socket()
      const binding = bindPreferencesPage(() => socket)
      const { scopes, store, session, snapshot, stop } = binding
      const head = createHilosProfileHeadStore(binding)
      const photoSection = scopes.pageDataSignal('profilePhoto')
      const secondFactorSection = scopes.pageDataSignal(
        PROFILE_SECOND_FACTOR_SECTION,
      )
      const addressSection = hilosNotificationAddressSection(scopes)
      const identity = pageIdentity(scopes)
      const page = HilosPages.PROFILE_NOTIFICATIONS

      try {
        socket.emit('open')
        session(socket, userId)
        socket.emit('message', { data: text })

        expect(snapshot.get()?.userId).toBe(userId)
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
      }
    }

    await readWireContract('page/hilos_profile_notifications.json').prove({
      'with-email': ({ text }) => assertPage(text, 1, 'person@example.test'),
      'without-email': ({ text }) => assertPage(text, 2, null),
    })
  })

  it('delivers both changed channel maps from their wire contract', async () => {
    const socket = new Socket()
    const { connection, store, session, answer, stop } = bindPreferencesPage(
      () => socket,
    )
    const received = vi.fn()
    try {
      socket.emit('open')
      session(socket, 1)
      answer(socket, 1, sampleSection())
      connection.on('projectSignal', received)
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
          const section = sampleSection()
          section.channels[0].hasAddress = false
          answer(socket, 1, section)
          received.mockClear()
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
    }
  })

  it('mounts after both profile keys arrived and waits for a fresh section on return', () => {
    const socket = new Socket()
    const binding = bindPreferencesPage(() => socket)
    const { scopes, store, session, answer, stopPreferences, stop } = binding
    stopPreferences()
    const section = sampleSection(2)
    section.channels[0].address = 'second@example.test'

    try {
      socket.emit('open')
      session(socket, 1)
      answer(socket, 1, sampleSection())
      session(socket, 2)
      answer(socket, 2)
      answer(socket, 2, section)
      expect(
        scopes.pageListSignal(HILOS_PROFILE_IDENTITIES_LIST).get(),
      ).toHaveLength(2)

      const unmount = startHilosNotificationPreferences(binding, store)
      try {
        expect(store.channels.get()).toEqual(section.channels)
        session(socket, 1)
        expect(store.channels.get()).toEqual([])
        session(socket, 2)
        expect(store.channels.get()).toEqual([])
        answer(socket, 2)
        expect(store.channels.get()).toEqual([])
        answer(socket, 2, section)
        expect(store.channels.get()).toEqual(section.channels)
      } finally {
        unmount()
      }
    } finally {
      stop()
    }
  })

  it('retires the section through account changes without a mounted reader', () => {
    const socket = new Socket()
    const binding = bindPreferencesPage(() => socket)
    const { session, answer, snapshot, store, stopPreferences, stop } = binding
    try {
      socket.emit('open')
      session(socket, 1)
      answer(socket, 1, sampleSection())
      expect(snapshot.get()).toEqual(sampleSection())
      stopPreferences()
      session(socket, 2)
      session(socket, 1)
      const unmount = startHilosNotificationPreferences(binding, store)
      try {
        expect(snapshot.get()).toBeNull()
        expect(store.channels.get()).toEqual([])
        answer(socket, 1, sampleSection())
        expect(store.channels.get()).toEqual(sampleSection().channels)
        socket.push(SIGNAL_HANDSHAKE_RESPONSE, {
          data: { accessLossReason: null, accountStanding: null },
          entities: { currentUser: null },
        })
        expect(snapshot.get()).toBeNull()
        expect(store.channels.get()).toEqual([])
        session(socket, 1)
        expect(snapshot.get()).toBeNull()
      } finally {
        unmount()
      }
    } finally {
      stop()
    }
  })

  it('keeps an email toggle pending across a full response for the same subscription', () => {
    const socket = new Socket()
    const { store, session, answer, stop } = bindPreferencesPage(() => socket)
    const section = sampleSection()
    const email = section.channels[0]
    email.address = 'person@example.test'

    try {
      socket.emit('open')
      session(socket, 1)
      answer(socket, 1, section)
      expect(store.channels.get()[0].address).toBe('person@example.test')

      store.markPending('email')
      session(socket, 1)
      answer(socket, 1)
      socket.push(SIGNAL_TYPE_ACTION_SUCCESS, {
        action: NOTIFICATION_ACTION_CHANNEL_SET,
      })
      expect(store.pending.get().has('email')).toBe(true)
      email.address = 'new@example.test'
      email.allowed = false
      section.channels[1].hasAddress = true
      section.mandatoryNote = false
      answer(socket, 1, section)

      expect(store.channels.get()).toEqual(section.channels)
      expect(store.mandatoryNote.get()).toBe(false)
      expect(store.pending.get().has('email')).toBe(true)

      socket.push(NOTIFICATION_SIGNAL_PREFERENCES_CHANGED, {
        channels: { email: true },
      })
      expect(store.channels.get()[0]).toEqual({ ...email, allowed: true })
      expect(store.pending.get().has('email')).toBe(false)
    } finally {
      stop()
    }
  })

  it('settles an unanswered toggle when the same page is subscribed on a new socket', () => {
    vi.useFakeTimers()
    const first = new Socket()
    const second = new Socket()
    const createSocket = vi
      .fn()
      .mockReturnValueOnce(first)
      .mockReturnValueOnce(second)
    const { connection, scopes, store, session, answer, snapshot, stop } =
      bindPreferencesPage(createSocket)

    try {
      first.emit('open')
      session(first, 1)
      expect(first.send).toHaveBeenCalledExactlyOnceWith(
        expect.stringContaining(SIGNAL_TYPE_PAGE_SUBSCRIBE),
      )
      const section = sampleSection()
      answer(first, 1, section)
      const scope = scopes.page()
      store.markPending('email')

      first.emit('close')
      expect(connection.state).toBe('reconnecting')
      expect(store.pending.get().size).toBe(0)
      expect(store.channels.get()).toEqual([])
      expect(snapshot.get()).toBeNull()
      vi.advanceTimersByTime(DEFAULT_RECONNECT_OPTIONS.baseDelayMs)
      expect(createSocket).toHaveBeenCalledTimes(2)
      second.emit('open')
      expect(connection.state).toBe('connected')
      expect(second.send).not.toHaveBeenCalled()
      session(second, 1)
      expect(store.channels.get()).toEqual([])
      expect(snapshot.get()).toBeNull()
      expect(second.send).toHaveBeenCalledExactlyOnceWith(
        expect.stringContaining(SIGNAL_TYPE_PAGE_SUBSCRIBE),
      )
      section.channels[0].allowed = false
      section.channels[0].address = 'restored@example.test'
      section.mandatoryNote = false
      answer(second, 1, section)

      expect(scopes.page()).toBe(scope)
      expect(store.channels.get()).toEqual(section.channels)
      expect(store.mandatoryNote.get()).toBe(false)
      expect(store.pending.get().has('email')).toBe(false)
    } finally {
      stop()
      vi.useRealTimers()
    }
  })

  it.each(['before', 'after'] as const)(
    'settles the previous account toggle when the session answer arrives %s the page response',
    (order) => {
      const socket = new Socket()
      const { scopes, store, session, answer, snapshot, stop } =
        bindPreferencesPage(() => socket)

      try {
        socket.emit('open')
        session(socket, 1)
        const section = sampleSection()
        answer(socket, 1, section)
        expect(store.channels.get()).toEqual(section.channels)
        const scope = scopes.page()
        store.markPending('email')

        section.userId = 2
        section.channels[0].address = 'another@example.test'
        section.channels[0].allowed = false
        section.mandatoryNote = false
        if (order === 'before') {
          session(socket, 2)
          expect(
            store.channels
              .get()
              .some(
                (row) =>
                  row.hasAddress && !store.pending.get().has(row.channel),
              ),
          ).toBe(false)
          answer(socket, 2)
          socket.push(SIGNAL_TYPE_ACTION_SUCCESS, {
            action: NOTIFICATION_ACTION_CHANNEL_SET,
          })
          expect(snapshot.get()).toBeNull()
          expect(store.channels.get()).toEqual([])
        }
        answer(socket, 2, section)
        if (order === 'after') {
          expect(snapshot.get()).toBeNull()
          expect(store.channels.get()).toEqual([])
          session(socket, 2)
        }

        expect(scopes.page()).toBe(scope)
        expect(snapshot.get()).toEqual(section)
        expect(store.channels.get()).toEqual(section.channels)
        expect(store.mandatoryNote.get()).toBe(false)
        expect(store.pending.get().has('email')).toBe(false)
      } finally {
        stop()
      }
    },
  )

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

  it('keeps the accepted snapshot for another mount and releases the previous listeners', () => {
    const socket = new Socket()
    const binding = bindPreferencesPage(() => socket)
    const { store, answer, session, stop, stopPreferences, snapshot } = binding
    try {
      socket.emit('open')
      session(socket, 1)
      const section = sampleSection()
      answer(socket, 1, section)
      expect(describeHilosNotificationChannels(store.channels.get())).toBe(
        'Email is on',
      )
      socket.push(NOTIFICATION_SIGNAL_PREFERENCES_CHANGED, {
        channels: { email: false },
      })
      expect(describeHilosNotificationChannels(store.channels.get())).toBe(
        'All channels are off',
      )
      section.channels[0].address = 'new@example.test'
      answer(socket, 1, section)
      expect(store.channels.get()).toEqual(section.channels)
      store.markPending('email')
      stopPreferences()
      expect(store.channels.get()).toEqual([])
      expect(store.pending.get().size).toBe(0)
      expect(snapshot.get()).toEqual(section)

      const remounted = createHilosNotificationPreferencesStore()
      remounted.markPending('email')
      const unmount = startHilosNotificationPreferences(binding, remounted)
      try {
        expect(remounted.channels.get()).toEqual(section.channels)
        expect(remounted.pending.get().size).toBe(0)
        store.markPending('email')
        socket.push(NOTIFICATION_SIGNAL_PREFERENCES_CHANGED, {
          channels: { email: false },
        })
        expect(remounted.channels.get()[0].allowed).toBe(false)
        expect(store.pending.get().has('email')).toBe(true)
        answer(socket, 1, section)
        expect(store.channels.get()).toEqual([])
        expect(remounted.channels.get()).toEqual(section.channels)
      } finally {
        unmount()
      }
    } finally {
      stop()
    }
  })

  it('publishes only a section applied by the active page binding', () => {
    const socket = new Socket()
    const { connection, scopes, session, answer, snapshot, stop } =
      bindPreferencesPage(() => socket)
    const page = HilosPages.PROFILE_NOTIFICATIONS
    try {
      socket.emit('open')
      session(socket, 1)
      answer(socket, 1, sampleSection())
      expect(snapshot.get()).toEqual(sampleSection())

      let omit = true
      const replacement = bindPageScope(connection, scopes, {
        pageResponseMatchers: new Map([
          [
            page,
            () =>
              omit
                ? { omitData: [PROFILE_NOTIFICATION_PREFERENCES_SECTION] }
                : true,
          ],
        ]),
      })
      try {
        expect(snapshot.get()).toBeNull()
        replacement.subscribe(page)
        answer(socket, 1, sampleSection())
        expect(snapshot.get()).toBeNull()
        omit = false
        answer(socket, 1, sampleSection())
        expect(snapshot.get()).toEqual(sampleSection())
        socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
          page,
          payload: {
            data: {
              [PROFILE_NOTIFICATION_PREFERENCES_SECTION]: {
                channels: [],
                mandatoryNote: false,
              },
            },
          },
        })
        expect(snapshot.get()).toBeNull()
      } finally {
        replacement.unsubscribe()
      }
    } finally {
      stop()
    }
  })

  it('distinguishes no answer, a push channel, an empty section and a refused page', () => {
    const socket = new Socket()
    const { pages, snapshot, store, session, answer, stop } =
      bindPreferencesPage(() => socket)
    const page = HilosPages.PROFILE_NOTIFICATIONS
    try {
      socket.emit('open')
      session(socket, 1)
      answer(socket, 1)
      expect(snapshot.get()).toBeNull()
      const section = sampleSection()
      section.channels.push({
        channel: 'push',
        label: 'Push',
        allowed: true,
        hasAddress: true,
        config: { vapid_public: 'public' },
      })
      answer(socket, 1, section)
      expect(profilePushChannel(snapshot.get()!.channels)?.vapidPublicKey).toBe(
        'public',
      )
      store.markPending('email')
      pages.subscribe(page)
      expect(snapshot.get()).toBeNull()
      expect(store.channels.get()).toEqual([])
      expect(store.pending.get().size).toBe(0)
      expect(store.mandatoryNote.get()).toBe(false)
      const empty = { userId: 1, channels: [], mandatoryNote: false }
      answer(socket, 1, empty)
      expect(snapshot.get()).toEqual(empty)
      expect(profilePushChannel(snapshot.get()!.channels)).toBeNull()
      answer(socket, 1, sampleSection())
      expect(store.channels.get()).toEqual(sampleSection().channels)
      store.markPending('email')
      socket.push(SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR, {
        page,
        httpCode: 403,
        errorCode: 'denied',
        title: 'Forbidden',
        message: 'Access denied',
      })
      expect(snapshot.get()).toBeNull()
      expect(store.channels.get()).toEqual([])
      expect(store.pending.get().size).toBe(0)
      answer(socket, 1)
      expect(snapshot.get()).toBeNull()
      answer(socket, 1, section)
      expect(snapshot.get()).toEqual(section)
      store.markPending('email')
      pages.unsubscribe()
      expect(snapshot.get()).toBeNull()
      expect(store.channels.get()).toEqual([])
      expect(store.pending.get().size).toBe(0)
      expect(store.mandatoryNote.get()).toBe(false)
    } finally {
      stop()
    }
  })

  it('ends a pending toggle on rotation even while the socket waits for an action reply', () => {
    const first = new Socket()
    const second = new Socket()
    const { connection, snapshot, store, session, answer, stop } =
      bindPreferencesPage(
        vi.fn().mockReturnValueOnce(first).mockReturnValueOnce(second),
      )
    try {
      first.emit('open')
      first.push(SIGNAL_TYPE_HANDSHAKE, {
        build: 'dev',
        sessionCookieName: 'session',
      })
      session(first, 1)
      answer(first, 1, sampleSection())
      store.markPending('email')
      connection.sendAction(
        NOTIFICATION_ACTION_CHANNEL_SET,
        { channel: 'email', enabled: false },
        'toggle',
      )
      first.push(SIGNAL_TYPE_SESSION_ROTATE, {
        ticket: 'a1b2c3d4e5f60718293a4b5c6d7e8f90',
      })
      expect(connection.state).toBe('connected')
      expect(store.pending.get().size).toBe(0)
      first.emit('message', {
        data: JSON.stringify({
          type: SIGNAL_TYPE_ACTION_SUCCESS,
          data: { action: NOTIFICATION_ACTION_CHANNEL_SET },
          requestId: 'toggle',
          outcome: 'success',
        }),
      })
      expect(snapshot.get()).toBeNull()
      second.emit('open')
      session(second, 1)
      expect(snapshot.get()).toBeNull()
      answer(second, 1, sampleSection())
      expect(snapshot.get()).toEqual(sampleSection())
    } finally {
      stop()
    }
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
