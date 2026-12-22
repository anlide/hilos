import { applyServerTime } from '../../src/session/serverClock.js'
// Covers the identifier-first auth flow machine (HIL-413): identifier
// classification, the icon visibility matrix (the CHECK examples), the
// debounced echo-guarded detection with NO degraded state, the intent
// derivation (none/pending/active), the consent-as-local-step registration, the
// channel-is-the-send code path, the resend gate, the second factor, the two
// return points plus cancelMethod, the applyExternal converge, screenKey on all
// fourteen screens, primaryAction, input preservation, and the
// method-set-agnostic guarantee. HIL-418 adds the cancel that reaches into the
// ceremony (the abort) and the intent-judged fate of an outcome that lands after
// it. HIL-419 wires TWO providers through the descriptor factory, so the matrix
// answers for a row rather than for a single button. HIL-651 adds the lookup a
// RETURN to the identifier step fires — the held-address screen it draws and the
// step it deliberately does not move. HIL-646 adds the reveal a typed re-ask
// holds on to, the submit that is muted for as long as it does, and the two
// places that deliberately keep nothing (the return and a failed lookup).
// HIL-973 adds the answer the icon row and a found number's channel choice now
// ask, and the proven reply the lookup schema lets through. HIL-926 adds the
// return that ends a parked ceremony with a refusal on the field (failMethod).
// HIL-427 moves the method set to the server: the machine builds its
// descriptors from the live set and reads every reply through it, so a switch
// reshapes the surface without the lookup being asked again.
// HIL-2563 adds the open window that follows the step its session stands on
// when it has nothing to lose, and stays where it is when it has.
import { consentTerms } from '../legal/consentFixture.js'

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ActionError } from '../../src/connection/actionLifecycle.js'
import {
  applicableChannels,
  authFlowMethodsFor,
  classifyIdentifier,
  createAuthFlow,
  isFlowSubmittable,
  screenKeyOf,
  visibleMethodIcons,
  DEFAULT_DETECT_DEBOUNCE_MS,
  DEFAULT_EXTERNAL_CANCEL_GRACE_MS,
  MAGIC_LINK_FLOW_METHOD,
  MAGIC_LINK_METHOD_KEY,
  oauthFlowMethod,
  PASSKEY_FLOW_METHOD,
  PASSWORD_FLOW_METHOD,
  PASSWORD_MIN_LENGTH,
  type AuthFlowForm,
  type AuthFlowOptions,
  type AuthFlowScreen,
  type AuthFlowState,
  type AuthFlowSubmitOutcome,
  type CodeChannelDescriptor,
  type DetectionState,
  type IdentifierDetection,
} from '../../src/auth/authFlow.js'
import { createAuthActions } from '../../src/auth/authActions.js'
import { toFlowPatch } from '../../src/auth/authFlowReply.js'
import { type HilosAuthContext } from '../../src/auth/authContext.js'
import {
  type ActionLifecycle,
  type ActionResult,
} from '../../src/connection/actionLifecycle.js'
import {
  type ConnectionState,
  type HilosConnection,
} from '../../src/connection/HilosConnection.js'
import {
  type AuthMethodEntry,
  type PendingAuthStep,
} from '../../src/session/sessionScope.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
} from '../../src/state/signal.js'
import { hilosToasts } from '../../src/state/toasts.js'
import { bindPageScope } from '../../src/subscription/bindPageScope.js'

/** One second in ms — the scale a backend `resendAt` moment is built in here. */
const SECOND_MS = 1000

const EMPTY_FORM: AuthFlowForm = {
  identifier: '',
  password: '',
  code: '',
  newPassword: '',
  consentAccepted: false,
  acceptedRevisions: null,
  usingBackupCode: false,
  trustDevice: false,
  secondFactorLabel: '',
  backupCodesSaved: false,
}

const INITIAL_FLOW: AuthFlowState = {
  step: 'identifier',
  intent: 'login',
  methodKey: null,
  identifierKind: 'unknown',
  channelKey: null,
  sendProgress: null,
}

/**
 * The two providers this file's fixture wires, in the order a project's registry
 * would hand them over — which is the order the icon row draws them in.
 */
const OAUTH_GITHUB_FLOW_METHOD = oauthFlowMethod(
  'oauth:github',
  'Continue with GitHub',
)
const OAUTH_GOOGLE_FLOW_METHOD = oauthFlowMethod(
  'oauth:google',
  'Continue with Google',
)

const ALL_METHODS = [
  PASSWORD_FLOW_METHOD,
  OAUTH_GITHUB_FLOW_METHOD,
  OAUTH_GOOGLE_FLOW_METHOD,
  PASSKEY_FLOW_METHOD,
  MAGIC_LINK_FLOW_METHOD,
]

/**
 * The enabled set the fixture's installation sends, in the order the server
 * would — the same buttons as {@link ALL_METHODS}, plus the phone code, which
 * draws no button but has to survive the reading of every reply.
 */
const ALL_ENTRIES: readonly AuthMethodEntry[] = [
  { key: 'password', name: null },
  { key: 'oauth:github', name: 'GitHub' },
  { key: 'oauth:google', name: 'Google' },
  { key: 'passkey', name: null },
  { key: MAGIC_LINK_METHOD_KEY, name: null },
  { key: 'sms', name: null },
]

/**
 * A live enabled set over the given keys, named as the fixture's server names them.
 *
 * @param keys The enabled method keys, in button order.
 */
function enabledSet(keys: readonly string[]) {
  return createSignal<readonly AuthMethodEntry[]>(
    keys.map(
      (key) =>
        ALL_ENTRIES.find((entry) => entry.key === key) ?? { key, name: null },
    ),
  )
}

const SMS_CHANNEL: CodeChannelDescriptor = {
  key: 'sms',
  label: 'Text me',
  identifierKinds: ['phone'],
  primary: true,
}

const TELEGRAM_CHANNEL: CodeChannelDescriptor = {
  key: 'telegram',
  label: 'Telegram',
  identifierKinds: ['phone'],
}

/** A resolved active-account detection stub echoing `a@b.com`. */
function detected(
  overrides: Partial<IdentifierDetection> = {},
): IdentifierDetection {
  return {
    identifier: 'a@b.com',
    normalized: 'a@b.com',
    kind: 'email',
    status: 'active',
    methods: ['password'],
    registerable: ['password'],
    registrationBlock: null,
    signInBlock: null,
    message: null,
    ...overrides,
  }
}

/** Build a flow with sensible passing stubs; override any seam per test. */
function setup(options: Partial<AuthFlowOptions> = {}) {
  return createAuthFlow({
    onConsentTerms: async () => consentTerms(),
    authMethods: createSignal<readonly AuthMethodEntry[]>(ALL_ENTRIES),
    channels: [SMS_CHANNEL, TELEGRAM_CHANNEL],
    onDetect: async (identifier) => detected({ identifier }),
    onSubmit: async () => ({ ok: true }),
    onMethodAction: async () => ({ ok: true }),
    ...options,
  })
}

/** Type an identifier and let the debounced lookup fire and settle. */
async function typeAndDetect(
  flow: ReturnType<typeof createAuthFlow>,
  identifier: string,
): Promise<void> {
  flow.setField('identifier', identifier)
  await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS)
}

/**
 * Let the lookup a RETURN to the identifier step fires settle. It carries no
 * debounce (HIL-651), so there is no window to advance — only the reply's own
 * microtasks to drain.
 */
async function settleRefresh(): Promise<void> {
  await vi.advanceTimersByTimeAsync(0)
}

beforeEach(() => {
  vi.useFakeTimers()
})

afterEach(() => {
  vi.useRealTimers()
})

describe('classifyIdentifier', () => {
  it('reads an @ as email, even mid-typing', () => {
    expect(classifyIdentifier('a@b.com')).toBe('email')
    expect(classifyIdentifier('a@')).toBe('email')
  })

  it('reads digits with cosmetic separators as phone', () => {
    expect(classifyIdentifier('+7 999 123-45-67')).toBe('phone')
    expect(classifyIdentifier('89991234567')).toBe('phone')
  })

  it('reads empty and unrecognized values as unknown', () => {
    expect(classifyIdentifier('')).toBe('unknown')
    expect(classifyIdentifier('   ')).toBe('unknown')
    expect(classifyIdentifier('john doe')).toBe('unknown')
  })
})

describe('oauthFlowMethod — the shape every provider button shares', () => {
  it('carries the key and label it is given and nothing else per provider', () => {
    expect(OAUTH_GOOGLE_FLOW_METHOD.key).toBe('oauth:google')
    expect(OAUTH_GOOGLE_FLOW_METHOD.label).toBe('Continue with Google')
  })

  it('places every provider in the icon row, on login only, on an empty field', () => {
    for (const method of [OAUTH_GITHUB_FLOW_METHOD, OAUTH_GOOGLE_FLOW_METHOD]) {
      expect(method.kind).toBe('icon')
      expect(method.placement).toBe('icon_row')
      expect(method.intents).toEqual(['login'])
      expect(method.visibility).toEqual({ whenEmpty: true, whenTyping: false })
    }
  })
})

describe('provider first sign-in consent (HIL-1235)', () => {
  it('enters registration consent from the OAuth wait and submits through onSubmit', async () => {
    const onSubmit = vi.fn(async () => ({ ok: true }))
    const onMethodAction = vi.fn(async () => ({ ok: true }))
    const flow = setup({ onSubmit, onMethodAction })
    flow.setField('identifier', 'old@example.test')
    flow.applyExternal({
      step: 'external',
      intent: 'login',
      methodKey: 'oauth:github',
    })

    flow.awaitProviderConsent()
    await Promise.resolve()

    expect(flow.flow.get()).toMatchObject({
      step: 'consent',
      intent: 'register',
      methodKey: 'oauth:github',
      identifierKind: 'unknown',
    })
    expect(flow.form.get().identifier).toBe('')
    expect(flow.form.get().acceptedRevisions).toEqual({
      terms: 'terms-v1',
      privacy: 'privacy-v1',
    })
    flow.setField('consentAccepted', true)
    await flow.submit()

    expect(onSubmit).toHaveBeenCalledWith(
      'submit',
      flow.flow.get(),
      flow.form.get(),
    )
    expect(onMethodAction).not.toHaveBeenCalled()
  })
})

describe('visibleMethodIcons — the matrix on the four input states', () => {
  it('empty field: whenEmpty icons only (both providers, passkey); magic link hidden', () => {
    expect(
      visibleMethodIcons(ALL_METHODS, '', 'unknown', 'login', null),
    ).toEqual([
      OAUTH_GITHUB_FLOW_METHOD,
      OAUTH_GOOGLE_FLOW_METHOD,
      PASSKEY_FLOW_METHOD,
    ])
  })

  it('typing an unrecognized value hides the whole row', () => {
    expect(
      visibleMethodIcons(ALL_METHODS, 'john doe', 'unknown', 'login', null),
    ).toEqual([])
  })

  it('typing an email: magic link only (both providers and passkey vanish on typing)', () => {
    expect(
      visibleMethodIcons(ALL_METHODS, 'a@b.com', 'email', 'login', null),
    ).toEqual([MAGIC_LINK_FLOW_METHOD])
  })

  it('typing a phone: nothing — the providers vanish here too, magic link is email-only', () => {
    expect(
      visibleMethodIcons(ALL_METHODS, '+79991234567', 'phone', 'login', null),
    ).toEqual([])
  })

  it('honors descriptor intents: a login-only icon hides under register', () => {
    expect(
      visibleMethodIcons(ALL_METHODS, '', 'unknown', 'register', null),
    ).toEqual([PASSKEY_FLOW_METHOD])
  })

  it('honors descriptor-level identifierKinds while typing', () => {
    const smsIcon = {
      key: 'sms_icon',
      label: 'Code by SMS',
      kind: 'icon',
      identifierKinds: ['phone'],
      visibility: { whenTyping: true },
    } as const
    expect(
      visibleMethodIcons([smsIcon], 'a@b.com', 'email', 'login', null),
    ).toEqual([])
    expect(
      visibleMethodIcons([smsIcon], '+79991234567', 'phone', 'login', null),
    ).toEqual([smsIcon])
  })

  it('a resolved reply that does not name the link darkens the envelope (HIL-973)', () => {
    expect(
      visibleMethodIcons(ALL_METHODS, 'a@b.com', 'email', 'login', [
        'password',
      ]),
    ).toEqual([])
    expect(
      visibleMethodIcons(ALL_METHODS, 'a@b.com', 'email', 'login', [
        'password',
        MAGIC_LINK_METHOD_KEY,
      ]),
    ).toEqual([MAGIC_LINK_FLOW_METHOD])
  })

  it('an empty field asks no reply: its icons name no identifier', () => {
    expect(visibleMethodIcons(ALL_METHODS, '', 'unknown', 'login', [])).toEqual(
      [OAUTH_GITHUB_FLOW_METHOD, OAUTH_GOOGLE_FLOW_METHOD, PASSKEY_FLOW_METHOD],
    )
  })
})

describe('a live account on an installation that cannot send (HIL-973)', () => {
  it('the machine hides the envelope from an account the reply names no link for', async () => {
    const flow = setup()
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.icons.get()).toEqual([])
  })

  it('the machine keeps the envelope for an account the reply names it for', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({ identifier, methods: ['password', MAGIC_LINK_METHOD_KEY] }),
    })
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.icons.get()).toEqual([MAGIC_LINK_FLOW_METHOD])
  })

  it('a found number with nothing to sign in with gets no channel to press', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          methods: [],
          signInBlock: 'no_channel',
          message:
            'This account signs in by a code, and this installation has nothing to send it with. Whoever runs it can set that up.',
        }),
    })
    await typeAndDetect(flow, '+79991234567')
    expect(flow.primaryAction.get()).toBeNull()
    expect(flow.submittable.get()).toBe(false)
  })

  it('an address with nothing to sign in with gets no primary action', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({
          identifier,
          methods: [],
          signInBlock: 'no_channel',
          message: ' Server refusal for this address.\nKeep this sentence. ',
        }),
    })
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.primaryAction.get()).toBeNull()
    expect(flow.submittable.get()).toBe(false)
    expect(flow.detection.get().result?.message).toBe(
      ' Server refusal for this address.\nKeep this sentence. ',
    )
  })
})

describe('the lookup reply schema', () => {
  /**
   * A context whose dispatch validates the given wire reply with the schema the
   * lookup hands it, and answers with the parsed value.
   *
   * @param wire The reply as the backend sends it.
   */
  function contextReplying(wire: unknown): HilosAuthContext {
    return {
      actions: {
        dispatch: (
          _name: string,
          _payload: unknown,
          options: { replySchema: { parse(value: unknown): unknown } },
        ) => ({
          done: Promise.resolve({ reply: options.replySchema.parse(wire) }),
        }),
      },
    } as unknown as HilosAuthContext
  }

  const wireReply = {
    identifier: 'a@b.com',
    normalized: 'a@b.com',
    kind: 'email',
    methods: [],
    registerable: [],
    registrationBlock: null,
    signInBlock: null,
    message: null,
  }

  it('lets a proven reply through (HIL-825), which the backend does send', async () => {
    const actions = createAuthActions(
      contextReplying({ ...wireReply, status: 'proven' }),
    )
    await expect(actions.onDetect('a@b.com')).resolves.toMatchObject({
      status: 'proven',
    })
  })

  it('carries the reason an account is offered no way in', async () => {
    const actions = createAuthActions(
      contextReplying({
        ...wireReply,
        status: 'active',
        signInBlock: 'no_channel',
        message: ' Server sign-in refusal.\nKeep this sentence. ',
      }),
    )
    await expect(actions.onDetect('a@b.com')).resolves.toMatchObject({
      signInBlock: 'no_channel',
      message: ' Server sign-in refusal.\nKeep this sentence. ',
    })
  })

  it.each(['none', 'active', 'pending', 'proven'])(
    'keeps an explicit null message for %s',
    async (status) => {
      const reply = { ...wireReply, status }
      const actions = createAuthActions(contextReplying(reply))
      await expect(actions.onDetect('a@b.com')).resolves.toEqual(reply)
    },
  )

  it('rejects an absent message instead of deriving words from the block', async () => {
    const reply: Record<string, unknown> = {
      ...wireReply,
      status: 'active',
      signInBlock: 'no_channel',
    }
    delete reply.message
    const actions = createAuthActions(contextReplying(reply))

    await expect(actions.onDetect('a@b.com')).rejects.toMatchObject({
      issues: [expect.objectContaining({ path: ['message'] })],
    })
  })

  it.each([undefined, 42, 1.5, false, [], {}])(
    'rejects a mistyped message %j',
    async (message) => {
      const actions = createAuthActions(
        contextReplying({ ...wireReply, status: 'none', message }),
      )

      await expect(actions.onDetect('a@b.com')).rejects.toMatchObject({
        issues: [expect.objectContaining({ path: ['message'] })],
      })
    },
  )
})

describe('applicableChannels', () => {
  it('filters by identifier kind and keeps registry order', () => {
    expect(
      applicableChannels([SMS_CHANNEL, TELEGRAM_CHANNEL], 'phone'),
    ).toEqual([SMS_CHANNEL, TELEGRAM_CHANNEL])
    expect(
      applicableChannels([SMS_CHANNEL, TELEGRAM_CHANNEL], 'email'),
    ).toEqual([])
  })
})

describe('isFlowSubmittable', () => {
  const resolved = (result: IdentifierDetection): DetectionState => ({
    status: 'resolved',
    result,
  })
  const idle: DetectionState = { status: 'idle', result: null }

  it('identifier: nothing submits until the detection revealed a field', () => {
    const flow = { ...INITIAL_FLOW, identifierKind: 'email' as const }
    const form = { ...EMPTY_FORM, identifier: 'a@b.com', password: 'secret-1' }
    expect(isFlowSubmittable(flow, form, idle)).toBe(false)
  })

  it('identifier login: a revealed password submits when non-empty', () => {
    const flow = { ...INITIAL_FLOW, identifierKind: 'email' as const }
    const form = { ...EMPTY_FORM, identifier: 'a@b.com' }
    const state = resolved(detected())
    expect(isFlowSubmittable(flow, form, state)).toBe(false)
    expect(isFlowSubmittable(flow, { ...form, password: 'x' }, state)).toBe(
      true,
    )
  })

  it('identifier register: the answer about the address is the whole gate', () => {
    // No password is measured here since HIL-825 — the step asks for the
    // address alone, and a password is chosen after the code proves it.
    const flow = {
      ...INITIAL_FLOW,
      intent: 'register' as const,
      identifierKind: 'email' as const,
    }
    const form = { ...EMPTY_FORM, identifier: 'new@b.com' }
    const free = resolved(
      detected({ identifier: 'new@b.com', status: 'none', methods: [] }),
    )
    expect(isFlowSubmittable(flow, form, free)).toBe(true)
    const closed = resolved(
      detected({
        identifier: 'new@b.com',
        status: 'none',
        methods: [],
        registerable: [],
        registrationBlock: 'closed',
        message: 'No account for this, and registration is closed.',
      }),
    )
    expect(isFlowSubmittable(flow, form, closed)).toBe(false)
  })

  it('identifier: a held reply does not submit while the re-ask is in flight', () => {
    // The one price of holding the reveal across a lookup (HIL-646): the form
    // must not go out on a verdict the machine is already re-asking about.
    const flow = { ...INITIAL_FLOW, identifierKind: 'email' as const }
    const form = { ...EMPTY_FORM, identifier: 'a@b.com', password: 'secret-1' }
    const held: DetectionState = { status: 'pending', result: detected() }
    expect(isFlowSubmittable(flow, form, held)).toBe(false)
    expect(isFlowSubmittable(flow, form, resolved(detected()))).toBe(true)
  })

  it('identifier proven: the way on is the primary action, not the submit', () => {
    const flow = {
      ...INITIAL_FLOW,
      intent: 'register' as const,
      identifierKind: 'email' as const,
    }
    const form = { ...EMPTY_FORM, identifier: 'proved@b.com' }
    const state = resolved(
      detected({
        identifier: 'proved@b.com',
        status: 'proven',
        methods: [],
        registerable: [],
      }),
    )
    expect(isFlowSubmittable(flow, form, state)).toBe(false)
  })

  it('a phone never submits from the identifier step', () => {
    const flow = { ...INITIAL_FLOW, identifierKind: 'phone' as const }
    const form = { ...EMPTY_FORM, identifier: '+79991234567', password: 'x' }
    const state = resolved(
      detected({
        identifier: '+79991234567',
        normalized: '+79991234567',
        kind: 'phone',
      }),
    )
    expect(isFlowSubmittable(flow, form, state)).toBe(false)
  })

  it('consent submits on accepted terms only', () => {
    const flow = { ...INITIAL_FLOW, step: 'consent' as const }
    expect(isFlowSubmittable(flow, EMPTY_FORM, idle)).toBe(false)
    expect(
      isFlowSubmittable(flow, { ...EMPTY_FORM, consentAccepted: true }, idle, {
        status: 'ready',
        terms: consentTerms(),
      }),
    ).toBe(true)
  })

  it('code and the second-factor code steps submit on a non-empty code', () => {
    for (const step of [
      'code',
      'second_factor',
      'second_factor_setup',
    ] as const) {
      const flow = { ...INITIAL_FLOW, step }
      expect(isFlowSubmittable(flow, EMPTY_FORM, idle)).toBe(false)
      expect(
        isFlowSubmittable(flow, { ...EMPTY_FORM, code: '123456' }, idle),
      ).toBe(true)
    }
  })

  it('the backup codes wait for "I have saved these codes"; the removal screens always submit', () => {
    const codes = { ...INITIAL_FLOW, step: 'second_factor_codes' as const }
    expect(isFlowSubmittable(codes, EMPTY_FORM, idle)).toBe(false)
    expect(
      isFlowSubmittable(codes, { ...EMPTY_FORM, backupCodesSaved: true }, idle),
    ).toBe(true)
    for (const step of [
      'second_factor_reset',
      'second_factor_reset_requested',
    ] as const) {
      expect(
        isFlowSubmittable({ ...INITIAL_FLOW, step }, EMPTY_FORM, idle),
      ).toBe(true)
    }
  })

  it('set_password needs the minimum length; external never; done always', () => {
    expect(
      isFlowSubmittable(
        { ...INITIAL_FLOW, step: 'set_password' },
        { ...EMPTY_FORM, newPassword: 'x'.repeat(PASSWORD_MIN_LENGTH) },
        idle,
      ),
    ).toBe(true)
    expect(
      isFlowSubmittable(
        { ...INITIAL_FLOW, step: 'external' },
        EMPTY_FORM,
        idle,
      ),
    ).toBe(false)
    expect(
      isFlowSubmittable({ ...INITIAL_FLOW, step: 'done' }, EMPTY_FORM, idle),
    ).toBe(true)
  })
})

