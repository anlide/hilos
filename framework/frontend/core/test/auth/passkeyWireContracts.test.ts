import { assert, expect, it, type MockInstance, vi } from 'vitest'

import { createHilosAuthContext } from '../../src/auth/authContext.js'
import { type AuthFlowSubmitOutcome } from '../../src/auth/authFlow.js'
import { createPasskeyCeremony } from '../../src/auth/passkeyCeremony.js'
import {
  AUTH_ACTION_COMPLETE_REGISTRATION_PASSKEY,
  AUTH_ACTION_PASSKEY_DISCOVERABLE_LOGIN_OPTIONS,
  AUTH_ACTION_PASSKEY_LOGIN_CONFIRM,
  AUTH_ACTION_PASSKEY_REGISTER_CONFIRM,
  AUTH_ACTION_PASSKEY_REGISTER_OPTIONS,
  AUTH_ACTION_REGISTRATION_PASSKEY_OPTIONS,
} from '../../src/auth/authProtocol.js'
import {
  PASSKEY_CEREMONY_LOGIN,
  PASSKEY_CEREMONY_NEW_ACCOUNT,
  PASSKEY_CEREMONY_REGISTER,
  PASSKEY_OPTIONS_SIGNAL,
  type PasskeyCeremony,
  type PasskeyOptionsSignalData,
} from '../../src/auth/passkeySignals.js'
import { type ActionLifecycle } from '../../src/connection/actionLifecycle.js'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import { SIGNAL_TYPE_ACTION_SUCCESS } from '../../src/protocol/constants.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import {
  hilosThemePick,
  setHilosThemePick,
} from '../../src/theme/themeState.js'
import { Socket } from '../status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
  type WireContractProof,
} from '../wireContract/wireContract.js'

const ADDRESS = 'ada@example.test'
const OPTIONS_REQUEST_ID = '1'
const CONFIRM_REQUEST_ID = '2'
const SIGNED_CHALLENGE = 'fixture-signed-challenge'
const CHALLENGE = 'AQID'
const ACCEPTED_REVISIONS = { terms: 'current-terms' }
const RESERVATION_EXPIRED = {
  ok: false,
  next: { step: 'identifier', intent: 'register' },
  code: 'reservation_expired',
  message: 'That registration expired, please start again',
} satisfies AuthFlowSubmitOutcome
const OPTIONS_ACTION = {
  [PASSKEY_CEREMONY_LOGIN]: AUTH_ACTION_PASSKEY_DISCOVERABLE_LOGIN_OPTIONS,
  [PASSKEY_CEREMONY_REGISTER]: AUTH_ACTION_PASSKEY_REGISTER_OPTIONS,
  [PASSKEY_CEREMONY_NEW_ACCOUNT]: AUTH_ACTION_REGISTRATION_PASSKEY_OPTIONS,
}
const CONFIRM_ACTION = {
  [PASSKEY_CEREMONY_LOGIN]: AUTH_ACTION_PASSKEY_LOGIN_CONFIRM,
  [PASSKEY_CEREMONY_REGISTER]: AUTH_ACTION_PASSKEY_REGISTER_CONFIRM,
  [PASSKEY_CEREMONY_NEW_ACCOUNT]: AUTH_ACTION_COMPLETE_REGISTRATION_PASSKEY,
}

const LOGIN_OPTIONS = {
  acceptKey: 'auth-tab',
  ceremony: 'login',
  publicKeyOptions: {
    challenge: CHALLENGE,
    rpId: 'localhost',
    allowCredentials: [],
    userVerification: 'preferred',
    timeout: 60000,
  },
  signedChallenge: SIGNED_CHALLENGE,
} satisfies PasskeyOptionsSignalData

const CREATION_OPTIONS = {
  challenge: CHALLENGE,
  rp: { id: 'localhost', name: 'Hilos (test)' },
  pubKeyCredParams: [
    { type: 'public-key', alg: -7 },
    { type: 'public-key', alg: -257 },
  ],
  authenticatorSelection: {
    residentKey: 'required',
    requireResidentKey: true,
    userVerification: 'preferred',
  },
  attestation: 'none',
  excludeCredentials: [],
  timeout: 60000,
}

