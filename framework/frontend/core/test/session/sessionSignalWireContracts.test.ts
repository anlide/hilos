import { expect, it, vi } from 'vitest'

import { createHilosUserStanding } from '../../src/admin/users/hilosUsers.js'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import { SIGNAL_ACCOUNT_STANDING_STATE } from '../../src/protocol/accountStandingSignals.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import {
  bindSessionScope,
  type CodeDelivery,
  type HilosAccountStanding,
  type ImpersonationPolicy,
  type SecondFactorPolicy,
  type ThemeSettings,
  sessionAuthMethods,
  sessionCodeDelivery,
  sessionEnabledAuthMethods,
  sessionImpersonationPolicy,
  sessionPasskeyAllowsUnproven,
  sessionSecondFactorPolicy,
  sessionThemeSettings,
  SIGNAL_AUTH_METHODS,
  SIGNAL_CODE_DELIVERY,
  SIGNAL_IMPERSONATION_POLICY,
  SIGNAL_SECOND_FACTOR_POLICY,
  SIGNAL_THEME_SETTINGS,
} from '../../src/session/sessionScope.js'
import { USER_ENTITY_TYPE } from '../../src/state/entity.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { Socket } from '../status/fixtures.js'
import { readWireContract } from '../wireContract/wireContract.js'

it('reads the account standing wire contract into the user card', async () => {
  const socket = new Socket()
  const { connection } = createHilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const scopes = new ScopeManager()
  const page = scopes.openPage(HilosPages.USER)
  page.tables.upsert('userDetail', 1137, {
    users: { type: USER_ENTITY_TYPE, id: 1137 },
  })
  const card = createHilosUserStanding({ connection, scopes })
  const received = vi.fn()
  connection.on('projectSignal', (signal) => received(signal.type, signal.data))
  card.start()
  connection.connect()
  socket.emit('open')

  const common = {
    blocked: false,
    frozen: false,
    lapsed: [],
    window: [],
    mergedInto: null,
    mergedIntoName: null,
  }

  function show(text: string, standing: HilosAccountStanding) {
    received.mockClear()
    socket.emit('message', { data: text })

    expect(received).toHaveBeenCalledExactlyOnceWith(
      SIGNAL_ACCOUNT_STANDING_STATE,
      {
        userId: 1137,
        accountStanding: standing,
        accountErasure: null,
        accountMerge: null,
        accountMergeAvailability: { reserved: false, available: true },
      },
    )
    expect(card.standing.get()).toEqual(standing)
    expect(card.erasure.get()).toBeNull()
    expect(card.merge.get()).toBeNull()
    expect(card.mergeAvailability.get()).toEqual({
      reserved: false,
      available: true,
    })
  }

  try {
    await readWireContract('frame/hilos_account_standing_state.json').prove({
      scheduled: (sample) =>
        show(sample.text, {
          ...common,
          shown: 'deletion_scheduled',
          deletionEffectiveAt: expect.any(Number),
          deletionGraceDays: 1,
        }),
      canceled: (sample) =>
        show(sample.text, {
          ...common,
          shown: 'none',
          deletionEffectiveAt: null,
          deletionGraceDays: null,
        }),
    })
  } finally {
    card.dispose()
    connection.close()
  }
})

it('reads the enabled sign-in methods, their readiness and the passkey policy', async () => {
  await withSessionPolicyReader(async (scopes, deliver) => {
    const ready = sessionAuthMethods(scopes)
    const enabled = sessionEnabledAuthMethods(scopes)
    const allowsUnproven = sessionPasskeyAllowsUnproven(scopes)
    const password = { key: 'password', name: null }
    const passkey = { key: 'passkey', name: null }
    const github = { key: 'oauth:github', name: 'GitHub' }
    const google = { key: 'oauth:google', name: 'Google' }
    const builtIn = [
      { ...password, ready: true },
      { ...passkey, ready: true },
    ]
    const enabledMethods = [password, passkey, github, google]

    await readWireContract('frame/hilos_auth_methods.json').prove({
      'providers-unconfigured': (sample) => {
        deliver(sample.text, SIGNAL_AUTH_METHODS, {
          authMethods: [
            ...builtIn,
            { ...github, ready: false },
            { ...google, ready: false },
          ],
          passkeyAllowsUnproven: false,
        })
        expect(enabled.get()).toStrictEqual(enabledMethods)
        expect(ready.get()).toStrictEqual([password, passkey])
        expect(allowsUnproven.get()).toBe(false)
      },
      'github-ready': (sample) => {
        deliver(sample.text, SIGNAL_AUTH_METHODS, {
          authMethods: [
            ...builtIn,
            { ...github, ready: true },
            { ...google, ready: false },
          ],
          passkeyAllowsUnproven: true,
        })
        expect(enabled.get()).toStrictEqual(enabledMethods)
        expect(ready.get()).toStrictEqual([password, passkey, github])
        expect(allowsUnproven.get()).toBe(true)
      },
      'no-methods': (sample) => {
        deliver(sample.text, SIGNAL_AUTH_METHODS, {
          authMethods: [],
          passkeyAllowsUnproven: false,
        })
        expect(enabled.get()).toStrictEqual([])
        expect(ready.get()).toStrictEqual([])
        expect(allowsUnproven.get()).toBe(false)
      },
    })
  })
})