describe('detection', () => {
  it('debounces: no lookup before the quiet window, one after', async () => {
    const onDetect = vi.fn(async (identifier: string) =>
      detected({ identifier }),
    )
    const flow = setup({ onDetect })
    flow.setField('identifier', 'a@b.com')
    expect(flow.detection.get().status).toBe('pending')
    expect(onDetect).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS)
    expect(onDetect).toHaveBeenCalledTimes(1)
    expect(flow.detection.get().status).toBe('resolved')
  })

  it('spends no lookup on a partial or unrecognized value', async () => {
    const onDetect = vi.fn(async (identifier: string) =>
      detected({ identifier }),
    )
    const flow = setup({ onDetect })
    flow.setField('identifier', 'a@')
    flow.setField('identifier', 'john doe')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS)
    expect(onDetect).not.toHaveBeenCalled()
    expect(flow.detection.get().status).toBe('idle')
  })

  it('drops a reply to a value the user has since retyped', async () => {
    let release: (value: IdentifierDetection) => void = () => undefined
    const first = new Promise<IdentifierDetection>((resolve) => {
      release = resolve
    })
    const onDetect = vi
      .fn<(identifier: string) => Promise<IdentifierDetection>>()
      .mockReturnValueOnce(first)
      .mockImplementation(async (identifier) =>
        detected({ identifier, status: 'none', methods: [] }),
      )
    const flow = setup({ onDetect })
    await typeAndDetect(flow, 'a@b.com')
    flow.setField('identifier', 'new@b.com')
    release(detected({ identifier: 'a@b.com' }))
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS)
    // The stale active-account reply must not have leaked into the new value's
    // resolution — the second lookup's none-account result stands.
    expect(flow.detection.get().result?.identifier).toBe('new@b.com')
    expect(flow.detection.get().result?.status).toBe('none')
  })

  it('matches by the request ECHO: a normalized phone keeps its own reply', async () => {
    const typed = '+7 999 123-45-67'
    const flow = setup({
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: '+79991234567',
          kind: 'phone',
          methods: ['sms'],
        }),
    })
    await typeAndDetect(flow, typed)
    expect(flow.detection.get().status).toBe('resolved')
    expect(flow.detection.get().result?.normalized).toBe('+79991234567')
  })

  it('an unanswered lookup reveals nothing (no degraded state)', async () => {
    const flow = setup({
      onDetect: () => new Promise<IdentifierDetection>(() => undefined),
    })
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.detection.get().status).toBe('pending')
    expect(flow.submittable.get()).toBe(false)
    expect(flow.primaryAction.get()).toBeNull()
  })

  it('a rejected lookup rolls back to idle, not to an error', async () => {
    const flow = setup({
      onDetect: async () => {
        throw new Error('transport down')
      },
    })
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.detection.get()).toEqual({ status: 'idle', result: null })
    expect(flow.error.get()).toBeNull()
  })

  it('an emptied field rolls detection back to idle', async () => {
    const flow = setup()
    await typeAndDetect(flow, 'a@b.com')
    flow.setField('identifier', '')
    expect(flow.detection.get().status).toBe('idle')
  })

  it('orders two in-flight lookups of the SAME text (type, edit away, retype)', async () => {
    let releaseFirst: (value: IdentifierDetection) => void = () => undefined
    const first = new Promise<IdentifierDetection>((resolve) => {
      releaseFirst = resolve
    })
    const onDetect = vi
      .fn<(identifier: string) => Promise<IdentifierDetection>>()
      .mockReturnValueOnce(first)
      .mockImplementation(async (identifier) => detected({ identifier }))
    const flow = setup({ onDetect })
    await typeAndDetect(flow, 'a@b.com')
    flow.setField('identifier', 'a@b.co')
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.detection.get().status).toBe('resolved')
    // The stale first reply's echo matches the field again — only the
    // sequence guard can drop it.
    releaseFirst(
      detected({ identifier: 'a@b.com', status: 'none', methods: [] }),
    )
    await vi.advanceTimersByTimeAsync(0)
    expect(flow.detection.get().result?.status).toBe('active')
    expect(flow.flow.get().intent).toBe('login')
  })

  it('re-emitting the same value retries a failed lookup', async () => {
    const onDetect = vi
      .fn<(identifier: string) => Promise<IdentifierDetection>>()
      .mockRejectedValueOnce(new Error('blip'))
      .mockImplementation(async (identifier) => detected({ identifier }))
    const flow = setup({ onDetect })
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.detection.get().status).toBe('idle')
    flow.setField('identifier', 'a@b.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS)
    expect(onDetect).toHaveBeenCalledTimes(2)
    expect(flow.detection.get().status).toBe('resolved')
  })
})

describe('the reveal is held across a new lookup (HIL-646)', () => {
  /** A lookup answering "account" for one address and "free" for any other. */
  function borderLookup() {
    return vi.fn(async (identifier: string) =>
      identifier === 'a@b.com'
        ? detected({ identifier })
        : detected({ identifier, status: 'none', methods: [] }),
    )
  }

  it('keeps the previous reply on screen until the new one lands', async () => {
    // The defect itself: editing a character across the "account exists ↔ free"
    // border used to redraw the form TWICE — once to nothing while the lookup
    // ran, once to the new composition.
    const flow = setup({ onDetect: borderLookup() })
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.detection.get()).toEqual({
      status: 'resolved',
      result: detected({ identifier: 'a@b.com' }),
    })
    flow.setField('identifier', 'a@b.co')
    expect(flow.detection.get()).toEqual({
      status: 'pending',
      result: detected({ identifier: 'a@b.com' }),
    })
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS)
    expect(flow.detection.get()).toEqual({
      status: 'resolved',
      result: detected({ identifier: 'a@b.co', status: 'none', methods: [] }),
    })
  })

  it('mutes the submit while the held reveal is being re-asked about', async () => {
    // A free address submits on the answer alone (HIL-825), so only the status
    // gate can stop it going out on the held verdict.
    const flow = setup({ onDetect: borderLookup() })
    await typeAndDetect(flow, 'free@b.com')
    expect(flow.submittable.get()).toBe(true)
    flow.setField('identifier', 'free2@b.com')
    expect(flow.detection.get().result?.identifier).toBe('free@b.com')
    expect(flow.submittable.get()).toBe(false)
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS)
    expect(flow.submittable.get()).toBe(true)
  })

  it('drops the held reply when the new lookup fails', async () => {
    // No degraded state (rules-and-violations §A): a reply nobody confirmed
    // must not keep a reveal alive that the machine can no longer stand behind.
    let fail = false
    const flow = setup({
      onDetect: async (identifier) => {
        if (fail) {
          throw new Error('transport down')
        }

        return detected({ identifier })
      },
    })
    await typeAndDetect(flow, 'a@b.com')
    fail = true
    await typeAndDetect(flow, 'a@b.co')
    expect(flow.detection.get()).toEqual({ status: 'idle', result: null })
  })
})

describe('intent derivation from the detection reply', () => {
  it('active → login on the identifier step', async () => {
    const flow = setup()
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.flow.get()).toMatchObject({
      step: 'identifier',
      intent: 'login',
    })
    expect(flow.screenKey.get()).toBe('sign_in')
  })

  it('none with open registration → register, still on the identifier step', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({ identifier, status: 'none', methods: [] }),
    })
    await typeAndDetect(flow, 'new@b.com')
    expect(flow.flow.get()).toMatchObject({
      step: 'identifier',
      intent: 'register',
    })
    expect(flow.screenKey.get()).toBe('create_account')
  })

  it('none with registration closed → no offer: login intent, nothing to press', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({ identifier, status: 'none', methods: [], registerable: [] }),
    })
    await typeAndDetect(flow, 'new@b.com')
    expect(flow.flow.get().intent).toBe('login')
    expect(flow.submittable.get()).toBe(false)
    expect(flow.primaryAction.get()).toBeNull()
  })

  it('a free address is submittable the moment the lookup answers — no password there any more', async () => {
    // HIL-825 took the password off the identifier step: registration asks for
    // one after the code, so there is nothing here to measure and the button
    // lives on the ANSWER about the address alone.
    const flow = setup({
      onDetect: async (identifier) =>
        detected({ identifier, status: 'none', methods: [] }),
    })
    await typeAndDetect(flow, 'new@b.com')
    expect(flow.form.get().password).toBe('')
    expect(flow.submittable.get()).toBe(true)
    expect(flow.primaryAction.get()).toEqual({ kind: 'submit' })
  })

  it('a proved reservation goes to the password screen WITHOUT a send', async () => {
    const onSubmit = vi.fn(async () => ({ ok: true }))
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({
          identifier,
          status: 'proven',
          methods: [],
          registerable: [],
        }),
    })
    await typeAndDetect(flow, 'proved@b.com')
    expect(flow.flow.get()).toMatchObject({
      step: 'set_password',
      intent: 'register',
    })
    expect(flow.screenKey.get()).toBe('set_first_password')
    expect(onSubmit).not.toHaveBeenCalled()
  })

  it('pending reservation parks on the code screen WITHOUT a send', async () => {
    const onSubmit = vi.fn(async () => ({ ok: true }))
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({ identifier, status: 'pending', methods: [] }),
    })
    await typeAndDetect(flow, 'reserved@b.com')
    expect(flow.flow.get()).toMatchObject({ step: 'code', intent: 'register' })
    expect(flow.screenKey.get()).toBe('confirm_identifier')
    expect(onSubmit).not.toHaveBeenCalled()
  })
})

describe('primaryAction — the six shapes', () => {
  it('submit: an active email account with a password', async () => {
    const flow = setup()
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.primaryAction.get()).toEqual({ kind: 'submit' })
  })

  it('method: a passwordless account promotes its passwordless method', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({ identifier, methods: [MAGIC_LINK_METHOD_KEY] }),
    })
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.primaryAction.get()).toEqual({
      kind: 'method',
      key: MAGIC_LINK_METHOD_KEY,
    })
  })

  it('channel: a phone signs in by its primary code channel', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          methods: ['sms'],
        }),
    })
    await typeAndDetect(flow, '+79991234567')
    expect(flow.primaryAction.get()).toEqual({ kind: 'channel', key: 'sms' })
  })

  it('resume_password: an address this browser has already proved', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({
          identifier,
          status: 'proven',
          methods: [],
          registerable: [],
        }),
    })
    await typeAndDetect(flow, 'proved@b.com')
    flow.backToIdentifier()
    await settleRefresh()
    expect(flow.screenKey.get()).toBe('proven_identifier')
    expect(flow.primaryAction.get()).toEqual({ kind: 'resume_password' })
    expect(flow.submittable.get()).toBe(false)
  })

  it('null: before the detection resolved', () => {
    const flow = setup()
    expect(flow.primaryAction.get()).toBeNull()
  })

  it('null: a parked external ceremony has no primary control', async () => {
    const flow = setup()
    flow.applyExternal({ step: 'external', methodKey: 'passkey' })
    expect(flow.primaryAction.get()).toBeNull()
  })

  it('passwordless-only registration promotes the registerable method, never a dead submit', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({
          identifier,
          status: 'none',
          methods: [],
          registerable: ['passkey'],
        }),
    })
    await typeAndDetect(flow, 'new@b.com')
    expect(flow.primaryAction.get()).toEqual({ kind: 'method', key: 'passkey' })
    flow.setField('password', 'x'.repeat(PASSWORD_MIN_LENGTH))
    expect(flow.submittable.get()).toBe(false)
  })
})

describe('screenKey — all twenty screens', () => {
  it('derives every screen from the axes', () => {
    // The third element is the resolved lookup: only the identifier step
    // consults one, and only a `pending` (HIL-651) or `proven` (HIL-825) reply
    // changes what it draws.
    const cases: ReadonlyArray<
      [Partial<AuthFlowState>, AuthFlowScreen, IdentifierDetection?]
    > = [
      [{}, 'sign_in'],
      [{ intent: 'register' }, 'create_account'],
      [
        { intent: 'register' },
        'held_identifier',
        detected({ status: 'pending', methods: [] }),
      ],
      [
        { intent: 'register' },
        'proven_identifier',
        detected({ status: 'proven', methods: [], registerable: [] }),
      ],
      [{ step: 'consent', intent: 'register' }, 'terms'],
      [{ step: 'code', intent: 'register' }, 'confirm_identifier'],
      [{ step: 'code', intent: 'login' }, 'enter_code'],
      [{ step: 'code', intent: 'recovery' }, 'reset_code'],
      [
        { step: 'code', intent: 'register', methodKey: MAGIC_LINK_METHOD_KEY },
        'check_inbox',
      ],
      [
        { step: 'code', intent: 'login', methodKey: MAGIC_LINK_METHOD_KEY },
        'check_inbox',
      ],
      [{ step: 'second_factor', intent: 'login' }, 'two_step'],
      [{ step: 'second_factor_setup', intent: 'login' }, 'two_step_setup'],
      [{ step: 'second_factor_codes', intent: 'login' }, 'two_step_codes'],
      [{ step: 'second_factor_reset', intent: 'login' }, 'two_step_reset'],
      [
        { step: 'second_factor_reset_requested', intent: 'login' },
        'two_step_reset_requested',
      ],
      [{ step: 'set_password', intent: 'recovery' }, 'choose_password'],
      [{ step: 'set_password', intent: 'register' }, 'set_first_password'],
      [{ step: 'external', methodKey: 'oauth:github' }, 'waiting_external'],
      [{ step: 'external', methodKey: MAGIC_LINK_METHOD_KEY }, 'check_inbox'],
      [{ step: 'done', intent: 'register' }, 'done_registered'],
      [{ step: 'done', intent: 'recovery' }, 'done_password_changed'],
      [{ step: 'done', intent: 'login' }, 'done_signed_in'],
    ]
    for (const [partial, expected, result] of cases) {
      expect(screenKeyOf({ ...INITIAL_FLOW, ...partial }, result)).toBe(
        expected,
      )
    }
  })
})

describe('registration: consent is a local step before anything is created', () => {
  it('submit from the identifier step moves to consent without a dispatch', async () => {
    const onSubmit = vi.fn(async () => ({ ok: true }))
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({ identifier, status: 'none', methods: [] }),
    })
    await typeAndDetect(flow, 'new@b.com')
    await flow.submit()
    expect(flow.flow.get().step).toBe('consent')
    expect(flow.screenKey.get()).toBe('terms')
    expect(onSubmit).not.toHaveBeenCalled()
  })

  it('the real dispatch happens from consent, with the terms accepted', async () => {
    const onSubmit = vi.fn(async () => ({
      ok: true,
      next: { step: 'code' as const },
      resendAt: Date.now() + 30 * SECOND_MS,
    }))
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({ identifier, status: 'none', methods: [] }),
    })
    await typeAndDetect(flow, 'new@b.com')
    await flow.submit()
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    expect(flow.submittable.get()).toBe(true)
    await flow.submit()
    expect(onSubmit).toHaveBeenCalledWith(
      'submit',
      expect.objectContaining({ step: 'consent', intent: 'register' }),
      expect.objectContaining({ consentAccepted: true }),
    )
    expect(flow.flow.get().step).toBe('code')
    expect(flow.screenKey.get()).toBe('confirm_identifier')
  })

  it('a registering phone hops to consent from its channel choice — nothing dispatches', async () => {
    const onSubmit = vi.fn(async () => ({ ok: true }))
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          status: 'none',
          methods: [],
        }),
    })
    await typeAndDetect(flow, '+79991234567')
    expect(flow.flow.get().intent).toBe('register')
    await flow.chooseChannel('sms')
    expect(flow.flow.get()).toMatchObject({
      step: 'consent',
      channelKey: 'sms',
    })
    expect(onSubmit).not.toHaveBeenCalled()
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    await flow.submit()
    expect(onSubmit).toHaveBeenCalledWith(
      'submit',
      expect.objectContaining({ step: 'consent', channelKey: 'sms' }),
      expect.anything(),
    )
  })

  it('a registering envelope hops to consent — nothing is sent', async () => {
    const onMethodAction = vi.fn(async () => ({ ok: true }))
    const flow = setup({
      onMethodAction,
      onDetect: async (identifier) =>
        detected({ identifier, status: 'none', methods: [] }),
    })
    await typeAndDetect(flow, 'new@b.com')
    expect(flow.flow.get().intent).toBe('register')
    await flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    expect(flow.flow.get()).toMatchObject({
      step: 'consent',
      methodKey: MAGIC_LINK_METHOD_KEY,
    })
    expect(flow.screenKey.get()).toBe('terms')
    expect(onMethodAction).not.toHaveBeenCalled()
  })

  it("consent's submit is the send for the chosen method", async () => {
    const onMethodAction = vi.fn(async () => ({
      ok: true,
      resendAt: Date.now() + 60 * SECOND_MS,
    }))
    const onSubmit = vi.fn(async () => ({ ok: true }))
    const flow = setup({
      onMethodAction,
      onSubmit,
      onDetect: async (identifier) =>
        detected({ identifier, status: 'none', methods: [] }),
    })
    await typeAndDetect(flow, 'new@b.com')
    await flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    await flow.submit()
    expect(onMethodAction).toHaveBeenCalledWith(
      MAGIC_LINK_METHOD_KEY,
      expect.objectContaining({ consentAccepted: true }),
      expect.any(AbortSignal),
    )
    expect(onSubmit).not.toHaveBeenCalled()
    expect(flow.flow.get().step).toBe('code')
    expect(flow.screenKey.get()).toBe('check_inbox')
    expect(flow.resendAvailableAt.get()).toBe(Date.now() + 60 * SECOND_MS)
  })

  it('a refused send keeps the terms screen and says why', async () => {
    const flow = setup({
      onMethodAction: async () => ({
        ok: false,
        code: 'send_cap_reached',
        message: 'Too many codes',
      }),
      onDetect: async (identifier) =>
        detected({ identifier, status: 'none', methods: [] }),
    })
    await typeAndDetect(flow, 'new@b.com')
    await flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    await flow.submit()
    expect(flow.flow.get().step).toBe('consent')
    expect(flow.error.get()).toEqual({
      message: 'Too many codes',
      code: 'send_cap_reached',
    })
  })

  it('a signing-in envelope still sends at once', async () => {
    const onMethodAction = vi.fn(async () => ({ ok: true }))
    const flow = setup({ onMethodAction })
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.flow.get().intent).toBe('login')
    await flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    expect(onMethodAction).toHaveBeenCalledWith(
      MAGIC_LINK_METHOD_KEY,
      expect.anything(),
      expect.any(AbortSignal),
    )
    expect(flow.flow.get().step).toBe('code')
    expect(flow.screenKey.get()).toBe('check_inbox')
  })

  it('a sent letter leaves the code field empty, whatever was in it before', async () => {
    const flow = setup({ onMethodAction: vi.fn(async () => ({ ok: true })) })
    await typeAndDetect(flow, 'a@b.com')
    flow.setField('code', '999999')
    await flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    expect(flow.form.get().code).toBe('')
    expect(flow.submittable.get()).toBe(false)
  })

  it('a send in flight still parks in external, where a cancel can end it', async () => {
    let release: () => void = () => undefined
    const sending = new Promise<AuthFlowSubmitOutcome>((resolve) => {
      release = () => {
        resolve({ ok: true })
      }
    })
    const flow = setup({ onMethodAction: vi.fn(async () => sending) })
    await typeAndDetect(flow, 'a@b.com')
    const choosing = flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    expect(flow.flow.get().step).toBe('external')
    expect(flow.screenKey.get()).toBe('check_inbox')
    release()
    await choosing
    expect(flow.flow.get().step).toBe('code')
  })

  it('a code the backend refuses leaves the waiting screen exactly where it is', async () => {
    const onSubmit = vi.fn(async () => ({
      ok: false,
      code: 'magic_link_invalid',
      message: 'That code did not work',
    }))
    const flow = setup({
      onSubmit,
      onMethodAction: vi.fn(async () => ({ ok: true })),
    })
    await typeAndDetect(flow, 'a@b.com')
    await flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    flow.setField('code', '000001')
    await flow.submit()
    expect(onSubmit).toHaveBeenCalledWith(
      'submit',
      expect.objectContaining({
        step: 'code',
        methodKey: MAGIC_LINK_METHOD_KEY,
      }),
      expect.objectContaining({ code: '000001' }),
    )
    expect(flow.flow.get().step).toBe('code')
    expect(flow.screenKey.get()).toBe('check_inbox')
    expect(flow.error.get()).toEqual({
      message: 'That code did not work',
      code: 'magic_link_invalid',
    })
  })

  it('a refused send falls back to the identifier field, not the code step', async () => {
    const flow = setup({
      onMethodAction: async () => ({ ok: false, code: 'send_cap_reached' }),
    })
    await typeAndDetect(flow, 'a@b.com')
    await flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    expect(flow.flow.get()).toMatchObject({
      step: 'identifier',
      methodKey: null,
    })
  })
})

describe('code channels: choosing the channel IS the send', () => {
  async function phoneFlow(onSubmit: AuthFlowOptions['onSubmit']) {
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          methods: ['sms'],
        }),
    })
    await typeAndDetect(flow, '+79991234567')

    return flow
  }

  it('puts the key into the state and dispatches; the backend moves to code', async () => {
    const onSubmit = vi.fn(async () => ({
      ok: true,
      next: { step: 'code' as const },
      resendAt: Date.now() + 60 * SECOND_MS,
    }))
    const flow = await phoneFlow(onSubmit)
    await flow.chooseChannel('sms')
    expect(onSubmit).toHaveBeenCalledWith(
      'submit',
      expect.objectContaining({ channelKey: 'sms' }),
      expect.anything(),
    )
    expect(flow.flow.get()).toMatchObject({ step: 'code', channelKey: 'sms' })
    expect(flow.screenKey.get()).toBe('enter_code')
  })

  it('ignores a channel outside the applicable registry', async () => {
    const onSubmit = vi.fn(async () => ({ ok: true }))
    const flow = await phoneFlow(onSubmit)
    await flow.chooseChannel('carrier_pigeon')
    expect(onSubmit).not.toHaveBeenCalled()
    expect(flow.flow.get().channelKey).toBeNull()
  })

  it('honors the resend cooldown: switching channels does not re-send', async () => {
    const onSubmit = vi.fn(async () => ({
      ok: true,
      next: { step: 'code' as const },
      resendAt: Date.now() + 30 * SECOND_MS,
    }))
    const flow = await phoneFlow(onSubmit)
    await flow.chooseChannel('sms')
    await flow.chooseChannel('telegram')
    expect(onSubmit).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(31 * SECOND_MS)
    await flow.chooseChannel('telegram')
    expect(onSubmit).toHaveBeenCalledTimes(2)
  })
})

describe('resend gate', () => {
  it('blocks resend() until the backend-allowed moment, then re-arms', async () => {
    const onSubmit = vi.fn(async () => ({
      ok: true,
      next: { step: 'code' as const },
      resendAt: Date.now() + 30 * SECOND_MS,
    }))
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          methods: ['sms'],
        }),
    })
    await typeAndDetect(flow, '+79991234567')
    await flow.chooseChannel('sms')
    expect(flow.resendAvailableAt.get()).toBe(Date.now() + 30 * SECOND_MS)
    await flow.resend()
    expect(onSubmit).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(31 * SECOND_MS)
    await flow.resend()
    expect(onSubmit).toHaveBeenCalledTimes(2)
    expect(onSubmit).toHaveBeenLastCalledWith(
      'resend',
      expect.anything(),
      expect.anything(),
    )
  })

  it('a ceremony outcome arms the gate too (a magic-link send)', async () => {
    const flow = setup({
      onMethodAction: async () => ({
        ok: true,
        next: { step: 'external' as const },
        resendAt: Date.now() + 60 * SECOND_MS,
      }),
    })
    await typeAndDetect(flow, 'a@b.com')
    await flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    expect(flow.resendAvailableAt.get()).toBe(Date.now() + 60 * SECOND_MS)
  })
})

