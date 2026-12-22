import { afterEach, describe, expect, it, onTestFinished, vi } from 'vitest'
import {
  ActionError,
  createHilosConnection,
  createHilosProfileSignInUnlink,
  createSignal,
  HILOS_PROFILE_SIGN_IN_UNLINK_COPY,
  type ActionHandle,
} from '../../src/base/index.js'
import { PROFILE_UNLINK_IDENTITY_ACTION } from '../../src/profile/signInMethods.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { deferred } from '../status/fixtures.js'
import { hilosTimeZone } from '../../src/timeZone/timeZoneState.js'
import { applyServerTime } from '../../src/session/serverClock.js'
import {
  describeHilosProfileSignInMethods,
  hilosProfileAddableWays,
  hilosProfileLinkableProviders,
  hilosProfilePasswordState,
  hilosProfileSignInSubtitle,
  hilosProfileSignInTitle,
  isHilosProfilePasskeyOnly,
  resolveHilosProfileSignInMethods,
} from '../../src/profile/profileSignInMethods.js'

const offered = [{ key: 'oauth:github', name: 'GitHub' }]
const password = {
  id: 1,
  type: 'password',
  provider: null,
  identifier: 'a@example.test',
  verified: true,
}
const key = {
  id: 2,
  type: 'passkey',
  provider: null,
  identifier: 'opaque',
  verified: true,
}

afterEach(() => {
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  applyServerTime(Date.now())
})

