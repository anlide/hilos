import { describe, expect, it, vi } from 'vitest'
import {
  bindSessionScope,
  handshakeResponseAck,
  handshakeResponseUserId,
  sessionUserName,
  sessionUserPhoto,
  sessionUserIsAdmin,
  sessionUserId,
  sessionAdminViewMode,
  sessionImpersonating,
  sessionImpersonatedByName,
  sessionPendingAck,
  sessionPendingAuthStep,
  sessionCodeDelivery,
  sessionAuthMethods,
  sessionEnabledAuthMethods,
  sessionPasskeyAllowsUnproven,
  sessionAccountBlocked,
  sessionAccessLossReason,
  sessionAccountStanding,
  sessionSecondFactorPolicy,
  sessionImpersonationPolicy,
  DEFAULT_IMPERSONATION_POLICY,
  sessionThemeSettings,
  SESSION_ACK_REGISTERED,
  SIGNAL_AUTH_METHODS,
  SIGNAL_SECOND_FACTOR_POLICY,
  SIGNAL_IMPERSONATION_POLICY,
  SIGNAL_THEME_SETTINGS,
  SIGNAL_CODE_DELIVERY,
  SESSION_SIGNAL_SCHEMAS,
} from '../../src/session/sessionScope.js'
import { applyServerTime, offsetMs } from '../../src/session/serverClock.js'
import { HIDDEN_VALUE } from '../../src/state/hiddenValue.js'
import { type EntityRef } from '../../src/state/EntityStore.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { subscribeSignal } from '../../src/state/signal.js'
import {
  type HilosConnection,
  type ProjectSignal,
} from '../../src/base/index.js'
import { parseSignal } from '../../src/protocol/parseSignal.js'
import { handshakeTabLanguageSchema } from '../../src/language/tabLanguageState.js'
import {
  readWireContract,
  type WireContractCase,
  type WireJson,
  type WireJsonObject,
} from '../wireContract/wireContract.js'

/** A browser clock parked at a known moment, so the measured drift is a chosen number. */
const LOCAL_NOW = 1_700_000_000_000

/** How far ahead of this browser the handshake claims the server is, in ms. */
const SERVER_DRIFT_MS = 45_000

/** A connection double replaying handshake-response project signals. */
function fakeConnection() {
  const projectListeners: Array<(signal: ProjectSignal) => void> = []

  return {
    on(event: string, listener: (payload: never) => void): () => void {
      if (event === 'projectSignal') {
        projectListeners.push(listener as (signal: ProjectSignal) => void)
      }

      return () => {}
    },
    emitHandshakeResponse(payload: Record<string, unknown>): void {
      this.emit('handshake_response', payload)
    },
    emit(type: string, payload: Record<string, unknown>): void {
      this.deliver({
        kind: 'project',
        type,
        data: payload,
        envelope: {},
      } as unknown as ProjectSignal)
    },
    deliver(signal: ProjectSignal): void {
      for (const listener of projectListeners) {
        listener(signal)
      }
    },
  }
}

/**
 * What a bound session scope holds for each slot and key a handshake response named, in the
 * response's own shape: an entity slot as the fields of the entity it references, or null once
 * the response cleared it; a data key as the value stored under it. The sections are the ones
 * the response named, so a section of its own beyond them leaves the read short of the response.
 *
 * @param scopes The scopes the response was ingested into.
 * @param sent The `data` of the response, naming what to read.
 */
function readSessionAsSent(
  scopes: ScopeManager,
  sent: WireJsonObject,
): Record<string, Record<string, unknown>> {
  const slots = Object.keys(sent['entities'] as WireJsonObject)
  const keys = Object.keys(sent['data'] as WireJsonObject)
  const session = scopes.session

  return {
    entities: Object.fromEntries(
      slots.map((slot) => {
        const ref = session.data.signal(slot).get() as EntityRef | undefined

        return [
          slot,
          ref === undefined ? null : session.entities.signal(ref).get()?.fields,
        ]
      }),
    ),
    data: Object.fromEntries(
      keys.map((key) => [key, session.data.signal(key).get()]),
    ),
  }
}

/**
 * What the browser reads of a bound session scope: each session selector over a slot or a key of
 * a handshake response, under the selector's own name. A selector reads a fixed name, and some
 * read it through a schema whose refusal falls back to a default.
 *
 * @param scopes The scopes the response was ingested into.
 */
function readSessionSelectors(scopes: ScopeManager): Record<string, unknown> {
  return {
    sessionUserId: sessionUserId(scopes).get(),
    sessionUserName: sessionUserName(scopes).get(),
    sessionUserPhoto: sessionUserPhoto(scopes).get(),
    sessionUserIsAdmin: sessionUserIsAdmin(scopes).get(),
    sessionImpersonating: sessionImpersonating(scopes).get(),
    sessionImpersonatedByName: sessionImpersonatedByName(scopes).get(),
    sessionPendingAck: sessionPendingAck(scopes).get(),
    sessionPendingAuthStep: sessionPendingAuthStep(scopes).get(),
    sessionCodeDelivery: sessionCodeDelivery(scopes).get(),
    sessionAuthMethods: sessionAuthMethods(scopes).get(),
    sessionEnabledAuthMethods: sessionEnabledAuthMethods(scopes).get(),
    sessionPasskeyAllowsUnproven: sessionPasskeyAllowsUnproven(scopes).get(),
    sessionAccountBlocked: sessionAccountBlocked(scopes).get(),
    sessionAccountStanding: sessionAccountStanding(scopes).get(),
    sessionAdminViewMode: sessionAdminViewMode(scopes).get(),
    sessionImpersonationPolicy: sessionImpersonationPolicy(scopes).get(),
    sessionThemeSettings: sessionThemeSettings(scopes).get(),
  }
}

/**
 * What a session selector should read of one field of an entity slot a handshake response sent:
 * the selector's nobody once the response cleared the slot, and otherwise the field as sent —
 * undefined, which no selector answers, when the response names no such slot or field.
 *
 * @param slot The slot as the response sent it.
 * @param field The field of the slot's entity the selector reads.
 * @param nobody What the selector reads while the slot holds no entity.
 */
function fieldOfSlot(
  slot: WireJson | undefined,
  field: string,
  nobody: WireJson,
): WireJson | undefined {
  return slot === null ? nobody : (slot as WireJsonObject | undefined)?.[field]
}

/**
 * What each session selector should read of a handshake response, built from the response by the
 * selector's own rule. A slot the response cleared reads as nobody — no id, no name, no photo, not
 * an admin, no administrator — and a slot it sent as the field the selector reads. Both method
 * lists keep each method's key and name, the offered one only the methods the response itself
 * marks ready, so a readiness flag sent under another name offers none.
 * Every other key reads as the response sent it. A slot or a key the response does not carry
 * reads as undefined, which no selector answers, so a name the browser reads and the response
 * lacks fails, and so does a value its schema refuses for a default.
 *
 * @param sent The `data` of the response.
 */