describe('second factor', () => {
  it('carries the backup-code and trust-device flags into the dispatch', async () => {
    const onSubmit = vi
      .fn<AuthFlowOptions['onSubmit']>()
      .mockResolvedValueOnce({ ok: true, next: { step: 'second_factor' } })
      .mockResolvedValue({ ok: true })
    const flow = setup({ onSubmit })
    await typeAndDetect(flow, 'a@b.com')
    flow.setField('password', 'secret-1')
    await flow.submit()
    expect(flow.flow.get().step).toBe('second_factor')
    expect(flow.screenKey.get()).toBe('two_step')
    flow.setField('code', 'ABCD-1234')
    flow.setField('usingBackupCode', true)
    flow.setField('trustDevice', true)
    await flow.submit()
    expect(onSubmit).toHaveBeenLastCalledWith(
      'submit',
      expect.objectContaining({ step: 'second_factor' }),
      expect.objectContaining({
        code: 'ABCD-1234',
        usingBackupCode: true,
        trustDevice: true,
      }),
    )
  })
})

describe('the two return points and cancelMethod', () => {
  it('backToIdentifier from consent keeps everything typed', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({ identifier, status: 'none', methods: [] }),
    })
    await typeAndDetect(flow, 'new@b.com')
    flow.setField('password', 'x'.repeat(PASSWORD_MIN_LENGTH))
    await flow.submit()
    flow.backToIdentifier()
    expect(flow.flow.get()).toMatchObject({
      step: 'identifier',
      intent: 'register',
    })
    expect(flow.form.get()).toMatchObject({
      identifier: 'new@b.com',
      password: 'x'.repeat(PASSWORD_MIN_LENGTH),
    })
  })

  it('backToIdentifier from the registration code screen', async () => {
    const onDetect = vi.fn(async (identifier: string) =>
      detected({ identifier, status: 'pending', methods: [] }),
    )
    const flow = setup({ onDetect })
    await typeAndDetect(flow, 'reserved@b.com')
    expect(flow.flow.get().step).toBe('code')
    flow.backToIdentifier()
    await settleRefresh()
    // The return asks the lookup again, undebounced, and the answer draws the
    // screen WITHOUT taking the step back away (HIL-651).
    expect(onDetect).toHaveBeenCalledTimes(2)
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.form.get().identifier).toBe('reserved@b.com')
    expect(flow.screenKey.get()).toBe('held_identifier')
    expect(flow.primaryAction.get()).toEqual({ kind: 'resume_code' })
  })

  it('leaves the code screen whatever intent opened it (HIL-829)', async () => {
    // The machine half of "every code screen has a way out": what the surface
    // adds is the wording and the cancel it sends beside this call, and neither
    // of those reaches here. Register arrives by a held address, recovery by the
    // key icon, sign-in by a backend that named the step.
    const register = setup({
      onDetect: async (identifier) =>
        detected({ identifier, status: 'pending', methods: [] }),
    })
    await typeAndDetect(register, 'reserved@b.com')
    const recovery = setup()
    await typeAndDetect(recovery, 'a@b.com')
    recovery.startRecovery()
    const login = setup({
      onSubmit: async () => ({
        ok: true,
        next: { step: 'code' as const, intent: 'login' as const },
      }),
    })
    await typeAndDetect(login, 'a@b.com')
    login.setField('password', 'x'.repeat(PASSWORD_MIN_LENGTH))
    await login.submit()

    for (const flow of [register, recovery, login]) {
      expect(flow.flow.get().step).toBe('code')
      flow.backToIdentifier()
      await settleRefresh()
      expect(flow.flow.get().step).toBe('identifier')
      // What was typed survives the way out on every one of them: the field is
      // cleared by an EDIT, never by leaving a screen.
      expect(flow.form.get().identifier).not.toBe('')
    }
  })

  it('cancelMethod re-asks the lookup too — the ceremony left an old answer behind', async () => {
    let status: IdentifierDetection['status'] = 'none'
    let settle: (outcome: AuthFlowSubmitOutcome) => void = () => undefined
    const onDetect = vi.fn(async (identifier: string) =>
      detected({
        identifier,
        status,
        methods: [],
        registerable: [MAGIC_LINK_METHOD_KEY],
      }),
    )
    const flow = setup({
      onDetect,
      // The send the terms screen makes (HIL-417) is the very thing that
      // reserves the address, so the answer behind the field changes while the
      // person is parked on the ceremony.
      onMethodAction: () => {
        status = 'pending'

        return new Promise((resolve) => {
          settle = resolve
        })
      },
    })
    await typeAndDetect(flow, 'new@b.com')
    await flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    const sending = flow.submit()
    expect(flow.flow.get().step).toBe('consent')
    flow.cancelMethod()
    settle({ ok: true })
    await sending
    await settleRefresh()
    expect(onDetect).toHaveBeenCalledTimes(2)
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.screenKey.get()).toBe('held_identifier')
  })

  it('cancelMethod abandons the parked ceremony and returns to the field', async () => {
    const flow = setup({
      onMethodAction: () => new Promise<AuthFlowSubmitOutcome>(() => undefined),
    })
    void flow.chooseMethod('passkey')
    expect(flow.flow.get()).toMatchObject({
      step: 'external',
      methodKey: 'passkey',
    })
    flow.cancelMethod()
    expect(flow.flow.get()).toMatchObject({
      step: 'identifier',
      methodKey: null,
    })
  })

  it('cancelMethod aborts the ceremony ITSELF — the driver is told, not just forgotten', () => {
    const aborted: string[] = []
    const flow = setup({
      onMethodAction: (key, _form, signal) => {
        signal.addEventListener('abort', () => aborted.push(key))

        return new Promise<AuthFlowSubmitOutcome>(() => undefined)
      },
    })
    void flow.chooseMethod('passkey')
    expect(aborted).toEqual([])
    flow.cancelMethod()
    expect(aborted).toEqual(['passkey'])
  })

  it('cancelMethod reaches the send a registration starts from the terms screen', async () => {
    const aborted: string[] = []
    const flow = setup({
      onDetect: async (identifier) =>
        detected({ identifier, status: 'none', methods: [] }),
      onMethodAction: (key, _form, signal) => {
        signal.addEventListener('abort', () => aborted.push(key))

        return new Promise<AuthFlowSubmitOutcome>(() => undefined)
      },
    })
    await typeAndDetect(flow, 'new@b.com')
    await flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    void flow.submit()
    expect(aborted).toEqual([])
    flow.cancelMethod()
    expect(aborted).toEqual([MAGIC_LINK_METHOD_KEY])
    expect(flow.flow.get()).toMatchObject({
      step: 'identifier',
      methodKey: null,
    })
    expect(flow.pending.get()).toBe(false)
  })

  it('cancelMethod on the terms screen with nothing sent yet does nothing — that is Back', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({ identifier, status: 'none', methods: [] }),
    })
    await typeAndDetect(flow, 'new@b.com')
    await flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    flow.cancelMethod()
    expect(flow.flow.get()).toMatchObject({
      step: 'consent',
      methodKey: MAGIC_LINK_METHOD_KEY,
    })
  })

  it('cancelMethod releases pending — the controls come back to life', async () => {
    const onSubmit = vi.fn(async () => ({ ok: true }))
    const flow = setup({
      onSubmit,
      // An abandoned popup: the ceremony promise never settles at all.
      onMethodAction: () => new Promise<{ ok: boolean }>(() => undefined),
    })
    await typeAndDetect(flow, 'a@b.com')
    void flow.chooseMethod('passkey')
    expect(flow.pending.get()).toBe(true)
    flow.cancelMethod()
    expect(flow.pending.get()).toBe(false)
    flow.setField('password', 'secret-1')
    await flow.submit()
    expect(onSubmit).toHaveBeenCalledTimes(1)
  })

  it('failMethod ends the parked ceremony with a refusal on the field (HIL-926)', async () => {
    const aborted: string[] = []
    const flow = setup({
      onMethodAction: (key, _form, signal) => {
        signal.addEventListener('abort', () => aborted.push(key))

        return new Promise<AuthFlowSubmitOutcome>(() => undefined)
      },
    })
    await typeAndDetect(flow, 'a@b.com')
    void flow.chooseMethod('passkey')
    expect(flow.flow.get().step).toBe('external')
    flow.failMethod('OAuth login failed. Please try again.')
    expect(aborted).toEqual(['passkey'])
    expect(flow.pending.get()).toBe(false)
    expect(flow.flow.get()).toMatchObject({
      step: 'identifier',
      methodKey: null,
    })
    expect(flow.error.get()).toEqual({
      message: 'OAuth login failed. Please try again.',
      code: null,
    })
    await settleRefresh()
    // The lookup the return fires does not take the refusal away.
    expect(flow.error.get()).toEqual({
      message: 'OAuth login failed. Please try again.',
      code: null,
    })
  })

  it('failMethod with nothing parked changes neither the step nor the error', async () => {
    const flow = setup({
      onSubmit: async () => ({ ok: false, message: 'Wrong password' }),
    })
    await typeAndDetect(flow, 'a@b.com')
    flow.setField('password', 'secret-1')
    await flow.submit()
    const before = flow.flow.get()
    flow.failMethod('OAuth login failed. Please try again.')
    expect(flow.flow.get()).toEqual(before)
    expect(flow.error.get()).toEqual({ message: 'Wrong password', code: null })
  })

  it('the next chosen method takes the refusal failMethod left', async () => {
    const flow = setup({
      onMethodAction: () => new Promise<AuthFlowSubmitOutcome>(() => undefined),
    })
    await typeAndDetect(flow, 'a@b.com')
    void flow.chooseMethod('passkey')
    flow.failMethod('OAuth login failed. Please try again.')
    expect(flow.error.get()).not.toBeNull()
    void flow.chooseMethod('passkey')
    expect(flow.error.get()).toBeNull()
  })
})

describe('an address held by this browser (HIL-651)', () => {
  it('stops offering "Create account" when the address got reserved in between', async () => {
    // The defect itself: `none` was answered BEFORE the reservation, the flow
    // left the field, and the return drew its offer from that dead answer —
    // inviting the person to register an address they had just reserved.
    let status: IdentifierDetection['status'] = 'none'
    const flow = setup({
      onDetect: async (identifier) =>
        detected({ identifier, status, methods: [] }),
      onSubmit: async () => ({ ok: true, next: { step: 'code' as const } }),
    })
    await typeAndDetect(flow, 'new@b.com')
    expect(flow.screenKey.get()).toBe('create_account')
    await flow.submit()
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    await flow.submit()
    expect(flow.flow.get().step).toBe('code')
    status = 'pending'
    flow.backToIdentifier()
    await settleRefresh()
    expect(flow.screenKey.get()).not.toBe('create_account')
    expect(flow.screenKey.get()).toBe('held_identifier')
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.submittable.get()).toBe(false)
  })

  it('the return takes the reveal away instead of holding it (HIL-646)', async () => {
    // The holding of HIL-646 is for a TYPED re-ask only. Here the screen just
    // changed and nobody is typing: keeping the old verdict on it would draw
    // exactly the stale answer this describe exists to forbid.
    const flow = setup({
      onDetect: async (identifier) =>
        detected({ identifier, status: 'pending', methods: [] }),
    })
    await typeAndDetect(flow, 'reserved@b.com')
    expect(flow.flow.get().step).toBe('code')
    flow.backToIdentifier()
    expect(flow.detection.get()).toEqual({ status: 'pending', result: null })
    await settleRefresh()
    expect(flow.detection.get().status).toBe('resolved')
  })

  it('still parks on the code step when the held address is TYPED again', async () => {
    // The existing path the lookup alone owns: an edit keeps its right to move
    // the step, and only the return gives it up.
    const flow = setup({
      onDetect: async (identifier) =>
        detected({ identifier, status: 'pending', methods: [] }),
    })
    await typeAndDetect(flow, 'reserved@b.com')
    expect(flow.flow.get().step).toBe('code')
    flow.backToIdentifier()
    await settleRefresh()
    expect(flow.flow.get().step).toBe('identifier')
    await typeAndDetect(flow, '')
    await typeAndDetect(flow, 'reserved@b.com')
    expect(flow.flow.get()).toMatchObject({ step: 'code', intent: 'register' })
  })

  it('resumeProvenRegistration goes on to the password, sending nothing and asking nothing', async () => {
    const onDetect = vi.fn(async (identifier: string) =>
      detected({
        identifier,
        status: 'proven',
        methods: [],
        registerable: [],
      }),
    )
    const onSubmit = vi.fn(async () => ({ ok: true }))
    const flow = setup({ onDetect, onSubmit })
    await typeAndDetect(flow, 'proved@b.com')
    flow.backToIdentifier()
    await settleRefresh()
    // Walking back to the field does NOT take the step away again, which is why
    // the screen offers the way on rather than moving on its own (HIL-825).
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.screenKey.get()).toBe('proven_identifier')
    const asked = onDetect.mock.calls.length
    flow.resumeProvenRegistration()
    expect(flow.flow.get()).toMatchObject({
      step: 'set_password',
      intent: 'register',
    })
    expect(flow.screenKey.get()).toBe('set_first_password')
    expect(onSubmit).not.toHaveBeenCalled()
    expect(onDetect).toHaveBeenCalledTimes(asked)
  })

  it('resumeHeldRegistration returns to the code, sending nothing and asking nothing', async () => {
    const onDetect = vi.fn(async (identifier: string) =>
      detected({ identifier, status: 'pending', methods: [] }),
    )
    const onSubmit = vi.fn(async () => ({ ok: true }))
    const flow = setup({ onDetect, onSubmit })
    await typeAndDetect(flow, 'reserved@b.com')
    flow.backToIdentifier()
    await settleRefresh()
    expect(flow.screenKey.get()).toBe('held_identifier')
    const asked = onDetect.mock.calls.length
    flow.resumeHeldRegistration()
    expect(flow.flow.get()).toMatchObject({ step: 'code', intent: 'register' })
    expect(flow.screenKey.get()).toBe('confirm_identifier')
    expect(onSubmit).not.toHaveBeenCalled()
    expect(onDetect).toHaveBeenCalledTimes(asked)
    // No deadline is invented for a code this browser never re-sent.
    expect(flow.expiresAt.get()).toBeNull()
    expect(flow.resendAvailableAt.get()).toBeNull()
  })
})

describe('a canceled ceremony that settles anyway', () => {
  /**
   * Run the whole late-outcome sequence: park an icon ceremony, cancel it, wait
   * out `afterMs`, then let the abandoned ceremony resolve.
   *
   * @param outcome What the abandoned ceremony finally resolves to.
   * @param afterMs How long after the cancel it lands.
   * @param registering Whether the flow is registering rather than signing in.
   * @returns The settled machine.
   */
  async function lateOutcome(
    outcome: AuthFlowSubmitOutcome,
    afterMs: number,
    registering = false,
  ): Promise<ReturnType<typeof createAuthFlow>> {
    let release: (value: AuthFlowSubmitOutcome) => void = () => undefined
    const flow = setup({
      onDetect: async (identifier) =>
        detected(registering ? { identifier, status: 'none' } : { identifier }),
      onMethodAction: () =>
        new Promise<AuthFlowSubmitOutcome>((resolve) => {
          release = resolve
        }),
    })
    if (registering) {
      await typeAndDetect(flow, 'new@b.com')
      expect(flow.flow.get().intent).toBe('register')
    }
    // A registration's ceremony starts where the terms are ACCEPTED, not where
    // the method is picked (HIL-417): the choice only hops to consent, and it
    // has to be awaited first — it settles without a dispatch of its own.
    let ceremony: ReturnType<typeof flow.submit> = flow.chooseMethod('passkey')
    if (registering) {
      await ceremony
      flow.setField('consentAccepted', true)
      ceremony = flow.submit()
    }
    flow.cancelMethod()
    await vi.advanceTimersByTimeAsync(afterMs)
    release(outcome)
    await ceremony

    return flow
  }

  it('a LOGIN success inside the window is applied — Cancel, then the finger lands', async () => {
    const flow = await lateOutcome(
      { ok: true, next: { step: 'done' } },
      DEFAULT_EXTERNAL_CANCEL_GRACE_MS,
    )
    expect(flow.flow.get().step).toBe('done')
  })

  it('a LOGIN success past the window is not — that gesture belonged to another moment', async () => {
    const flow = await lateOutcome(
      { ok: true, next: { step: 'done' } },
      DEFAULT_EXTERNAL_CANCEL_GRACE_MS + 1,
    )
    expect(flow.flow.get().step).toBe('identifier')
  })

  it('a REGISTER success is dropped however fresh — the refused account is not undoable', async () => {
    const flow = await lateOutcome(
      { ok: true, next: { step: 'done' } },
      0,
      true,
    )
    expect(flow.flow.get().step).toBe('identifier')
  })

  it('a reset ends the ceremony and outlasts its grace window', async () => {
    const aborted: string[] = []
    let release: (value: AuthFlowSubmitOutcome) => void = () => undefined
    const flow = setup({
      onMethodAction: (key, _form, signal) => {
        signal.addEventListener('abort', () => aborted.push(key))

        return new Promise<AuthFlowSubmitOutcome>((resolve) => {
          release = resolve
        })
      },
    })
    const choice = flow.chooseMethod('passkey')
    flow.cancelMethod()
    // A (re)mount is a stronger forget than a cancel: the device dialog closes
    // and the freshly emptied flow takes nothing from the old ceremony.
    flow.reset()
    expect(aborted).toEqual(['passkey'])
    release({ ok: true, next: { step: 'done' } })
    await choice
    expect(flow.flow.get().step).toBe('identifier')
  })

  it('a late FAILURE is noise under either intent — no error surfaces', async () => {
    const failure: AuthFlowSubmitOutcome = { ok: false, message: 'Timed out' }
    const signingIn = await lateOutcome(failure, 0)
    expect(signingIn.flow.get().step).toBe('identifier')
    expect(signingIn.error.get()).toBeNull()
    const registering = await lateOutcome(failure, 0, true)
    expect(registering.flow.get().step).toBe('identifier')
    expect(registering.error.get()).toBeNull()
  })
})