const PASSKEY_OPTIONS = {
  [PASSKEY_CEREMONY_LOGIN]: LOGIN_OPTIONS,
  [PASSKEY_CEREMONY_REGISTER]: {
    acceptKey: 'other-auth-tab',
    ceremony: 'register',
    publicKeyOptions: {
      ...CREATION_OPTIONS,
      user: {
        id: 'oiNmfIXGjJKMw6Aa31q6qn0CzEmgGEQ7_QnDJ7n5jmM',
        name: 'Fixture person',
        displayName: 'Fixture person',
      },
    },
    signedChallenge: SIGNED_CHALLENGE,
  },
  [PASSKEY_CEREMONY_NEW_ACCOUNT]: {
    acceptKey: 'auth-tab',
    ceremony: 'new_account',
    publicKeyOptions: {
      ...CREATION_OPTIONS,
      user: { id: 'BAUG', name: ADDRESS, displayName: ADDRESS },
    },
    signedChallenge: SIGNED_CHALLENGE,
  },
} satisfies Record<PasskeyCeremony, PasskeyOptionsSignalData>

const ADDRESSLESS_OPTIONS = {
  ...PASSKEY_OPTIONS[PASSKEY_CEREMONY_NEW_ACCOUNT],
  publicKeyOptions: {
    ...CREATION_OPTIONS,
    user: { id: 'BAUG', name: 'User123456', displayName: 'User123456' },
  },
} satisfies PasskeyOptionsSignalData

/** Supplies native credential data for the SDK to encode on the confirm action. */
function installAuthenticator() {
  const clientDataJSON = Uint8Array.of(4, 5, 6).buffer
  const create = vi.fn().mockResolvedValue({
    response: {
      attestationObject: Uint8Array.of(1, 2, 3).buffer,
      clientDataJSON,
      getTransports: () => ['internal'],
    },
  })
  const get = vi.fn().mockResolvedValue({
    rawId: Uint8Array.of(7, 8, 9).buffer,
    response: {
      authenticatorData: Uint8Array.of(10, 11, 12).buffer,
      clientDataJSON,
      signature: Uint8Array.of(13, 14, 15).buffer,
      userHandle: Uint8Array.of(16, 17, 18).buffer,
    },
  })
  vi.stubGlobal('PublicKeyCredential', class {})
  vi.stubGlobal('navigator', {
    credentials: { create, get },
    userAgent: 'Fixture browser',
  })

  return { create, get }
}

interface CeremonyRun {
  readonly socket: Socket
  readonly outcome: ReturnType<typeof vi.fn>
  readonly replies: ReturnType<typeof vi.fn>
  readonly device: ReturnType<typeof installAuthenticator>
  readonly dispatch: MockInstance<ActionLifecycle['dispatch']>
}

/**
 * Run the browser ceremony through the real connection and action lifecycle.
 *
 * @param ceremony Browser entry point to invoke.
 * @param prove Assertions for the case while the socket is still open.
 * @param identifier Address for new-account registration, or null to register without one.
 */
function ceremonyProof(
  ceremony: PasskeyCeremony,
  prove: (sample: WireContractCase, run: CeremonyRun) => void | Promise<void>,
  identifier: string | null = ADDRESS,
): WireContractProof {
  return async (sample) => {
    const device = installAuthenticator()
    const previousPick = hilosThemePick.get()
    setHilosThemePick('dark')
    const socket = new Socket()
    const { connection, actions } = createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
    })
    const dispatch = vi.spyOn(actions, 'dispatch')
    const replies = vi.fn()
    connection.on('actionSuccess', replies)
    connection.on('actionError', replies)
    const driver = createPasskeyCeremony(
      createHilosAuthContext({
        connection,
        actions,
        scopes: new ScopeManager(),
        channels: [],
      }),
    )
    const start = {
      [PASSKEY_CEREMONY_LOGIN]: () => driver.runPasskeyDiscoverableLogin(),
      [PASSKEY_CEREMONY_REGISTER]: () => driver.runPasskeyRegister(),
      [PASSKEY_CEREMONY_NEW_ACCOUNT]: () =>
        driver.runPasskeyNewAccount(identifier, {
          acceptedRevisions: identifier === null ? ACCEPTED_REVISIONS : null,
        }),
    }

    connection.connect()
    socket.emit('open')
    try {
      const outcome = vi.fn()
      void start[ceremony]().then(outcome)
      expect(socket.send).toHaveBeenCalledOnce()
      await prove(sample, { socket, outcome, replies, device, dispatch })
    } finally {
      connection.close()
      setHilosThemePick(previousPick)
      vi.unstubAllGlobals()
    }
  }
}