function selectorsOfFrame(sent: WireJsonObject): Record<string, unknown> {
  const entities = sent['entities'] as WireJsonObject
  const data = sent['data'] as WireJsonObject
  const user = entities['currentUser']
  const administrator = entities['impersonatedBy']
  const methods = data['authMethods'] as WireJsonObject[] | undefined
  const keyAndName = (method: WireJsonObject): WireJsonObject => ({
    key: method['key'],
    name: method['name'],
  })
  const rawStep = data['pendingAuthStep']
  const driftMs = Number(data['serverTimeMs']) - LOCAL_NOW
  const pendingAuthStep =
    rawStep === null || rawStep === undefined
      ? rawStep
      : {
          ...(rawStep as WireJsonObject),
          expiresAt:
            typeof (rawStep as WireJsonObject)['expiresAt'] === 'number'
              ? Number((rawStep as WireJsonObject)['expiresAt']) - driftMs
              : (rawStep as WireJsonObject)['expiresAt'],
          ...('resendAt' in (rawStep as WireJsonObject)
            ? {
                resendAt:
                  Number((rawStep as WireJsonObject)['resendAt']) - driftMs,
              }
            : {}),
          secondFactor: (rawStep as WireJsonObject)['secondFactor'] ?? null,
          acceptedRevisions:
            (rawStep as WireJsonObject)['acceptedRevisions'] ?? null,
        }

  return {
    sessionUserId: fieldOfSlot(user, 'id', null),
    sessionUserName: fieldOfSlot(user, 'name', ''),
    sessionUserPhoto: fieldOfSlot(user, 'photo', null),
    sessionUserIsAdmin: fieldOfSlot(user, 'admin', false),
    sessionImpersonating:
      administrator === undefined ? undefined : administrator !== null,
    sessionImpersonatedByName: fieldOfSlot(administrator, 'name', ''),
    sessionPendingAck: data['pendingAck'],
    sessionPendingAuthStep: pendingAuthStep,
    sessionCodeDelivery: data['codeDelivery'],
    sessionAuthMethods: methods
      ?.filter((method) => method['ready'] === true)
      .map(keyAndName),
    sessionEnabledAuthMethods: methods?.map(keyAndName),
    sessionPasskeyAllowsUnproven: data['passkeyAllowsUnproven'],
    sessionAccountBlocked: data['accountBlocked'],
    sessionAccountStanding: data['accountStanding'],
    sessionAdminViewMode: data['adminViewMode'],
    sessionImpersonationPolicy: data['impersonationPolicy'],
    sessionThemeSettings: data['themeSettings'],
  }
}