describe('profile sign-in projection', () => {
  it('joins by identity id and disables removal only for the last method', () => {
    const [single] = resolveHilosProfileSignInMethods(
      [key],
      [{ identityId: 2, label: 'Laptop', createdAt: 1790463600000 }],
    )
    expect(single.canUnlink).toBe(false)
    expect(hilosProfileSignInTitle(single, offered)).toBe('Laptop')
    vi.spyOn(hilosTimeZone, 'get').mockReturnValue('UTC')
    expect(hilosProfileSignInSubtitle(single)).toBe(
      'Passkey · added 26.09.2026',
    )
    expect(
      resolveHilosProfileSignInMethods([password, key], []).every(
        (method) => method.canUnlink,
      ),
    ).toBe(true)
  })
  it.each([
    { verified: true, subtitle: '+1 555 123 4567 · verified' },
    { verified: false, subtitle: '+1 555 123 4567' },
  ])(
    'formats a phone subtitle with verified=$verified',
    ({ verified, subtitle }) => {
      const [method] = resolveHilosProfileSignInMethods(
        [{ ...password, type: 'sms', identifier: '+15551234567', verified }],
        [],
      )
      expect(method.verified).toBe(verified)
      expect(method.identifier).toBe('+15551234567')
      expect(hilosProfileSignInSubtitle(method)).toBe(subtitle)
    },
  )
  it.each(['magic_link', 'custom'])(
    'keeps the identifier subtitle for a verified %s method',
    (type) => {
      const [method] = resolveHilosProfileSignInMethods(
        [{ ...password, type }],
        [],
      )
      expect(hilosProfileSignInSubtitle(method)).toBe(password.identifier)
    },
  )
  it('normalizes metadata from old callers to required nullable fields', () => {
    const [method] = resolveHilosProfileSignInMethods([password], [])
    expect(method.passwordChangedAt).toBeNull()
    expect(method.providerName).toBeNull()
    expect(hilosProfileSignInSubtitle(method)).toBe('Set')
    expect(hilosProfilePasswordState([method])).toEqual({
      hasPassword: true,
      verifiedEmail: password.identifier,
    })
  })
  it('shows the password change moment without exposing or replacing the email', () => {
    vi.spyOn(hilosTimeZone, 'get').mockReturnValue('Europe/Warsaw')
    applyServerTime(Date.now() + 300000)
    const [method] = resolveHilosProfileSignInMethods(
      [{ ...password, passwordChangedAt: 1767227400000 }],
      [],
    )
    expect(method.passwordChangedAt).toBe(1767227400000)
    expect(hilosProfileSignInSubtitle(method)).toBe(
      'Set · last changed 01.01.2026 01:30:00',
    )
    expect(hilosProfilePasswordState([method]).verifiedEmail).toBe(
      password.identifier,
    )
  })
  it.each([null, NaN, Infinity, -Infinity, 8640000000000001])(
    'uses Set for an absent or invalid password moment %s',
    (passwordChangedAt) => {
      const [method] = resolveHilosProfileSignInMethods(
        [{ ...password, passwordChangedAt }],
        [],
      )
      expect(hilosProfileSignInSubtitle(method)).toBe('Set')
    },
  )
  it('uses Set when the moment formatter is unavailable', () => {
    const [method] = resolveHilosProfileSignInMethods(
      [{ ...password, passwordChangedAt: 1767227400000 }],
      [],
    )
    vi.stubGlobal('Intl', {})
    expect(hilosProfileSignInSubtitle(method)).toBe('Set')
    vi.stubGlobal('Intl', undefined)
    expect(hilosProfileSignInSubtitle(method)).toBe('Set')
  })
  it.each([
    ['Octocat', 'Octocat'],
    ['  Octocat  ', 'Octocat'],
    ['', 'Linked'],
    [' \t\n', 'Linked'],
    [null, 'Linked'],
    [undefined, 'Linked'],
  ])(
    'uses provider name %s or the linked fallback',
    (providerName, expected) => {
      const [method] = resolveHilosProfileSignInMethods(
        [
          {
            ...password,
            type: 'oauth',
            provider: 'oauth:github',
            identifier: 'github:subject-123',
            providerName,
          },
        ],
        [],
      )
      expect(method.providerName).toBe(providerName ?? null)
      expect(hilosProfileSignInSubtitle(method)).toBe(expected)
      expect(hilosProfileSignInTitle(method, offered)).toBe('GitHub')
      expect(describeHilosProfileSignInMethods([method], offered)).toBe(
        'GitHub',
      )
    },
  )
  it('formats enrollment across midnight and falls back for an absent or invalid moment', () => {
    const [method] = resolveHilosProfileSignInMethods(
      [key],
      [{ identityId: 2, label: null, createdAt: 1767227400000 }],
    )
    const zone = vi.spyOn(hilosTimeZone, 'get').mockReturnValue('Europe/Warsaw')
    expect(hilosProfileSignInSubtitle(method)).toBe(
      'Passkey · added 01.01.2026',
    )
    zone.mockReturnValue('America/New_York')
    expect(hilosProfileSignInSubtitle(method)).toBe(
      'Passkey · added 31.12.2025',
    )
    expect(hilosProfileSignInSubtitle({ ...method, addedAt: null })).toBe(
      'Passkey',
    )
    expect(hilosProfileSignInSubtitle({ ...method, addedAt: NaN })).toBe(
      'Passkey',
    )
  })
  it('uses only a verified email-bearing identity for password addition', () => {
    const methods = resolveHilosProfileSignInMethods(
      [{ ...password, verified: false }, key],
      [],
    )
    expect(hilosProfilePasswordState(methods)).toEqual({
      hasPassword: true,
      verifiedEmail: null,
    })
    expect(
      hilosProfilePasswordState(
        resolveHilosProfileSignInMethods(
          [{ ...password, type: 'magic_link' }],
          [],
        ),
      ),
    ).toEqual({ hasPassword: false, verifiedEmail: password.identifier })
  })
  it('uses provider names, excludes linked providers and counts device keys together', () => {
    const methods = resolveHilosProfileSignInMethods(
      [
        password,
        {
          id: 3,
          type: 'sms',
          provider: null,
          identifier: '+15551234567',
          verified: true,
        },
        {
          id: 4,
          type: 'oauth',
          provider: 'oauth:github',
          identifier: 'octocat',
          verified: true,
        },
        key,
        { ...key, id: 5 },
      ],
      [],
    )
    expect(describeHilosProfileSignInMethods(methods, offered)).toBe(
      'Password, phone, GitHub, 2 passkeys',
    )
    expect(hilosProfileLinkableProviders(methods, offered)).toEqual([])
    expect(hilosProfileLinkableProviders([], offered)).toEqual([
      { key: 'oauth:github', label: 'Continue with GitHub', name: 'GitHub' },
    ])
    expect(describeHilosProfileSignInMethods([], offered)).toBe(
      'No ways to sign in',
    )
  })
  it('reads the account as passkey-only when every method is a device key, and never on an empty list', () => {
    expect(isHilosProfilePasskeyOnly([])).toBe(false)
    expect(
      isHilosProfilePasskeyOnly(
        resolveHilosProfileSignInMethods([key, { ...key, id: 5 }], []),
      ),
    ).toBe(true)
    expect(
      isHilosProfilePasskeyOnly(
        resolveHilosProfileSignInMethods(
          [
            key,
            {
              id: 3,
              type: 'sms',
              provider: null,
              identifier: '+15551234567',
              verified: true,
            },
          ],
          [],
        ),
      ),
    ).toBe(false)
  })
  it('lists the ways that can still be added, in the window order and only among the offered ones', () => {
    const all = [
      { key: 'passkey', name: null },
      { key: 'oauth:github', name: 'GitHub' },
      { key: 'sms', name: null },
      { key: 'password', name: null },
    ]
    const keysOnly = resolveHilosProfileSignInMethods([key], [])
    expect(hilosProfileAddableWays(keysOnly, all, true)).toEqual([
      { kind: 'password' },
      { kind: 'phone' },
      {
        kind: 'provider',
        key: 'oauth:github',
        label: 'Continue with GitHub',
        name: 'GitHub',
      },
      { kind: 'passkey' },
    ])
    expect(hilosProfileAddableWays(keysOnly, all, false)).not.toContainEqual({
      kind: 'passkey',
    })
    expect(
      hilosProfileAddableWays(keysOnly, [{ key: 'passkey', name: null }], true),
    ).toEqual([{ kind: 'passkey' }])
    expect(hilosProfileAddableWays(keysOnly, [], true)).toEqual([])
    expect(
      hilosProfileAddableWays(
        resolveHilosProfileSignInMethods(
          [
            password,
            {
              id: 4,
              type: 'oauth',
              provider: 'oauth:github',
              identifier: 'octocat',
              verified: true,
            },
          ],
          [],
        ),
        all,
        true,
      ),
    ).toEqual([{ kind: 'phone' }, { kind: 'passkey' }])
  })
})

