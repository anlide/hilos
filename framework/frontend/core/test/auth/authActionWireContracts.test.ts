import { expect, it, vi } from 'vitest'

import {
  createAuthActions,
  type HilosAuthActions,
} from '../../src/auth/authActions.js'
import {
  AUTH_CODE_REASON_CAP_REACHED,
  AUTH_CODE_REASON_RATE_LIMITED,
  AUTH_CODE_REASON_SENT,
} from '../../src/auth/authCodeSignals.js'
import { createHilosAuthContext } from '../../src/auth/authContext.js'
import {
  type AuthFlowForm,
  type AuthFlowState,
  type AuthFlowSubmitOutcome,
  type AuthStep,
  type AuthSubmitAction,
  type IdentifierDetection,
  MAGIC_LINK_METHOD_KEY,
  SMS_CODE_CHANNEL,
} from '../../src/auth/authFlow.js'
import {
  CODE_SEND_STATE_FAILED,
  CODE_SEND_STATE_SENT,
  SIGNAL_CODE_SEND_PROGRESS,
} from '../../src/auth/authSendProgress.js'
import { ActionError } from '../../src/connection/actionLifecycle.js'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { openPageReady } from '../../src/subscription/pageReadyGate.js'
import {
  hilosThemePick,
  setHilosThemePick,
} from '../../src/theme/themeState.js'
import { Socket } from '../status/fixtures.js'
import {
  type WireContractProof,
  readWireContract,
} from '../wireContract/wireContract.js'

const TYPED_IDENTIFIER = '  Ada@Example.TEST  '
const FORM: AuthFlowForm = {
  identifier: 'ada@example.test',
  password: ' fixture password ',
  code: '',
  newPassword: '',
  consentAccepted: false,
  acceptedRevisions: null,
  usingBackupCode: false,
  trustDevice: false,
  secondFactorLabel: '',
  backupCodesSaved: false,
}
const LOGIN_FLOW: AuthFlowState = {
  step: 'identifier',
  intent: 'login',
  methodKey: null,
  identifierKind: 'email',
  channelKey: null,
  sendProgress: null,
}

/**
 * Dispatch through the auth SDK over a fresh socket for each contract case.
 *
 * @param submit SDK entry point supplied with independent form values.
 * @param expectReply SDK outcome expected when the case is a server answer.
 * @param endSend Session progress needed to finish an acknowledged phone order.
 */
function authActionProof<T>(
  submit: (auth: HilosAuthActions) => Promise<T>,
  expectReply?: (result: Promise<T>) => Promise<void>,
  endSend?: (socket: Socket) => void,
): WireContractProof {
  return async (sample) => {
    const socket = new Socket()
    const { connection, actions } = createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
    })
    const auth = createAuthActions(
      createHilosAuthContext({
        connection,
        actions,
        scopes: new ScopeManager(),
        channels: [],
      }),
    )

    connection.connect()
    socket.emit('open')
    try {
      const result = submit(auth)
      const settled = vi.fn()
      void result.then(settled, settled)
      await Promise.resolve()
      expect(socket.send).toHaveBeenCalledOnce()

      if (expectReply === undefined) {
        sample.expectSent(String(socket.send.mock.lastCall?.[0]))
        return
      }

      await Promise.resolve()
      expect(settled).not.toHaveBeenCalled()
      socket.emit('message', { data: sample.text })
      if (endSend !== undefined) {
        await new Promise<void>((resolve) => setImmediate(resolve))
        expect(settled).not.toHaveBeenCalled()
        endSend(socket)
        await new Promise<void>((resolve) => setImmediate(resolve))
        expect(settled).toHaveBeenCalledOnce()
      }
      await expectReply(result)
    } finally {
      connection.close()
    }
  }
}