describe('sessionScope', () => {
  it.each([null, 'unknown', '', 'session_ended', 1, {}, ['session_ended']])(
    'replaces a previous access-loss reason with null for %j',
    (value) => {
      const connection = fakeConnection()
      const scopes = new ScopeManager()
      bindSessionScope(connection as unknown as HilosConnection, scopes)
      const reason = sessionAccessLossReason(scopes)
      expect(reason.get()).toBeNull()
      connection.emitHandshakeResponse({
        data: { accessLossReason: 'ended_by_administrator' },
      })
      expect(reason.get()).toBe('ended_by_administrator')

      connection.emitHandshakeResponse({
        data: { accessLossReason: value },
      })

      expect(reason.get()).toBeNull()
      expect(scopes.session.data.signal('accessLossReason').get()).toBeNull()
    },
  )

  it.each([
    'account_blocked',
    'ended_by_administrator',
    'ended_from_another_browser',
    'password_changed',
    'password_recovered',
  ])('publishes the current %s reason before identity changes', (value) => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    connection.emitHandshakeResponse({ entities: { currentUser: { id: 1 } } })
    const reason = sessionAccessLossReason(scopes)
    const observed: unknown[] = []
    const off = subscribeSignal(sessionUserId(scopes), () =>
      observed.push(reason.get()),
    )

    connection.emitHandshakeResponse({
      entities: { currentUser: null },
      data: { accessLossReason: value },
    })

    expect(observed).toEqual([value])
    off()
  })

  it('exposes the handshake_response schema keyed for projectSchemas', () => {
    expect(SESSION_SIGNAL_SCHEMAS['handshake_response']).toBeDefined()
  })

  it('reads the handshake response frames of its wire contract sample', async () => {
    // The schema only asks that data name accessLossReason and lets any data through, so the
    // parse holds the type and the envelope, and the reading is the scope's own: whatever it
    // drops or narrows — a policy it cannot parse, a reason outside its words, a clock that is
    // not a number — leaves the session short of the frame. Every value expected is the frame's.
    // The browser then reads the session through its selectors, by fixed names and some through a
    // schema of their own, so each selector is held to the frame as well.
    const accept = (contractCase: WireContractCase): void => {
      const parsed = parseSignal(contractCase.text, SESSION_SIGNAL_SCHEMAS)
      expect(parsed).toEqual({
        ok: true,
        signal: {
          kind: 'project',
          type: 'handshake_response',
          data: contractCase.frame.data,
          envelope: contractCase.frame,
        },
      })
      if (!parsed.ok || parsed.signal.kind !== 'project') return
      const sent = contractCase.frame.data as WireJsonObject
      const sentData = sent['data'] as WireJsonObject
      const language = handshakeTabLanguageSchema.parse(parsed.signal.data).data
      expect(language.tabLanguage).toStrictEqual(sentData['tabLanguage'])
      if ('translationRevision' in sentData) {
        expect(language.translationRevision).toBe(1)
        expect(language.translationRevision).toBe(
          sentData['translationRevision'],
        )
      } else {
        expect(language).not.toHaveProperty('translationRevision')
      }
      expect(parsed.signal.envelope).not.toHaveProperty('targetAcceptKey')
      expect(parsed.signal.data).not.toHaveProperty('targetAcceptKey')
      vi.useFakeTimers()
      vi.setSystemTime(LOCAL_NOW)
      try {
        const connection = fakeConnection()
        const scopes = new ScopeManager()
        bindSessionScope(connection as unknown as HilosConnection, scopes)

        connection.deliver(parsed.signal)

        expect(readSessionAsSent(scopes, sent)).toStrictEqual(sent)
        expect(readSessionSelectors(scopes)).toStrictEqual(
          selectorsOfFrame(sent),
        )
        expect(sessionAccessLossReason(scopes).get()).toBe(
          sentData['accessLossReason'],
        )
        expect(offsetMs()).toBe(Number(sentData['serverTimeMs']) - LOCAL_NOW)
      } finally {
        applyServerTime(Date.now())
        vi.useRealTimers()
      }
    }

    await readWireContract('frame/handshake_response.json').prove({
      'without-i18n': accept,
      guest: accept,
      'registration-code': accept,
      person: accept,
      impersonated: accept,
      admin: accept,
    })
  })

  it.each([0, -1, 1.5, '1', null])(
    'requires a positive integer when translationRevision is present (%s)',
    (translationRevision) => {
      expect(
        handshakeTabLanguageSchema.safeParse({
          data: { tabLanguage: null, translationRevision },
        }).success,
      ).toBe(false)
    },
  )

  it('rejects a handshake_response that omits data', () => {
    expect(
      SESSION_SIGNAL_SCHEMAS['handshake_response'].safeParse({
        entities: { currentUser: { id: 1 } },
      }).success,
    ).toBe(false)
  })

  it('rejects a handshake_response whose data omits accessLossReason', () => {
    expect(
      SESSION_SIGNAL_SCHEMAS['handshake_response'].safeParse({
        data: { accountBlocked: null },
      }).success,
    ).toBe(false)
  })

  it('accepts null and a present value normalization may drop', () => {
    const schema = SESSION_SIGNAL_SCHEMAS['handshake_response']
    expect(schema.safeParse({ data: { accessLossReason: null } }).success).toBe(
      true,
    )
    expect(
      schema.safeParse({ data: { accessLossReason: 'unknown' } }).success,
    ).toBe(true)
    expect(schema.safeParse({ data: { accessLossReason: 1 } }).success).toBe(
      true,
    )
  })

  it('ingests the handshake response and resolves the current user name', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const name = sessionUserName(scopes)

    expect(name.get()).toBe('')

    connection.emitHandshakeResponse({
      entities: { currentUser: { id: 1, name: 'Ada' } },
    })

    expect(name.get()).toBe('Ada')
  })

  it('takes a published photo and its removal from successive session identities', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const photo = sessionUserPhoto(scopes)

    expect(photo.get()).toBeNull()
    connection.emitHandshakeResponse({
      entities: { currentUser: { id: 1, photo: null } },
    })
    expect(photo.get()).toBeNull()
    connection.emitHandshakeResponse({
      entities: { currentUser: { id: 1, photo: '/_hilos/file?id=8' } },
    })
    expect(photo.get()).toBe('/_hilos/file?id=8')
    connection.emitHandshakeResponse({
      entities: { currentUser: { id: 1, photo: null } },
    })
    expect(photo.get()).toBeNull()
  })

  it('resolves the admin flag the handshake response carries', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const admin = sessionUserIsAdmin(scopes)

    expect(admin.get()).toBe(false)

    connection.emitHandshakeResponse({
      entities: { currentUser: { id: 1, name: 'Ada', admin: true } },
    })

    expect(admin.get()).toBe(true)

    // A revoke arrives the same way and takes the entry away again.
    connection.emitHandshakeResponse({
      entities: { currentUser: { id: 1, name: 'Ada', admin: false } },
    })

    expect(admin.get()).toBe(false)
  })

  it('ingests the handshake response and resolves the current user id', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const id = sessionUserId(scopes)

    expect(id.get()).toBeNull()

    connection.emitHandshakeResponse({
      entities: { currentUser: { id: 1, name: 'Ada' } },
    })

    expect(id.get()).toBe(1)
  })

  it.each([
    ['another person', { me: { id: 8 } }, 8],
    ['an id sent as text', { me: { id: '8' } }, 8],
    ['an id that is no number', { me: { id: 'ada' } }, null],
    ['a list in the slot', { me: [{ id: 8 }] }, null],
    ['a guest', { me: null }, null],
    ['no such slot', { currentUser: { id: 8 } }, undefined],
    ['no entities', undefined, undefined],
  ])(
    'reads off the frame the person the session takes from it: %s',
    (_, entities, named) => {
      const connection = fakeConnection()
      const scopes = new ScopeManager()
      const options = { currentUserSlot: 'me' }
      bindSessionScope(
        connection as unknown as HilosConnection,
        scopes,
        options,
      )
      const id = sessionUserId(scopes, options)
      connection.emitHandshakeResponse({ entities: { me: { id: 7 } } })
      const frame = { entities, data: { accessLossReason: null } }

      expect(handshakeResponseUserId(frame, options)).toBe(named)
      connection.emitHandshakeResponse(frame)
      expect(id.get()).toBe(named === undefined ? 7 : named)
    },
  )

  it('resolves the current user under a custom slot, type, and name field', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    const options = {
      currentUserSlot: 'me',
      currentUserEntityType: 'member',
      currentUserNameField: 'handle',
    }
    bindSessionScope(connection as unknown as HilosConnection, scopes, options)
    const name = sessionUserName(scopes, options)

    connection.emitHandshakeResponse({
      entities: { me: { id: 9, handle: 'ada' } },
    })

    expect(name.get()).toBe('ada')
  })

  it('derives impersonating and the admin name from the impersonatedBy slot', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const impersonating = sessionImpersonating(scopes)
    const byName = sessionImpersonatedByName(scopes)

    expect(impersonating.get()).toBe(false)
    expect(byName.get()).toBe('')

    connection.emitHandshakeResponse({
      entities: {
        currentUser: { id: 2, name: 'Bob' },
        impersonatedBy: { id: 1, name: 'Ada' },
      },
    })

    expect(impersonating.get()).toBe(true)
    expect(byName.get()).toBe('Ada')
  })

  it('clears impersonating when the impersonatedBy slot goes null', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const impersonating = sessionImpersonating(scopes)
    const byName = sessionImpersonatedByName(scopes)

    connection.emitHandshakeResponse({
      entities: {
        currentUser: { id: 2, name: 'Bob' },
        impersonatedBy: { id: 1, name: 'Ada' },
      },
    })
    expect(impersonating.get()).toBe(true)

    connection.emitHandshakeResponse({
      entities: { currentUser: { id: 1, name: 'Ada' }, impersonatedBy: null },
    })

    expect(impersonating.get()).toBe(false)
    expect(byName.get()).toBe('')
  })

  it('resolves the pending ack and drops it back to null when the slot clears', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const ack = sessionPendingAck(scopes)

    expect(ack.get()).toBeNull()

    connection.emitHandshakeResponse({
      entities: { currentUser: { id: 1, name: 'Ada' } },
      data: { pendingAck: SESSION_ACK_REGISTERED },
    })
    expect(ack.get()).toBe(SESSION_ACK_REGISTERED)

    connection.emitHandshakeResponse({
      entities: { currentUser: { id: 1, name: 'Ada' } },
      data: { pendingAck: null },
    })

    expect(ack.get()).toBeNull()
  })

  it('has the ack of the same response ready when the current user lands', () => {
    // The gate decides whether the rising session may close the surface by
    // reading the ack inside its currentUserId subscriber, so the two arriving in
    // one response is not enough — the ack has to be applied FIRST.
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const userId = sessionUserId(scopes)
    const ack = sessionPendingAck(scopes)
    const seen: Array<string | null> = []
    subscribeSignal(userId, () => seen.push(ack.get()))

    connection.emitHandshakeResponse({ data: { pendingAck: null } })
    connection.emitHandshakeResponse({
      entities: { currentUser: { id: 1, name: 'Ada' } },
      data: { pendingAck: SESSION_ACK_REGISTERED },
    })

    expect(seen).toStrictEqual([SESSION_ACK_REGISTERED])
  })

  it('measures the server clock from the handshake, before the scope is published', () => {
    // The offset has to be in place by the time a subscriber wakes: the values
    // that wake it are the ones a countdown is drawn from.
    vi.useFakeTimers()
    vi.setSystemTime(LOCAL_NOW)
    try {
      const connection = fakeConnection()
      const scopes = new ScopeManager()
      bindSessionScope(connection as unknown as HilosConnection, scopes)
      const userId = sessionUserId(scopes)
      const seen: number[] = []
      subscribeSignal(userId, () => seen.push(offsetMs()))

      connection.emitHandshakeResponse({
        entities: { currentUser: { id: 1, name: 'Ada' } },
        data: { pendingAck: null, serverTimeMs: LOCAL_NOW + SERVER_DRIFT_MS },
      })

      expect(offsetMs()).toBe(SERVER_DRIFT_MS)
      expect(seen).toStrictEqual([SERVER_DRIFT_MS])
    } finally {
      applyServerTime(Date.now())
      vi.useRealTimers()
    }
  })

  it('reads what the installation can deliver a code to, per kind', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const delivery = sessionCodeDelivery(scopes)

    // Before any handshake there is nothing to read, and nothing to read must
    // never be read as a withdrawn registration (HIL-830).
    expect(delivery.get()).toStrictEqual({ email: true, phone: true })

    connection.emitHandshakeResponse({
      data: { codeDelivery: { email: true, phone: false } },
    })

    expect(delivery.get()).toStrictEqual({ email: true, phone: false })

    connection.emitHandshakeResponse({
      data: { codeDelivery: { email: false, phone: false } },
    })

    expect(delivery.get()).toStrictEqual({ email: false, phone: false })
  })

  it('registers the delivery frame and shares its slot with every handshake (HIL-1102)', () => {
    const schema = SESSION_SIGNAL_SCHEMAS[SIGNAL_CODE_DELIVERY]
    expect(
      schema.safeParse({ codeDelivery: { email: true, phone: false } }).success,
    ).toBe(true)
    expect(schema.safeParse({ codeDelivery: { email: true } }).success).toBe(
      false,
    )
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const delivery = sessionCodeDelivery(scopes)
    connection.emitHandshakeResponse({
      data: { codeDelivery: { email: true, phone: true } },
    })

    connection.emit(SIGNAL_CODE_DELIVERY, {
      codeDelivery: { email: true, phone: false },
    })
    expect(delivery.get()).toStrictEqual({ email: true, phone: false })

    connection.emitHandshakeResponse({
      data: { codeDelivery: { email: false, phone: true } },
    })
    expect(delivery.get()).toStrictEqual({ email: false, phone: true })
  })

  it('falls back to everything deliverable when the answer is unreadable', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const delivery = sessionCodeDelivery(scopes)

    // A half-written node is the case the two rules part on: the auth step drops
    // to null and the surface falls back to the identifier field, while a
    // delivery answer falls the other way rather than lock a working deployment.
    connection.emitHandshakeResponse({
      data: { codeDelivery: { email: false } },
    })

    expect(delivery.get()).toStrictEqual({ email: true, phone: true })

    connection.emitHandshakeResponse({ data: { codeDelivery: null } })

    expect(delivery.get()).toStrictEqual({ email: true, phone: true })
  })

  it('reads the enabled sign-in methods the handshake and the settings frame write (HIL-427)', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const methods = sessionAuthMethods(scopes)

    // Before the handshake the surface is not interactive, and no set is read as
    // no method rather than as an invented one.
    expect(methods.get()).toStrictEqual([])

    connection.emitHandshakeResponse({
      data: {
        authMethods: [
          { key: 'password', name: null },
          { key: 'oauth:github', name: 'GitHub' },
        ],
      },
    })
    expect(methods.get()).toStrictEqual([
      { key: 'password', name: null },
      { key: 'oauth:github', name: 'GitHub' },
    ])

    // An administrator switched the password off: the frame rewrites the same
    // slot, and whoever reads it cannot tell which of the two brought the set.
    connection.emit(SIGNAL_AUTH_METHODS, {
      authMethods: [{ key: 'oauth:github', name: 'GitHub' }],
    })
    expect(methods.get()).toStrictEqual([
      { key: 'oauth:github', name: 'GitHub' },
    ])
    expect(SESSION_SIGNAL_SCHEMAS[SIGNAL_AUTH_METHODS]).toBeDefined()
  })

  it('reads the passkey policy the handshake and the method-set frame write (HIL-1105)', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const allowed = sessionPasskeyAllowsUnproven(scopes)
    const methods = sessionEnabledAuthMethods(scopes)

    // Nothing said yet: the policy reads as no, the backend's own default.
    expect(allowed.get()).toBe(false)

    connection.emitHandshakeResponse({
      data: {
        authMethods: [{ key: 'passkey', name: null, ready: true }],
        passkeyAllowsUnproven: true,
      },
    })
    expect(allowed.get()).toBe(true)

    // The frame carries the set and the policy together and rewrites both.
    connection.emit(SIGNAL_AUTH_METHODS, {
      authMethods: [
        { key: 'password', name: null, ready: true },
        { key: 'passkey', name: null, ready: true },
      ],
      passkeyAllowsUnproven: false,
    })
    expect(allowed.get()).toBe(false)
    expect(methods.get()).toHaveLength(2)

    connection.emit(SIGNAL_AUTH_METHODS, {
      authMethods: [{ key: 'passkey', name: null, ready: true }],
      passkeyAllowsUnproven: true,
    })
    expect(allowed.get()).toBe(true)

    // A frame without the flag reads as no rather than keeping the old yes.
    connection.emit(SIGNAL_AUTH_METHODS, {
      authMethods: [{ key: 'passkey', name: null, ready: true }],
    })
    expect(allowed.get()).toBe(false)

    // A handshake whose flag is not a boolean is no as well.
    connection.emitHandshakeResponse({
      data: { passkeyAllowsUnproven: 'yes' },
    })
    expect(allowed.get()).toBe(false)
  })

  it("reads the node's admin view mode every handshake writes (HIL-1253)", () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const viewMode = sessionAdminViewMode(scopes)

    // Nothing said yet: off, the fail-closed default of the admin flag.
    expect(viewMode.get()).toBe(false)

    // A handshake that carries no key says nothing about the mode: off.
    connection.emitHandshakeResponse({ entities: { currentUser: null } })
    expect(viewMode.get()).toBe(false)

    connection.emitHandshakeResponse({
      entities: { currentUser: null },
      data: { adminViewMode: true },
    })
    expect(viewMode.get()).toBe(true)

    // The next handshake rewrites it, and only a true is on.
    connection.emitHandshakeResponse({ data: { adminViewMode: false } })
    expect(viewMode.get()).toBe(false)

    connection.emitHandshakeResponse({ data: { adminViewMode: true } })
    connection.emitHandshakeResponse({ data: { adminViewMode: null } })
    expect(viewMode.get()).toBe(false)

    connection.emitHandshakeResponse({ data: { adminViewMode: 'true' } })
    expect(viewMode.get()).toBe(false)
  })

  it('hands a listener of the admin flag the admin view mode of the same response (HIL-1253)', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const admin = sessionUserIsAdmin(scopes)
    const viewMode = sessionAdminViewMode(scopes)
    const seen: boolean[] = []
    subscribeSignal(admin, () => seen.push(viewMode.get()))

    connection.emitHandshakeResponse({
      entities: { currentUser: { id: 1, name: 'Ada', admin: true } },
      data: { adminViewMode: true },
    })
    connection.emitHandshakeResponse({
      entities: { currentUser: { id: 1, name: 'Ada', admin: false } },
      data: { adminViewMode: false },
    })

    // The data section lands ahead of the entities, so neither read is a frame late.
    expect(seen).toEqual([true, false])
  })

  it('reads the "Access closed" card every handshake writes (HIL-289)', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const card = sessionAccountBlocked(scopes)

    // Nothing said yet: no card.
    expect(card.get()).toBeNull()

    connection.emitHandshakeResponse({
      data: { accountBlocked: { identifier: 'maria@example.com' } },
    })
    expect(card.get()).toEqual({
      identifier: 'maria@example.com',
      dataExport: null,
    })

    // A card is a card without an address, and an empty address names nobody.
    connection.emitHandshakeResponse({
      data: { accountBlocked: { identifier: '' } },
    })
    expect(card.get()).toEqual({ identifier: null, dataExport: null })

    // The next handshake without a card takes it down by overwriting the key.
    connection.emitHandshakeResponse({ data: { accountBlocked: null } })
    expect(card.get()).toBeNull()

    // Anything that is not a node reads as no card.
    connection.emitHandshakeResponse({ data: { accountBlocked: 'blocked' } })
    expect(card.get()).toBeNull()
  })

  it('reads the standing every handshake writes, on the local clock (HIL-945)', () => {
    vi.useFakeTimers()
    vi.setSystemTime(LOCAL_NOW)
    try {
      const connection = fakeConnection()
      const scopes = new ScopeManager()
      bindSessionScope(connection as unknown as HilosConnection, scopes)
      const standing = sessionAccountStanding(scopes)

      // Nothing said yet, and an anonymous session: no standing.
      expect(standing.get()).toBeNull()
      connection.emitHandshakeResponse({ data: { accountStanding: null } })
      expect(standing.get()).toBeNull()

      connection.emitHandshakeResponse({
        data: {
          serverTimeMs: LOCAL_NOW + SERVER_DRIFT_MS,
          accountStanding: {
            shown: 'frozen',
            blocked: false,
            frozen: true,
            deletionEffectiveAt: LOCAL_NOW + SERVER_DRIFT_MS + 86_400_000,
            lapsed: [
              { document: 'terms', deadline: '2026-09-01' },
              // A document this client does not know drops out alone.
              { document: 'cookies', deadline: '2026-09-01' },
              { document: 'privacy', deadline: null },
            ],
            // The documents still inside their window are read the same way (HIL-500).
            window: [
              { document: 'privacy', deadline: '2026-11-10' },
              { document: 'cookies', deadline: '2026-11-10' },
              'garbage',
            ],
            mergedInto: null,
            mergedIntoName: null,
          },
        },
      })
      expect(standing.get()).toEqual({
        shown: 'frozen',
        blocked: false,
        frozen: true,
        deletionEffectiveAt: LOCAL_NOW + SERVER_DRIFT_MS + 86_400_000,
        deletionGraceDays: null,
        lapsed: [{ document: 'terms', deadline: '2026-09-01' }],
        window: [{ document: 'privacy', deadline: '2026-11-10' }],
        mergedInto: null,
        mergedIntoName: null,
      })

      // A merged account says where it went (HIL-1292); a viewer of the admin
      // view mode reads the survivor's name as the one hidden value.
      connection.emitHandshakeResponse({
        data: {
          accountStanding: {
            shown: 'merged',
            blocked: true,
            frozen: false,
            deletionEffectiveAt: null,
            lapsed: [],
            window: [],
            mergedInto: 9,
            mergedIntoName: 'Bob',
          },
        },
      })
      expect(standing.get()).toMatchObject({
        shown: 'merged',
        blocked: true,
        mergedInto: 9,
        mergedIntoName: 'Bob',
      })
      connection.emitHandshakeResponse({
        data: {
          accountStanding: {
            shown: 'merged',
            blocked: true,
            frozen: false,
            deletionEffectiveAt: null,
            lapsed: [],
            window: [],
            mergedInto: 9,
            mergedIntoName: { _hidden: true },
          },
        },
      })
      expect(standing.get()?.mergedInto).toBe(9)
      expect(standing.get()?.mergedIntoName).toBe(HIDDEN_VALUE)

      // A hidden mark, or any shape that is not a standing, reads as none.
      connection.emitHandshakeResponse({
        data: { accountStanding: { _hidden: true } },
      })
      expect(standing.get()).toBeNull()
      connection.emitHandshakeResponse({
        data: {
          accountStanding: {
            shown: 'suspended',
            blocked: false,
            frozen: false,
            deletionEffectiveAt: null,
            lapsed: [],
            window: [],
            mergedInto: null,
            mergedIntoName: null,
          },
        },
      })
      expect(standing.get()).toBeNull()
    } finally {
      applyServerTime(Date.now())
      vi.useRealTimers()
    }
  })

  it('offers only the ready methods and keeps the unready ones enabled (HIL-1080)', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const offered = sessionAuthMethods(scopes)
    const enabled = sessionEnabledAuthMethods(scopes)

    connection.emitHandshakeResponse({
      data: {
        authMethods: [
          { key: 'password', name: null, ready: true },
          { key: 'oauth:google', name: 'Google', ready: false },
        ],
      },
    })
    expect(offered.get()).toStrictEqual([{ key: 'password', name: null }])
    expect(enabled.get()).toStrictEqual([
      { key: 'password', name: null },
      { key: 'oauth:google', name: 'Google' },
    ])

    // The administrator entered Google's pair: the provider page's frame says so.
    connection.emit(SIGNAL_AUTH_METHODS, {
      authMethods: [
        { key: 'password', name: null, ready: true },
        { key: 'oauth:google', name: 'Google', ready: true },
      ],
    })
    expect(offered.get()).toStrictEqual(enabled.get())
    expect(offered.get()).toContainEqual({
      key: 'oauth:google',
      name: 'Google',
    })

    // An entry that does not say whether it is ready is offered.
    connection.emit(SIGNAL_AUTH_METHODS, {
      authMethods: [{ key: 'oauth:google', name: 'Google' }],
    })
    expect(offered.get()).toStrictEqual([
      { key: 'oauth:google', name: 'Google' },
    ])
    expect(enabled.get()).toStrictEqual([
      { key: 'oauth:google', name: 'Google' },
    ])
  })

  it('drops a method entry it cannot read rather than guessing at it', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)

    connection.emitHandshakeResponse({
      data: { authMethods: [{ key: 'sms', name: null }, { name: 'no key' }] },
    })

    expect(sessionAuthMethods(scopes).get()).toStrictEqual([
      { key: 'sms', name: null },
    ])
  })

  it('reads the step a session was moved to, with the reason it was moved for', () => {
    // HIL-833: the address this session was registering became somebody else's
    // while it was offline, so the handshake reports the address field under the
    // sign-in intent — and the reason, which is the whole of what it has to say.
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const step = sessionPendingAuthStep(scopes)

    connection.emitHandshakeResponse({
      data: {
        pendingAuthStep: {
          identifier: 'ada@b.com',
          kind: 'email',
          intent: 'login',
          step: 'identifier',
          channel: null,
          expiresAt: null,
          code: 'identifier_taken',
          message: 'That address already has an account — sign in instead.',
        },
      },
    })

    expect(step.get()).toStrictEqual({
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
  })

  it.each(['code', 'set_password'])(
    'reads accepted revisions on a pending registration %s step',
    (step) => {
      const connection = fakeConnection()
      const scopes = new ScopeManager()
      bindSessionScope(connection as unknown as HilosConnection, scopes)
      const acceptedRevisions = { terms: 'terms-1', privacy: 'privacy-1' }
      const pending = {
        identifier: 'ada@b.com',
        kind: 'email',
        intent: 'register',
        step,
        expiresAt: Date.now() + 60_000,
        ...(step === 'code' ? { resendAt: Date.now() + 30_000 } : {}),
        message: null,
      }
      connection.emitHandshakeResponse({
        data: { pendingAuthStep: { ...pending, acceptedRevisions } },
      })
      expect(sessionPendingAuthStep(scopes).get()?.acceptedRevisions).toEqual(
        acceptedRevisions,
      )
      connection.emitHandshakeResponse({ data: { pendingAuthStep: pending } })
      expect(sessionPendingAuthStep(scopes).get()?.acceptedRevisions).toBeNull()
    },
  )

  it.each([false, 'terms-1', [], ['terms-1'], { terms: '' }, { terms: 3 }])(
    'drops a pending registration with malformed acceptance %j',
    (acceptedRevisions) => {
      const connection = fakeConnection()
      const scopes = new ScopeManager()
      bindSessionScope(connection as unknown as HilosConnection, scopes)
      connection.emitHandshakeResponse({
        data: {
          pendingAuthStep: {
            identifier: 'ada@b.com',
            kind: 'email',
            intent: 'register',
            step: 'code',
            expiresAt: Date.now() + 60_000,
            resendAt: Date.now() + 30_000,
            message: null,
            acceptedRevisions,
          },
        },
      })
      expect(sessionPendingAuthStep(scopes).get()).toBeNull()
    },
  )

  it.each(['register', 'recovery'] as const)(
    'translates both expiresAt and resendAt into local time for %s code steps',
    (intent) => {
      vi.useFakeTimers()
      vi.setSystemTime(LOCAL_NOW)
      try {
        const connection = fakeConnection()
        const scopes = new ScopeManager()
        bindSessionScope(connection as unknown as HilosConnection, scopes)
        const serverNow = LOCAL_NOW + SERVER_DRIFT_MS

        connection.emitHandshakeResponse({
          data: {
            serverTimeMs: serverNow,
            pendingAuthStep: {
              identifier: 'ada@b.com',
              kind: 'email',
              intent,
              step: 'code',
              channel: null,
              expiresAt: serverNow + 600_000,
              resendAt: serverNow + 60_000,
              code: null,
              message: null,
            },
          },
        })

        expect(sessionPendingAuthStep(scopes).get()).toStrictEqual({
          identifier: 'ada@b.com',
          kind: 'email',
          intent,
          step: 'code',
          channel: null,
          expiresAt: LOCAL_NOW + 600_000,
          resendAt: LOCAL_NOW + 60_000,
          code: null,
          message: null,
          secondFactor: null,
          acceptedRevisions: null,
        })
      } finally {
        applyServerTime(Date.now())
        vi.useRealTimers()
      }
    },
  )

  it.each([
    ['missing', {}],
    ['null', { resendAt: null }],
    ['fraction', { resendAt: 1_700_000_060_000.5 }],
    ['string', { resendAt: '1700000060000' }],
    ['boolean', { resendAt: true }],
    ['NaN', { resendAt: Number.NaN }],
    ['Infinity', { resendAt: Number.POSITIVE_INFINITY }],
  ])(
    'drops register and recovery code steps with %s resendAt',
    (_label, resendField) => {
      const connection = fakeConnection()
      const scopes = new ScopeManager()
      bindSessionScope(connection as unknown as HilosConnection, scopes)
      for (const intent of ['register', 'recovery']) {
        connection.emitHandshakeResponse({
          data: {
            pendingAuthStep: {
              identifier: 'ada@b.com',
              kind: 'email',
              intent,
              step: 'code',
              channel: null,
              expiresAt: LOCAL_NOW + 600_000,
              code: null,
              message: null,
              ...resendField,
            },
          },
        })
        expect(sessionPendingAuthStep(scopes).get()).toBeNull()
      }
    },
  )

  it('drops non-code steps carrying resendAt and omits the key on valid non-code steps', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const passwordStep = {
      identifier: 'ada@b.com',
      kind: 'email',
      intent: 'register',
      step: 'set_password',
      channel: null,
      expiresAt: LOCAL_NOW + 600_000,
      code: null,
      message: null,
    }
    connection.emitHandshakeResponse({
      data: { pendingAuthStep: passwordStep },
    })
    const parsed = sessionPendingAuthStep(scopes).get()
    expect(parsed).not.toBeNull()
    expect('resendAt' in (parsed as object)).toBe(false)

    for (const unexpected of [
      { ...passwordStep, resendAt: LOCAL_NOW + 60_000 },
      { ...passwordStep, resendAt: null },
      {
        identifier: 'ada@b.com',
        kind: 'email',
        intent: 'login',
        step: 'identifier',
        channel: null,
        expiresAt: null,
        code: 'identifier_taken',
        message: null,
        resendAt: LOCAL_NOW + 60_000,
      },
      {
        identifier: null,
        kind: null,
        intent: 'login',
        step: 'second_factor',
        channel: null,
        expiresAt: LOCAL_NOW + 600_000,
        code: null,
        message: null,
        secondFactor: { trustDeviceDays: 30, resetEffectiveAt: null },
        resendAt: LOCAL_NOW + 60_000,
      },
    ]) {
      connection.emitHandshakeResponse({
        data: { pendingAuthStep: unexpected },
      })
      expect(sessionPendingAuthStep(scopes).get()).toBeNull()
    }
  })

  it('drops a code step that promises no moment, and an identifier step that promises one', () => {
    // The two halves of the same rule: the screens that count down are unreadable
    // without a deadline, and the one that does not count down would be drawn
    // against a deadline belonging to nothing.
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const step = sessionPendingAuthStep(scopes)

    connection.emitHandshakeResponse({
      data: {
        pendingAuthStep: {
          identifier: 'ada@b.com',
          kind: 'email',
          intent: 'register',
          step: 'code',
          channel: null,
          expiresAt: null,
          code: null,
          message: null,
        },
      },
    })
    expect(step.get()).toBeNull()

    connection.emitHandshakeResponse({
      data: {
        pendingAuthStep: {
          identifier: 'ada@b.com',
          kind: 'email',
          intent: 'login',
          step: 'identifier',
          channel: null,
          expiresAt: 1_700_000_000_000,
          code: 'identifier_taken',
          message: 'That address already has an account — sign in instead.',
        },
      },
    })

    expect(step.get()).toBeNull()
  })

  it('drops an identifier step that names no reason for being there', () => {
    // Nobody stands on the address field by not having finished something: it is
    // the screen a session is SENT back to, so a node naming it and saying nothing
    // else would take a person off the code screen they were using in silence.
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const step = sessionPendingAuthStep(scopes)

    connection.emitHandshakeResponse({
      data: {
        pendingAuthStep: {
          identifier: 'ada@b.com',
          kind: 'email',
          intent: 'login',
          step: 'identifier',
          channel: null,
          expiresAt: null,
          code: null,
          message: null,
        },
      },
    })

    expect(step.get()).toBeNull()
  })
})

