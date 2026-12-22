// Covers the profile's second-factor section (HIL-494): the section read off
// the wire with its absolute server moments, the store that takes it from the
// page and from the person's group, the administrator's policy frame laid over
// an older section and not over a newer one, the view the section is drawn in
// once the factor is turned off for everyone (HIL-1303), and the profile
// actions with the replies they read — including the empty reply a PHP array
// with nothing in it becomes.
import {
  afterEach,
  beforeEach,
  describe,
  expect,
  it,
  onTestFinished,
  vi,
} from 'vitest'
import {
  ActionError,
  createHilosSecondFactorRemoveWindow,
  createHilosSecondFactorResetRequestWindow,
  createSignal,
  HILOS_SECOND_FACTOR_DELETE_COPY,
  type ActionHandle,
  type HilosSecondFactorState,
  type HilosSecondFactorView,
} from '../../src/base/index.js'
import {
  createHilosSecondFactorActions,
  createHilosSecondFactorStore,
  readHilosSecondFactorState,
  SIGNAL_SECOND_FACTOR_STATE,
} from '../../src/profile/secondFactor.js'
import { type ActionLifecycle } from '../../src/connection/actionLifecycle.js'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import { deferred, Socket } from '../status/fixtures.js'
import { type HilosConnection } from '../../src/connection/HilosConnection.js'
import { type ProjectSignal } from '../../src/protocol/parseSignal.js'
import { applyServerTime } from '../../src/session/serverClock.js'
import {
  bindSessionScope,
  SIGNAL_SECOND_FACTOR_POLICY,
} from '../../src/session/sessionScope.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import {
  sessionActionProof,
  type SessionActionSender,
} from '../wireContract/sessionActionProof.js'
import { readWireContract } from '../wireContract/wireContract.js'

/** A browser clock parked at a known moment. */
const LOCAL_NOW = 1_700_000_000_000

/** How far ahead of this browser the server's clock runs, in ms. */
const SERVER_DRIFT_MS = 45_000

/** A section as the backend sends it, its moments on the server's scale. */
function wireSection(overrides: Record<string, unknown> = {}) {
  return {
    enabled: true,
    authenticators: [
      {
        id: 7,
        label: 'Work phone',
        createdAt: LOCAL_NOW + SERVER_DRIFT_MS,
        lastUsedAt: null,
      },
    ],
    backupCodesLeft: 9,
    backupCodesTotal: 10,
    required: false,
    resetWait: {
      days: 8,
      pendingDays: 2,
      pendingFrom: LOCAL_NOW + SERVER_DRIFT_MS + 1_000,
      defaultDays: 8,
      minDays: 1,
      maxDays: 30,
    },
    reset: {
      requestedAt: LOCAL_NOW + SERVER_DRIFT_MS,
      effectiveAt: LOCAL_NOW + SERVER_DRIFT_MS + 5_000,
    },
    ...overrides,
  }
}

/** A connection double that replays project signals to its listeners. */
function fakeConnection() {
  const listeners: Array<(signal: ProjectSignal) => void> = []

  return {
    on(event: string, listener: (payload: never) => void): () => void {
      if (event !== 'projectSignal') {
        return () => {}
      }
      const typed = listener as (signal: ProjectSignal) => void
      listeners.push(typed)

      return () => {
        listeners.splice(listeners.indexOf(typed), 1)
      }
    },
    emit(type: string, data: unknown): void {
      const signal = { kind: 'project', type, data } as unknown as ProjectSignal
      for (const listener of [...listeners]) {
        listener(signal)
      }
    },
    listenerCount(): number {
      return listeners.length
    },
  }
}

/** A store over a fake connection whose session scope takes the policy frame. */
function storeSetup() {
  const connection = fakeConnection()
  const scopes = new ScopeManager()
  bindSessionScope(connection as unknown as HilosConnection, scopes)
  const store = createHilosSecondFactorStore({
    connection: connection as unknown as HilosConnection,
    scopes,
    actions: {} as ActionLifecycle,
  })

  return { connection, store }
}