describe('cancelable Continue (HIL-1557)', () => {
  /** A real auth adapter and subscription owner; only transport and replies are scripted. */
  function waitingContinue() {
    const listeners = new Map<string, Set<(value: unknown) => void>>()
    let state: ConnectionState = 'connected'
    const connection = {
      get state() {
        return state
      },
      reconnectDragging: false,
      send: () => true,
      forgetPageFrames: () => {},
      tableWindowDescriptors: () => ({}),
      on(event: string, handler: (value: unknown) => void) {
        const handlers = listeners.get(event) ?? new Set()
        handlers.add(handler)
        listeners.set(event, handlers)
        return () => handlers.delete(handler)
      },
    } as unknown as HilosConnection
    const scopes = new ScopeManager()
    const pages = bindPageScope(connection, scopes)
    pages.subscribe('main')
    const answers: Array<(result: ActionResult) => void> = []
    const dispatch = vi.fn(() => ({
      done: new Promise<ActionResult>((resolve) => answers.push(resolve)),
    }))
    const actions = createAuthActions({
      connection,
      scopes,
      actions: { dispatch } as unknown as ActionLifecycle,
      channels: [],
    })
    const onSubmit = vi.fn(actions.onSubmit)
    const flow = setup({ onSubmit })
    flow.applyExternal({ step: 'done' })
    return {
      flow,
      pages,
      onSubmit,
      dispatch,
      answer: (result: ActionResult = {}) => answers.shift()!(result),
      setState(next: ConnectionState): void {
        state = next
        for (const listener of listeners.get('state') ?? []) listener(next)
      },
    }
  }

  it('holds pending immediately, accepts one press and keeps it held until the action replies', async () => {
    const { flow, pages, onSubmit, dispatch, answer } = waitingContinue()
    const submitted = flow.submit()
    expect(flow.pending.get()).toBe(true)
    expect(await flow.submit()).toBeUndefined()
    expect(onSubmit).toHaveBeenCalledTimes(1)
    expect(onSubmit.mock.calls[0]![3]?.aborted).toBe(false)
    expect(dispatch).not.toHaveBeenCalled()

    pages.releaseOnSession()
    expect(dispatch).toHaveBeenCalledExactlyOnceWith(
      'hilos_dismiss_session_ack',
      {},
      expect.any(Object),
    )
    await flow.submit()
    expect(onSubmit).toHaveBeenCalledTimes(1)
    expect(flow.pending.get()).toBe(true)
    answer()
    const completion = await submitted
    expect(completion?.isCurrent()).toBe(true)
    expect(flow.pending.get()).toBe(false)
    expect(flow.error.get()).toBeNull()
  })

  it.each([
    'reset',
    'back',
    'identifier',
    'step',
    'intent',
    'method',
    'kind',
    'channel',
    'resume',
  ] as const)(
    'aborts on %s and never dismisses on late subscription readiness',
    async (change) => {
      const { flow, pages, onSubmit, dispatch } = waitingContinue()
      const submitted = flow.submit()
      const signal = onSubmit.mock.calls[0]![3]!
      switch (change) {
        case 'reset':
          flow.reset()
          break
        case 'back':
          flow.backToIdentifier()
          break
        case 'identifier':
          flow.setField('identifier', 'other@example.test')
          break
        case 'step':
          flow.applyExternal({ step: 'code' })
          break
        case 'intent':
          flow.applyExternal({ intent: 'register' })
          break
        case 'method':
          flow.applyExternal({ methodKey: 'oauth:github' })
          break
        case 'kind':
          flow.applyExternal({ identifierKind: 'phone' })
          break
        case 'channel':
          flow.applyExternal({ channelKey: 'sms' })
          break
        case 'resume':
          flow.resume({
            step: 'code',
            intent: 'register',
            identifier: 'other@example.test',
            kind: 'email',
            channel: null,
            expiresAt: null,
            code: null,
            message: null,
            secondFactor: null,
            acceptedRevisions: null,
          })
          break
      }
      expect(signal.aborted).toBe(true)
      expect(flow.pending.get()).toBe(false)
      const changed = flow.flow.get()
      // The abort settles without waiting for any later connection event.
      expect(await submitted).toBeUndefined()
      pages.releaseOnSession()
      expect(dispatch).not.toHaveBeenCalled()
      expect(flow.flow.get()).toEqual(changed)
      expect(flow.error.get()).toBeNull()
    },
  )

  it('keeps a same-scenario echo and the send-progress clear from canceling Continue', async () => {
    const { flow, pages, onSubmit, dispatch, answer } = waitingContinue()
    const submitted = flow.submit()
    flow.applyExternal({ step: 'done', intent: 'login' })
    flow.reportSendProgress(null)
    flow.setField('identifier', '')
    expect(onSubmit.mock.calls[0]![3]?.aborted).toBe(false)
    expect(flow.pending.get()).toBe(true)
    pages.releaseOnSession()
    answer()
    await submitted
    expect(dispatch).toHaveBeenCalledTimes(1)
    expect(flow.pending.get()).toBe(false)
  })

  it('releases pending on unavailable connection and lets another press retry', async () => {
    const { flow, pages, onSubmit, dispatch, answer, setState } =
      waitingContinue()
    const submitted = flow.submit()
    setState('disconnected')
    expect(await submitted).toBeUndefined()
    expect(flow.pending.get()).toBe(false)
    expect(flow.error.get()?.message).toBe(
      'Could not reach the server. Please try again.',
    )
    expect(dispatch).not.toHaveBeenCalled()

    setState('connecting')
    const retried = flow.submit()
    expect(flow.pending.get()).toBe(true)
    expect(flow.error.get()).toBeNull()
    expect(onSubmit.mock.calls[1]![3]).not.toBe(onSubmit.mock.calls[0]![3])
    setState('connected')
    pages.releaseOnSession()
    answer()
    await retried
    expect(dispatch).toHaveBeenCalledTimes(1)
    expect(flow.pending.get()).toBe(false)
  })

  it('does not release or detach the newer Continue when an aborted wait finishes', async () => {
    const { flow, pages, onSubmit, dispatch } = waitingContinue()
    const first = flow.submit()
    flow.reset()
    flow.applyExternal({ step: 'done' })
    const second = flow.submit()
    expect(await first).toBeUndefined()
    expect(flow.pending.get()).toBe(true)
    expect(onSubmit.mock.calls[1]![3]?.aborted).toBe(false)
    flow.reset()
    expect(onSubmit.mock.calls[1]![3]?.aborted).toBe(true)
    await second
    pages.releaseOnSession()
    expect(dispatch).not.toHaveBeenCalled()
    expect(flow.pending.get()).toBe(false)
    expect(flow.error.get()).toBeNull()
  })

  it('detaches before applying its own successful transition and clears pending', async () => {
    const { flow, pages, onSubmit, answer } = waitingContinue()
    const submitted = flow.submit()
    pages.releaseOnSession()
    answer({ reply: { ok: true, next: { step: 'identifier' } } })
    const completion = await submitted
    expect(completion?.isCurrent()).toBe(true)
    expect(onSubmit.mock.calls[0]![3]?.aborted).toBe(false)
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.pending.get()).toBe(false)
    expect(flow.error.get()).toBeNull()
  })

  it.each<AuthFlowSubmitOutcome>([
    { ok: true, next: { step: 'identifier' } },
    { ok: false, message: 'Old refusal', next: { step: 'code' } },
  ])(
    'does not apply a Continue reply after a scenario changes between promise continuations: %j',
    async (outcome) => {
      let answer!: (outcome: AuthFlowSubmitOutcome) => void
      const flow = setup({
        onSubmit: () => new Promise((resolve) => (answer = resolve)),
      })
      flow.applyExternal({ step: 'done', intent: 'register' })
      const submitted = flow.submit()
      answer(outcome)
      // Run the inner onSubmit finally, but not dispatch's acceptance continuation.
      await Promise.resolve()
      flow.applyExternal({ step: 'done', intent: 'recovery' })
      await submitted
      expect(flow.flow.get()).toMatchObject({
        step: 'done',
        intent: 'recovery',
      })
      expect(flow.error.get()).toBeNull()
      expect(flow.pending.get()).toBe(false)
    },
  )

  it('cannot complete a replacement done scenario, whose own Continue still works', async () => {
    const { flow, pages, onSubmit, dispatch, answer } = waitingContinue()
    flow.applyExternal({ intent: 'register' })
    const first = flow.submit()
    flow.applyExternal({ step: 'done', intent: 'recovery' })
    expect(await first).toBeUndefined()
    expect(onSubmit.mock.calls[0]![3]?.aborted).toBe(true)
    expect(dispatch).not.toHaveBeenCalled()

    const second = flow.submit()
    pages.releaseOnSession()
    expect(dispatch).toHaveBeenCalledTimes(1)
    answer()
    expect((await second)?.isCurrent()).toBe(true)
    expect(flow.flow.get()).toMatchObject({ step: 'done', intent: 'recovery' })
    expect(flow.pending.get()).toBe(false)
  })

  it('keeps the newer pending and controller when the old acceptance continuation finishes', async () => {
    const answers: Array<(outcome: AuthFlowSubmitOutcome) => void> = []
    const onSubmit = vi.fn<AuthFlowOptions['onSubmit']>(
      () => new Promise((resolve) => answers.push(resolve)),
    )
    const flow = setup({ onSubmit })
    flow.applyExternal({ step: 'done', intent: 'register' })
    const first = flow.submit()
    answers.shift()!({ ok: false, message: 'Old refusal' })
    await Promise.resolve()
    flow.applyExternal({ step: 'done', intent: 'recovery' })
    const second = flow.submit()
    expect(await first).toBeUndefined()
    expect(onSubmit).toHaveBeenCalledTimes(2)
    expect(flow.pending.get()).toBe(true)
    expect(flow.error.get()).toBeNull()
    expect(onSubmit.mock.calls[1]![3]?.aborted).toBe(false)
    flow.reset()
    expect(onSubmit.mock.calls[1]![3]?.aborted).toBe(true)
    answers.shift()!({ ok: true, next: { step: 'code' } })
    expect(await second).toBeUndefined()
    expect(flow.pending.get()).toBe(false)
    expect(flow.flow.get().step).toBe('identifier')
  })

  it.each(['scenario', 'reset'] as const)(
    'invalidates an accepted completion on %s before submit resumes',
    async (change) => {
      let answer!: (outcome: AuthFlowSubmitOutcome) => void
      const flow = setup({
        onSubmit: () => new Promise((resolve) => (answer = resolve)),
      })
      flow.applyExternal({ step: 'done', intent: 'register' })
      const submitted = flow.submit()
      answer({ ok: true })
      // Dispatch has accepted, but submit's own await has not resumed yet.
      await Promise.resolve()
      expect(flow.pending.get()).toBe(false)
      if (change === 'reset') flow.reset()
      flow.applyExternal({ step: 'done', intent: 'recovery' })
      const completion = await submitted
      expect(completion).toBeDefined()
      expect(completion?.isCurrent()).toBe(false)
      expect(flow.flow.get()).toMatchObject({
        step: 'done',
        intent: 'recovery',
      })
    },
  )

  it('rechecks ownership after the consumer await, even if submit has already resolved', async () => {
    const flow = setup()
    flow.applyExternal({ step: 'done', intent: 'register' })
    const submitted = flow.submit()
    // This reaction runs after submit resolves but before the consumer resumes.
    const replacement = submitted.then((completion) => {
      expect(completion?.isCurrent()).toBe(true)
      flow.applyExternal({ step: 'done', intent: 'recovery' })
    })
    const completion = await submitted
    expect(completion?.isCurrent()).toBe(false)
    expect(flow.flow.get()).toMatchObject({ step: 'done', intent: 'recovery' })
    expect(flow.error.get()).toBeNull()
    await replacement
    expect((await flow.submit())?.isCurrent()).toBe(true)
  })

  it('invalidates a completion when reset returns to identical done values with a new pending', async () => {
    const { flow, pages, answer, onSubmit } = waitingContinue()
    const submitted = flow.submit()
    pages.releaseOnSession()
    answer()
    const completion = await submitted
    expect(completion?.isCurrent()).toBe(true)
    const acceptedFlow = flow.flow.get()
    flow.reset()
    flow.applyExternal({ step: 'done' })
    const second = flow.submit()
    expect(flow.flow.get()).toEqual(acceptedFlow)
    expect(completion?.isCurrent()).toBe(false)
    expect(flow.pending.get()).toBe(true)
    expect(onSubmit.mock.calls[1]![3]?.aborted).toBe(false)
    answer()
    expect((await second)?.isCurrent()).toBe(true)
    expect(completion?.isCurrent()).toBe(false)
    expect(flow.pending.get()).toBe(false)
  })

  it('expires the accepted snapshot on an echo as well as a newer dispatch', async () => {
    const flow = setup()
    flow.applyExternal({ step: 'done' })
    const first = await flow.submit()
    expect(first?.isCurrent()).toBe(true)
    flow.applyExternal({ step: 'done' })
    expect(first?.isCurrent()).toBe(false)
    const second = await flow.submit()
    expect(second?.isCurrent()).toBe(true)
    const third = await flow.submit()
    expect(second?.isCurrent()).toBe(false)
    expect(third?.isCurrent()).toBe(true)
  })

  it('cleans up a rejected driver without detaching a newer Continue', async () => {
    let reject!: (reason: Error) => void
    const onSubmit = vi.fn<AuthFlowOptions['onSubmit']>(
      () => new Promise(() => {}),
    )
    onSubmit.mockImplementationOnce(
      () => new Promise((_, fail) => (reject = fail)),
    )
    const flow = setup({ onSubmit })
    flow.applyExternal({ step: 'done' })
    const first = flow.submit()
    const refused = expect(first).rejects.toThrow('Driver failed')
    flow.reset()
    flow.applyExternal({ step: 'done' })
    onSubmit.mockImplementationOnce(
      (_action, _flow, _form, signal) =>
        new Promise((resolve) => {
          signal!.addEventListener('abort', () => resolve({ ok: false }))
        }),
    )
    const second = flow.submit()
    reject(new Error('Driver failed'))
    await refused
    expect(flow.pending.get()).toBe(true)
    expect(onSubmit.mock.calls[1]![3]?.aborted).toBe(false)
    flow.reset()
    expect(onSubmit.mock.calls[1]![3]?.aborted).toBe(true)
    expect(await second).toBeUndefined()
    expect(flow.pending.get()).toBe(false)
  })

  it('does not undo or repeat an already sent action when its flow is abandoned', async () => {
    const { flow, pages, onSubmit, dispatch, answer } = waitingContinue()
    const submitted = flow.submit()
    pages.releaseOnSession()
    expect(dispatch).toHaveBeenCalledTimes(1)
    flow.reset()
    expect(onSubmit.mock.calls[0]![3]?.aborted).toBe(true)
    const reset = flow.flow.get()
    pages.releaseOnSession()
    answer({ reply: { ok: true, next: { step: 'done' } } })
    await submitted
    expect(flow.flow.get()).toEqual(reset)
    expect(flow.pending.get()).toBe(false)
    expect(dispatch).toHaveBeenCalledTimes(1)
  })

  it('ignores a late sent reply without clearing the next dispatch pending', async () => {
    const { flow, pages, onSubmit, dispatch, answer } = waitingContinue()
    const first = flow.submit()
    pages.releaseOnSession()
    flow.reset()
    flow.applyExternal({ step: 'done', intent: 'register' })
    const second = flow.submit()
    answer({
      reply: {
        ok: false,
        message: 'Old refusal',
        next: { step: 'identifier' },
      },
    })
    await first
    expect(flow.pending.get()).toBe(true)
    expect(flow.flow.get()).toMatchObject({ step: 'done', intent: 'register' })
    expect(flow.error.get()).toBeNull()
    expect(onSubmit.mock.calls[1]![3]?.aborted).toBe(false)
    answer()
    await second
    expect(flow.pending.get()).toBe(false)
    expect(dispatch).toHaveBeenCalledTimes(2)
  })
})

describe('a dispatch whose surface went away before the answer (HIL-2657)', () => {
  afterEach(() => hilosToasts.clear())

  /** The toasts shown so far, by their words, severity and repeats. */
  function toasts(): { message: string; severity: string; repeats: number }[] {
    return hilosToasts.toasts.get().map(({ message, severity, repeats }) => ({
      message,
      severity,
      repeats,
    }))
  }

  /**
   * Submit from the last step and leave the answer out.
   *
   * @returns The flow, its submit and the means to answer it.
   */
  function submitting(): {
    flow: ReturnType<typeof setup>
    submitted: Promise<unknown>
    answer: (outcome: AuthFlowSubmitOutcome) => void
  } {
    let answer!: (outcome: AuthFlowSubmitOutcome) => void
    const flow = setup({
      onSubmit: () => new Promise((resolve) => (answer = resolve)),
    })
    flow.applyExternal({ step: 'second_factor', intent: 'login' })

    return { flow, submitted: flow.submit(), answer }
  }

  it('toasts the refusal of a surface that was reset, in the words of its plate', async () => {
    const { flow, submitted, answer } = submitting()
    flow.reset()

    answer({ ok: false, message: 'Wrong code', code: 'invalid_code' })

    expect(await submitted).toBeUndefined()
    expect(flow.error.get()).toBeNull()
    expect(flow.pending.get()).toBe(false)
    expect(flow.flow.get().step).toBe('identifier')
    expect(toasts()).toEqual([
      { message: 'Wrong code', severity: 'error', repeats: 1 },
    ])
  })

  it('toasts a refusal that names nothing in the words the plate shows for it', async () => {
    const { flow, submitted, answer } = submitting()
    flow.reset()

    answer({ ok: false })

    await submitted
    expect(toasts()).toEqual([
      {
        message: 'That did not work. Please try again.',
        severity: 'error',
        repeats: 1,
      },
    ])
  })

  it.each([
    ['a success', { ok: true }],
    ['a consent ask', { ok: false, code: 'consent_required' }],
  ])('says nothing of %s', async (_case, outcome) => {
    const { flow, submitted, answer } = submitting()
    flow.reset()

    answer(outcome)

    await submitted
    expect(flow.error.get()).toBeNull()
    expect(toasts()).toEqual([])
  })

  it('says nothing of a Continue whose wait the reset ended', async () => {
    const flow = setup({
      onSubmit: (_action, _flow, _form, signal) =>
        new Promise((resolve) => {
          signal!.addEventListener('abort', () =>
            resolve({ ok: false, message: 'The wait was abandoned.' }),
          )
        }),
    })
    flow.applyExternal({ step: 'done' })
    const submitted = flow.submit()

    flow.reset()

    await submitted
    expect(flow.pending.get()).toBe(false)
    expect(toasts()).toEqual([])
  })

  it('says nothing of a send on the terms whose ceremony the reset ended', async () => {
    const flow = setup({
      onMethodAction: (_key, _form, signal) =>
        new Promise((resolve) => {
          signal.addEventListener('abort', () =>
            resolve({ ok: false, message: 'The send was abandoned.' }),
          )
        }),
      onDetect: async (identifier) =>
        detected({ identifier, status: 'none', methods: [] }),
    })
    await typeAndDetect(flow, 'new@b.com')
    await flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    const submitted = flow.submit()

    flow.reset()

    await submitted
    expect(flow.pending.get()).toBe(false)
    expect(toasts()).toEqual([])
  })

  it('says nothing of a refusal the person left by editing the address', async () => {
    const { flow, submitted, answer } = submitting()
    flow.setField('identifier', 'another@example.com')

    answer({ ok: false, message: 'Wrong code' })

    expect(await submitted).toBeUndefined()
    expect(flow.error.get()).toBeNull()
    expect(toasts()).toEqual([])
  })

  it('keeps the refusal of the open surface in its plate, with no toast', async () => {
    const { flow, submitted, answer } = submitting()

    answer({ ok: false, message: 'Wrong code' })

    await submitted
    expect(flow.error.get()).toMatchObject({ message: 'Wrong code' })
    expect(toasts()).toEqual([])
  })
})

describe('dispatch generations', () => {
  it('an identifier edit orphans an in-flight submit: no merge, no pending leak', async () => {
    let release: (outcome: {
      ok: boolean
      next?: Partial<AuthFlowState>
    }) => void = () => undefined
    const flow = setup({
      onSubmit: () =>
        new Promise((resolve) => {
          release = resolve
        }),
    })
    await typeAndDetect(flow, 'a@b.com')
    flow.setField('password', 'secret-1')
    const submit = flow.submit()
    expect(flow.pending.get()).toBe(true)
    flow.setField('identifier', 'other@b.com')
    expect(flow.pending.get()).toBe(false)
    release({ ok: true, next: { step: 'done' } })
    await submit
    // The stale outcome belongs to the abandoned identifier: nothing merged.
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.pending.get()).toBe(false)
  })

  /** A flow on a found number whose sends wait for the test to answer them. */
  async function phoneFlowWithHeldSends(): Promise<{
    flow: ReturnType<typeof createAuthFlow>
    onSubmit: ReturnType<typeof vi.fn>
    release: (outcome: AuthFlowSubmitOutcome) => void
  }> {
    const answers: ((outcome: AuthFlowSubmitOutcome) => void)[] = []
    const onSubmit = vi.fn(
      async () =>
        await new Promise<AuthFlowSubmitOutcome>((resolve) => {
          answers.push(resolve)
        }),
    )
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          status: 'active',
          methods: ['sms'],
        }),
    })
    await typeAndDetect(flow, '+79991234567')

    return {
      flow,
      onSubmit,
      release: (outcome) => answers.shift()?.(outcome),
    }
  }

  it('Back orphans a code send still in flight: its late answer neither moves nor errs', async () => {
    const { flow, onSubmit, release } = await phoneFlowWithHeldSends()
    const sending = flow.chooseChannel('sms')
    flow.setField('code', '000000')

    flow.backToIdentifier()
    expect(flow.pending.get()).toBe(false)
    expect(flow.flow.get().step).toBe('identifier')

    // The send's own "code sent" lands after the person left the screen.
    release({
      ok: true,
      next: { step: 'code' },
      expiresAt: Date.now() + 300 * SECOND_MS,
    })
    await sending
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.error.get()).toBeNull()
    expect(flow.expiresAt.get()).toBeNull()

    // A new send is free at once and opens the code screen with an empty field.
    const resending = flow.chooseChannel('sms')
    expect(onSubmit).toHaveBeenCalledTimes(2)
    expect(flow.flow.get().step).toBe('code')
    expect(flow.form.get().code).toBe('')
    release({ ok: true, next: { step: 'code' } })
    await resending
  })

  it('Back orphans a refused send: no rollback line on the field', async () => {
    const { flow, release } = await phoneFlowWithHeldSends()
    const sending = flow.chooseChannel('sms')

    flow.backToIdentifier()
    release({ ok: false, message: 'not this way' })
    await sending

    expect(flow.error.get()).toBeNull()
    expect(flow.flow.get().step).toBe('identifier')
  })

  it('Back from the terms orphans the registration in flight', async () => {
    let release: (outcome: AuthFlowSubmitOutcome) => void = () => undefined
    const flow = setup({
      onSubmit: async () =>
        await new Promise<AuthFlowSubmitOutcome>((resolve) => {
          release = resolve
        }),
      onDetect: async (identifier) =>
        detected({ identifier, status: 'none', methods: [] }),
    })
    await typeAndDetect(flow, 'new@b.com')
    await flow.submit()
    await Promise.resolve()
    expect(flow.flow.get().step).toBe('consent')
    flow.setField('consentAccepted', true)
    const registering = flow.submit()

    flow.backToIdentifier()
    release({ ok: true, next: { step: 'code' } })
    await registering

    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.pending.get()).toBe(false)
  })
})

describe('startRecovery', () => {
  it('moves locally to the recovery code screen', async () => {
    const onSubmit = vi.fn(async () => ({ ok: true }))
    const flow = setup({ onSubmit })
    await typeAndDetect(flow, 'a@b.com')
    flow.startRecovery()
    expect(flow.flow.get()).toMatchObject({ step: 'code', intent: 'recovery' })
    expect(flow.screenKey.get()).toBe('reset_code')
    expect(onSubmit).not.toHaveBeenCalled()
  })

  it('starts the challenge clean: a foreign code never pre-fills it', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({ identifier, status: 'pending', methods: [] }),
    })
    await typeAndDetect(flow, 'reserved@b.com')
    flow.setField('code', '111111')
    flow.backToIdentifier()
    flow.startRecovery()
    expect(flow.form.get().code).toBe('')
    expect(flow.submittable.get()).toBe(false)
    expect(flow.form.get().identifier).toBe('reserved@b.com')
  })
})

describe('applyExternal — the converge entry', () => {
  it('merges a partial state atomically, like a backend next', () => {
    const flow = setup()
    flow.applyExternal({ step: 'second_factor', intent: 'login' })
    expect(flow.flow.get()).toMatchObject({
      step: 'second_factor',
      intent: 'login',
      methodKey: null,
    })
  })

  it('clears the shown error', async () => {
    const flow = setup({
      onSubmit: async () => ({ ok: false, message: 'Wrong password' }),
    })
    await typeAndDetect(flow, 'a@b.com')
    flow.setField('password', 'wrong')
    await flow.submit()
    expect(flow.error.get()).toEqual({ message: 'Wrong password', code: null })
    flow.applyExternal({ step: 'done' })
    expect(flow.error.get()).toBeNull()
  })

  it('never touches the form', async () => {
    const flow = setup()
    await typeAndDetect(flow, 'a@b.com')
    flow.setField('password', 'secret-1')
    flow.applyExternal({ step: 'second_factor' })
    expect(flow.form.get()).toMatchObject({
      identifier: 'a@b.com',
      password: 'secret-1',
    })
  })

  it("rebuilds any step under the user's hands", async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({ identifier, status: 'pending', methods: [] }),
    })
    await typeAndDetect(flow, 'reserved@b.com')
    expect(flow.flow.get().step).toBe('code')
    // The reservation completed in another tab — this surface converges.
    flow.applyExternal({ step: 'done' })
    expect(flow.screenKey.get()).toBe('done_registered')
  })

  it('a converge onto the identifier field asks the address again and drops the answer it had', async () => {
    let status: IdentifierDetection['status'] = 'pending'
    const flow = setup({
      onDetect: async (identifier) =>
        detected({
          identifier,
          status,
          methods: status === 'active' ? ['password'] : [],
        }),
    })
    await typeAndDetect(flow, 'reserved@b.com')
    expect(flow.flow.get().step).toBe('code')

    status = 'active'
    flow.applyExternal({ step: 'identifier', intent: 'login' })
    expect(flow.detection.get()).toEqual({ status: 'pending', result: null })
    await settleRefresh()
    expect(flow.screenKey.get()).toBe('sign_in')
    expect(flow.primaryAction.get()).toMatchObject({ kind: 'submit' })
    expect(flow.flow.get().step).toBe('identifier')
  })

  it('a converge that stays on the identifier field still asks again', async () => {
    const onDetect = vi.fn(async (identifier: string) =>
      detected({ identifier }),
    )
    const flow = setup({ onDetect })
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.flow.get().step).toBe('identifier')
    expect(onDetect).toHaveBeenCalledTimes(1)

    flow.applyExternal({ step: 'identifier' })
    await settleRefresh()
    expect(onDetect).toHaveBeenCalledTimes(2)
  })

  it('a converge onto another step asks nothing', async () => {
    const onDetect = vi.fn(async (identifier: string) =>
      detected({ identifier }),
    )
    const flow = setup({ onDetect })
    await typeAndDetect(flow, 'a@b.com')
    expect(onDetect).toHaveBeenCalledTimes(1)

    flow.applyExternal({ step: 'done' })
    await settleRefresh()
    expect(onDetect).toHaveBeenCalledTimes(1)
  })
})

describe('input preservation', () => {
  it('only an identifier CHANGE clears the form; re-setting the same value is a no-op', async () => {
    const flow = setup()
    await typeAndDetect(flow, 'a@b.com')
    flow.setField('password', 'secret-1')
    flow.setField('identifier', 'a@b.com')
    expect(flow.form.get().password).toBe('secret-1')
    expect(flow.detection.get().status).toBe('resolved')
    flow.setField('identifier', 'other@b.com')
    expect(flow.form.get().password).toBe('')
    expect(flow.flow.get()).toMatchObject({
      step: 'identifier',
      intent: 'login',
    })
  })

  it('stepping forward never clears what was typed', async () => {
    const flow = setup({
      onSubmit: async () => ({
        ok: true,
        next: { step: 'second_factor' as const },
      }),
    })
    await typeAndDetect(flow, 'a@b.com')
    flow.setField('password', 'secret-1')
    await flow.submit()
    expect(flow.form.get().password).toBe('secret-1')
  })
})