it('sends the raw identifier and reads the lookup outcome over the socket', async () => {
  const detect = (auth: HilosAuthActions) => auth.onDetect(TYPED_IDENTIFIER)
  const detection: IdentifierDetection = {
    identifier: TYPED_IDENTIFIER,
    normalized: 'ada@example.test',
    kind: 'email',
    status: 'pending',
    methods: [],
    registerable: [],
    registrationBlock: null,
    signInBlock: null,
    message: null,
  }
  const lookup = (expected: IdentifierDetection) =>
    authActionProof(detect, async (result) => {
      await expect(result).resolves.toEqual(expected)
    })

  await readWireContract('action/hilos_detect_identifier.json').prove({
    request: authActionProof(detect),
    'free-without-channel': lookup({
      ...detection,
      status: 'none',
      registrationBlock: 'no_channel',
      message: 'No account for this, and there is nothing to send a code with.',
    }),
    pending: lookup(detection),
    proven: lookup({ ...detection, status: 'proven' }),
    active: lookup({ ...detection, status: 'active', methods: ['password'] }),
    'invalid-identifier': authActionProof(
      (auth) => auth.onDetect('ada@'),
      async (result) => {
        await expect(result).rejects.toBeInstanceOf(ActionError)
        await expect(result).rejects.toMatchObject({
          action: 'hilos_detect_identifier',
          outcome: 'fail',
          message: 'Enter an email address or a phone number',
        })
      },
    ),
  })
})

const ACCOUNT_BLOCKED: AuthFlowSubmitOutcome = {
  ok: false,
  code: 'account_blocked',
  next: { step: 'identifier', intent: 'login' },
  message: 'This account has been blocked by the project administration.',
}
const SECOND_FACTOR_NEEDED: AuthFlowSubmitOutcome = {
  ok: true,
  next: { step: 'second_factor', intent: 'login' },
  expiresAt: 1788255000000,
  secondFactor: { trustDeviceDays: 30, resetEffectiveAt: null },
}

it('sends the password submit and reads both dispatch and flow outcomes', async () => {
  const login = (auth: HilosAuthActions, password = FORM.password) =>
    auth.onSubmit('submit', LOGIN_FLOW, { ...FORM, password })
  const outcome = (expected: AuthFlowSubmitOutcome, password?: string) =>
    authActionProof(
      (auth) => login(auth, password),
      async (result) => {
        await expect(result).resolves.toEqual(expected)
      },
    )

  await readWireContract('action/hilos_login.json').prove({
    request: authActionProof(login),
    'unknown-email': outcome({
      ok: false,
      message: 'No account found for this email',
    }),
    'no-password': outcome({
      ok: false,
      message: 'This account has no password',
    }),
    'wrong-password': outcome(
      { ok: false, message: 'Incorrect password' },
      'fixture password',
    ),
    'account-blocked': outcome(ACCOUNT_BLOCKED),
    'second-factor': outcome(SECOND_FACTOR_NEEDED),
    'signed-in': outcome({ ok: true }),
  })
})

const REGISTRATION_FLOW: AuthFlowState = { ...LOGIN_FLOW, intent: 'register' }
const REGISTRATION_FORM: AuthFlowForm = {
  ...FORM,
  code: '123456',
  newPassword: ' fixture password ',
  consentAccepted: true,
  acceptedRevisions: { terms: 'current-terms' },
}

function registrationSubmit(
  step: AuthStep,
  action: AuthSubmitAction = 'submit',
  fields: Partial<AuthFlowForm> = {},
): (auth: HilosAuthActions) => Promise<AuthFlowSubmitOutcome> {
  return (auth) =>
    auth.onSubmit(
      action,
      { ...REGISTRATION_FLOW, step },
      { ...REGISTRATION_FORM, ...fields },
    )
}

function flowOutcome(
  submit: (auth: HilosAuthActions) => Promise<AuthFlowSubmitOutcome>,
  expected: AuthFlowSubmitOutcome,
): WireContractProof {
  return authActionProof(submit, async (result) => {
    await expect(result).resolves.toEqual(expected)
  })
}