const POLICY = {
  enabled: true,
  required: 'none',
  trustDays: 30,
  backupCodes: 10,
  resetWaitDefaultDays: 8,
  resetWaitMinDays: 1,
  resetWaitMaxDays: 30,
}

beforeEach(() => {
  applyServerTime(Date.now() + SERVER_DRIFT_MS)
})

afterEach(() => {
  applyServerTime(Date.now())
})

describe('readHilosSecondFactorState', () => {
  it('preserves every absolute server moment of the section', () => {
    vi.useFakeTimers()
    vi.setSystemTime(LOCAL_NOW)
    try {
      applyServerTime(LOCAL_NOW + SERVER_DRIFT_MS)
      const state = readHilosSecondFactorState(wireSection())

      expect(state?.authenticators).toStrictEqual([
        {
          id: 7,
          label: 'Work phone',
          createdAt: LOCAL_NOW + SERVER_DRIFT_MS,
          lastUsedAt: null,
        },
      ])
      expect(state?.resetWait.pendingFrom).toBe(
        LOCAL_NOW + SERVER_DRIFT_MS + 1_000,
      )
      expect(state?.reset).toStrictEqual({
        requestedAt: LOCAL_NOW + SERVER_DRIFT_MS,
        effectiveAt: LOCAL_NOW + SERVER_DRIFT_MS + 5_000,
      })
    } finally {
      vi.useRealTimers()
    }
  })

  it('refuses half a section rather than draw a factor that is not there', () => {
    expect(readHilosSecondFactorState(null)).toBeNull()
    expect(
      readHilosSecondFactorState(wireSection({ resetWait: undefined })),
    ).toBeNull()
    expect(
      readHilosSecondFactorState(
        wireSection({ authenticators: [{ id: 'seven' }] }),
      ),
    ).toBeNull()
    expect(
      readHilosSecondFactorState(wireSection({ enabled: undefined })),
    ).toBeNull()
  })

  it('reads whether the factor exists in the installation', () => {
    expect(readHilosSecondFactorState(wireSection())?.enabled).toBe(true)
    expect(
      readHilosSecondFactorState(wireSection({ enabled: false }))?.enabled,
    ).toBe(false)
  })
})

describe('the section store', () => {
  it('takes the section from the page and then from the frames of the group', () => {
    const { connection, store } = storeSetup()
    expect(store.state.get()).toBeNull()

    store.applyState(wireSection())
    expect(store.state.get()?.backupCodesLeft).toBe(9)

    store.start()
    connection.emit(
      SIGNAL_SECOND_FACTOR_STATE,
      wireSection({ backupCodesLeft: 8 }),
    )
    expect(store.state.get()?.backupCodesLeft).toBe(8)

    store.dispose()
    expect(store.state.get()).toBeNull()
    connection.emit(SIGNAL_SECOND_FACTOR_STATE, wireSection())
    expect(store.state.get()).toBeNull()
  })

  it('takes the section the page subscription put in the page data', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    const store = createHilosSecondFactorStore({
      connection: connection as unknown as HilosConnection,
      scopes,
      actions: {} as ActionLifecycle,
    })
    scopes
      .openPage('hilos_profile_security')
      .data.set('secondFactor', wireSection({ backupCodesLeft: 4 }))
    store.start()

    expect(store.state.get()?.backupCodesLeft).toBe(4)

    scopes.page()?.data.set('secondFactor', wireSection({ backupCodesLeft: 3 }))
    expect(store.state.get()?.backupCodesLeft).toBe(3)
    store.dispose()
  })

  it('keeps one listener however often it is started', () => {
    const { connection, store } = storeSetup()
    const before = connection.listenerCount()
    store.start()
    store.start()

    expect(connection.listenerCount()).toBe(before + 1)
    store.dispose()
    expect(connection.listenerCount()).toBe(before)
  })

  it('ignores a copy that is not a section', () => {
    const { store } = storeSetup()
    store.applyState(wireSection())
    store.applyState({ broken: true })

    expect(store.state.get()?.backupCodesLeft).toBe(9)
  })

  it('lays a newer policy frame over the section, and not the one it was sent under', () => {
    const { connection, store } = storeSetup()
    connection.emit(SIGNAL_SECOND_FACTOR_POLICY, POLICY)
    store.applyState(wireSection())
    // The frame that stood when the section came is what it was computed under.
    expect(store.state.get()?.resetWait.minDays).toBe(1)

    connection.emit(SIGNAL_SECOND_FACTOR_POLICY, {
      ...POLICY,
      required: 'everyone',
      resetWaitMinDays: 3,
      resetWaitMaxDays: 20,
    })
    expect(store.state.get()).toMatchObject({
      required: true,
      resetWait: { days: 8, minDays: 3, maxDays: 20 },
    })

    // A new copy of the section is the server's word again.
    store.applyState(wireSection())
    expect(store.state.get()).toMatchObject({
      required: false,
      resetWait: { minDays: 1 },
    })
  })

  it('leaves "required" to the next section when the policy turns on who the administrators are', () => {
    const { connection, store } = storeSetup()
    store.applyState(wireSection({ required: true }))

    connection.emit(SIGNAL_SECOND_FACTOR_POLICY, {
      ...POLICY,
      required: 'admins',
    })
    expect(store.state.get()?.required).toBe(true)

    connection.emit(SIGNAL_SECOND_FACTOR_POLICY, { ...POLICY })
    expect(store.state.get()?.required).toBe(false)
  })
})