describe('pending auth step server words', () => {
  it.each([
    {
      identifier: 'ada@example.com',
      kind: 'email',
      intent: 'register',
      step: 'code',
      expiresAt: 1_700_000_600_000,
      resendAt: 1_700_000_060_000,
    },
    {
      identifier: 'ada@example.com',
      kind: 'email',
      intent: 'recovery',
      step: 'set_password',
      expiresAt: 1_700_000_600_000,
    },
    {
      identifier: 'ada@example.com',
      kind: 'email',
      intent: 'login',
      step: 'identifier',
      expiresAt: null,
      code: 'identifier_taken',
    },
    {
      identifier: null,
      kind: null,
      intent: 'login',
      step: 'identifier',
      expiresAt: null,
      code: 'second_factor_expired',
    },
    ...['second_factor', 'second_factor_setup'].map((step) => ({
      identifier: null,
      kind: null,
      intent: 'login',
      step,
      expiresAt: 1_700_000_600_000,
      secondFactor: { trustDeviceDays: 30, resetEffectiveAt: null },
    })),
  ])('preserves and validates message on $intent / $step', (node) => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const pending = sessionPendingAuthStep(scopes)

    for (const message of [null, 'Arbitrary server words: déjà vu.']) {
      connection.emitHandshakeResponse({
        data: { pendingAuthStep: { ...node, message } },
      })
      expect(pending.get()).toMatchObject({ step: node.step, message })
    }

    // Missing is not a quiet resume, even after a valid node was received.
    connection.emitHandshakeResponse({ data: { pendingAuthStep: node } })
    expect(pending.get()).toBeNull()
    for (const message of [undefined, false, 42, [], {}]) {
      connection.emitHandshakeResponse({
        data: { pendingAuthStep: { ...node, message } },
      })
      expect(pending.get()).toBeNull()
    }
  })
})