const IDENTIFIER_TAKEN: AuthFlowSubmitOutcome = {
  ok: false,
  next: { step: 'identifier', intent: 'login' },
  code: 'identifier_taken',
  message: 'This email already has an account',
}
const REGISTRATION_MOVED: AuthFlowSubmitOutcome = {
  ok: false,
  next: { step: 'identifier', intent: 'register' },
  code: 'registration_moved',
  message:
    'You started another registration in another tab, so this one was closed.',
}
const RESERVATION_EXPIRED: AuthFlowSubmitOutcome = {
  ok: false,
  next: { step: 'code_expired', intent: 'register' },
  code: 'reservation_expired',
  message: 'That registration expired, please start again',
}
const SEND_CAP_REACHED: AuthFlowSubmitOutcome = {
  ok: false,
  code: 'send_cap_reached',
  message:
    'Too many codes have been sent to this address. Please try again later.',
}
const CONSENT_REQUIRED: AuthFlowSubmitOutcome = {
  ok: false,
  next: { step: 'consent', intent: 'register' },
  code: 'consent_required',
}
const CODE_SENT: AuthFlowSubmitOutcome = {
  ok: true,
  next: { step: 'code', intent: 'register' },
  resendAt: 1788254130000,
  expiresAt: 1788255000000,
}
const REGISTERED: AuthFlowSubmitOutcome = {
  ok: true,
  next: { step: 'done', intent: 'register' },
}

it('sends accepted terms at registration and reads the code timing or refusal', async () => {
  const register = registrationSubmit('consent')
  await readWireContract('action/hilos_register.json').prove({
    request: authActionProof(register),
    'invalid-email': flowOutcome(
      registrationSubmit('consent', 'submit', { identifier: 'ada@' }),
      { ok: false, message: 'Enter a valid email address' },
    ),
    'terms-unpublished': flowOutcome(register, {
      ok: false,
      next: { step: 'consent', intent: 'register' },
      code: 'terms_unpublished',
      message:
        'This project has not published its terms yet, so an account cannot be created here.',
    }),
    'consent-required': flowOutcome(
      registrationSubmit('code_expired', 'resend', { acceptedRevisions: null }),
      CONSENT_REQUIRED,
    ),
    'consent-revised': flowOutcome(
      registrationSubmit('consent', 'submit', {
        acceptedRevisions: { terms: 'earlier-terms' },
      }),
      {
        ok: false,
        next: { step: 'consent', intent: 'register' },
        code: 'consent_revised',
        message:
          'The terms were updated while you were reading. Review the differences and accept again.',
      },
    ),
    'code-sent': flowOutcome(register, CODE_SENT),
    'send-cap-reached': flowOutcome(register, SEND_CAP_REACHED),
    'identifier-taken': flowOutcome(register, IDENTIFIER_TAKEN),
  })
})

it('asks for another registration code and reads its timing or the reason it cannot be sent', async () => {
  const resend = registrationSubmit('code', 'resend')
  await readWireContract('action/hilos_request_register_confirm.json').prove({
    request: authActionProof(resend),
    'reservation-expired': flowOutcome(resend, RESERVATION_EXPIRED),
    'registration-moved': flowOutcome(resend, REGISTRATION_MOVED),
    'code-sent': flowOutcome(resend, CODE_SENT),
    cooldown: flowOutcome(resend, CODE_SENT),
    'send-cap-reached': flowOutcome(resend, SEND_CAP_REACHED),
    'identifier-taken': flowOutcome(resend, IDENTIFIER_TAKEN),
  })
})