describe('the view of the section (HIL-1303)', () => {
  it('has none before the first copy and draws the section whole while the factor is on', () => {
    const { store } = storeSetup()
    expect(store.view.get()).toBeNull()

    store.applyState(wireSection())
    expect(store.view.get()).toBe('full')
  })

  it('says only "turned off" for a section sent with the factor off', () => {
    const { store } = storeSetup()
    store.applyState(wireSection({ enabled: false }))

    expect(store.view.get()).toBe('turnedOff')
    expect(store.state.get()?.authenticators).toHaveLength(1)
  })

  it('follows a newer policy frame off and back on, with no new copy of the section', () => {
    const { connection, store } = storeSetup()
    connection.emit(SIGNAL_SECOND_FACTOR_POLICY, POLICY)
    store.applyState(wireSection())

    connection.emit(SIGNAL_SECOND_FACTOR_POLICY, { ...POLICY, enabled: false })
    expect(store.state.get()?.enabled).toBe(false)
    expect(store.view.get()).toBe('turnedOff')

    connection.emit(SIGNAL_SECOND_FACTOR_POLICY, { ...POLICY })
    expect(store.view.get()).toBe('full')
  })

  it('takes the section, not the frame it was sent under, as the word on the factor', () => {
    const { connection, store } = storeSetup()
    connection.emit(SIGNAL_SECOND_FACTOR_POLICY, { ...POLICY, enabled: false })
    // Sent after the frame: computed with the factor back on.
    store.applyState(wireSection())

    expect(store.view.get()).toBe('full')
  })
})

describe('the profile actions', () => {
  /**
   * A lifecycle recording every dispatch and answering each with the given
   * reply, validated by the schema the caller hands it.
   *
   * @param wire The reply as the backend sends it.
   */
  function recordingLifecycle(wire: unknown) {
    const sent: Array<{ name: string; payload: unknown }> = []
    const actions = {
      dispatch: (
        name: string,
        payload: unknown,
        options: { replySchema?: { parse(value: unknown): unknown } } = {},
      ) => {
        sent.push({ name, payload })

        return {
          done: Promise.resolve({
            reply:
              options.replySchema === undefined
                ? wire
                : options.replySchema.parse(wire),
          }),
        }
      },
    } as unknown as ActionLifecycle

    return { actions, sent }
  }

  it('sends each action with its proof under the keys the server reads', async () => {
    const { actions, sent } = recordingLifecycle([])
    const profile = createHilosSecondFactorActions({ actions })
    const proof = { code: '123456', backupCode: false }

    await profile.enrollConfirm(7, '654321', 'Work phone').done
    await profile.remove(7, proof).done
    await profile.setResetWait(5).done
    await profile.requestReset().done
    await profile.cancelReset().done

    expect(sent).toStrictEqual([
      {
        name: 'profile_second_factor_enroll_confirm',
        payload: { authenticatorId: 7, code: '654321', label: 'Work phone' },
      },
      {
        name: 'profile_second_factor_remove',
        payload: {
          authenticatorId: 7,
          proofCode: '123456',
          proofBackup: false,
        },
      },
      { name: 'profile_second_factor_reset_wait_set', payload: { days: 5 } },
      { name: 'profile_second_factor_reset_request', payload: {} },
      { name: 'profile_second_factor_reset_cancel', payload: {} },
    ])
  })
})

