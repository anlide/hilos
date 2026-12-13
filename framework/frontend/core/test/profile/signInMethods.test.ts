import { describe, expect, it, vi } from 'vitest'

import {
  ActionError,
  createHilosConnection,
  createHilosProfileSignInActions,
  PROFILE_ADD_PASSWORD_CONFIRM_ACTION,
  PROFILE_ADD_PASSWORD_REQUEST_ACTION,
  PROFILE_ADD_SMS_CONFIRM_ACTION,
  PROFILE_ADD_SMS_REQUEST_ACTION,
  PROFILE_PASSWORD_MODE_ADDED,
  PROFILE_PASSWORD_MODE_CHANGED,
  PROFILE_PASSWORD_SIGNAL_SCHEMAS,
  PROFILE_SET_PASSWORD_ACTION,
  PROFILE_UNLINK_IDENTITY_ACTION,
  profilePasswordUpdatedSchema,
  SIGNAL_PROFILE_PASSWORD_UPDATED,
  type ActionHandle,
  type ActionResult,
  type HilosProfileSignInActions,
} from '../../src/base/index.js'
import { Socket } from '../status/fixtures.js'
import {
  readWireContract,
  type WireContractProof,
} from '../wireContract/wireContract.js'

const PASSWORD = 'a-brand-new-secret'
const CODE = '424242'
const WRONG_CODE = '000000'
const MAIL_ADDRESS = 'PROFILE@EXAMPLE.TEST'
const PHONE = '+1 555 123 1137'
const IDENTITY_ID = 7
const CODE_SENT = {
  sent: true,
  resendAt: 1700000060000,
  expiresAt: 1700000600000,
}
const COOLDOWN = { ...CODE_SENT, sent: false }

type Submit<T> = (signIn: HilosProfileSignInActions) => ActionHandle<T>

/**
 * Exercise a fresh tracked action through the browser's real socket boundary.
 *
 * @param submit SDK call using values supplied by the test.
 * @param expectReply Expected result of consuming a server sample.
 */
function signInProof<T>(
  submit: Submit<T>,
  expectReply?: (result: Promise<ActionResult<T>>) => Promise<void>,
): WireContractProof {
  return async (sample) => {
    const socket = new Socket()
    const { connection, actions } = createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
    })
    const signIn = createHilosProfileSignInActions({ actions })
    connection.connect()
    socket.emit('open')
    try {
      const handle = submit(signIn)
      const settled = vi.fn()
      void handle.done.then(settled, settled)
      expect(handle.sent).toBe(true)
      expect(socket.send).toHaveBeenCalledOnce()
      if (expectReply === undefined) {
        sample.expectSent(String(socket.send.mock.lastCall?.[0]))
        return
      }

      await Promise.resolve()
      expect(settled).not.toHaveBeenCalled()
      socket.emit('message', { data: sample.text })
      await Promise.resolve()
      expect(settled).toHaveBeenCalledOnce()
      await expectReply(handle.done)
    } finally {
      connection.close()
    }
  }
}

function accepted<T>(submit: Submit<T>, reply?: T): WireContractProof {
  return signInProof(submit, async (result) => {
    await expect(result).resolves.toEqual({ message: undefined, reply })
  })
}

function refused<T>(
  submit: Submit<T>,
  action: string,
  message: string,
): WireContractProof {
  return signInProof(submit, async (result) => {
    await expect(result).rejects.toBeInstanceOf(ActionError)
    await expect(result).rejects.toMatchObject({
      action,
      outcome: 'fail',
      message,
    })
  })
}