describe('a sign-in held on its second factor (HIL-494)', () => {
  it('reads the code step with a local expiry and an absolute server removal moment', () => {
    vi.useFakeTimers()
    vi.setSystemTime(LOCAL_NOW)
    try {
      const connection = fakeConnection()
      const scopes = new ScopeManager()
      bindSessionScope(connection as unknown as HilosConnection, scopes)
      const step = sessionPendingAuthStep(scopes)

      connection.emitHandshakeResponse({
        data: {
          serverTimeMs: LOCAL_NOW + SERVER_DRIFT_MS,
          pendingAuthStep: {
            identifier: null,
            kind: null,
            intent: 'login',
            step: 'second_factor',
            channel: null,
            expiresAt: LOCAL_NOW + SERVER_DRIFT_MS + 60_000,
            code: null,
            message: null,
            secondFactor: {
              trustDeviceDays: 30,
              resetEffectiveAt: LOCAL_NOW + SERVER_DRIFT_MS + 86_400_000,
            },
          },
        },
      })

      expect(step.get()).toStrictEqual({
        identifier: null,
        kind: null,
        intent: 'login',
        step: 'second_factor',
        channel: null,
        expiresAt: LOCAL_NOW + 60_000,
        code: null,
        message: null,
        secondFactor: {
          trustDeviceDays: 30,
          resetEffectiveAt: LOCAL_NOW + SERVER_DRIFT_MS + 86_400_000,
        },
        acceptedRevisions: null,
      })
    } finally {
      applyServerTime(Date.now())
      vi.useRealTimers()
    }
  })

  it('reads the enrolment on the way in, whose trust may be none', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const step = sessionPendingAuthStep(scopes)

    connection.emitHandshakeResponse({
      data: {
        pendingAuthStep: {
          identifier: null,
          kind: null,
          intent: 'login',
          step: 'second_factor_setup',
          channel: null,
          expiresAt: 1_700_000_000_000,
          code: null,
          message: null,
          secondFactor: { trustDeviceDays: null, resetEffectiveAt: null },
        },
      },
    })

    expect(step.get()).toMatchObject({
      step: 'second_factor_setup',
      secondFactor: { trustDeviceDays: null, resetEffectiveAt: null },
    })
  })

  it('drops a second-factor step that names somebody, counts to nothing or carries no data', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const step = sessionPendingAuthStep(scopes)
    const node = {
      identifier: null,
      kind: null,
      intent: 'login',
      step: 'second_factor',
      channel: null,
      expiresAt: 1_700_000_000_000,
      code: null,
      message: null,
      secondFactor: { trustDeviceDays: 30, resetEffectiveAt: null },
    }

    for (const broken of [
      { ...node, identifier: 'ada@b.com', kind: 'email' },
      { ...node, expiresAt: null },
      { ...node, secondFactor: null },
      { ...node, secondFactor: { trustDeviceDays: 30 } },
    ]) {
      connection.emitHandshakeResponse({ data: { pendingAuthStep: broken } })
      expect(step.get()).toBeNull()
    }
  })

  it('reads the field a let-go wait sends a session to, with or without a reason', () => {
    // Another tab stepped back, or the factor was switched off: news without a
    // sentence, told apart from a lost race by naming nobody.
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const step = sessionPendingAuthStep(scopes)
    const released = {
      identifier: null,
      kind: null,
      intent: 'login',
      step: 'identifier',
      channel: null,
      expiresAt: null,
      code: null,
      message: null,
    }

    connection.emitHandshakeResponse({ data: { pendingAuthStep: released } })
    expect(step.get()).toStrictEqual({
      ...released,
      secondFactor: null,
      acceptedRevisions: null,
    })

    connection.emitHandshakeResponse({
      data: {
        pendingAuthStep: { ...released, code: 'second_factor_attempts' },
      },
    })
    expect(step.get()).toMatchObject({
      step: 'identifier',
      identifier: null,
      code: 'second_factor_attempts',
    })
  })

  it('keeps the policy frame an administrator sends, and nothing before it', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const policy = sessionSecondFactorPolicy(scopes)
    const frame = {
      enabled: true,
      required: 'everyone',
      trustDays: 0,
      backupCodes: 12,
      resetWaitDefaultDays: 8,
      resetWaitMinDays: 2,
      resetWaitMaxDays: 30,
    }

    expect(SESSION_SIGNAL_SCHEMAS[SIGNAL_SECOND_FACTOR_POLICY]).toBeDefined()
    expect(policy.get()).toBeNull()

    connection.emit(SIGNAL_SECOND_FACTOR_POLICY, frame)
    expect(policy.get()).toStrictEqual(frame)

    const first = policy.get()
    connection.emit(SIGNAL_SECOND_FACTOR_POLICY, { ...frame })
    // Every frame is a new value: that is how a reader tells a frame newer
    // than its answer from the one it was answered under.
    expect(policy.get()).not.toBe(first)
  })
})