it.each([-300_000, 300_000])(
  'preserves all scalar moments from the initial slot and a frame with drift %i',
  (drift) => {
    applyServerTime(Date.now() + drift)
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    const raw = wireSection({
      authenticators: [
        { id: 7, label: 'Phone', createdAt: 1000, lastUsedAt: 2000 },
      ],
    })
    scopes.openPage('hilos_profile_security').data.set('secondFactor', raw)
    const store = createHilosSecondFactorStore({
      connection: connection as unknown as HilosConnection,
      scopes,
      actions: {} as ActionLifecycle,
    })
    store.start()
    expect(store.state.get()?.authenticators).toEqual([
      { id: 7, label: 'Phone', createdAt: 1000, lastUsedAt: 2000 },
    ])
    expect(store.state.get()?.resetWait.pendingFrom).toBe(1_700_000_046_000)
    expect(store.state.get()?.reset).toEqual({
      requestedAt: 1_700_000_045_000,
      effectiveAt: 1_700_000_050_000,
    })
    connection.emit(SIGNAL_SECOND_FACTOR_STATE, {
      ...raw,
      reset: { requestedAt: 3000, effectiveAt: 4000 },
    })
    expect(store.state.get()?.reset).toEqual({
      requestedAt: 3000,
      effectiveAt: 4000,
    })
    store.dispose()
  },
)

describe('profile second-factor wire contracts', () => {
  const backup = { code: 'abcde-fghjk', backupCode: true }
  const backupCodes = ['xyz23-45678', 'pqrst-vwxyz']

  function turnedOff(send: SessionActionSender, action: string) {
    return sessionActionProof(send, {
      action,
      reason: 'Two-step verification is turned off by your administrator',
      errorCode: undefined,
    })
  }

  it('starts the first app and sends proof for a further app', async () => {
    const first: SessionActionSender = ({ actions }) =>
      createHilosSecondFactorActions({ actions }).enrollStart(null)
    const further: SessionActionSender = ({ actions }) =>
      createHilosSecondFactorActions({ actions }).enrollStart(backup)

    await readWireContract(
      'action/profile_second_factor_enroll_start.json',
    ).prove({
      'first-request': sessionActionProof(first),
      'further-request': sessionActionProof(further),
      started: sessionActionProof(first, {
        reply: {
          authenticatorId: 7,
          secret: 'JBSWY3DPEHPK3PXP',
          otpauthUri:
            'otpauth://totp/Example:Phone?secret=JBSWY3DPEHPK3PXP&issuer=Example',
        },
      }),
      'turned-off': turnedOff(first, 'profile_second_factor_enroll_start'),
    })
  })

  it('confirms an app and reads backup codes only for the first', async () => {
    const confirm: SessionActionSender = ({ actions }) =>
      createHilosSecondFactorActions({ actions }).enrollConfirm(
        7,
        '123456',
        'Work phone',
      )

    await readWireContract(
      'action/profile_second_factor_enroll_confirm.json',
    ).prove({
      request: sessionActionProof(confirm),
      'first-app': sessionActionProof(confirm, { reply: { backupCodes } }),
      'further-app': sessionActionProof(confirm, { reply: {} }),
      'turned-off': turnedOff(confirm, 'profile_second_factor_enroll_confirm'),
    })
  })

  it('acknowledges removal without returning profile state', async () => {
    const remove: SessionActionSender = ({ actions }) =>
      createHilosSecondFactorActions({ actions }).remove(7, backup)

    await readWireContract('action/profile_second_factor_remove.json').prove({
      request: sessionActionProof(remove),
      removed: sessionActionProof(remove, 'accepted'),
      'turned-off': turnedOff(remove, 'profile_second_factor_remove'),
    })
  })

  it('lists both spent and available codes', async () => {
    const show: SessionActionSender = ({ actions }) =>
      createHilosSecondFactorActions({ actions }).showCodes(backup)

    await readWireContract(
      'action/profile_second_factor_codes_show.json',
    ).prove({
      request: sessionActionProof(show),
      listed: sessionActionProof(show, {
        reply: {
          codes: [
            { code: 'abcde-fghjk', used: true },
            { code: 'mnpqr-stuvw', used: false },
          ],
        },
      }),
      'turned-off': turnedOff(show, 'profile_second_factor_codes_show'),
    })
  })

  it('receives the renewed set of backup codes', async () => {
    const renew: SessionActionSender = ({ actions }) =>
      createHilosSecondFactorActions({ actions }).renewCodes(backup)

    await readWireContract(
      'action/profile_second_factor_codes_renew.json',
    ).prove({
      request: sessionActionProof(renew),
      renewed: sessionActionProof(renew, { reply: { backupCodes } }),
      'turned-off': turnedOff(renew, 'profile_second_factor_codes_renew'),
    })
  })
})