describe('failure surface', () => {
  it('surfaces the backend message and semantic code, inventing no text', async () => {
    const flow = setup({
      onSubmit: async () => ({ ok: false, code: 'rate_limited' }),
    })
    await typeAndDetect(flow, 'a@b.com')
    flow.setField('password', 'secret-1')
    await flow.submit()
    expect(flow.error.get()).toEqual({ message: null, code: 'rate_limited' })
  })

  it('a failed ceremony falls back to the identifier field', async () => {
    const flow = setup({
      onMethodAction: async () => ({ ok: false, message: 'Ceremony failed' }),
    })
    await flow.chooseMethod('passkey')
    expect(flow.flow.get()).toMatchObject({
      step: 'identifier',
      methodKey: null,
    })
    expect(flow.error.get()).toEqual({ message: 'Ceremony failed', code: null })
  })

  it('a refusal that names a step moves the surface and keeps the reason on screen', async () => {
    let status: IdentifierDetection['status'] = 'none'
    const flow = setup({
      onSubmit: async () => {
        status = 'active'

        return {
          ok: false,
          code: 'identifier_taken',
          message: 'That address is already registered.',
          next: { step: 'identifier' as const, intent: 'login' as const },
        }
      },
      onDetect: async (identifier) =>
        detected({
          identifier,
          status,
          methods: status === 'active' ? ['password'] : [],
        }),
    })
    await typeAndDetect(flow, 'new@b.com')
    await flow.submit()
    expect(flow.flow.get().step).toBe('consent')
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    await flow.submit()
    expect(flow.flow.get()).toMatchObject({
      step: 'identifier',
      intent: 'login',
    })
    expect(flow.screenKey.get()).toBe('sign_in')
    expect(flow.error.get()).toEqual({
      message: 'That address is already registered.',
      code: 'identifier_taken',
    })
  })

  it('a refusal that names a step arms no countdown', async () => {
    const flow = setup({
      onSubmit: async () => ({
        ok: false,
        code: 'identifier_taken',
        message: 'That address is already registered.',
        next: { step: 'identifier' as const, intent: 'login' as const },
        resendAt: Date.now() + 30 * SECOND_MS,
        expiresAt: Date.now() + 300 * SECOND_MS,
      }),
      onDetect: async (identifier) =>
        detected({ identifier, status: 'none', methods: [] }),
    })
    await typeAndDetect(flow, 'new@b.com')
    await flow.submit()
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    await flow.submit()
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.resendAvailableAt.get()).toBeNull()
    expect(flow.expiresAt.get()).toBeNull()
  })

  it('a refusal that names no step still leaves the surface exactly where it is', async () => {
    const flow = setup({
      onSubmit: async () => ({
        ok: false,
        message: 'That password was already changed elsewhere.',
      }),
    })
    await typeAndDetect(flow, 'a@b.com')
    flow.applyExternal({ step: 'set_password', intent: 'recovery' })
    flow.setField('newPassword', 'x'.repeat(PASSWORD_MIN_LENGTH))
    await flow.submit()
    expect(flow.flow.get()).toMatchObject({
      step: 'set_password',
      intent: 'recovery',
    })
    expect(flow.error.get()).toEqual({
      message: 'That password was already changed elsewhere.',
      code: null,
    })
  })

  it('a ceremony refusal that names a step goes where the backend said, not to the identifier field', async () => {
    const flow = setup({
      onMethodAction: async () => ({
        ok: false,
        code: 'magic_link_invalid',
        message: 'That link is no longer good.',
        next: { step: 'code' as const, intent: 'login' as const },
      }),
    })
    await typeAndDetect(flow, 'a@b.com')
    await flow.chooseMethod('passkey')
    expect(flow.flow.get()).toMatchObject({
      step: 'code',
      intent: 'login',
      methodKey: 'passkey',
    })
    expect(flow.error.get()).toEqual({
      message: 'That link is no longer good.',
      code: 'magic_link_invalid',
    })
  })

  it('a refusal that sends the person back to the address asks it again and keeps the refusal', async () => {
    const onDetect = vi.fn(async (identifier: string) =>
      detected({ identifier, status: 'none', methods: [] }),
    )
    const flow = setup({
      onDetect,
      onSubmit: async () => ({
        ok: false,
        code: 'reservation_expired',
        next: { step: 'identifier', intent: 'register' },
      }),
    })
    flow.resume({
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'register',
      step: 'set_password',
      channel: null,
      expiresAt: Date.now() + 10 * SECOND_MS,
      code: null,
      message: null,
      secondFactor: null,
      acceptedRevisions: null,
    })
    flow.setField('newPassword', 'long-enough-1')
    await flow.submit()
    await settleRefresh()
    expect(onDetect).toHaveBeenCalledWith('ada@b.com', 'email')
    expect(flow.screenKey.get()).toBe('create_account')
    expect(flow.primaryAction.get()).toMatchObject({ kind: 'submit' })
    expect(flow.error.get()).toEqual({
      message: null,
      code: 'reservation_expired',
    })
  })
})

describe('method-set-agnostic', () => {
  it('password only: no icons anywhere, the machine still flows', async () => {
    const flow = setup({ authMethods: enabledSet(['password']) })
    expect(flow.icons.get()).toEqual([])
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.primaryAction.get()).toEqual({ kind: 'submit' })
  })

  it('icons only: a passwordless account still gets a primary method', async () => {
    const flow = setup({
      authMethods: enabledSet(['oauth:github', MAGIC_LINK_METHOD_KEY]),
      onDetect: async (identifier) =>
        detected({ identifier, methods: [MAGIC_LINK_METHOD_KEY] }),
    })
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.primaryAction.get()).toEqual({
      kind: 'method',
      key: MAGIC_LINK_METHOD_KEY,
    })
  })

  it('an empty channel registry leaves a phone with nothing to press, not a crash', async () => {
    const onSubmit = vi.fn(async () => ({ ok: true }))
    const flow = setup({
      channels: [],
      onSubmit,
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          methods: ['sms'],
        }),
    })
    await typeAndDetect(flow, '+79991234567')
    expect(flow.channels.get()).toEqual([])
    expect(flow.primaryAction.get()).toBeNull()
    await flow.chooseChannel('sms')
    expect(onSubmit).not.toHaveBeenCalled()
  })

  it('an empty method registry never throws', async () => {
    const flow = setup({
      authMethods: enabledSet([]),
      onDetect: async (identifier) =>
        detected({ identifier, methods: [MAGIC_LINK_METHOD_KEY] }),
    })
    expect(flow.icons.get()).toEqual([])
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.primaryAction.get()).toBeNull()
    await flow.chooseMethod('passkey')
    expect(flow.flow.get().step).toBe('identifier')
  })
})

describe('a delivery change re-asks the held lookup (HIL-1102)', () => {
  const phone = '+79991234567'
  const available = { email: true, phone: true }
  const unavailable = { email: true, phone: false }
  const phoneReply = detected({
    identifier: phone,
    normalized: phone,
    kind: 'phone',
    status: 'none',
    methods: [],
    registerable: ['sms'],
  })

  it('holds the reply, blocks sending and asks immediately without moving the step', async () => {
    const codeDelivery = createSignal(available)
    let finish!: (reply: IdentifierDetection) => void
    const onDetect = vi
      .fn()
      .mockResolvedValueOnce(phoneReply)
      .mockImplementationOnce(
        () =>
          new Promise<IdentifierDetection>((resolve) => {
            finish = resolve
          }),
      )
    const onSubmit = vi.fn(async () => ({ ok: true }))
    const flow = setup({ codeDelivery, onDetect, onSubmit })
    await typeAndDetect(flow, phone)
    expect(flow.primaryAction.get()).not.toBeNull()

    codeDelivery.set(unavailable)
    flow.followCodeDelivery()
    expect(onDetect).toHaveBeenCalledTimes(2)
    expect(onDetect).toHaveBeenLastCalledWith(phone, 'phone')
    expect(flow.detection.get()).toEqual({
      status: 'pending',
      result: phoneReply,
    })
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.submittable.get()).toBe(false)
    expect(onSubmit).not.toHaveBeenCalled()

    finish({
      ...phoneReply,
      registerable: [],
      registrationBlock: 'no_channel',
      message: ' Server refusal after delivery changed. ',
    })
    await settleRefresh()
    expect(flow.detection.get().result?.registrationBlock).toBe('no_channel')
    expect(flow.detection.get().result?.message).toBe(
      ' Server refusal after delivery changed. ',
    )
    expect(flow.primaryAction.get()).toBeNull()
    expect(flow.flow.get().step).toBe('identifier')
  })

  it('restores an offered action when delivery becomes available', async () => {
    const codeDelivery = createSignal(unavailable)
    const onDetect = vi
      .fn()
      .mockResolvedValueOnce({
        ...phoneReply,
        registerable: [],
        registrationBlock: 'no_channel',
        message:
          'No account for this, and there is nothing to send a code with.',
      })
      .mockResolvedValueOnce(phoneReply)
    const flow = setup({ codeDelivery, onDetect })
    await typeAndDetect(flow, phone)
    expect(flow.primaryAction.get()).toBeNull()
    codeDelivery.set(available)
    flow.followCodeDelivery()
    await settleRefresh()
    expect(onDetect).toHaveBeenCalledTimes(2)
    expect(flow.primaryAction.get()).not.toBeNull()
  })

  it('does not ask for a change to the other kind or an equivalent reconnect answer', async () => {
    const codeDelivery = createSignal(available)
    const onDetect = vi.fn(async () => phoneReply)
    const flow = setup({ codeDelivery, onDetect })
    await typeAndDetect(flow, phone)
    codeDelivery.set({ email: false, phone: true })
    flow.followCodeDelivery()
    codeDelivery.set({ ...available })
    flow.followCodeDelivery()
    expect(onDetect).toHaveBeenCalledTimes(1)
  })

  it('does not re-ask on the code step', async () => {
    const codeDelivery = createSignal(available)
    const onDetect = vi.fn(async () => phoneReply)
    const flow = setup({ codeDelivery, onDetect })
    await typeAndDetect(flow, phone)
    flow.applyExternal({ step: 'code' })
    codeDelivery.set(unavailable)
    flow.followCodeDelivery()
    expect(onDetect).toHaveBeenCalledTimes(1)
    expect(flow.flow.get().step).toBe('code')
  })

  it('does nothing without the delivery option', async () => {
    const onDetect = vi.fn(async () => phoneReply)
    const flow = setup({ onDetect })
    await typeAndDetect(flow, phone)
    flow.followCodeDelivery()
    expect(onDetect).toHaveBeenCalledTimes(1)
  })

  it('orphans a lookup still in flight under the old delivery answer', async () => {
    const codeDelivery = createSignal(available)
    let finishOld!: (reply: IdentifierDetection) => void
    const onDetect = vi
      .fn()
      .mockImplementationOnce(
        () =>
          new Promise<IdentifierDetection>((resolve) => {
            finishOld = resolve
          }),
      )
      .mockResolvedValueOnce({
        ...phoneReply,
        registerable: [],
        registrationBlock: 'no_channel',
        message: ' The current server refusal. ',
      })
    const flow = setup({ codeDelivery, onDetect })
    await typeAndDetect(flow, phone)
    codeDelivery.set(unavailable)
    flow.followCodeDelivery()
    flow.followCodeDelivery()
    await settleRefresh()
    finishOld(phoneReply)
    await settleRefresh()
    expect(onDetect).toHaveBeenCalledTimes(2)
    expect(flow.detection.get().result?.registrationBlock).toBe('no_channel')
    expect(flow.detection.get().result?.message).toBe(
      ' The current server refusal. ',
    )
  })

  it('leaves an in-flight send to its own reply', async () => {
    const codeDelivery = createSignal(available)
    const onDetect = vi.fn(async () => ({
      ...phoneReply,
      status: 'active' as const,
      methods: ['sms'],
    }))
    let finish!: (outcome: AuthFlowSubmitOutcome) => void
    const flow = setup({
      codeDelivery,
      onDetect,
      onSubmit: () =>
        new Promise((resolve) => {
          finish = resolve
        }),
    })
    await typeAndDetect(flow, phone)
    const sending = flow.chooseChannel('sms')
    expect(flow.pending.get()).toBe(true)
    codeDelivery.set(unavailable)
    flow.followCodeDelivery()
    expect(onDetect).toHaveBeenCalledTimes(1)
    finish({ ok: true, next: { step: 'code' } })
    await sending
  })

  it('does not replace a debounce for a newly typed identifier with an old lookup snapshot', async () => {
    const codeDelivery = createSignal(available)
    const onDetect = vi.fn(async (identifier: string) => ({
      ...phoneReply,
      identifier,
    }))
    const flow = setup({ codeDelivery, onDetect })
    await typeAndDetect(flow, phone)
    flow.setField('identifier', '+79991234568')
    codeDelivery.set(unavailable)
    flow.followCodeDelivery()
    expect(onDetect).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS)
    expect(onDetect).toHaveBeenCalledTimes(2)
    flow.followCodeDelivery()
    expect(onDetect).toHaveBeenCalledTimes(2)
    flow.reset()
    codeDelivery.set(available)
    flow.followCodeDelivery()
    expect(onDetect).toHaveBeenCalledTimes(2)
  })
})

describe('the live method set (HIL-427)', () => {
  it('builds the descriptors in the order the server sent, sms drawing none', () => {
    expect(authFlowMethodsFor(ALL_ENTRIES)).toEqual(ALL_METHODS)
    expect(
      authFlowMethodsFor([
        { key: 'sms', name: null },
        { key: 'some_future_method', name: null },
      ]),
    ).toEqual([])
  })

  it('captions a provider with the name the server sent', () => {
    expect(
      authFlowMethodsFor([{ key: 'oauth:acme', name: 'Acme ID' }]),
    ).toEqual([oauthFlowMethod('oauth:acme', 'Continue with Acme ID')])
  })

  it('a method switched off leaves the icon row without the lookup being asked', () => {
    const authMethods = enabledSet(ALL_ENTRIES.map((entry) => entry.key))
    const flow = setup({ authMethods })
    expect(flow.icons.get().map((icon) => icon.key)).toContain('passkey')

    authMethods.set(ALL_ENTRIES.filter((entry) => entry.key !== 'passkey'))

    expect(flow.icons.get().map((icon) => icon.key)).not.toContain('passkey')
    expect(flow.methods.get().map((method) => method.key)).not.toContain(
      'passkey',
    )
  })

  it('a switch re-reads the held reply: the password goes, the link steps up, nothing is re-asked', async () => {
    const onDetect = vi.fn(async (identifier: string) =>
      detected({ identifier, methods: ['password', MAGIC_LINK_METHOD_KEY] }),
    )
    const authMethods = enabledSet(ALL_ENTRIES.map((entry) => entry.key))
    const flow = setup({ authMethods, onDetect })
    await typeAndDetect(flow, 'a@b.com')
    expect(flow.primaryAction.get()).toEqual({ kind: 'submit' })

    authMethods.set(ALL_ENTRIES.filter((entry) => entry.key !== 'password'))

    expect(flow.detection.get().result?.methods).toEqual([
      MAGIC_LINK_METHOD_KEY,
    ])
    expect(flow.primaryAction.get()).toEqual({
      kind: 'method',
      key: MAGIC_LINK_METHOD_KEY,
    })
    expect(onDetect).toHaveBeenCalledTimes(1)
  })

  it('a phone keeps its code when only sms is left: the set is read by key, not by button', async () => {
    const flow = setup({
      authMethods: enabledSet(['sms']),
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          methods: ['sms'],
        }),
    })
    await typeAndDetect(flow, '+79991234567')
    expect(flow.detection.get().result?.methods).toEqual(['sms'])
    expect(flow.primaryAction.get()).toEqual({ kind: 'channel', key: 'sms' })
  })

  it('a free address whose only registrable method is off is not a registration', async () => {
    const flow = setup({
      authMethods: enabledSet([MAGIC_LINK_METHOD_KEY]),
      onDetect: async (identifier) =>
        detected({
          identifier,
          status: 'none',
          methods: [],
          registerable: ['password'],
        }),
    })
    await typeAndDetect(flow, 'new@b.com')
    expect(flow.detection.get().result?.registerable).toEqual([])
    expect(flow.flow.get().intent).toBe('login')
  })
})

describe('reset', () => {
  it('returns to the initial state with an empty form and idle detection', async () => {
    const flow = setup()
    await typeAndDetect(flow, 'a@b.com')
    flow.setField('password', 'secret-1')
    flow.reset()
    expect(flow.flow.get()).toEqual(INITIAL_FLOW)
    expect(flow.form.get()).toEqual(EMPTY_FORM)
    expect(flow.detection.get()).toEqual({ status: 'idle', result: null })
    expect(flow.error.get()).toBeNull()
    expect(flow.resendAvailableAt.get()).toBeNull()
  })
})

describe('resuming an unfinished auth step', () => {
  it.each(['code', 'set_password'] as const)(
    'restores consent from a registration %s step',
    (step) => {
      const acceptedRevisions = { terms: 'terms-1', privacy: 'privacy-1' }
      const flow = setup()
      flow.resume({
        identifier: 'ada@b.com',
        kind: 'email',
        intent: 'register',
        step,
        channel: null,
        expiresAt: Date.now() + SECOND_MS,
        code: null,
        message: null,
        secondFactor: null,
        acceptedRevisions,
      })
      expect(flow.form.get()).toMatchObject({
        acceptedRevisions,
        consentAccepted: true,
      })
    },
  )

  it('renews an expired code with the consent restored from its hold', async () => {
    const acceptedRevisions = { terms: 'terms-1', privacy: 'privacy-1' }
    const onSubmit = vi.fn(async () => ({ ok: true }))
    const flow = setup({ onSubmit })
    flow.resume({
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'register',
      step: 'code',
      channel: null,
      expiresAt: Date.now() + SECOND_MS,
      code: null,
      message: null,
      secondFactor: null,
      acceptedRevisions,
    })
    await vi.advanceTimersByTimeAsync(SECOND_MS)
    expect(flow.flow.get().step).toBe('code_expired')
    await flow.renewCode()
    expect(onSubmit).toHaveBeenCalledWith(
      'resend',
      expect.objectContaining({ step: 'code_expired' }),
      expect.objectContaining({ acceptedRevisions, consentAccepted: true }),
    )
  })

  it('parks on the code screen with the identifier and the expiry back', () => {
    const flow = setup()
    flow.resume({
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'register',
      step: 'code',
      channel: null,
      expiresAt: Date.now() + 10 * SECOND_MS,
      code: null,
      message: null,
      secondFactor: null,
      acceptedRevisions: null,
    })
    expect(flow.flow.get()).toMatchObject({
      step: 'code',
      intent: 'register',
      identifierKind: 'email',
      channelKey: null,
    })
    expect(flow.form.get().identifier).toBe('ada@b.com')
    expect(flow.expiresAt.get()).toBe(Date.now() + 10 * SECOND_MS)
    expect(flow.screenKey.get()).toBe('confirm_identifier')
  })

  it('names the channel a phone code went over', () => {
    const flow = setup()
    flow.resume({
      identifier: '+79991234567',
      kind: 'phone',
      intent: 'register',
      step: 'code',
      channel: 'telegram',
      expiresAt: Date.now() + 10 * SECOND_MS,
      code: null,
      message: null,
      secondFactor: null,
      acceptedRevisions: null,
    })
    expect(flow.flow.get()).toMatchObject({
      identifierKind: 'phone',
      channelKey: 'telegram',
    })
  })

  it('does nothing when the session stands on no unfinished step', async () => {
    // A reconnect lands while somebody is typing: a handshake with nothing to
    // say must not take away what they are doing.
    const flow = setup()
    await typeAndDetect(flow, 'a@b.com')
    flow.setField('password', 'secret-1')
    flow.resume(null)
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.form.get().password).toBe('secret-1')
    expect(flow.expiresAt.get()).toBeNull()
  })

  it('drops the countdown when the identifier is edited', () => {
    const flow = setup()
    flow.resume({
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'register',
      step: 'code',
      channel: null,
      expiresAt: Date.now() + 10 * SECOND_MS,
      code: null,
      message: null,
      secondFactor: null,
      acceptedRevisions: null,
    })
    flow.setField('identifier', 'other@b.com')
    expect(flow.expiresAt.get()).toBeNull()
  })

  it('starts the countdown off a submit that just sent something', async () => {
    // The other half of the same fact: a resume is how a RETURNING tab learns the
    // moment, and this is how the tab that asked for the code learns it.
    const flow = setup({
      onSubmit: async () => ({
        ok: true,
        next: { step: 'code' as const },
        expiresAt: Date.now() + 10 * SECOND_MS,
      }),
    })
    await typeAndDetect(flow, 'a@b.com')
    await flow.submit()
    expect(flow.flow.get().step).toBe('code')
    expect(flow.expiresAt.get()).toBe(Date.now() + 10 * SECOND_MS)
  })

  it('leaves a running countdown alone when an outcome names no moment', async () => {
    // A mistyped code is answered without one, and the screen it lands on is still
    // counting down the very code being retyped.
    const flow = setup({
      onSubmit: async () => ({ ok: false, message: 'Wrong code' }),
    })
    flow.resume({
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'register',
      step: 'code',
      channel: null,
      expiresAt: Date.now() + 10 * SECOND_MS,
      code: null,
      message: null,
      secondFactor: null,
      acceptedRevisions: null,
    })
    flow.setField('code', '000000')
    await flow.submit()
    expect(flow.expiresAt.get()).toBe(Date.now() + 10 * SECOND_MS)
  })

  it('parks on the new-password screen when the node names that step', () => {
    // HIL-648: a tab opened after the code was accepted is told where its SESSION
    // stands, so it lands on the password screen instead of retyping the code.
    const flow = setup()
    flow.resume({
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'recovery',
      step: 'set_password',
      channel: null,
      expiresAt: Date.now() + 10 * SECOND_MS,
      code: null,
      message: null,
      secondFactor: null,
      acceptedRevisions: null,
    })
    expect(flow.flow.get()).toMatchObject({
      step: 'set_password',
      intent: 'recovery',
      identifierKind: 'email',
    })
    expect(flow.form.get().identifier).toBe('ada@b.com')
  })

  it('parks on the code screen of a recovery that has not been proven yet', () => {
    const flow = setup()
    flow.resume({
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'recovery',
      step: 'code',
      channel: null,
      expiresAt: Date.now() + 10 * SECOND_MS,
      code: null,
      message: null,
      secondFactor: null,
      acceptedRevisions: null,
    })
    expect(flow.flow.get()).toMatchObject({
      step: 'code',
      intent: 'recovery',
    })
  })

  it('sends a session back to the address field when it lost the race while away', () => {
    // HIL-833: the browser that was offline in the second somebody else
    // registered the address never saw the live converge, so the handshake is the
    // only thing left that can tell it — and it tells it by naming the step the
    // session was MOVED to, with the same reason the converge carries.
    const flow = setup()
    flow.resume({
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'login',
      step: 'identifier',
      channel: null,
      expiresAt: null,
      code: 'identifier_taken',
      message: 'That address already has an account — sign in instead.',
      secondFactor: null,
      acceptedRevisions: null,
    })
    expect(flow.flow.get()).toMatchObject({
      step: 'identifier',
      intent: 'login',
      identifierKind: 'email',
      channelKey: null,
    })
    // The address comes back in the field, because signing in is what is left to
    // do with it and retyping it is not part of being told.
    expect(flow.form.get().identifier).toBe('ada@b.com')
    expect(flow.expiresAt.get()).toBeNull()
  })

  it('a session that lost the race while away can sign in on the screen it comes back to (HIL-1027)', async () => {
    const onDetect = vi.fn(async (identifier: string) =>
      detected({ identifier }),
    )
    const flow = setup({ onDetect })
    flow.resume({
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'login',
      step: 'identifier',
      channel: null,
      expiresAt: null,
      code: 'identifier_taken',
      message: 'That address already has an account — sign in instead.',
      secondFactor: null,
      acceptedRevisions: null,
    })
    expect(flow.detection.get()).toEqual({ status: 'pending', result: null })
    await settleRefresh()
    expect(onDetect).toHaveBeenCalledWith('ada@b.com', 'email')
    expect(flow.screenKey.get()).toBe('sign_in')
    expect(flow.primaryAction.get()).toMatchObject({ kind: 'submit' })
    flow.setField('password', 'secret-1')
    expect(flow.submittable.get()).toBe(true)
  })

  it('an ordinary resume onto a code screen asks nothing', async () => {
    const onDetect = vi.fn(async (identifier: string) =>
      detected({ identifier }),
    )
    const flow = setup({ onDetect })
    flow.resume({
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'register',
      step: 'code',
      channel: null,
      expiresAt: Date.now() + 10 * SECOND_MS,
      code: null,
      message: null,
      secondFactor: null,
      acceptedRevisions: null,
    })
    await settleRefresh()
    expect(onDetect).not.toHaveBeenCalled()
  })

  it('takes the old countdown down when the step it lands on has no code in play', async () => {
    // The timer belongs to the code screen, and a step carrying no moment has to
    // TAKE IT DOWN rather than merely not add one: left armed, it would outlive
    // the screen it was made for and expire the next code the person asks for,
    // seconds before that code's own deadline.
    const flow = setup()
    flow.resume({
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'register',
      step: 'code',
      channel: null,
      expiresAt: Date.now() + 5 * SECOND_MS,
      code: null,
      message: null,
      secondFactor: null,
      acceptedRevisions: null,
    })
    flow.resume({
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'login',
      step: 'identifier',
      channel: null,
      expiresAt: null,
      code: 'identifier_taken',
      message: 'That address already has an account — sign in instead.',
      secondFactor: null,
      acceptedRevisions: null,
    })
    expect(flow.flow.get().step).toBe('identifier')

    // Back on a code screen, on a deadline of its own that has not come yet.
    flow.applyExternal({ step: 'code', intent: 'register' })
    await vi.advanceTimersByTimeAsync(6 * SECOND_MS)

    expect(flow.flow.get().step).toBe('code')
  })
})