describe('the impersonation policy (HIL-1170, HIL-1307)', () => {
  it('reads the defaults until a handshake says otherwise', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const policy = sessionImpersonationPolicy(scopes)

    // Nothing said yet: defaults from ImpersonationSettings.
    expect(policy.get()).toStrictEqual(DEFAULT_IMPERSONATION_POLICY)

    const fullPolicy = {
      viewOnly: true,
      carryAdmin: true,
      allowed: true,
      accountAccess: false,
      blocked: false,
      frozen: true,
      equal: false,
    }

    connection.emitHandshakeResponse({
      data: { impersonationPolicy: fullPolicy },
    })
    expect(policy.get()).toStrictEqual(fullPolicy)

    // An unreadable node on initial empty slot falls back to the defaults rather than guessing.
    const emptyScopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, emptyScopes)
    const emptyPolicy = sessionImpersonationPolicy(emptyScopes)

    connection.emitHandshakeResponse({
      data: { impersonationPolicy: { viewOnly: 'yes', carryAdmin: true } },
    })
    expect(emptyPolicy.get()).toStrictEqual(DEFAULT_IMPERSONATION_POLICY)

    connection.emitHandshakeResponse({ data: { impersonationPolicy: null } })
    expect(emptyPolicy.get()).toStrictEqual(DEFAULT_IMPERSONATION_POLICY)
  })

  it('registers the policy frame and shares its slot with every handshake', () => {
    const schema = SESSION_SIGNAL_SCHEMAS[SIGNAL_IMPERSONATION_POLICY]
    expect(SIGNAL_IMPERSONATION_POLICY).toBe('hilos_impersonation_policy')
    const valid = {
      viewOnly: true,
      carryAdmin: false,
      allowed: true,
      accountAccess: false,
      blocked: true,
      frozen: true,
      equal: true,
    }
    expect(schema.safeParse(valid).success).toBe(true)
    expect(schema.safeParse({ viewOnly: true }).success).toBe(false)
    expect(schema.safeParse({ ...valid, viewOnly: 'yes' }).success).toBe(false)

    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const policy = sessionImpersonationPolicy(scopes)

    const initial = {
      viewOnly: false,
      carryAdmin: false,
      allowed: true,
      accountAccess: false,
      blocked: true,
      frozen: true,
      equal: true,
    }
    connection.emitHandshakeResponse({
      data: { impersonationPolicy: initial },
    })
    expect(policy.get()).toStrictEqual(initial)

    const liveUpdated = {
      viewOnly: true,
      carryAdmin: false,
      allowed: false,
      accountAccess: true,
      blocked: false,
      frozen: false,
      equal: false,
    }
    connection.emit(SIGNAL_IMPERSONATION_POLICY, liveUpdated)
    expect(policy.get()).toStrictEqual(liveUpdated)

    // A malformed live frame does not overwrite the active value.
    connection.emit(SIGNAL_IMPERSONATION_POLICY, {
      viewOnly: false,
      carryAdmin: true,
    })
    expect(policy.get()).toStrictEqual(liveUpdated)

    // A malformed reconnect handshake does not overwrite the active value.
    connection.emitHandshakeResponse({
      data: { impersonationPolicy: { invalid: true } },
    })
    expect(policy.get()).toStrictEqual(liveUpdated)

    // A valid reconnect handshake updates the slot.
    const reconnected = {
      viewOnly: false,
      carryAdmin: true,
      allowed: true,
      accountAccess: false,
      blocked: true,
      frozen: true,
      equal: true,
    }
    connection.emitHandshakeResponse({
      data: { impersonationPolicy: reconnected },
    })
    expect(policy.get()).toStrictEqual(reconnected)
  })
})