describe('profile reset wire contracts', () => {
  it('sets the wait and reports the current bounds', async () => {
    const setWait =
      (days: number): SessionActionSender =>
      ({ actions }) =>
        createHilosSecondFactorActions({ actions }).setResetWait(days)
    await readWireContract(
      'action/profile_second_factor_reset_wait_set.json',
    ).prove({
      request: sessionActionProof(setWait(20)),
      saved: sessionActionProof(setWait(20), 'accepted'),
      'outside-bounds': sessionActionProof(setWait(31), {
        action: 'profile_second_factor_reset_wait_set',
        reason: 'Choose a wait from 1 to 30 days',
        errorCode: undefined,
      }),
    })
  })

  it('requests a reset and receives its acknowledgement', async () => {
    const request: SessionActionSender = ({ actions }) =>
      createHilosSecondFactorActions({ actions }).requestReset()
    await readWireContract(
      'action/profile_second_factor_reset_request.json',
    ).prove({
      request: sessionActionProof(request),
      requested: sessionActionProof(request, 'accepted'),
    })
  })

  it('cancels the scheduled reset', async () => {
    const cancel: SessionActionSender = ({ actions }) =>
      createHilosSecondFactorActions({ actions }).cancelReset()
    await readWireContract(
      'action/profile_second_factor_reset_cancel.json',
    ).prove({
      request: sessionActionProof(cancel),
      canceled: sessionActionProof(cancel, 'accepted'),
    })
  })

  it('updates the section from empty and scheduled state frames', async () => {
    const socket = new Socket()
    const { actions, connection } = createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
    })
    const store = createHilosSecondFactorStore({
      actions,
      connection,
      scopes: new ScopeManager(),
    })
    const empty = {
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
    }
    store.start()
    connection.connect()
    socket.emit('open')
    try {
      await readWireContract('frame/hilos_second_factor_state.json').prove({
        empty: (sample) => {
          socket.emit('message', { data: sample.text })
          expect(store.state.get()).toStrictEqual(empty)
        },
        scheduled: (sample) => {
          socket.emit('message', { data: sample.text })
          expect(store.state.get()).toStrictEqual({
            ...empty,
            authenticators: [
              {
                id: 1,
                label: 'Phone',
                createdAt: 1800000000000,
                lastUsedAt: null,
              },
            ],
            backupCodesLeft: 2,
            backupCodesTotal: 2,
            resetWait: {
              ...empty.resetWait,
              pendingDays: 3,
              pendingFrom: 1800691200000,
            },
            reset: { requestedAt: 1800000000000, effectiveAt: 1800691200000 },
          })
        },
      })
    } finally {
      store.dispose()
      connection.close()
    }
  })
})