/**
 * The step a session stands on, as its live frame or a handshake reports it: a
 * registration of `ada@b.com` on its code, ten seconds before the code runs out,
 * unless a row says otherwise.
 *
 * @param overrides The fields the row changes.
 */
function sessionStep(
  overrides: Partial<PendingAuthStep> = {},
): PendingAuthStep {
  return {
    identifier: 'ada@b.com',
    kind: 'email',
    intent: 'register',
    step: 'code',
    channel: null,
    expiresAt: Date.now() + 10 * SECOND_MS,
    code: null,
    message: null,
    secondFactor: null,
    acceptedRevisions: null,
    ...overrides,
  }
}

/**
 * The lookup of an address nobody has an account on, the one a registration
 * starts from.
 *
 * @param identifier The address asked about.
 */
async function unclaimed(identifier: string): Promise<IdentifierDetection> {
  return detected({ identifier, status: 'none', methods: [] })
}

describe('an open window follows the step of its session (HIL-2563)', () => {
  it.each([
    { intent: 'register', step: 'code' },
    { intent: 'register', step: 'set_password' },
    { intent: 'recovery', step: 'code' },
    { intent: 'recovery', step: 'set_password' },
  ] as const)(
    'takes an empty field to the $intent $step step with its address and deadline',
    ({ intent, step }) => {
      const acceptedRevisions =
        intent === 'register'
          ? { terms: 'terms-1', privacy: 'privacy-1' }
          : null
      const flow = setup()

      flow.followReportedStep(sessionStep({ intent, step, acceptedRevisions }))

      expect(flow.flow.get()).toMatchObject({
        step,
        intent,
        identifierKind: 'email',
      })
      expect(flow.form.get().identifier).toBe('ada@b.com')
      expect(flow.form.get().acceptedRevisions).toEqual(acceptedRevisions)
      expect(flow.expiresAt.get()).toBe(Date.now() + 10 * SECOND_MS)
    },
  )

  it.each([
    {
      typed: 'ada@b.com',
      normalized: 'ada@b.com',
      kind: 'email',
      reported: 'ada@b.com',
    },
    {
      typed: 'Ada@B.com',
      normalized: 'Ada@B.com',
      kind: 'email',
      reported: 'ada@b.com',
    },
    {
      typed: '+7 999 123-45-67',
      normalized: '+79991234567',
      kind: 'phone',
      reported: '+79991234567',
    },
  ] as const)(
    'takes the field holding $typed on to the code of $reported',
    async ({ typed, normalized, kind, reported }) => {
      const flow = setup({
        onDetect: async (identifier) =>
          detected({
            identifier,
            normalized,
            kind,
            status: 'none',
            methods: [],
          }),
      })
      await typeAndDetect(flow, typed)

      flow.followReportedStep(sessionStep({ identifier: reported, kind }))

      expect(flow.flow.get()).toMatchObject({
        step: 'code',
        intent: 'register',
      })
      expect(flow.form.get().identifier).toBe(reported)
    },
  )

  it('takes the terms screen of the same address on to its code', async () => {
    const flow = setup({ onDetect: unclaimed })
    await typeAndDetect(flow, 'ada@b.com')
    await flow.submit()
    expect(flow.flow.get().step).toBe('consent')

    flow.followReportedStep(sessionStep())

    expect(flow.flow.get()).toMatchObject({ step: 'code', intent: 'register' })
  })

  it('leaves the field and the terms of another address where they stand', async () => {
    const flow = setup({ onDetect: unclaimed })
    await typeAndDetect(flow, 'bob@b.com')

    flow.followReportedStep(sessionStep())
    expect(flow.flow.get().step).toBe('identifier')

    await flow.submit()
    flow.followReportedStep(sessionStep())
    expect(flow.flow.get().step).toBe('consent')
    expect(flow.form.get().identifier).toBe('bob@b.com')
  })

  it('leaves a field changed to another address while its lookup is out', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          status: 'none',
          methods: [],
        }),
    })
    await typeAndDetect(flow, 'ada@b.com')
    flow.setField('identifier', 'adam@b.com')
    // The reply about the address before stays on show until the new one lands.
    expect(flow.detection.get().result?.normalized).toBe('ada@b.com')

    flow.followReportedStep(sessionStep())

    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.form.get().identifier).toBe('adam@b.com')
  })

  it('only brings the deadline of the step on show up to date', async () => {
    const flow = setup()
    flow.resume(sessionStep())
    flow.setField('code', '12')

    flow.followReportedStep(
      sessionStep({ expiresAt: Date.now() + 60 * SECOND_MS }),
    )

    expect(flow.flow.get().step).toBe('code')
    expect(flow.form.get().code).toBe('12')
    expect(flow.expiresAt.get()).toBe(Date.now() + 60 * SECOND_MS)
    // The deadline the screen was restored on no longer flips it.
    await vi.advanceTimersByTimeAsync(11 * SECOND_MS)
    expect(flow.flow.get().step).toBe('code')
  })

  it('counts the flow in what stands: a sign-in code moves on to the recovery code', async () => {
    const flow = setup()
    await typeAndDetect(flow, 'ada@b.com')
    flow.applyExternal({ step: 'code', intent: 'login' })
    flow.setField('code', '12')

    flow.followReportedStep(sessionStep({ intent: 'recovery' }))

    expect(flow.flow.get()).toMatchObject({ step: 'code', intent: 'recovery' })
    // The digits of the sign-in code would spend an attempt of the recovery.
    expect(flow.form.get().code).toBe('')
  })

  it.each([
    { deadline: 'ahead', offset: 10 * SECOND_MS, step: 'code' },
    { deadline: 'behind', offset: -SECOND_MS, step: 'code_expired' },
  ] as const)(
    'answers a run-out code with a code whose deadline is $deadline with $step',
    async ({ offset, step }) => {
      const flow = setup()
      flow.resume(sessionStep({ expiresAt: Date.now() + SECOND_MS }))
      await vi.advanceTimersByTimeAsync(SECOND_MS)
      expect(flow.flow.get().step).toBe('code_expired')

      flow.followReportedStep(sessionStep({ expiresAt: Date.now() + offset }))

      expect(flow.flow.get().step).toBe(step)
    },
  )

  it('does not bring back the digits of the code that opened the password', async () => {
    const flow = setup({
      onSubmit: async () => ({
        ok: true,
        next: { step: 'set_password' as const },
      }),
    })
    flow.resume(sessionStep())
    flow.setField('code', '123456')
    await flow.submit()
    expect(flow.flow.get().step).toBe('set_password')

    flow.followReportedStep(sessionStep())

    expect(flow.flow.get().step).toBe('code')
    expect(flow.form.get().code).toBe('')
  })

  it('takes the inline error of the screen it leaves along', async () => {
    const flow = setup({
      onSubmit: async () => ({ ok: false, message: 'Wrong code' }),
    })
    flow.resume(sessionStep())
    flow.setField('code', '000000')
    await flow.submit()
    expect(flow.error.get()?.message).toBe('Wrong code')

    flow.followReportedStep(sessionStep({ step: 'set_password' }))

    expect(flow.flow.get().step).toBe('set_password')
    expect(flow.error.get()).toBeNull()
  })

  it('moves nothing while this window waits for its own answer', async () => {
    const flow = setup({
      onSubmit: () => new Promise<AuthFlowSubmitOutcome>(() => undefined),
    })
    await typeAndDetect(flow, 'ada@b.com')
    flow.setField('password', 'secret-1')
    void flow.submit()
    expect(flow.pending.get()).toBe(true)

    flow.followReportedStep(sessionStep())

    expect(flow.flow.get().step).toBe('identifier')
  })

  it('leaves a field alone while a send it orphaned still runs', async () => {
    const flow = setup({
      onDetect: unclaimed,
      onMethodAction: () => new Promise<AuthFlowSubmitOutcome>(() => undefined),
    })
    await typeAndDetect(flow, 'bob@b.com')
    await flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    void flow.submit()
    // An address edit orphans the send without ending it.
    await typeAndDetect(flow, 'ada@b.com')
    expect(flow.pending.get()).toBe(false)

    flow.followReportedStep(sessionStep())

    expect(flow.flow.get().step).toBe('identifier')
  })

  it('leaves the magic-link wait of the same address alone', async () => {
    const flow = setup({ onDetect: unclaimed })
    await typeAndDetect(flow, 'ada@b.com')
    await flow.chooseMethod(MAGIC_LINK_METHOD_KEY)
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    await flow.submit()
    expect(flow.screenKey.get()).toBe('check_inbox')

    flow.followReportedStep(sessionStep({ step: 'set_password' }))

    expect(flow.screenKey.get()).toBe('check_inbox')
  })

  it('leaves the terms of an account with no address where they stand', () => {
    const flow = setup()
    flow.createWithPasskey()

    flow.followReportedStep(sessionStep())

    expect(flow.flow.get()).toMatchObject({
      step: 'consent',
      methodKey: 'passkey',
    })
    expect(flow.form.get().identifier).toBe('')
  })

  it('takes the screen of an address this browser holds on to its code', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({ identifier, status: 'pending', methods: [] }),
    })
    await typeAndDetect(flow, 'ada@b.com')
    // Sent back to the field by the session rather than by this window.
    flow.applyExternal({ step: 'identifier' })
    await settleRefresh()
    expect(flow.screenKey.get()).toBe('held_identifier')

    flow.followReportedStep(sessionStep())

    expect(flow.flow.get()).toMatchObject({ step: 'code', intent: 'register' })
  })

  it('does not follow a late report of the step this window called off', () => {
    const flow = setup()
    flow.resume(sessionStep())
    flow.backToIdentifier()

    flow.followReportedStep(sessionStep())

    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.form.get().identifier).toBe('ada@b.com')
  })

  it('follows again once the session stands on no step', () => {
    const flow = setup()
    flow.resume(sessionStep())
    flow.backToIdentifier()

    flow.followReportedStep(null)
    flow.followReportedStep(sessionStep())

    expect(flow.flow.get().step).toBe('code')
  })

  it('follows a step other than the one it called off', () => {
    const flow = setup()
    flow.resume(sessionStep())
    flow.backToIdentifier()

    flow.followReportedStep(sessionStep({ step: 'set_password' }))

    expect(flow.flow.get().step).toBe('set_password')
  })

  it('follows the step it called off once a report of another step came between', () => {
    const flow = setup()
    flow.resume(sessionStep())
    flow.backToIdentifier()
    // A wait let go: the field, naming nobody, which moves nothing here.
    flow.followReportedStep(
      sessionStep({
        identifier: null,
        kind: null,
        intent: 'login',
        step: 'identifier',
        expiresAt: null,
      }),
    )
    expect(flow.flow.get().step).toBe('identifier')

    flow.followReportedStep(sessionStep())

    expect(flow.flow.get()).toMatchObject({ step: 'code', intent: 'register' })
  })
})

describe('an address the session wrote into the field (HIL-2563)', () => {
  /**
   * A window that followed its session onto the code of `ada@b.com` and was sent
   * back to the field by the session, so the address there is the session's.
   */
  function followedBack() {
    const flow = setup()
    flow.followReportedStep(sessionStep())
    flow.applyExternal({ step: 'identifier', intent: 'login' })

    return flow
  }

  it('is followed onto the code of another address', () => {
    const flow = followedBack()

    flow.followReportedStep(sessionStep({ identifier: 'bob@b.com' }))

    expect(flow.flow.get().step).toBe('code')
    expect(flow.form.get().identifier).toBe('bob@b.com')
  })

  it("stays the session's through the next step of the same address", () => {
    const flow = setup()
    flow.followReportedStep(sessionStep())
    flow.followReportedStep(sessionStep({ step: 'set_password' }))
    expect(flow.flow.get().step).toBe('set_password')
    flow.applyExternal({ step: 'identifier', intent: 'login' })

    flow.followReportedStep(sessionStep({ identifier: 'bob@b.com' }))

    expect(flow.flow.get().step).toBe('code')
    expect(flow.form.get().identifier).toBe('bob@b.com')
  })

  it("a typed address stays the person's after the window followed it", () => {
    const flow = setup()
    flow.setField('identifier', 'ada@b.com')
    flow.followReportedStep(sessionStep({ intent: 'recovery' }))
    expect(flow.flow.get()).toMatchObject({ step: 'code', intent: 'recovery' })
    flow.applyExternal({ step: 'identifier', intent: 'login' })

    flow.followReportedStep(sessionStep({ identifier: 'bob@b.com' }))

    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.form.get().identifier).toBe('ada@b.com')
  })

  it.each([
    {
      act: 'an edit of the address',
      run: async (flow: ReturnType<typeof createAuthFlow>) =>
        flow.setField('identifier', 'ada@b.org'),
      kept: 'ada@b.org',
    },
    {
      act: 'a typed password',
      run: async (flow: ReturnType<typeof createAuthFlow>) =>
        flow.setField('password', 'secret-1'),
      kept: 'ada@b.com',
    },
    {
      act: 'a press',
      run: async (flow: ReturnType<typeof createAuthFlow>) => {
        await flow.submit()
      },
      kept: 'ada@b.com',
    },
  ])("becomes the person's after $act", async ({ run, kept }) => {
    const flow = followedBack()
    await run(flow)

    flow.followReportedStep(sessionStep({ identifier: 'bob@b.com' }))

    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.form.get().identifier).toBe(kept)
  })

  it("is the session's when a handshake put it there", () => {
    const flow = setup()
    flow.resume(
      sessionStep({
        intent: 'login',
        step: 'identifier',
        expiresAt: null,
        code: 'identifier_taken',
        message: 'That address already has an account — sign in instead.',
      }),
    )

    flow.followReportedStep(sessionStep({ identifier: 'bob@b.com' }))

    expect(flow.flow.get().step).toBe('code')
    expect(flow.form.get().identifier).toBe('bob@b.com')
  })
})

describe('the send-progress line (HIL-826)', () => {
  const guest = {
    purpose: null,
    ticket: null,
    reason: null,
    message: null,
    resendAt: null,
    expiresAt: null,
  }

  it('holds the step the server reported', () => {
    const flow = setup()

    flow.reportSendProgress({
      state: 'sending',
      channel: 'email',
      detail: null,
      ...guest,
    })

    expect(flow.flow.get().sendProgress).toEqual({
      state: 'sending',
      channel: 'email',
      detail: null,
      ...guest,
    })
  })

  it('takes the line away on an empty frame', () => {
    const flow = setup()
    flow.reportSendProgress({
      state: 'sent',
      channel: 'email',
      detail: null,
      ...guest,
    })

    flow.reportSendProgress(null)

    // A code screen with no line is a legal state, read as "nothing to say" -
    // which is exactly what the server means by the empty frame.
    expect(flow.flow.get().sendProgress).toBeNull()
  })

  it('forgets the old line the moment a new ask goes out', async () => {
    const flow = setup()
    flow.reportSendProgress({
      state: 'failed',
      channel: 'email',
      detail: 'no',
      ...guest,
    })

    await flow.submit()

    // The line on screen was about the previous send. The server's own `queued`
    // lands a tick later and says the same thing with authority; what must not
    // happen is a refusal from the last attempt sitting under a fresh one.
    expect(flow.flow.get().sendProgress).toBeNull()
  })

  it('forgets the line when the person walks back to the field', () => {
    const flow = setup()
    flow.reportSendProgress({
      state: 'sent',
      channel: 'email',
      detail: null,
      ...guest,
    })

    flow.backToIdentifier()

    expect(flow.flow.get().sendProgress).toBeNull()
  })

  it('ignores a profile window line on the guest screen', () => {
    const flow = setup()
    flow.reportSendProgress({
      state: 'held',
      channel: 'email',
      detail: null,
      ...guest,
      purpose: 'change_password',
    })

    expect(flow.flow.get().sendProgress).toBeNull()
  })
})

describe('the phone code screen opens at once (HIL-826, Design D7)', () => {
  it('shows the code screen while the send is still being asked about', async () => {
    let release = (): void => {}
    const onSubmit = vi.fn(
      async () =>
        await new Promise<AuthFlowSubmitOutcome>((resolve) => {
          release = () => resolve({ ok: true, next: { step: 'code' } })
        }),
    )
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          status: 'active',
          methods: ['sms'],
        }),
    })
    await typeAndDetect(flow, '+79991234567')

    const sending = flow.chooseChannel('sms')

    // The screen no longer waits for the transport's word: it says "queued",
    // then "sending", and neither is a promise that a code exists.
    expect(flow.flow.get()).toMatchObject({ step: 'code', channelKey: 'sms' })
    // The wire is still given the step the send was ORDERED from - which action
    // a submit becomes is keyed by it.
    expect(onSubmit).toHaveBeenCalledWith(
      'submit',
      expect.objectContaining({ step: 'identifier' }),
      expect.anything(),
    )
    release()
    await sending
  })

  it('takes the person back when the channel cannot be reached', async () => {
    const flow = setup({
      onSubmit: async () => ({ ok: false, message: 'not this way' }),
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          status: 'active',
          methods: ['sms'],
        }),
    })
    await typeAndDetect(flow, '+79991234567')

    await flow.chooseChannel('sms')

    // What is paid for opening early: the field comes back a second later, with
    // the refusal on it, exactly as it did when the screen had not opened yet.
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.error.get()?.message).toBe('not this way')
  })

  it('takes a registering phone back to the terms, not to the field', async () => {
    const flow = setup({
      onSubmit: async () => ({ ok: false, message: 'not this way' }),
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          status: 'none',
          methods: [],
        }),
    })
    await typeAndDetect(flow, '+79991234567')
    await flow.chooseChannel('sms')
    await Promise.resolve()
    flow.setField('consentAccepted', true)

    await flow.submit()

    // The send was ordered from the terms screen, so that is where a refusal
    // returns - going to the field would drop an accepted consent.
    expect(flow.flow.get().step).toBe('consent')
  })
})