it('sends the entered registration code and reads the move to password or the refusal', async () => {
  const confirm = registrationSubmit('code')
  await readWireContract('action/hilos_confirm_register.json').prove({
    request: authActionProof(confirm),
    'reservation-expired': flowOutcome(confirm, RESERVATION_EXPIRED),
    'registration-moved': flowOutcome(confirm, REGISTRATION_MOVED),
    'wrong-code': flowOutcome(
      registrationSubmit('code', 'submit', { code: '123457' }),
      { ok: false, message: 'Invalid or expired code' },
    ),
    'code-proven': flowOutcome(confirm, {
      ok: true,
      next: { step: 'set_password', intent: 'register' },
    }),
    'identifier-taken': flowOutcome(confirm, IDENTIFIER_TAKEN),
  })
})

const PROVEN_HOLD_EXPIRED: AuthFlowSubmitOutcome = {
  ...RESERVATION_EXPIRED,
  next: { step: 'identifier', intent: 'register' },
}

it('sends the first password with the guest theme and reads registration completion', async () => {
  const previous = hilosThemePick.get()
  setHilosThemePick('dark')
  try {
    const complete = registrationSubmit('set_password')
    await readWireContract('action/hilos_complete_registration.json').prove({
      request: authActionProof(complete),
      'reservation-expired': flowOutcome(complete, PROVEN_HOLD_EXPIRED),
      'consent-required': flowOutcome(complete, CONSENT_REQUIRED),
      'password-too-short': flowOutcome(
        registrationSubmit('set_password', 'submit', { newPassword: 'short' }),
        { ok: false, message: 'Password must be at least 8 characters' },
      ),
      'password-too-common': flowOutcome(
        registrationSubmit('set_password', 'submit', {
          newPassword: 'password123',
        }),
        {
          ok: false,
          code: 'password_too_common',
          message:
            'That password is too common and easy to guess, choose a different one',
        },
      ),
      'identifier-taken': flowOutcome(complete, IDENTIFIER_TAKEN),
      registered: flowOutcome(complete, REGISTERED),
    })
  } finally {
    setHilosThemePick(previous)
  }
})

it('sends only the guest theme for passwordless completion and reads its result', async () => {
  const previous = hilosThemePick.get()
  setHilosThemePick('dark')
  try {
    const complete = registrationSubmit(
      'set_password',
      'finish_without_password',
    )
    await readWireContract(
      'action/hilos_complete_registration_passwordless.json',
    ).prove({
      request: authActionProof(complete),
      'reservation-expired': flowOutcome(complete, PROVEN_HOLD_EXPIRED),
      'consent-required': flowOutcome(complete, CONSENT_REQUIRED),
      'identifier-taken': flowOutcome(complete, IDENTIFIER_TAKEN),
      registered: flowOutcome(complete, REGISTERED),
    })
  } finally {
    setHilosThemePick(previous)
  }
})

it('cancels the session registration and reads the return to the identifier step', async () => {
  const cancel = (auth: HilosAuthActions) => auth.cancelRegistration()
  await readWireContract('action/hilos_cancel_registration.json').prove({
    request: authActionProof(cancel),
    canceled: flowOutcome(cancel, {
      ok: true,
      next: { step: 'identifier', intent: 'register' },
    }),
  })
})

const RECOVERY_FLOW: AuthFlowState = {
  ...LOGIN_FLOW,
  step: 'code',
  intent: 'recovery',
}
const RECOVERY_FORM: AuthFlowForm = { ...FORM, code: '123456' }
const SEND_TIMES = { resendAt: 1788254130000, expiresAt: 1788255000000 }
const RECOVERY_CODE_EXPIRED =
  'That reset code is no longer valid, please start again'
const INVALID_CODE = 'Invalid or expired code'
const SEND_WINDOW_FULL =
  'Too many codes have been sent to this address. Please try again later.'