describe('the theme settings (HIL-1428)', () => {
  it('parses the whole pair and rejects missing or invalid values', () => {
    const schema = SESSION_SIGNAL_SCHEMAS[SIGNAL_THEME_SETTINGS]
    expect(SIGNAL_THEME_SETTINGS).toBe('hilos_theme_settings')
    expect(
      schema.safeParse({ switchingEnabled: false, defaultTheme: 'dark' })
        .success,
    ).toBe(true)
    expect(schema.safeParse({ switchingEnabled: false }).success).toBe(false)
    expect(
      schema.safeParse({ switchingEnabled: 'false', defaultTheme: 'dark' })
        .success,
    ).toBe(false)
    expect(
      schema.safeParse({ switchingEnabled: true, defaultTheme: 'sepia' })
        .success,
    ).toBe(false)
  })

  it('takes the same slot from a guest handshake, live frame and reconnect', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    const settings = sessionThemeSettings(scopes)

    expect(settings.get()).toStrictEqual({
      switchingEnabled: true,
      defaultTheme: 'system',
    })
    connection.emitHandshakeResponse({
      data: {
        themeSettings: { switchingEnabled: false, defaultTheme: 'dark' },
      },
    })
    expect(settings.get()).toStrictEqual({
      switchingEnabled: false,
      defaultTheme: 'dark',
    })

    connection.emit(SIGNAL_THEME_SETTINGS, {
      switchingEnabled: true,
      defaultTheme: 'light',
    })
    expect(settings.get()).toStrictEqual({
      switchingEnabled: true,
      defaultTheme: 'light',
    })

    connection.emitHandshakeResponse({
      data: {
        themeSettings: { switchingEnabled: false, defaultTheme: 'system' },
      },
    })
    expect(settings.get()).toStrictEqual({
      switchingEnabled: false,
      defaultTheme: 'system',
    })

    connection.emitHandshakeResponse({
      data: {
        themeSettings: { switchingEnabled: true, defaultTheme: 'sepia' },
      },
    })
    expect(settings.get()).toStrictEqual({
      switchingEnabled: true,
      defaultTheme: 'system',
    })
  })
})