function flush(): Promise<void> {
  return new Promise((resolve) => setImmediate(resolve))
}

/**
 * @param signal Parsed action signal observed on the socket.
 * @param action Name expected on the reply.
 * @param requestId Correlation ID expected at both levels of the envelope.
 * @param outcome WebSocket outcome of the action.
 */
function expectReply(
  signal: unknown,
  action: string,
  requestId: string,
  outcome: 'success' | 'fail' = 'success',
): void {
  expect(signal).toMatchObject({
    kind: outcome === 'success' ? 'actionSuccess' : 'actionError',
    action,
    requestId,
    envelope: { outcome, data: { requestId } },
  })
}

function optionsRequest(
  ceremony: PasskeyCeremony,
  identifier?: string | null,
): WireContractProof {
  return ceremonyProof(
    ceremony,
    (sample, { socket }) => {
      sample.expectSent(String(socket.send.mock.calls[0]?.[0]))
    },
    identifier,
  )
}

function optionsAccepted(ceremony: PasskeyCeremony): WireContractProof {
  return ceremonyProof(
    ceremony,
    async (sample, { socket, outcome, replies, device, dispatch }) => {
      const handle = dispatch.mock.results[0]
      assert(handle?.type === 'return', 'Options were not dispatched')
      expect(handle.value.requestId).toBe(OPTIONS_REQUEST_ID)
      const acknowledgment = vi.fn()
      void handle.value.done.then(acknowledgment, acknowledgment)
      await flush()
      expect(acknowledgment).not.toHaveBeenCalled()

      socket.emit('message', { data: sample.text })
      await flush()
      expectReply(
        replies.mock.lastCall?.[0],
        OPTIONS_ACTION[ceremony],
        OPTIONS_REQUEST_ID,
      )
      expect(acknowledgment).toHaveBeenCalledExactlyOnceWith({
        message: undefined,
        reply: undefined,
      })
      expect(device.create).not.toHaveBeenCalled()
      expect(device.get).not.toHaveBeenCalled()
      expect(outcome).not.toHaveBeenCalled()

      socket.push(PASSKEY_OPTIONS_SIGNAL, PASSKEY_OPTIONS[ceremony])
      await flush()
      expect(socket.send).toHaveBeenCalledTimes(2)
    },
  )
}

/**
 * @param ceremony Browser entry point that sends the confirmation.
 * @param expected Expected outcome when the case is a server reply.
 * @param options Registration identifier and transport outcome of the confirmation.
 */
function confirmation(
  ceremony: PasskeyCeremony,
  expected?: AuthFlowSubmitOutcome,
  {
    identifier = ADDRESS,
    replyOutcome = 'success',
  }: { identifier?: string | null; replyOutcome?: 'success' | 'fail' } = {},
): WireContractProof {
  return ceremonyProof(
    ceremony,
    async (sample, { socket, outcome, replies }) => {
      socket.emit('message', {
        data: JSON.stringify({
          type: SIGNAL_TYPE_ACTION_SUCCESS,
          data: {
            action: OPTIONS_ACTION[ceremony],
            requestId: OPTIONS_REQUEST_ID,
          },
          outcome: 'success',
          requestId: OPTIONS_REQUEST_ID,
        }),
      })
      socket.push(
        PASSKEY_OPTIONS_SIGNAL,
        identifier === null ? ADDRESSLESS_OPTIONS : PASSKEY_OPTIONS[ceremony],
      )
      await flush()
      expect(socket.send).toHaveBeenCalledTimes(2)

      if (expected === undefined) {
        sample.expectSent(String(socket.send.mock.calls[1]?.[0]))

        return
      }

      expect(outcome).not.toHaveBeenCalled()
      socket.emit('message', { data: sample.text })
      await flush()
      expect(replies).toHaveBeenCalledTimes(2)
      expectReply(
        replies.mock.lastCall?.[0],
        CONFIRM_ACTION[ceremony],
        CONFIRM_REQUEST_ID,
        replyOutcome,
      )
      expect(outcome).toHaveBeenCalledExactlyOnceWith(expected)
    },
    identifier,
  )
}

it('requests enrollment options and confirms the key from the browser authenticator', async () => {
  await readWireContract('action/hilos_passkey_register_options.json').prove({
    request: optionsRequest(PASSKEY_CEREMONY_REGISTER),
    accepted: optionsAccepted(PASSKEY_CEREMONY_REGISTER),
  })
  await readWireContract('action/hilos_passkey_register_confirm.json').prove({
    request: confirmation(PASSKEY_CEREMONY_REGISTER),
    stored: confirmation(PASSKEY_CEREMONY_REGISTER, { ok: true }),
  })
})