describe('sign-in unlink confirmation', () => {
  function setup() {
    const [passwordMethod, passkey] = resolveHilosProfileSignInMethods(
      [password, key],
      [{ identityId: key.id, label: 'Laptop', createdAt: 0 }],
    )
    const methods = createSignal([passwordMethod, passkey])
    const { actions } = createHilosConnection({ url: 'ws://test/ws' })
    const dispatch = vi.spyOn(actions, 'dispatch')
    const scopes = new ScopeManager()
    scopes.openPage(HilosPages.PROFILE_SIGN_IN)
    const unlink = createHilosProfileSignInUnlink(
      { actions, scopes },
      { methods, offered: createSignal(offered) },
    )
    unlink.start()
    onTestFinished(unlink.dispose)
    return { unlink, methods, passwordMethod, passkey, dispatch, scopes }
  }

  it('keeps the window open when the method disappears or ceases to offer unlinking', () => {
    const { unlink, methods, passwordMethod, passkey } = setup()

    expect(unlink.open('missing')).toBe(false)
    expect(unlink.open(passkey.key)).toBe(true)
    methods.set([{ ...passkey, canUnlink: false }])
    expect(unlink.openState.get()).toBe(true)
    expect(unlink.notice.get()).toEqual({
      kind: 'deleted',
      text: HILOS_PROFILE_SIGN_IN_UNLINK_COPY.deleted,
    })
    expect(unlink.open(passkey.key)).toBe(false)
    methods.set([passwordMethod, passkey])
    unlink.open(passkey.key)
    methods.set([passwordMethod])
    expect(unlink.openState.get()).toBe(true)
    expect(unlink.submitAvailable.get()).toBe(false)
    expect(unlink.notice.get()?.kind).toBe('deleted')
  })

  it('treats a different type under the same key as a gone target', () => {
    const { unlink, methods, passwordMethod, passkey } = setup()
    unlink.open(passkey.key)
    methods.set([passwordMethod, { ...passkey, type: passwordMethod.type }])
    expect(unlink.notice.get()?.kind).toBe('deleted')
  })

  it.each(['title', 'remaining'] as const)(
    'freezes %s when it changes',
    async (field) => {
      const { unlink, methods, passwordMethod, passkey, dispatch } = setup()
      const target = field === 'title' ? passkey : passwordMethod

      unlink.open(target.key)
      const snapshot = unlink.target.get()
      expect(snapshot).toEqual({
        id: Number(target.key),
        key: target.key,
        type: target.type,
        title: field === 'title' ? 'Laptop' : 'Password',
        remaining: field === 'title' ? 'Password' : 'Laptop',
      })
      methods.set([passwordMethod, { ...passkey, deviceName: 'Desktop' }])
      expect(unlink.target.get()?.[field]).toBe(snapshot?.[field])
      expect(unlink.notice.get()).toEqual({
        kind: 'conflict',
        text: HILOS_PROFILE_SIGN_IN_UNLINK_COPY.changed,
      })
      methods.set([passwordMethod, passkey])
      await unlink.submit(vi.fn())
      expect(dispatch).not.toHaveBeenCalled()
      expect(unlink.submitAvailable.get()).toBe(false)
      expect(unlink.open(target.key)).toBe(true)
      expect(unlink.submitAvailable.get()).toBe(true)
    },
  )

  it.each([true, false])(
    'holds its own unlink echo through success=%s',
    async (success) => {
      const { unlink, methods, passwordMethod, passkey, dispatch } = setup()
      const answer = deferred<boolean>()
      const refusal = new ActionError(
        PROFILE_UNLINK_IDENTITY_ACTION,
        'fail',
        'The method could not be removed.',
      )
      dispatch.mockReturnValue({
        requestId: 'unlink',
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
      unlink.open(passkey.key)
      const submission = unlink.submit(run)

      expect(dispatch).toHaveBeenCalledExactlyOnceWith(
        PROFILE_UNLINK_IDENTITY_ACTION,
        { identityId: key.id },
      )
      methods.set([passwordMethod])
      expect(unlink.target.get()?.title).toBe('Laptop')
      expect(unlink.saving.get()).toBe(true)
      expect(unlink.submitAvailable.get()).toBe(true)
      expect(unlink.notice.get()).toBeNull()
      answer.resolve(success)
      await submission
      expect(unlink.saving.get()).toBe(false)
      expect(unlink.openState.get()).toBe(!success)
      expect(unlink.notice.get()?.kind).toBe(success ? undefined : 'deleted')
    },
  )

  it('closes on a new page scope', () => {
    const { unlink, passkey, scopes } = setup()
    unlink.open(passkey.key)
    scopes.openPage(HilosPages.PROFILE_DEVICES)
    expect(unlink.openState.get()).toBe(false)
  })
})