describe('second-factor deletion confirmations', () => {
  afterEach(() => vi.restoreAllMocks())

  function setup() {
    const initial = readHilosSecondFactorState(wireSection({ reset: null }))!
    const [app] = initial.authenticators
    const state = createSignal<HilosSecondFactorState | null>(initial)
    const view = createSignal<HilosSecondFactorView | null>('full')
    const { actions } = createHilosConnection({ url: 'ws://test/ws' })
    const dispatch = vi.spyOn(actions, 'dispatch')
    const context = { actions, scopes: new ScopeManager() }
    const remove = createHilosSecondFactorRemoveWindow(context, { state, view })
    const reset = createHilosSecondFactorResetRequestWindow(context, {
      state,
      view,
    })
    remove.start()
    reset.start()
    onTestFinished(() => {
      remove.dispose()
      reset.dispose()
    })
    return { initial, app, state, view, remove, reset, dispatch }
  }

  it('pauses both confirmations while the section is unknown', () => {
    const { initial, app, state, remove, reset } = setup()
    state.set(null)
    expect(remove.open(app.id)).toBe(false)
    expect(reset.open()).toBe(false)
    state.set(initial)
    expect(remove.open(app.id)).toBe(true)
    expect(reset.open()).toBe(true)
    state.set(null)
    for (const window of [remove, reset]) {
      expect(window.openState.get()).toBe(true)
      expect(window.submitAvailable.get()).toBe(false)
      expect(window.notice.get()).toBeNull()
    }
    state.set(initial)
    expect(remove.submitAvailable.get()).toBe(true)
    expect(reset.submitAvailable.get()).toBe(true)
  })

  it('keeps confirmations open and withdraws both offers when two-step verification is turned off', () => {
    const { app, view, remove, reset } = setup()
    remove.open(app.id)
    reset.open()
    view.set('turnedOff')
    expect(remove.openState.get()).toBe(true)
    expect(remove.notice.get()).toEqual({
      kind: 'deleted',
      text: HILOS_SECOND_FACTOR_DELETE_COPY.removeDeleted,
    })
    expect(reset.openState.get()).toBe(true)
    expect(reset.notice.get()).toEqual({
      kind: 'deleted',
      text: HILOS_SECOND_FACTOR_DELETE_COPY.resetDeleted,
    })
    expect(remove.open(app.id)).toBe(false)
    expect(reset.open()).toBe(false)
  })

  it('withdraws removal of a required last app, and of a missing app', () => {
    const { initial, app, state, remove } = setup()
    remove.open(app.id)
    state.set({ ...initial, required: true })
    expect(remove.notice.get()?.kind).toBe('deleted')
    expect(remove.open(app.id)).toBe(false)
    state.set({
      ...initial,
      required: true,
      authenticators: [app, { ...app, id: app.id + 1 }],
    })
    expect(remove.open(app.id)).toBe(true)
    state.set({ ...initial, authenticators: [] })
    expect(remove.openState.get()).toBe(true)
    expect(remove.notice.get()?.kind).toBe('deleted')
    expect(remove.submitAvailable.get()).toBe(false)
  })

  it.each(['label', 'removingLast'] as const)(
    'holds the app snapshot when %s changes',
    (field) => {
      const { initial, app, state, remove } = setup()
      remove.open(app.id)
      state.set({
        ...initial,
        authenticators:
          field === 'label'
            ? [{ ...app, label: 'New phone' }]
            : [app, { ...app, id: app.id + 1 }],
      })
      expect(remove.target.get()).toEqual({
        id: app.id,
        label: app.label,
        removingLast: true,
      })
      expect(remove.notice.get()).toEqual({
        kind: 'conflict',
        text: HILOS_SECOND_FACTOR_DELETE_COPY.removeChanged,
      })
      state.set(initial)
      expect(remove.submitAvailable.get()).toBe(false)
      expect(remove.open(app.id)).toBe(true)
      expect(remove.submitAvailable.get()).toBe(true)
    },
  )

  it('withdraws a delayed removal request when a reset stands or when no apps remain', () => {
    const { initial, state, reset } = setup()
    reset.open()
    state.set({
      ...initial,
      reset: {
        requestedAt: LOCAL_NOW,
        effectiveAt: LOCAL_NOW + SERVER_DRIFT_MS,
      },
    })
    expect(reset.openState.get()).toBe(true)
    expect(reset.notice.get()?.kind).toBe('deleted')
    expect(reset.open()).toBe(false)
    state.set(initial)
    reset.open()
    state.set({ ...initial, authenticators: [] })
    expect(reset.openState.get()).toBe(true)
    expect(reset.notice.get()?.kind).toBe('deleted')
    expect(reset.open()).toBe(false)
  })

  it('keeps the original wait and opening time once the wait changes', () => {
    const { initial, state, reset } = setup()
    vi.spyOn(Date, 'now').mockReturnValue(LOCAL_NOW)
    reset.open()
    vi.mocked(Date.now).mockReturnValue(LOCAL_NOW + SERVER_DRIFT_MS)
    state.set({
      ...initial,
      resetWait: { ...initial.resetWait, days: initial.resetWait.days + 1 },
    })
    expect(reset.target.get()).toEqual({
      waitDays: initial.resetWait.days,
      openedAt: LOCAL_NOW,
    })
    expect(reset.notice.get()).toEqual({
      kind: 'conflict',
      text: HILOS_SECOND_FACTOR_DELETE_COPY.resetChanged,
    })
    state.set(initial)
    expect(reset.submitAvailable.get()).toBe(false)
    expect(reset.open()).toBe(true)
    expect(reset.target.get()?.openedAt).toBe(LOCAL_NOW + SERVER_DRIFT_MS)
    expect(reset.submitAvailable.get()).toBe(true)
  })

  it.each([
    { kind: 'remove', success: true },
    { kind: 'remove', success: false },
    { kind: 'reset', success: true },
    { kind: 'reset', success: false },
  ])(
    'holds the $kind echo through success=$success',
    async ({ kind, success }) => {
      const { initial, app, state, remove, reset, dispatch } = setup()
      const removing = kind === 'remove'
      const window = removing ? remove : reset
      const action = removing
        ? 'profile_second_factor_remove'
        : 'profile_second_factor_reset_request'
      const proof = { code: '123456', backupCode: false }
      const answer = deferred<boolean>()
      const refusal = new ActionError(
        action,
        'fail',
        'The second factor could not be changed.',
      )
      dispatch.mockReturnValue({
        requestId: kind,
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
      window.open(app.id)
      const submission = removing
        ? remove.submit(proof, run)
        : reset.submit(run)

      expect(dispatch).toHaveBeenCalledExactlyOnceWith(
        action,
        removing
          ? {
              authenticatorId: app.id,
              proofCode: proof.code,
              proofBackup: proof.backupCode,
            }
          : {},
      )
      state.set(
        removing
          ? { ...initial, authenticators: [] }
          : {
              ...initial,
              reset: {
                requestedAt: LOCAL_NOW,
                effectiveAt: LOCAL_NOW + SERVER_DRIFT_MS,
              },
            },
      )
      expect(window.openState.get()).toBe(true)
      expect(window.saving.get()).toBe(true)
      expect(window.submitAvailable.get()).toBe(true)
      expect(window.notice.get()).toBeNull()

      answer.resolve(success)
      await submission
      expect(window.saving.get()).toBe(false)
      expect(window.openState.get()).toBe(!success)
      expect(window.notice.get()?.kind).toBe(success ? undefined : 'deleted')
    },
  )
})