describe('profile sign-in methods', () => {
  it('tracks setting a first password and reads whether a confirmed email is needed', async () => {
    const submit = (signIn: HilosProfileSignInActions) =>
      signIn.setPassword(PASSWORD)

    await readWireContract('action/profile_set_password.json').prove({
      request: signInProof(submit),
      added: accepted(submit),
      'confirm-email-first': refused(
        submit,
        PROFILE_SET_PASSWORD_ACTION,
        'Confirm an email address first',
      ),
    })
  })

  it('tracks unlinking an identity and reads the only-method refusal', async () => {
    const submit = (signIn: HilosProfileSignInActions) =>
      signIn.unlinkIdentity(IDENTITY_ID)

    await readWireContract('action/profile_unlink_identity.json').prove({
      request: signInProof(submit),
      removed: accepted(submit),
      'only-sign-in-method': refused(
        submit,
        PROFILE_UNLINK_IDENTITY_ACTION,
        'cannot remove your only sign-in method',
      ),
    })
  })

  it('orders a password code and reads its send, cooldown, or refusal', async () => {
    const submit = (signIn: HilosProfileSignInActions) =>
      signIn.requestPasswordAdd(MAIL_ADDRESS)

    await readWireContract('action/profile_add_password_request.json').prove({
      request: signInProof(submit),
      'code-sent': accepted(submit, CODE_SENT),
      cooldown: accepted(submit, COOLDOWN),
      'email-in-use': refused(
        (signIn) => signIn.requestPasswordAdd('someone-else@example.test'),
        PROFILE_ADD_PASSWORD_REQUEST_ACTION,
        'That email is already in use',
      ),
    })
  })

  it('confirms a password addition and reads an invalid-code refusal', async () => {
    const submit = (signIn: HilosProfileSignInActions) =>
      signIn.confirmPasswordAdd(CODE, PASSWORD)

    await readWireContract('action/profile_add_password_confirm.json').prove({
      request: signInProof(submit),
      added: accepted(submit),
      'invalid-code': refused(
        (signIn) => signIn.confirmPasswordAdd(WRONG_CODE, PASSWORD),
        PROFILE_ADD_PASSWORD_CONFIRM_ACTION,
        'Invalid or expired code',
      ),
    })
  })

  it('orders a phone code and reads its send, cooldown, or refusal', async () => {
    const submit = (signIn: HilosProfileSignInActions) =>
      signIn.requestSmsAdd(PHONE)

    await readWireContract('action/profile_add_sms_request.json').prove({
      request: signInProof(submit),
      'code-sent': accepted(submit, CODE_SENT),
      cooldown: accepted(submit, COOLDOWN),
      'invalid-phone': refused(
        (signIn) => signIn.requestSmsAdd('not a number'),
        PROFILE_ADD_SMS_REQUEST_ACTION,
        'Enter a valid phone number',
      ),
    })
  })

  it('confirms a phone addition and reads an invalid-code refusal', async () => {
    const submit = (signIn: HilosProfileSignInActions) =>
      signIn.confirmSmsAdd(CODE)

    await readWireContract('action/profile_add_sms_confirm.json').prove({
      request: signInProof(submit),
      added: accepted(submit),
      'invalid-code': refused(
        (signIn) => signIn.confirmSmsAdd(WRONG_CODE),
        PROFILE_ADD_SMS_CONFIRM_ACTION,
        'Invalid or expired code',
      ),
    })
  })

  it('dispatches both password-updated modes to the browser', async () => {
    const socket = new Socket()
    const { connection } = createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
    })
    const received = vi.fn()
    connection.on('projectSignal', (signal) =>
      received(signal.type, signal.data),
    )
    connection.connect()
    socket.emit('open')

    try {
      await readWireContract('frame/profile_password_updated.json').prove({
        added: (sample) => {
          socket.emit('message', { data: sample.text })
          expect(received).toHaveBeenCalledExactlyOnceWith(
            SIGNAL_PROFILE_PASSWORD_UPDATED,
            { mode: PROFILE_PASSWORD_MODE_ADDED },
          )
        },
        changed: (sample) => {
          received.mockClear()
          socket.emit('message', { data: sample.text })
          expect(received).toHaveBeenCalledExactlyOnceWith(
            SIGNAL_PROFILE_PASSWORD_UPDATED,
            { mode: PROFILE_PASSWORD_MODE_CHANGED },
          )
        },
      })
    } finally {
      connection.close()
    }
  })

  it('parses the password-updated mode and reads an unknown one as changed', () => {
    expect(
      PROFILE_PASSWORD_SIGNAL_SCHEMAS[SIGNAL_PROFILE_PASSWORD_UPDATED],
    ).toBe(profilePasswordUpdatedSchema)
    expect(profilePasswordUpdatedSchema.parse({ mode: 'added' }).mode).toBe(
      PROFILE_PASSWORD_MODE_ADDED,
    )
    expect(profilePasswordUpdatedSchema.parse({ mode: 'changed' }).mode).toBe(
      PROFILE_PASSWORD_MODE_CHANGED,
    )
    expect(profilePasswordUpdatedSchema.parse({ mode: 'renamed' }).mode).toBe(
      PROFILE_PASSWORD_MODE_CHANGED,
    )
  })
})