describe('a code that ran out says so itself (HIL-828)', () => {
  /** A backend answer that opens a code screen with a deadline on it. */
  function sentCode(lifetimeMs: number): AuthFlowSubmitOutcome {
    return {
      ok: true,
      next: { step: 'code' as const, intent: 'register' as const },
      expiresAt: Date.now() + lifetimeMs,
    }
  }

  it('moves the code step to the expired screen when the countdown reaches zero', async () => {
    const flow = setup({ onSubmit: async () => sentCode(10 * SECOND_MS) })
    await typeAndDetect(flow, 'a@b.com')
    await flow.submit()
    flow.setField('code', '123456')
    expect(flow.flow.get().step).toBe('code')

    await vi.advanceTimersByTimeAsync(10 * SECOND_MS)

    expect(flow.flow.get().step).toBe('code_expired')
    // A code typed for a dead challenge must not carry into the next one, and
    // "that code is wrong" was about a challenge that no longer exists.
    expect(flow.form.get().code).toBe('')
    expect(flow.error.get()).toBeNull()
  })

  it('keeps the heading and the countdown the code screen had', async () => {
    const flow = setup({ onSubmit: async () => sentCode(10 * SECOND_MS) })
    await typeAndDetect(flow, 'a@b.com')
    await flow.submit()
    const deadline = flow.expiresAt.get()

    await vi.advanceTimersByTimeAsync(10 * SECOND_MS)

    // The person is still confirming the same address, so the screen key does
    // not move; the deadline is what the screen stands on and is not cleared.
    expect(flow.screenKey.get()).toBe('confirm_identifier')
    expect(flow.expiresAt.get()).toBe(deadline)
    expect(flow.submittable.get()).toBe(false)
    expect(flow.primaryAction.get()).toBeNull()
  })

  it('flips at once on a tab restored onto a code that died while it was closed', async () => {
    const flow = setup()
    flow.resume({
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'register',
      step: 'code',
      channel: null,
      expiresAt: Date.now() - SECOND_MS,
      code: null,
      message: null,
      secondFactor: null,
      acceptedRevisions: null,
    })

    await vi.advanceTimersByTimeAsync(0)

    expect(flow.flow.get().step).toBe('code_expired')
  })

  it('does not flip a flow that left the code step before its old timer fired', async () => {
    // The accepted code opens the password screen on the SAME deadline (HIL-825),
    // so the timer outlives the step it was armed for and must own nothing there.
    const flow = setup({ onSubmit: async () => sentCode(10 * SECOND_MS) })
    await typeAndDetect(flow, 'a@b.com')
    await flow.submit()
    flow.applyExternal({ step: 'set_password', intent: 'register' })

    await vi.advanceTimersByTimeAsync(10 * SECOND_MS)

    expect(flow.flow.get().step).toBe('set_password')
  })

  it('disarms the timer when the identifier is edited', async () => {
    const flow = setup({ onSubmit: async () => sentCode(10 * SECOND_MS) })
    await typeAndDetect(flow, 'a@b.com')
    await flow.submit()
    flow.setField('identifier', 'other@b.com')

    await vi.advanceTimersByTimeAsync(10 * SECOND_MS)

    expect(flow.flow.get().step).toBe('identifier')
  })

  it('dispatches the first send of the flow when the new-code button is pressed', async () => {
    const onSubmit = vi
      .fn<AuthFlowOptions['onSubmit']>()
      .mockImplementation(async () => sentCode(10 * SECOND_MS))
    const flow = setup({ onSubmit })
    await typeAndDetect(flow, 'a@b.com')
    await flow.submit()
    await vi.advanceTimersByTimeAsync(10 * SECOND_MS)
    expect(flow.flow.get().step).toBe('code_expired')

    await flow.renewCode()

    // The step is what selects the branch below, so the action name it travels
    // under is unchanged and no new wire string appears.
    expect(onSubmit).toHaveBeenLastCalledWith(
      'resend',
      expect.objectContaining({ step: 'code_expired' }),
      expect.anything(),
    )
    // The answer is an ordinary send: the code screen is back, with a field and
    // a countdown armed again.
    expect(flow.flow.get().step).toBe('code')
    expect(flow.expiresAt.get()).toBe(Date.now() + 10 * SECOND_MS)
  })

  it('re-arms the countdown of the code the button just ordered', async () => {
    const flow = setup({ onSubmit: async () => sentCode(10 * SECOND_MS) })
    await typeAndDetect(flow, 'a@b.com')
    await flow.submit()
    await vi.advanceTimersByTimeAsync(10 * SECOND_MS)
    await flow.renewCode()
    expect(flow.flow.get().step).toBe('code')

    await vi.advanceTimersByTimeAsync(10 * SECOND_MS)

    expect(flow.flow.get().step).toBe('code_expired')
  })

  it('is a silent no-op inside the send cooldown', async () => {
    const onSubmit = vi
      .fn<AuthFlowOptions['onSubmit']>()
      .mockImplementation(async () => ({
        ok: true,
        next: { step: 'code' as const, intent: 'register' as const },
        resendAt: Date.now() + 30 * SECOND_MS,
        expiresAt: Date.now() + 10 * SECOND_MS,
      }))
    const flow = setup({ onSubmit })
    await typeAndDetect(flow, 'a@b.com')
    await flow.submit()
    await vi.advanceTimersByTimeAsync(10 * SECOND_MS)
    expect(flow.flow.get().step).toBe('code_expired')

    await flow.renewCode()

    // The gate belongs to the address and outlives the code: a person could
    // otherwise spend a code, watch it die and re-take the address inside the
    // very cooldown the gate exists to hold.
    expect(onSubmit).toHaveBeenCalledTimes(1)
    expect(flow.flow.get().step).toBe('code_expired')
  })

  it('leaves the expired screen where a refusal that names a step sends it', async () => {
    let sends = 0
    const flow = setup({
      onSubmit: async () => {
        sends += 1

        return sends === 1
          ? sentCode(10 * SECOND_MS)
          : {
              ok: false,
              next: { step: 'identifier' as const, intent: 'login' as const },
              message: 'That address already has an account',
            }
      },
    })
    await typeAndDetect(flow, 'a@b.com')
    await flow.submit()
    await vi.advanceTimersByTimeAsync(10 * SECOND_MS)

    await flow.renewCode()

    // Somebody claimed the address in those seconds: the ordinary
    // identifier_taken refusal of a first submit, from a different screen.
    expect(flow.flow.get()).toMatchObject({
      step: 'identifier',
      intent: 'login',
    })
    expect(flow.error.get()?.message).toBe(
      'That address already has an account',
    )
  })

  it('stays put on a refusal that names nowhere else', async () => {
    let sends = 0
    const flow = setup({
      onSubmit: async () => {
        sends += 1

        return sends === 1
          ? sentCode(10 * SECOND_MS)
          : { ok: false, message: 'Too many codes for now' }
      },
    })
    await typeAndDetect(flow, 'a@b.com')
    await flow.submit()
    await vi.advanceTimersByTimeAsync(10 * SECOND_MS)

    await flow.renewCode()

    // The send cap refuses out loud without moving anyone, so the screen keeps
    // the sentence and keeps offering the button under the gate.
    expect(flow.flow.get().step).toBe('code_expired')
    expect(flow.error.get()?.message).toBe('Too many codes for now')
  })

  it('returns to the code screen when the send it ordered names no step', async () => {
    // A magic link and a recovery both answer `sent()` with a life and a gate and
    // nothing else: where their letter lands has always been the core's to say.
    let sends = 0
    const flow = setup({
      onSubmit: async () => {
        sends += 1

        return sends === 1
          ? sentCode(10 * SECOND_MS)
          : { ok: true, expiresAt: Date.now() + 10 * SECOND_MS }
      },
    })
    await typeAndDetect(flow, 'a@b.com')
    await flow.submit()
    await vi.advanceTimersByTimeAsync(10 * SECOND_MS)
    expect(flow.flow.get().step).toBe('code_expired')

    await flow.renewCode()

    expect(flow.flow.get().step).toBe('code')
  })

  it('lets a converge name the expired step over the wire', () => {
    // Without the step in the list the sweep frame would be dropped as unknown,
    // and the browser swept off the screen it had just flipped to.
    expect(toFlowPatch('code_expired', 'register')).toEqual({
      step: 'code_expired',
      intent: 'register',
    })
  })

  it('accepts a converge that names the expired step, and a local flip agrees with it', async () => {
    const flow = setup({ onSubmit: async () => sentCode(10 * SECOND_MS) })
    await typeAndDetect(flow, 'a@b.com')
    await flow.submit()

    // The sweep's converge lands BEFORE this browser's own clock reaches zero.
    flow.applyExternal({ step: 'code_expired', intent: 'register' })
    expect(flow.flow.get().step).toBe('code_expired')

    await vi.advanceTimersByTimeAsync(10 * SECOND_MS)

    // The timer then finds a step it does not own and does nothing: which of the
    // two arrives first stops mattering.
    expect(flow.flow.get().step).toBe('code_expired')
  })
})

describe('a new code empties the field (HIL-1173)', () => {
  it('an accepted resend empties the code field', async () => {
    const onSubmit = vi.fn(async () => ({
      ok: true,
      next: { step: 'code' as const },
      resendAt: Date.now() + 30 * SECOND_MS,
    }))
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          status: 'active',
          methods: ['sms'],
        }),
    })
    await typeAndDetect(flow, '+79991234567')
    await flow.chooseChannel('sms')
    flow.setField('code', '123456')

    await vi.advanceTimersByTimeAsync(31 * SECOND_MS)
    await flow.resend()

    expect(flow.form.get().code).toBe('')
  })

  it('a refused resend leaves the typed code in place', async () => {
    let sends = 0
    const onSubmit = vi.fn(async () => {
      sends += 1
      if (sends === 1) {
        return {
          ok: true,
          next: { step: 'code' as const },
          resendAt: Date.now() + 30 * SECOND_MS,
        }
      }
      return { ok: false, message: 'Too many attempts' }
    })
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          status: 'active',
          methods: ['sms'],
        }),
    })
    await typeAndDetect(flow, '+79991234567')
    await flow.chooseChannel('sms')
    flow.setField('code', '123456')

    await vi.advanceTimersByTimeAsync(31 * SECOND_MS)
    await flow.resend()

    expect(flow.flow.get().step).toBe('code')
    expect(flow.form.get().code).toBe('123456')
  })

  it('owner scenario: reservation_expired leads to code_expired with the typed code, then renewCode empties it', async () => {
    let mode: 'first' | 'submit_code' | 'renew' = 'first'
    const onSubmit = vi.fn(async () => {
      if (mode === 'first') {
        return {
          ok: true,
          next: { step: 'code' as const, intent: 'register' as const },
        }
      }
      if (mode === 'submit_code') {
        return {
          ok: false,
          code: 'reservation_expired',
          message: 'That registration expired. Ask for a new code.',
          next: { step: 'code_expired' as const, intent: 'register' as const },
        }
      }
      return {
        ok: true,
        next: { step: 'code' as const, intent: 'register' as const },
        resendAt: Date.now() + 30 * SECOND_MS,
        expiresAt: Date.now() + 60 * SECOND_MS,
      }
    })
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({
          identifier,
          status: 'none',
          methods: [],
        }),
    })
    await typeAndDetect(flow, 'new@b.com')
    await flow.submit()
    expect(flow.flow.get().step).toBe('consent')
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    await flow.submit()
    expect(flow.flow.get().step).toBe('code')

    flow.setField('code', '123456')
    mode = 'submit_code'
    await flow.submit()

    expect(flow.flow.get().step).toBe('code_expired')
    expect(flow.form.get().code).toBe('123456')

    mode = 'renew'
    await flow.renewCode()

    expect(flow.flow.get().step).toBe('code')
    expect(flow.form.get().code).toBe('')
  })

  it('a refused renewCode leaves the code field alone and stays on code_expired', async () => {
    const onSubmit = vi.fn(async () => ({
      ok: false,
      message: 'Too many codes for now',
    }))
    const flow = setup({ onSubmit })
    flow.applyExternal({ step: 'code_expired', intent: 'register' })
    flow.setField('code', '123456')

    await flow.renewCode()

    expect(flow.flow.get().step).toBe('code_expired')
    expect(flow.form.get().code).toBe('123456')
  })

  it('renewCode without next (magic link or recovery) empties the code field and moves to code', async () => {
    const onSubmit = vi.fn(async () => ({
      ok: true,
      resendAt: Date.now() + 30 * SECOND_MS,
      expiresAt: Date.now() + 60 * SECOND_MS,
    }))
    const flow = setup({ onSubmit })
    flow.applyExternal({ step: 'code_expired', intent: 'login' })
    flow.setField('code', '123456')

    await flow.renewCode()

    expect(flow.flow.get().step).toBe('code')
    expect(flow.form.get().code).toBe('')
  })

  it('the first send of an email registration from consent empties the code field', async () => {
    const onSubmit = vi.fn(async () => ({
      ok: true,
      next: { step: 'code' as const, intent: 'register' as const },
    }))
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({
          identifier,
          status: 'none',
          methods: [],
        }),
    })
    await typeAndDetect(flow, 'new@b.com')
    await flow.submit()
    expect(flow.flow.get().step).toBe('consent')
    await Promise.resolve()

    flow.setField('code', '123456')
    flow.setField('consentAccepted', true)
    await flow.submit()

    expect(flow.flow.get().step).toBe('code')
    expect(flow.form.get().code).toBe('')
  })

  it('a phone send empties the code field at once when the code screen opens before reply', async () => {
    let release = (): void => {}
    const onSubmit = vi.fn(
      async () =>
        await new Promise<AuthFlowSubmitOutcome>((resolve) => {
          release = () => resolve({ ok: true, next: { step: 'code' as const } })
        }),
    )
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          status: 'active',
          methods: ['sms'],
        }),
    })
    await typeAndDetect(flow, '+79991234567')
    flow.setField('code', '123456')

    const sending = flow.chooseChannel('sms')

    expect(flow.flow.get().step).toBe('code')
    expect(flow.form.get().code).toBe('')

    release()
    await sending

    expect(flow.form.get().code).toBe('')
  })

  it('a wrong code refusal leaves the typed code in the field', async () => {
    let mode: 'first' | 'verify' = 'first'
    const onSubmit = vi.fn(async () => {
      if (mode === 'first') {
        return {
          ok: true,
          next: { step: 'code' as const, intent: 'login' as const },
        }
      }
      return { ok: false, message: 'Invalid code. Try again.' }
    })
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier,
          kind: 'phone',
          status: 'active',
          methods: ['sms'],
        }),
    })
    await typeAndDetect(flow, '+79991234567')
    await flow.chooseChannel('sms')
    expect(flow.flow.get().step).toBe('code')

    flow.setField('code', '123456')
    mode = 'verify'
    await flow.submit()

    expect(flow.flow.get().step).toBe('code')
    expect(flow.form.get().code).toBe('123456')
    expect(flow.error.get()?.message).toBe('Invalid code. Try again.')
  })
})

describe('the passkey ending of a registration (HIL-1104)', () => {
  it('is offered on the password screen of a registration while passkeys are on', () => {
    const flow = setup()
    expect(flow.canFinishWithPasskey.get()).toBe(false)

    flow.applyExternal({ step: 'set_password', intent: 'register' })

    expect(flow.canFinishWithPasskey.get()).toBe(true)
  })

  it('is offered neither to a recovery nor where passkeys are off', () => {
    const recovery = setup()
    recovery.applyExternal({ step: 'set_password', intent: 'recovery' })
    const withoutPasskeys = setup({
      authMethods: enabledSet(['password', MAGIC_LINK_METHOD_KEY]),
    })
    withoutPasskeys.applyExternal({ step: 'set_password', intent: 'register' })

    expect(recovery.canFinishWithPasskey.get()).toBe(false)
    expect(withoutPasskeys.canFinishWithPasskey.get()).toBe(false)
  })

  it('dispatches the ending with a signal it can call off, and applies its refusal', async () => {
    const onSubmit = vi
      .fn<AuthFlowOptions['onSubmit']>()
      .mockImplementation(async () => ({
        ok: false,
        message: 'That registration expired, please start again',
        code: 'reservation_expired',
        next: { step: 'identifier' as const, intent: 'register' as const },
      }))
    const flow = setup({ onSubmit })
    flow.applyExternal({ step: 'set_password', intent: 'register' })

    await flow.finishWithPasskey()

    expect(onSubmit).toHaveBeenLastCalledWith(
      'finish_with_passkey',
      expect.objectContaining({ step: 'set_password', intent: 'register' }),
      expect.anything(),
      expect.any(AbortSignal),
    )
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.error.get()?.code).toBe('reservation_expired')
    expect(flow.pending.get()).toBe(false)
  })

  it('does nothing where the ending is not offered', async () => {
    const onSubmit = vi.fn<AuthFlowOptions['onSubmit']>()
    const flow = setup({ onSubmit })
    flow.applyExternal({ step: 'set_password', intent: 'recovery' })

    await flow.finishWithPasskey()

    expect(onSubmit).not.toHaveBeenCalled()
  })

  it('ends the ceremony when the registration is called off, and drops its late success', async () => {
    let received: AbortSignal | undefined
    let settle: (outcome: AuthFlowSubmitOutcome) => void = () => undefined
    const onSubmit = vi
      .fn<AuthFlowOptions['onSubmit']>()
      .mockImplementation((_action, _flow, _form, signal) => {
        received = signal

        return new Promise<AuthFlowSubmitOutcome>((resolve) => {
          settle = resolve
        })
      })
    const flow = setup({ onSubmit })
    flow.applyExternal({ step: 'set_password', intent: 'register' })

    const running = flow.finishWithPasskey()
    expect(flow.pending.get()).toBe(true)
    flow.backToIdentifier()

    expect(received?.aborted).toBe(true)
    expect(flow.pending.get()).toBe(false)
    expect(flow.flow.get().step).toBe('identifier')

    // A finger on the device after the call-off: the account it would announce
    // is the one the person just refused.
    settle({ ok: true, next: { step: 'done', intent: 'register' } })
    await running

    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.error.get()).toBeNull()
  })
})

describe('a passkey account from an empty field (HIL-1106)', () => {
  it('offers the entry only on an empty identifier step with live passkeys', () => {
    const methods = enabledSet(['passkey'])
    const flow = setup({ authMethods: methods })
    expect(flow.canCreateWithPasskey.get()).toBe(true)
    methods.set([])
    expect(flow.canCreateWithPasskey.get()).toBe(false)
    flow.createWithPasskey()
    expect(flow.flow.get().step).toBe('identifier')
    methods.set([{ key: 'passkey', name: null }])
    flow.setField('identifier', 'a')
    expect(flow.canCreateWithPasskey.get()).toBe(false)
    flow.createWithPasskey()
    expect(flow.flow.get().step).toBe('identifier')
    flow.setField('identifier', '')
    expect(flow.canCreateWithPasskey.get()).toBe(true)
    flow.createWithPasskey()
    expect(flow.canCreateWithPasskey.get()).toBe(false)
  })

  it('enters consent locally and returns to Sign in with the provider icons', () => {
    const onSubmit = vi.fn<AuthFlowOptions['onSubmit']>()
    const flow = setup({ onSubmit })
    flow.createWithPasskey()
    expect(flow.flow.get()).toMatchObject({
      step: 'consent',
      intent: 'register',
      methodKey: 'passkey',
    })
    expect(onSubmit).not.toHaveBeenCalled()
    flow.backToIdentifier()
    expect(flow.screenKey.get()).toBe('sign_in')
    expect(flow.flow.get().intent).toBe('login')
    expect(flow.icons.get().map((method) => method.key)).toContain(
      'oauth:github',
    )
  })

  it('submits consent as an abortable account ceremony without parking on external', async () => {
    const onSubmit = vi
      .fn<AuthFlowOptions['onSubmit']>()
      .mockResolvedValue({ ok: true })
    const onMethodAction = vi.fn<AuthFlowOptions['onMethodAction']>()
    const flow = setup({ onSubmit, onMethodAction })
    flow.createWithPasskey()
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    await flow.submit()
    expect(onSubmit).toHaveBeenCalledWith(
      'finish_with_passkey',
      expect.objectContaining({ step: 'consent', intent: 'register' }),
      expect.objectContaining({ identifier: '', consentAccepted: true }),
      expect.any(AbortSignal),
    )
    expect(onMethodAction).not.toHaveBeenCalled()
    expect(flow.flow.get().step).toBe('consent')
  })

  it.each(['back', 'cancel'] as const)(
    'aborts through %s and drops a late account outcome',
    async (action) => {
      let received: AbortSignal | undefined
      let settle: (outcome: AuthFlowSubmitOutcome) => void = () => undefined
      const flow = setup({
        onSubmit: (_action, _flow, _form, signal) => {
          received = signal
          return new Promise((resolve) => {
            settle = resolve
          })
        },
      })
      flow.createWithPasskey()
      await Promise.resolve()
      flow.setField('consentAccepted', true)
      const running = flow.submit()
      expect(flow.pending.get()).toBe(true)
      if (action === 'back') flow.backToIdentifier()
      else flow.cancelMethod()
      expect(received?.aborted).toBe(true)
      expect(flow.pending.get()).toBe(false)
      expect(flow.flow.get()).toMatchObject({
        step: 'identifier',
        intent: 'login',
      })
      settle({ ok: true, next: { step: 'done', intent: 'register' } })
      await running
      expect(flow.screenKey.get()).toBe('sign_in')
    },
  )

  it('keeps the refusal on consent so the same submit can retry', async () => {
    const onSubmit = vi
      .fn<AuthFlowOptions['onSubmit']>()
      .mockResolvedValueOnce({
        ok: false,
        message: 'The passkey request was canceled',
      })
      .mockResolvedValueOnce({ ok: true })
    const flow = setup({ onSubmit })
    flow.createWithPasskey()
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    await flow.submit()
    expect(flow.flow.get().step).toBe('consent')
    expect(flow.error.get()?.message).toBe('The passkey request was canceled')
    await flow.submit()
    expect(onSubmit).toHaveBeenCalledTimes(2)
    expect(flow.error.get()).toBeNull()
  })

  it('applies a disabled-policy refusal to the empty Sign in field', async () => {
    const flow = setup({
      onSubmit: async () => ({
        ok: false,
        code: 'passkey_address_unproven',
        message: 'Confirm your address with a code first',
        next: { step: 'identifier', intent: 'login' },
      }),
    })
    flow.createWithPasskey()
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    await flow.submit()
    expect(flow.screenKey.get()).toBe('sign_in')
    expect(flow.error.get()?.code).toBe('passkey_address_unproven')
    expect(flow.form.get().identifier).toBe('')
    expect(flow.icons.get().map((method) => method.key)).toContain(
      'oauth:github',
    )
  })

  it('does not overwrite the registered mark when the action answers later', async () => {
    let settle: (outcome: AuthFlowSubmitOutcome) => void = () => undefined
    const flow = setup({
      onSubmit: () =>
        new Promise((resolve) => {
          settle = resolve
        }),
    })
    flow.createWithPasskey()
    const running = flow.submit()
    flow.applyExternal({ step: 'done', intent: 'register' })
    settle({ ok: true })
    await running
    expect(flow.screenKey.get()).toBe('done_registered')
  })

  it('does not accept the entry while a submit is in flight', async () => {
    let settle: (outcome: AuthFlowSubmitOutcome) => void = () => undefined
    const flow = setup({
      onSubmit: () =>
        new Promise((resolve) => {
          settle = resolve
        }),
    })
    const running = flow.submit()
    expect(flow.canCreateWithPasskey.get()).toBe(false)
    flow.createWithPasskey()
    expect(flow.flow.get().step).toBe('identifier')
    settle({ ok: true })
    await running
    expect(flow.canCreateWithPasskey.get()).toBe(true)
  })
})