it('requests discoverable login and reads the assertion outcome', async () => {
  await readWireContract(
    'action/hilos_passkey_discoverable_login_options.json',
  ).prove({
    request: optionsRequest(PASSKEY_CEREMONY_LOGIN),
    accepted: optionsAccepted(PASSKEY_CEREMONY_LOGIN),
  })
  await readWireContract('action/hilos_passkey_login_confirm.json').prove({
    request: confirmation(PASSKEY_CEREMONY_LOGIN),
    'signed-in': confirmation(PASSKEY_CEREMONY_LOGIN, { ok: true }),
    'second-factor': confirmation(PASSKEY_CEREMONY_LOGIN, {
      ok: true,
      next: { step: 'second_factor', intent: 'login' },
      expiresAt: 1788255000000,
      secondFactor: { trustDeviceDays: 30, resetEffectiveAt: null },
    }),
    'unknown-credential': confirmation(
      PASSKEY_CEREMONY_LOGIN,
      { ok: false, message: 'Passkey sign-in could not be completed' },
      { replyOutcome: 'fail' },
    ),
  })
})

it('requests and completes registration with or without a proven address', async () => {
  await readWireContract(
    'action/hilos_registration_passkey_options.json',
  ).prove({
    request: optionsRequest(PASSKEY_CEREMONY_NEW_ACCOUNT),
    'request-without-address': optionsRequest(
      PASSKEY_CEREMONY_NEW_ACCOUNT,
      null,
    ),
    accepted: optionsAccepted(PASSKEY_CEREMONY_NEW_ACCOUNT),
    'reservation-expired': ceremonyProof(
      PASSKEY_CEREMONY_NEW_ACCOUNT,
      async (sample, { socket, outcome, replies, device }) => {
        await flush()
        expect(outcome).not.toHaveBeenCalled()
        socket.emit('message', { data: sample.text })
        await flush()
        expectReply(
          replies.mock.lastCall?.[0],
          AUTH_ACTION_REGISTRATION_PASSKEY_OPTIONS,
          OPTIONS_REQUEST_ID,
        )
        expect(outcome).toHaveBeenCalledExactlyOnceWith(RESERVATION_EXPIRED)
        expect(device.create).not.toHaveBeenCalled()
        expect(socket.send).toHaveBeenCalledOnce()
      },
    ),
  })
  await readWireContract(
    'action/hilos_complete_registration_passkey.json',
  ).prove({
    request: confirmation(PASSKEY_CEREMONY_NEW_ACCOUNT),
    'request-without-address': confirmation(
      PASSKEY_CEREMONY_NEW_ACCOUNT,
      undefined,
      { identifier: null },
    ),
    registered: confirmation(PASSKEY_CEREMONY_NEW_ACCOUNT, {
      ok: true,
      next: { step: 'done', intent: 'register' },
    }),
    'reservation-expired': confirmation(
      PASSKEY_CEREMONY_NEW_ACCOUNT,
      RESERVATION_EXPIRED,
    ),
  })
})

function optionsSignal(ceremony: PasskeyCeremony): WireContractProof {
  return (sample) => {
    const socket = new Socket()
    const { connection } = createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
    })
    const received = vi.fn()
    const unknown = vi.fn()
    connection.on('projectSignal', received)
    connection.on('unknownSignal', unknown)
    connection.connect()
    socket.emit('open')
    try {
      socket.emit('message', { data: sample.text })
      expect(received).toHaveBeenCalledExactlyOnceWith(
        expect.objectContaining({
          kind: 'project',
          type: PASSKEY_OPTIONS_SIGNAL,
          data: PASSKEY_OPTIONS[ceremony],
        }),
      )
      expect(unknown).not.toHaveBeenCalled()
    } finally {
      connection.close()
    }
  }
}

it('parses the three options signals through the framework registry', async () => {
  await readWireContract('frame/hilos_passkey_options.json').prove({
    login: optionsSignal(PASSKEY_CEREMONY_LOGIN),
    register: optionsSignal(PASSKEY_CEREMONY_REGISTER),
    'new-account': optionsSignal(PASSKEY_CEREMONY_NEW_ACCOUNT),
  })
})