it('requests a password-reset code and reads its timing or refusal', async () => {
  const request = (auth: HilosAuthActions) =>
    auth.onSubmit('resend', RECOVERY_FLOW, RECOVERY_FORM)
  await readWireContract('action/hilos_request_password_reset.json').prove({
    request: authActionProof(request),
    'no-password': flowOutcome(request, {
      ok: false,
      message: 'No password to reset for this email',
    }),
    'code-sent': flowOutcome(request, { ok: true, ...SEND_TIMES }),
    cooldown: flowOutcome(request, { ok: true, ...SEND_TIMES }),
    'send-cap-reached': flowOutcome(request, {
      ok: false,
      code: 'send_cap_reached',
      message: SEND_WINDOW_FULL,
    }),
  })
})

it('submits a recovery code and reads the grant, expiry, or typo', async () => {
  const confirm = (auth: HilosAuthActions, code = RECOVERY_FORM.code) =>
    auth.onSubmit('submit', RECOVERY_FLOW, { ...RECOVERY_FORM, code })
  await readWireContract('action/hilos_confirm_password_reset.json').prove({
    request: authActionProof(confirm),
    'code-expired': flowOutcome(confirm, {
      ok: false,
      next: { step: 'code_expired', intent: 'recovery' },
      code: 'reset_code_expired',
      message: RECOVERY_CODE_EXPIRED,
    }),
    'wrong-code': flowOutcome((auth) => confirm(auth, '123457'), {
      ok: false,
      message: INVALID_CODE,
    }),
    'code-proven': flowOutcome(confirm, {
      ok: true,
      next: { step: 'set_password', intent: 'recovery' },
    }),
  })
})

it('sends the new password and reads the recovery ending', async () => {
  const complete = (
    auth: HilosAuthActions,
    newPassword = 'new fixture password',
  ) =>
    auth.onSubmit(
      'submit',
      { ...RECOVERY_FLOW, step: 'set_password' },
      { ...RECOVERY_FORM, newPassword },
    )
  await readWireContract('action/hilos_complete_password_reset.json').prove({
    request: authActionProof(complete),
    'grant-expired': flowOutcome(complete, {
      ok: false,
      next: { step: 'identifier', intent: 'recovery' },
      code: 'reset_code_expired',
      message: RECOVERY_CODE_EXPIRED,
    }),
    'recovery-moved': flowOutcome(complete, {
      ok: false,
      next: { step: 'identifier', intent: 'recovery' },
      code: 'recovery_moved',
      message:
        'You started another password recovery in another tab, so this one was closed.',
    }),
    'password-unchanged': flowOutcome((auth) => complete(auth, FORM.password), {
      ok: false,
      code: 'password_unchanged',
      message: 'That is already your password, choose a different one',
    }),
    'common-password': flowOutcome((auth) => complete(auth, 'password123'), {
      ok: false,
      code: 'password_too_common',
      message:
        'That password is too common and easy to guess, choose a different one',
    }),
    'short-password': flowOutcome((auth) => complete(auth, 'short'), {
      ok: false,
      message: 'Password must be at least 8 characters',
    }),
    'password-changed': flowOutcome(complete, {
      ok: true,
      next: { step: 'done', intent: 'recovery' },
    }),
    'already-changed': flowOutcome(complete, {
      ok: false,
      next: { step: 'identifier', intent: 'login' },
      code: 'password_already_changed',
      message: 'The password was already changed, please sign in',
    }),
    'account-blocked': flowOutcome(
      (auth) => complete(auth, 'alternate recovery password'),
      ACCOUNT_BLOCKED,
    ),
    'second-factor': flowOutcome(
      (auth) => complete(auth, 'password chosen after unblock'),
      SECOND_FACTOR_NEEDED,
    ),
  })
})

const PHONE_FORM = { ...REGISTRATION_FORM, identifier: '+14155552671' }
const PHONE_FLOW: AuthFlowState = {
  ...REGISTRATION_FLOW,
  identifierKind: 'phone',
  channelKey: SMS_CODE_CHANNEL.key,
}