describe('current registration consent (HIL-499)', () => {
  it.each(['timeout', 'disconnected', 'invalid-reply'] as const)(
    'keeps technical %s details out of the load failure',
    async (outcome) => {
      const flow = setup({
        onConsentTerms: async () => {
          throw new ActionError(
            'hilos_legal_consent',
            outcome,
            'Internal transport detail',
          )
        },
      })
      flow.applyExternal({ step: 'consent', intent: 'register' })
      await Promise.resolve()
      expect(flow.consent.get().status).toBe('failed')
      expect(flow.error.get()?.message).toBe('The terms could not be loaded.')
      expect(flow.submittable.get()).toBe(false)
    },
  )

  it.each([false, true])(
    'ignores a late server refusal after leaving consent, reopened=%s',
    async (reopened) => {
      let rejectOld!: (reason: unknown) => void
      const onConsentTerms = vi
        .fn<AuthFlowOptions['onConsentTerms']>()
        .mockImplementationOnce(
          () =>
            new Promise((_, reject) => {
              rejectOld = reject
            }),
        )
        .mockResolvedValue(consentTerms('terms-v2'))
      const flow = setup({ onConsentTerms })
      flow.applyExternal({ step: 'consent', intent: 'register' })
      flow.backToIdentifier()
      if (reopened) {
        flow.applyExternal({ step: 'consent', intent: 'register' })
        await Promise.resolve()
      }
      const settled = flow.consent.get()
      rejectOld(
        new ActionError('hilos_legal_consent', 'fail', 'Old server refusal'),
      )
      await Promise.resolve()
      expect(flow.error.get()).toBeNull()
      expect(flow.consent.get()).toBe(settled)
      if (reopened) {
        expect(
          flow.consent.get().terms?.documents[0]?.revision.revisionId,
        ).toBe('terms-v2')
      }
    },
  )

  it.each(['reordered', 'removed', 'added', 'privacy changed'])(
    'compares the whole accepted revision map when documents are %s',
    async (change) => {
      const initial = consentTerms()
      const next = consentTerms()
      if (change === 'reordered') next.documents.reverse()
      if (change === 'removed') next.documents.pop()
      if (change === 'added') initial.documents.pop()
      if (change === 'privacy changed')
        next.documents[1]!.revision.revisionId = 'privacy-v2'
      next.revisedMessage = 'Review this newly published document set.'
      const onConsentTerms = vi
        .fn<AuthFlowOptions['onConsentTerms']>()
        .mockResolvedValueOnce(initial)
        .mockResolvedValueOnce(next)
      const flow = setup({ onConsentTerms })
      flow.applyExternal({ step: 'consent', intent: 'register' })
      await Promise.resolve()
      flow.setField('consentAccepted', true)
      flow.refreshConsentTerms()
      await Promise.resolve()
      expect(flow.form.get().consentAccepted).toBe(change === 'reordered')
      expect(flow.error.get()).toEqual(
        change === 'reordered'
          ? null
          : {
              code: 'consent_revised',
              message: 'Review this newly published document set.',
            },
      )
    },
  )

  it('preserves the server load refusal even for a familiar code', async () => {
    const flow = setup({
      onConsentTerms: async () => {
        throw new ActionError(
          'hilos_legal_consent',
          'fail',
          'This project is preparing its legal documents.',
          undefined,
          undefined,
          'terms_unpublished',
        )
      },
    })
    flow.applyExternal({ step: 'consent', intent: 'register' })
    await Promise.resolve()
    expect(flow.consent.get().status).toBe('failed')
    expect(flow.error.get()).toEqual({
      code: 'consent_load_failed',
      message: 'This project is preparing its legal documents.',
    })
    expect(flow.submittable.get()).toBe(false)
  })

  it('blocks submission during loading and after load failure, and retries explicitly', async () => {
    const onSubmit = vi
      .fn<AuthFlowOptions['onSubmit']>()
      .mockResolvedValue({ ok: true })
    const onConsentTerms = vi
      .fn<AuthFlowOptions['onConsentTerms']>()
      .mockRejectedValueOnce(new Error('Offline'))
      .mockResolvedValueOnce(consentTerms())
    const flow = setup({ onConsentTerms, onSubmit })
    flow.applyExternal({ step: 'consent', intent: 'register' })
    expect(flow.consent.get().status).toBe('loading')
    flow.setField('consentAccepted', true)
    await flow.submit()
    expect(onSubmit).not.toHaveBeenCalled()
    expect(flow.consent.get().status).toBe('failed')
    expect(flow.error.get()?.message).toBe('The terms could not be loaded.')
    flow.refreshConsentTerms()
    await Promise.resolve()
    expect(flow.consent.get().status).toBe('ready')
    expect(flow.form.get().consentAccepted).toBe(false)
    expect(flow.error.get()).toBeNull()
    flow.setField('consentAccepted', true)
    expect(flow.submittable.get()).toBe(true)
  })

  it('reloads on every entry and preserves acceptance only for the same revisions', async () => {
    const onConsentTerms = vi
      .fn<AuthFlowOptions['onConsentTerms']>()
      .mockResolvedValueOnce(consentTerms())
      .mockResolvedValueOnce(consentTerms())
      .mockResolvedValueOnce({
        ...consentTerms('terms-v2'),
        revisedMessage: 'A new project revision is ready for your review.',
      })
    const flow = setup({ onConsentTerms })
    flow.applyExternal({ step: 'consent', intent: 'register' })
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    flow.backToIdentifier()
    flow.applyExternal({ step: 'consent', intent: 'register' })
    await Promise.resolve()
    expect(flow.form.get().consentAccepted).toBe(true)
    flow.refreshConsentTerms()
    await Promise.resolve()
    expect(onConsentTerms).toHaveBeenCalledTimes(3)
    expect(flow.form.get().consentAccepted).toBe(false)
    expect(flow.form.get().acceptedRevisions).toEqual({
      terms: 'terms-v2',
      privacy: 'privacy-v1',
    })
    expect(flow.error.get()?.code).toBe('consent_revised')
    expect(flow.error.get()?.message).toBe(
      'A new project revision is ready for your review.',
    )
  })

  it('applies a changed form setting on the next entry, including overlapping reconnect reads', async () => {
    const onConsentTerms = vi
      .fn<AuthFlowOptions['onConsentTerms']>()
      .mockResolvedValueOnce(consentTerms())
      .mockResolvedValue(consentTerms('terms-v1', 'line'))
    const flow = setup({ onConsentTerms })
    flow.applyExternal({ step: 'consent', intent: 'register' })
    await Promise.resolve()
    flow.refreshConsentTerms()
    flow.refreshConsentTerms()
    await Promise.resolve()
    expect(flow.consent.get().terms?.form).toBe('checkbox')
    expect(flow.submittable.get()).toBe(false)
    flow.backToIdentifier()
    flow.applyExternal({ step: 'consent', intent: 'register' })
    await Promise.resolve()
    expect(flow.consent.get().terms?.form).toBe('line')
    expect(flow.form.get().consentAccepted).toBe(false)
    expect(flow.submittable.get()).toBe(true)
  })

  it('drops late content after an identifier edit and when a newer read has won', async () => {
    let resolveOld!: (terms: ReturnType<typeof consentTerms>) => void
    const onConsentTerms = vi
      .fn<AuthFlowOptions['onConsentTerms']>()
      .mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            resolveOld = resolve
          }),
      )
      .mockResolvedValue(consentTerms('terms-v2'))
    const flow = setup({ onConsentTerms })
    flow.applyExternal({ step: 'consent', intent: 'register' })
    flow.setField('identifier', 'other@b.test')
    flow.refreshConsentTerms()
    expect(onConsentTerms).toHaveBeenCalledTimes(1)
    flow.applyExternal({ step: 'consent', intent: 'register' })
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    resolveOld(consentTerms())
    await Promise.resolve()
    expect(flow.form.get().acceptedRevisions?.['terms']).toBe('terms-v2')
    expect(flow.form.get().consentAccepted).toBe(true)
  })

  it('never enables registration for an unpublished project', async () => {
    const onSubmit = vi.fn<AuthFlowOptions['onSubmit']>()
    const flow = setup({
      onSubmit,
      onConsentTerms: async () => ({
        ...consentTerms('terms-v1', 'line'),
        documents: [],
        unpublishedMessage: 'The project has no published terms today.',
      }),
    })
    flow.applyExternal({ step: 'consent', intent: 'register' })
    await Promise.resolve()
    flow.setField('consentAccepted', true)
    expect(flow.submittable.get()).toBe(false)
    expect(flow.error.get()?.code).toBe('terms_unpublished')
    expect(flow.error.get()?.message).toBe(
      'The project has no published terms today.',
    )
    await flow.submit()
    expect(onSubmit).not.toHaveBeenCalled()
  })

  it.each(['consent_required', 'consent_revised'])(
    'obeys the server %s refusal and reloads the documents',
    async (code) => {
      const onConsentTerms = vi
        .fn<AuthFlowOptions['onConsentTerms']>()
        .mockResolvedValue(consentTerms())
      const flow = setup({
        onConsentTerms,
        onSubmit: async () => ({
          ok: false,
          code,
          next: { step: 'consent', intent: 'register' },
        }),
      })
      flow.applyExternal({ step: 'consent', intent: 'register' })
      await Promise.resolve()
      flow.setField('consentAccepted', true)
      await flow.submit()
      expect(onConsentTerms).toHaveBeenCalledTimes(2)
      expect(flow.flow.get().step).toBe('consent')
      expect(flow.form.get().consentAccepted).toBe(code !== 'consent_revised')
    },
  )
})

it.each([-300_000, 300_000])(
  'keeps a submit removal moment in UTC with drift %i',
  async (drift) => {
    applyServerTime(Date.now() + drift)
    const at = Date.parse('2026-01-01T00:30:05Z')
    const flow = setup({
      onSubmit: async () => ({
        ok: true,
        next: { step: 'second_factor' },
        secondFactor: { trustDeviceDays: 30, resetEffectiveAt: at },
      }),
    })
    try {
      await typeAndDetect(flow, 'a@b.com')
      flow.setField('password', 'secret-1')
      await flow.submit()
      expect(flow.secondFactor.get()?.resetEffectiveAt).toBe(1_767_227_405_000)
    } finally {
      applyServerTime(Date.now())
    }
  },
)

it.each([-300_000, 300_000])(
  'resumes a second-factor step with its absolute removal moment at drift %i',
  (drift) => {
    applyServerTime(Date.now() + drift)
    try {
      const flow = setup()
      flow.resume({
        identifier: null,
        kind: null,
        intent: 'login',
        step: 'second_factor',
        channel: null,
        expiresAt: null,
        code: null,
        message: null,
        secondFactor: {
          trustDeviceDays: 30,
          resetEffectiveAt: 1_767_227_405_000,
        },
        acceptedRevisions: null,
      })
      expect(flow.secondFactor.get()?.resetEffectiveAt).toBe(1_767_227_405_000)
    } finally {
      applyServerTime(Date.now())
    }
  },
)

describe('shared resend cooldown and screen-bound notice (HIL-2676)', () => {
  const guestSendProgress = {
    purpose: null,
    ticket: null,
    reason: null,
    message: null,
    resendAt: null,
    expiresAt: null,
  }

  function codeStep(overrides: Partial<PendingAuthStep> = {}): PendingAuthStep {
    return {
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'register',
      step: 'code',
      channel: null,
      expiresAt: Date.now() + 60 * SECOND_MS,
      resendAt: Date.now() + 30 * SECOND_MS,
      code: null,
      message: null,
      secondFactor: null,
      acceptedRevisions: null,
      ...overrides,
    }
  }

  it('restores the session resend cooldown on open, enforces its exact boundary, keeps it on refusal, and clears it on exit', async () => {
    const start = Date.now()
    const resendAt = start + 30 * SECOND_MS
    const nextResendAt = start + 90 * SECOND_MS
    const onSubmit = vi
      .fn<AuthFlowOptions['onSubmit']>()
      .mockResolvedValueOnce({ ok: false, message: 'Wrong code' })
      .mockResolvedValueOnce({
        ok: true,
        next: { step: 'code' },
        resendAt: nextResendAt,
      })
    const flow = setup({ onSubmit })

    flow.resume(codeStep({ resendAt }))
    expect(flow.resendAvailableAt.get()).toBe(resendAt)
    expect(onSubmit).not.toHaveBeenCalled()

    // One millisecond before the boundary resend stays blocked.
    await vi.advanceTimersByTimeAsync(30 * SECOND_MS - 1)
    await flow.resend()
    expect(onSubmit).not.toHaveBeenCalled()

    // A refusal without a step transition does not drop the cooldown.
    flow.setField('code', '000000')
    await flow.submit()
    expect(flow.error.get()?.message).toBe('Wrong code')
    expect(flow.resendAvailableAt.get()).toBe(resendAt)

    // Reaching the boundary unblocks resend without auto-sending.
    await vi.advanceTimersByTimeAsync(1)
    expect(onSubmit).toHaveBeenCalledTimes(1)

    await flow.resend()
    expect(onSubmit).toHaveBeenCalledTimes(2)
    expect(onSubmit).toHaveBeenLastCalledWith(
      'resend',
      expect.objectContaining({ step: 'code', intent: 'register' }),
      expect.anything(),
    )
    expect(flow.form.get().code).toBe('')
    expect(flow.resendAvailableAt.get()).toBe(nextResendAt)

    // Switching to another code intent does not carry over the old cooldown.
    flow.followReportedStep(
      codeStep({
        intent: 'recovery',
        expiresAt: Date.now() + 60 * SECOND_MS,
        resendAt: undefined,
      }),
    )
    expect(flow.flow.get()).toMatchObject({ step: 'code', intent: 'recovery' })
    expect(flow.resendAvailableAt.get()).toBeNull()

    // Leaving code for set_password also drops the cooldown.
    flow.resume(codeStep({ resendAt: Date.now() + 20 * SECOND_MS }))
    expect(flow.resendAvailableAt.get()).not.toBeNull()
    flow.applyExternal({ step: 'set_password', intent: 'register' })
    expect(flow.resendAvailableAt.get()).toBeNull()
  })

  it('updates both code moments on the same step without dropping typed digits, while own resend clears them', async () => {
    const onSubmit = vi
      .fn<AuthFlowOptions['onSubmit']>()
      .mockImplementation(async () => ({
        ok: true,
        next: { step: 'code' },
        resendAt: Date.now() + 45 * SECOND_MS,
        expiresAt: Date.now() + 120 * SECOND_MS,
      }))
    const flow = setup({
      onSubmit,
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: 'ada@b.com',
          status: 'pending',
          methods: [],
        }),
    })

    await typeAndDetect(flow, 'ADA@B.COM')
    flow.setField('code', '123')

    const updatedExpiresAt = Date.now() + 90 * SECOND_MS
    const updatedResendAt = Date.now() + 25 * SECOND_MS
    flow.followReportedStep(
      codeStep({
        identifier: 'ada@b.com',
        expiresAt: updatedExpiresAt,
        resendAt: updatedResendAt,
      }),
    )

    expect(flow.flow.get()).toMatchObject({ step: 'code', intent: 'register' })
    expect(flow.form.get().code).toBe('123')
    expect(flow.expiresAt.get()).toBe(updatedExpiresAt)
    expect(flow.resendAvailableAt.get()).toBe(updatedResendAt)

    await flow.resend()
    expect(onSubmit).not.toHaveBeenCalled()

    await vi.advanceTimersByTimeAsync(25 * SECOND_MS)
    await flow.resend()
    expect(onSubmit).toHaveBeenCalledTimes(1)
    expect(flow.form.get().code).toBe('')
    expect(flow.resendAvailableAt.get()).toBe(Date.now() + 45 * SECOND_MS)
  })

  it('preserves the session resend cooldown across expiry, ignores stale expired steps, and returns to code on a fresh issue', async () => {
    const start = Date.now()
    const resendAt = start + 30 * SECOND_MS
    const onSubmit = vi
      .fn<AuthFlowOptions['onSubmit']>()
      .mockImplementation(async () => ({
        ok: true,
        resendAt: Date.now() + 30 * SECOND_MS,
        expiresAt: Date.now() + 60 * SECOND_MS,
      }))
    const flow = setup({ onSubmit })

    // Restoring onto an already expired code arms resendAvailableAt before
    // expiry flips the screen so code_expired keeps the countdown.
    flow.resume(
      codeStep({
        expiresAt: start - SECOND_MS,
        resendAt,
      }),
    )
    await vi.advanceTimersByTimeAsync(0)
    expect(flow.flow.get().step).toBe('code_expired')
    expect(flow.resendAvailableAt.get()).toBe(resendAt)

    // Renewing inside the cooldown is blocked.
    await flow.renewCode()
    expect(onSubmit).not.toHaveBeenCalled()

    // A stale report whose deadline is in the past must not revive the code.
    flow.followReportedStep(
      codeStep({
        expiresAt: Date.now() - SECOND_MS,
        resendAt: Date.now() + 50 * SECOND_MS,
      }),
    )
    expect(flow.flow.get().step).toBe('code_expired')
    expect(flow.resendAvailableAt.get()).toBe(resendAt)

    // A fresh issue with a future deadline returns to code with its cooldown.
    const freshExpiresAt = Date.now() + 10 * SECOND_MS
    const freshResendAt = Date.now() + 20 * SECOND_MS
    flow.followReportedStep(
      codeStep({
        expiresAt: freshExpiresAt,
        resendAt: freshResendAt,
      }),
    )
    expect(flow.flow.get().step).toBe('code')
    expect(flow.expiresAt.get()).toBe(freshExpiresAt)
    expect(flow.resendAvailableAt.get()).toBe(freshResendAt)

    // Live expiry keeps the cooldown; hitting the boundary enables renewCode
    // without auto-sending.
    await vi.advanceTimersByTimeAsync(10 * SECOND_MS)
    expect(flow.flow.get().step).toBe('code_expired')
    expect(flow.resendAvailableAt.get()).toBe(freshResendAt)
    await flow.renewCode()
    expect(onSubmit).not.toHaveBeenCalled()

    await vi.advanceTimersByTimeAsync(10 * SECOND_MS)
    expect(onSubmit).not.toHaveBeenCalled()
    await flow.renewCode()
    expect(onSubmit).toHaveBeenCalledTimes(1)
    expect(flow.flow.get().step).toBe('code')
    expect(flow.resendAvailableAt.get()).toBe(Date.now() + 30 * SECOND_MS)
  })

  it('adopts the held registration cooldown only for a matching register code step and still protects another typed address', async () => {
    const start = Date.now()
    const phoneResendAt = start + 40 * SECOND_MS
    const pendingAuthStep = createSignal<PendingAuthStep | null>(
      codeStep({
        identifier: '+79991234567',
        kind: 'phone',
        intent: 'register',
        step: 'code',
        channel: 'telegram',
        resendAt: phoneResendAt,
      }),
    )
    const onSubmit = vi.fn<AuthFlowOptions['onSubmit']>(async () => ({
      ok: true,
    }))
    const flow = setup({
      pendingAuthStep,
      onSubmit,
      onDetect: async (identifier) => {
        if (identifier === '+7 (999) 123-45-67') {
          return detected({
            identifier,
            normalized: '+79991234567',
            kind: 'phone',
            status: 'pending',
            methods: [],
          })
        }

        return detected({
          identifier,
          normalized: identifier.trim().toLowerCase(),
          kind: 'email',
          status: 'none',
          methods: [],
        })
      },
    })

    // Detecting pending on a formatted phone picks up the session cooldown
    // without dispatching a new send.
    await typeAndDetect(flow, '+7 (999) 123-45-67')
    expect(flow.flow.get()).toMatchObject({ step: 'code', intent: 'register' })
    expect(flow.resendAvailableAt.get()).toBe(phoneResendAt)
    expect(onSubmit).not.toHaveBeenCalled()

    // Stepping back clears the cooldown; returning via "already have a code"
    // restores it while the session still stands on the matching register code.
    flow.backToIdentifier()
    await settleRefresh()
    expect(flow.screenKey.get()).toBe('held_identifier')
    expect(flow.resendAvailableAt.get()).toBeNull()

    flow.resumeHeldRegistration()
    expect(flow.flow.get()).toMatchObject({ step: 'code', intent: 'register' })
    expect(flow.resendAvailableAt.get()).toBe(phoneResendAt)
    expect(onSubmit).not.toHaveBeenCalled()

    // Non-matching session steps (other address, recovery, or set_password)
    // must not leak a cooldown onto resumeHeldRegistration.
    const mismatches: PendingAuthStep[] = [
      codeStep({ identifier: 'other@b.com', resendAt: start + 50 * SECOND_MS }),
      codeStep({
        identifier: '+79991234567',
        kind: 'phone',
        intent: 'recovery',
        resendAt: start + 50 * SECOND_MS,
      }),
      codeStep({
        identifier: '+79991234567',
        kind: 'phone',
        step: 'set_password',
        resendAt: start + 50 * SECOND_MS,
      }),
    ]
    for (const mismatched of mismatches) {
      flow.backToIdentifier()
      await settleRefresh()
      pendingAuthStep.set(mismatched)
      flow.resumeHeldRegistration()
      expect(flow.resendAvailableAt.get()).toBeNull()
    }

    // Typing another address remains protected from session follow reports.
    await typeAndDetect(flow, 'bob@b.com')
    flow.followReportedStep(
      codeStep({
        identifier: 'ada@b.com',
        resendAt: Date.now() + 55 * SECOND_MS,
      }),
    )
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.form.get().identifier).toBe('bob@b.com')
    expect(flow.resendAvailableAt.get()).toBeNull()
  })

  it('keeps a screen-bound notice across non-navigating activity and replaces or clears it on external transitions', async () => {
    let releaseSubmit: (outcome: AuthFlowSubmitOutcome) => void = () =>
      undefined
    const flow = setup({
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier.trim().toLowerCase(),
          status: 'none',
          methods: [],
          registerable: ['password'],
        }),
      onSubmit: () =>
        new Promise<AuthFlowSubmitOutcome>((resolve) => {
          releaseSubmit = resolve
        }),
    })

    const snapshots = computedSignal(() => ({
      step: flow.flow.get().step,
      notice: flow.notice.get(),
    }))
    const seen: Array<{ step: AuthFlowState['step']; notice: string | null }> =
      []
    const stop = subscribeSignal(snapshots, (value) => {
      seen.push(value)
    })

    await typeAndDetect(flow, 'bob@b.com')
    flow.applyExternal(
      { step: 'identifier', intent: 'login' },
      'Another tab replaced this flow.',
    )
    expect(flow.notice.get()).toBe('Another tab replaced this flow.')
    // Same-field detection that switches login -> register keeps the notice.
    await settleRefresh()
    expect(flow.flow.get()).toMatchObject({
      step: 'identifier',
      intent: 'register',
    })
    expect(flow.notice.get()).toBe('Another tab replaced this flow.')

    // Ignored foreign session report does not clear the notice.
    flow.followReportedStep(codeStep({ identifier: 'ada@b.com' }))
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.notice.get()).toBe('Another tab replaced this flow.')

    // On a code screen with a notice, send progress, same-step deadline/resend
    // updates, pending dispatch, and inline form refusal all keep the notice.
    flow.applyExternal(
      { step: 'code', intent: 'register' },
      'Notice on code screen.',
    )
    expect(flow.notice.get()).toBe('Notice on code screen.')

    flow.reportSendProgress({
      state: 'sending',
      channel: 'email',
      detail: null,
      ...guestSendProgress,
    })
    expect(flow.notice.get()).toBe('Notice on code screen.')

    flow.followReportedStep(
      codeStep({
        identifier: 'bob@b.com',
        expiresAt: Date.now() + 90 * SECOND_MS,
        resendAt: Date.now() + 35 * SECOND_MS,
      }),
    )
    expect(flow.notice.get()).toBe('Notice on code screen.')

    flow.setField('code', '123456')
    const submitting = flow.submit()
    expect(flow.pending.get()).toBe(true)
    expect(flow.notice.get()).toBe('Notice on code screen.')

    releaseSubmit({ ok: false, message: 'Wrong code' })
    await submitting
    expect(flow.error.get()?.message).toBe('Wrong code')
    expect(flow.notice.get()).toBe('Notice on code screen.')

    // Explicit replacement updates the notice; silent external transition clears it.
    flow.applyExternal({}, 'Replacement notice.')
    expect(flow.notice.get()).toBe('Replacement notice.')

    seen.length = 0
    flow.applyExternal({ step: 'done', intent: 'recovery' })
    expect(flow.flow.get()).toMatchObject({ step: 'done', intent: 'recovery' })
    expect(flow.notice.get()).toBeNull()
    expect(seen).toEqual([{ step: 'done', notice: null }])

    stop()
  })

  it('clears a screen-bound notice atomically when leaving the screen and never resurrects it on return', async () => {
    const flow = setup({
      onDetect: async (identifier) =>
        detected({
          identifier,
          normalized: identifier.trim().toLowerCase(),
          status: 'none',
          methods: [],
          registerable: ['password'],
        }),
    })

    const snapshots = computedSignal(() => ({
      step: flow.flow.get().step,
      notice: flow.notice.get(),
    }))
    const seen: Array<{ step: AuthFlowState['step']; notice: string | null }> =
      []
    const stop = subscribeSignal(snapshots, (value) => {
      seen.push(value)
    })

    // Displaced session-owned tab following a new address's code sees zero
    // intermediate frame with the old notice on the new screen.
    flow.resume(codeStep({ identifier: 'old@b.com', intent: 'recovery' }))
    flow.applyExternal(
      { step: 'identifier', intent: 'login' },
      'You started another password recovery in another tab.',
    )
    await settleRefresh()
    expect(flow.notice.get()).toBe(
      'You started another password recovery in another tab.',
    )

    seen.length = 0
    flow.followReportedStep(
      codeStep({
        identifier: 'new@b.com',
        intent: 'recovery',
        resendAt: Date.now() + 25 * SECOND_MS,
      }),
    )
    expect(seen).toEqual([{ step: 'code', notice: null }])
    expect(flow.notice.get()).toBeNull()

    // Returning to the field never resurrects the old notice.
    flow.backToIdentifier()
    await settleRefresh()
    expect(flow.flow.get().step).toBe('identifier')
    expect(flow.notice.get()).toBeNull()

    // User navigation off the screen also clears atomically without resurrection.
    flow.applyExternal(
      { step: 'identifier', intent: 'login' },
      'Replaced while away.',
    )
    await settleRefresh()
    seen.length = 0
    await flow.submit()
    expect(seen).toEqual([{ step: 'consent', notice: null }])
    flow.backToIdentifier()
    await settleRefresh()
    expect(flow.notice.get()).toBeNull()

    // Editing the identifier clears the notice even on the same step.
    flow.applyExternal(
      { step: 'identifier', intent: 'login' },
      'Before identifier edit.',
    )
    expect(flow.notice.get()).toBe('Before identifier edit.')
    flow.setField('identifier', 'edited@b.com')
    expect(flow.notice.get()).toBeNull()

    // Closing/resetting the flow clears the notice.
    flow.applyExternal({ step: 'identifier', intent: 'login' }, 'Before reset.')
    expect(flow.notice.get()).toBe('Before reset.')
    flow.reset()
    expect(flow.notice.get()).toBeNull()

    stop()
  })
})