describe('handshakeResponseAck', () => {
  it('returns a kind the frame carries', () => {
    expect(
      handshakeResponseAck({
        data: { pendingAck: SESSION_ACK_REGISTERED },
      }),
    ).toBe(SESSION_ACK_REGISTERED)
  })

  it('returns null when the frame carries null', () => {
    expect(handshakeResponseAck({ data: { pendingAck: null } })).toBeNull()
  })

  it('returns null when the frame carries the empty string', () => {
    expect(handshakeResponseAck({ data: { pendingAck: '' } })).toBeNull()
  })

  it('returns null when the plain section is absent', () => {
    expect(
      handshakeResponseAck({
        entities: { currentUser: { id: 1, name: 'Ada' } },
      }),
    ).toBeNull()
  })
})

it.each([-300_000, 300_000])(
  'keeps removal and deletion moments absolute beside countdown expiry at drift %i',
  (drift) => {
    vi.useFakeTimers()
    vi.setSystemTime(LOCAL_NOW)
    const socket = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(socket as unknown as HilosConnection, scopes)
    const at = Date.parse('2026-01-01T00:30:05Z')
    try {
      socket.emitHandshakeResponse({
        data: {
          serverTimeMs: Date.now() + drift,
          accountStanding: {
            shown: 'deletion_scheduled',
            blocked: false,
            frozen: false,
            deletionEffectiveAt: at,
            lapsed: [],
            window: [],
            mergedInto: null,
            mergedIntoName: null,
          },
          pendingAuthStep: {
            identifier: null,
            kind: null,
            intent: 'login',
            step: 'second_factor',
            channel: null,
            expiresAt: at,
            code: null,
            message: null,
            secondFactor: { trustDeviceDays: 30, resetEffectiveAt: at },
          },
        },
      })
      expect(sessionAccountStanding(scopes).get()?.deletionEffectiveAt).toBe(
        1_767_227_405_000,
      )
      expect(
        sessionPendingAuthStep(scopes).get()?.secondFactor?.resetEffectiveAt,
      ).toBe(1_767_227_405_000)
      expect(sessionPendingAuthStep(scopes).get()?.expiresAt).toBe(at - drift)
    } finally {
      applyServerTime(Date.now())
      vi.useRealTimers()
    }
  },
)

describe('historical deletion duration', () => {
  const scheduled = {
    shown: 'deletion_scheduled',
    blocked: false,
    frozen: false,
    deletionEffectiveAt: LOCAL_NOW + 30 * 86_400_000,
    lapsed: [],
    window: [],
    mergedInto: null,
    mergedIntoName: null,
  }

  it.each([30, 7, 1, null, undefined])(
    'keeps duration %s through handshake and session frames',
    (deletionGraceDays) => {
      const connection = fakeConnection()
      const scopes = new ScopeManager()
      bindSessionScope(connection as unknown as HilosConnection, scopes)
      const standing = sessionAccountStanding(scopes)
      const raw = {
        ...scheduled,
        ...(deletionGraceDays === undefined ? {} : { deletionGraceDays }),
      }
      connection.emitHandshakeResponse({ data: { accountStanding: raw } })
      expect(standing.get()).toEqual({
        ...scheduled,
        deletionGraceDays: deletionGraceDays ?? null,
      })
      // The session holder's state is delivered to the browser as handshake_response.
      connection.emitHandshakeResponse({
        data: { accountStanding: { ...raw, deletionEffectiveAt: LOCAL_NOW } },
      })
      expect(standing.get()?.deletionGraceDays).toBe(deletionGraceDays ?? null)
      expect(standing.get()?.deletionEffectiveAt).toBe(LOCAL_NOW)
    },
  )

  it.each([0, -1, 1.5, '30', true, Infinity, NaN])(
    'refuses malformed duration %s',
    (deletionGraceDays) => {
      const connection = fakeConnection()
      const scopes = new ScopeManager()
      bindSessionScope(connection as unknown as HilosConnection, scopes)
      connection.emitHandshakeResponse({
        data: { accountStanding: { ...scheduled, deletionGraceDays } },
      })
      expect(sessionAccountStanding(scopes).get()).toBeNull()
    },
  )
})