it('reads email and phone code delivery independently', async () => {
  await withSessionPolicyReader(async (scopes, deliver) => {
    const policy = sessionCodeDelivery(scopes)
    function show(text: string, expected: CodeDelivery) {
      deliver(text, SIGNAL_CODE_DELIVERY, { codeDelivery: expected })
      expect(policy.get()).toStrictEqual(expected)
    }

    await readWireContract('frame/hilos_code_delivery.json').prove({
      both: (sample) => show(sample.text, { email: true, phone: true }),
      'email-only': (sample) =>
        show(sample.text, { email: true, phone: false }),
      'phone-only': (sample) =>
        show(sample.text, { email: false, phone: true }),
      neither: (sample) => show(sample.text, { email: false, phone: false }),
    })
  })
})

it('reads the impersonation policy in the active session', async () => {
  await withSessionPolicyReader(async (scopes, deliver) => {
    const policy = sessionImpersonationPolicy(scopes)
    const common = {
      carryAdmin: false,
      accountAccess: false,
      blocked: true,
      frozen: true,
      equal: true,
    }
    function show(text: string, expected: ImpersonationPolicy) {
      deliver(text, SIGNAL_IMPERSONATION_POLICY, expected)
      expect(policy.get()).toStrictEqual(expected)
    }

    await readWireContract('frame/hilos_impersonation_policy.json').prove({
      'view-only': (sample) =>
        show(sample.text, { ...common, viewOnly: true, allowed: true }),
      'may-act': (sample) =>
        show(sample.text, { ...common, viewOnly: false, allowed: true }),
      disabled: (sample) =>
        show(sample.text, { ...common, viewOnly: false, allowed: false }),
    })
  })
})

it('reads the installation theme and whether people can switch it', async () => {
  await withSessionPolicyReader(async (scopes, deliver) => {
    const policy = sessionThemeSettings(scopes)
    function show(text: string, expected: ThemeSettings) {
      deliver(text, SIGNAL_THEME_SETTINGS, expected)
      expect(policy.get()).toStrictEqual(expected)
    }

    await readWireContract('frame/hilos_theme_settings.json').prove({
      'fixed-system': (sample) =>
        show(sample.text, { switchingEnabled: false, defaultTheme: 'system' }),
      'fixed-dark': (sample) =>
        show(sample.text, { switchingEnabled: false, defaultTheme: 'dark' }),
      'switchable-light': (sample) =>
        show(sample.text, { switchingEnabled: true, defaultTheme: 'light' }),
    })
  })
})

it('reads who needs a second factor and the terms in force', async () => {
  await withSessionPolicyReader(async (scopes, deliver) => {
    const policy = sessionSecondFactorPolicy(scopes)
    const common = {
      trustDays: 30,
      backupCodes: 10,
      resetWaitDefaultDays: 8,
      resetWaitMinDays: 1,
      resetWaitMaxDays: 30,
    }
    function show(text: string, expected: SecondFactorPolicy) {
      deliver(text, SIGNAL_SECOND_FACTOR_POLICY, expected)
      expect(policy.get()).toStrictEqual(expected)
    }

    await readWireContract('frame/hilos_second_factor_policy.json').prove({
      'required-for-admins': (sample) =>
        show(sample.text, { ...common, enabled: true, required: 'admins' }),
      'required-for-everyone': (sample) =>
        show(sample.text, { ...common, enabled: true, required: 'everyone' }),
      optional: (sample) =>
        show(sample.text, { ...common, enabled: true, required: 'none' }),
      disabled: (sample) =>
        show(sample.text, { ...common, enabled: false, required: 'none' }),
    })
  })
})

async function withSessionPolicyReader(
  prove: (
    scopes: ScopeManager,
    deliver: (text: string, type: string, data: unknown) => void,
  ) => Promise<void>,
): Promise<void> {
  const socket = new Socket()
  const { connection } = createHilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const scopes = new ScopeManager()
  bindSessionScope(connection, scopes)
  const received = vi.fn()
  connection.on('projectSignal', (signal) => received(signal.type, signal.data))
  connection.connect()
  socket.emit('open')

  try {
    await prove(scopes, (text, type, data) => {
      received.mockClear()
      socket.emit('message', { data: text })
      expect(received).toHaveBeenCalledExactlyOnceWith(type, data)
    })
  } finally {
    connection.close()
  }
}