it('reads the phone order ticket and waits for that send to settle', async () => {
  const order = (auth: HilosAuthActions) =>
    auth.onSubmit('submit', { ...PHONE_FLOW, step: 'consent' }, PHONE_FORM)
  const sent: AuthFlowSubmitOutcome = {
    ok: true,
    next: {
      step: 'code',
      intent: 'register',
      channelKey: SMS_CODE_CHANNEL.key,
    },
    ...SEND_TIMES,
  }
  const capMessage =
    'Too many codes have been sent to this number. Please try again later.'
  const ordered = (
    reason: string,
    state: string,
    expected: AuthFlowSubmitOutcome,
    message: string | null = null,
  ) =>
    authActionProof(
      order,
      async (result) => {
        await expect(result).resolves.toEqual(expected)
      },
      (socket) => {
        socket.push(SIGNAL_CODE_SEND_PROGRESS, {
          state,
          channel: SMS_CODE_CHANNEL.key,
          purpose: null,
          detail: null,
          ticket: 'a1b2c3d4e5f60718',
          reason,
          resendAt: state === CODE_SEND_STATE_SENT ? SEND_TIMES.resendAt : null,
          expiresAt:
            state === CODE_SEND_STATE_SENT ? SEND_TIMES.expiresAt : null,
          message,
        })
      },
    )

  await readWireContract('action/hilos_request_phone_code.json').prove({
    request: authActionProof(order),
    'invalid-phone': flowOutcome(
      (auth) =>
        auth.onSubmit(
          'submit',
          { ...PHONE_FLOW, step: 'consent' },
          { ...PHONE_FORM, identifier: '123' },
        ),
      { ok: false, message: 'Enter a valid phone number' },
    ),
    'unavailable-channel': flowOutcome(
      (auth) =>
        auth.onSubmit(
          'submit',
          { ...PHONE_FLOW, step: 'consent', channelKey: 'unavailable' },
          PHONE_FORM,
        ),
      { ok: false, message: 'That code channel is not available' },
    ),
    ordered: ordered(AUTH_CODE_REASON_SENT, CODE_SEND_STATE_SENT, sent),
    cooldown: ordered(
      AUTH_CODE_REASON_RATE_LIMITED,
      CODE_SEND_STATE_SENT,
      sent,
    ),
    'send-cap-reached': ordered(
      AUTH_CODE_REASON_CAP_REACHED,
      CODE_SEND_STATE_FAILED,
      { ok: false, message: capMessage },
      capMessage,
    ),
  })
})

const SIGNED_IN: AuthFlowSubmitOutcome = {
  ok: true,
  next: { step: 'done', intent: 'login' },
}

it('submits a phone code and reads sign-in, signup, or an ordinary refusal', async () => {
  const previous = hilosThemePick.get()
  setHilosThemePick('dark')
  try {
    const confirm = (auth: HilosAuthActions, code = PHONE_FORM.code) =>
      auth.onSubmit(
        'submit',
        { ...PHONE_FLOW, step: 'code' },
        { ...PHONE_FORM, code },
      )
    await readWireContract('action/hilos_confirm_phone_code.json').prove({
      request: authActionProof(confirm),
      'wrong-code': flowOutcome((auth) => confirm(auth, '123457'), {
        ok: false,
        message: INVALID_CODE,
      }),
      'reservation-expired': flowOutcome(confirm, {
        ...RESERVATION_EXPIRED,
        next: { step: 'identifier', intent: 'register' },
      }),
      'registration-moved': flowOutcome(confirm, REGISTRATION_MOVED),
      registered: flowOutcome(confirm, REGISTERED),
      'account-blocked': flowOutcome(confirm, ACCOUNT_BLOCKED),
      'second-factor': flowOutcome(confirm, SECOND_FACTOR_NEEDED),
      'signed-in': flowOutcome(confirm, SIGNED_IN),
    })
  } finally {
    setHilosThemePick(previous)
  }
})

it('orders the sign-in letter and reads timing and consent outcomes', async () => {
  const order = (auth: HilosAuthActions, form = REGISTRATION_FORM) =>
    auth.onMethodAction(
      MAGIC_LINK_METHOD_KEY,
      form,
      new AbortController().signal,
    )
  await readWireContract('action/hilos_request_magic_link.json').prove({
    request: authActionProof(order),
    'empty-email': flowOutcome(
      (auth) => order(auth, { ...REGISTRATION_FORM, identifier: ' ' }),
      { ok: false, message: 'Email is required' },
    ),
    'terms-unpublished': flowOutcome(order, {
      ok: false,
      next: { step: 'consent', intent: 'register' },
      code: 'terms_unpublished',
      message:
        'This project has not published its terms yet, so an account cannot be created here.',
    }),
    'consent-required': flowOutcome(
      (auth) => order(auth, { ...REGISTRATION_FORM, acceptedRevisions: null }),
      CONSENT_REQUIRED,
    ),
    'consent-revised': flowOutcome(
      (auth) =>
        order(auth, {
          ...REGISTRATION_FORM,
          acceptedRevisions: { terms: 'earlier-terms' },
        }),
      {
        ok: false,
        next: { step: 'consent', intent: 'register' },
        code: 'consent_revised',
        message:
          'The terms were updated while you were reading. Review the differences and accept again.',
      },
    ),
    'link-sent': flowOutcome(order, { ok: true, ...SEND_TIMES }),
    cooldown: flowOutcome(order, { ok: true, ...SEND_TIMES }),
    'send-cap-reached': flowOutcome(order, SEND_CAP_REACHED),
  })
})

const INVALID_MAGIC_LINK: AuthFlowSubmitOutcome = {
  ok: false,
  code: 'magic_link_invalid',
  message: 'This sign-in link is invalid or expired',
}

it('relays a clicked link and reads the landing or return to the address', async () => {
  openPageReady()
  const previous = hilosThemePick.get()
  setHilosThemePick('dark')
  try {
    const confirm = (auth: HilosAuthActions) =>
      auth.confirmMagicLink(FORM.identifier, 'fixture-link-token')
    await readWireContract('action/hilos_confirm_magic_link.json').prove({
      request: authActionProof(confirm),
      invalid: flowOutcome(confirm, {
        ...INVALID_MAGIC_LINK,
        next: { step: 'identifier', intent: 'login' },
      }),
      'consent-required': flowOutcome(confirm, CONSENT_REQUIRED),
      registered: flowOutcome(confirm, REGISTERED),
      'account-blocked': flowOutcome(confirm, ACCOUNT_BLOCKED),
      'second-factor': flowOutcome(confirm, SECOND_FACTOR_NEEDED),
      'signed-in': flowOutcome(confirm, SIGNED_IN),
    })
  } finally {
    setHilosThemePick(previous)
  }
})

it('submits the code from the sign-in letter and keeps a refusal on the code step', async () => {
  const previous = hilosThemePick.get()
  setHilosThemePick('dark')
  try {
    const confirm = (auth: HilosAuthActions) =>
      auth.onSubmit(
        'submit',
        { ...LOGIN_FLOW, step: 'code', methodKey: MAGIC_LINK_METHOD_KEY },
        RECOVERY_FORM,
      )
    await readWireContract('action/hilos_confirm_magic_link_code.json').prove({
      request: authActionProof(confirm),
      invalid: flowOutcome(confirm, INVALID_MAGIC_LINK),
      'consent-required': flowOutcome(confirm, CONSENT_REQUIRED),
      registered: flowOutcome(confirm, REGISTERED),
      'account-blocked': flowOutcome(confirm, ACCOUNT_BLOCKED),
      'second-factor': flowOutcome(confirm, SECOND_FACTOR_NEEDED),
      'signed-in': flowOutcome(confirm, SIGNED_IN),
    })
  } finally {
    setHilosThemePick(previous)
  }
})
