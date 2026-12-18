import {
  sessionActionProof,
  type SessionActionSender,
} from '../wireContract/sessionActionProof.js'
import {
  readWireContract,
  type WireContractProof,
} from '../wireContract/wireContract.js'
import { SIGNAL_TYPE_ACTION_SUCCESS } from '../../src/protocol/constants.js'
import { hilosToasts } from '../../src/state/toasts.js'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  PROFILE_FLOW_STEP_CODE_SENT,
  bindProfileFlows,
  profileFlowsSchema,
  SIGNAL_PROFILE_FLOWS,
} from '../../src/profile/profileFlows.js'
import {
  CODE_SEND_STATE_SENT,
  CODE_SEND_STATE_QUEUED,
  bindCodeSendProgress,
  SIGNAL_CODE_SEND_PROGRESS,
} from '../../src/auth/authSendProgress.js'
import {
  PASSWORD_CHANGE_OPERATION,
  PROFILE_CHANGE_PASSWORD_ACTION,
  PROFILE_CHANGE_PASSWORD_CODE_CONFIRM_ACTION,
  PROFILE_CHANGE_PASSWORD_CODE_REQUEST_ACTION,
  PROFILE_CHANGE_PASSWORD_OPEN_ACTION,
  createHilosProfilePasswordChangeActions,
  createHilosProfilePasswordChangeFlow,
} from '../../src/profile/passwordChange.js'
import {
  ActionError,
  type ActionLifecycle,
} from '../../src/connection/actionLifecycle.js'
import { type HilosConnection } from '../../src/connection/HilosConnection.js'

const OPENING = { channel: 'email', destination: 'me@example.test' }
const SKIP = { required: false, purpose: 'change your password' }
const ASK = {
  required: true,
  purpose: 'change your password',
  method: 'password',
}
const SEND_REPLY = {
  sent: true,
  resendAt: 1_900_000_000_000,
  expiresAt: 1_900_000_600_000,
}
const HELD_REPLY = { sent: false, resendAt: 1_900_000_000_000, expiresAt: null }
/** The session's record of the password change at one step. */
function record(step: string) {
  return {
    operation: 'change_password',
    step,
    address: 'me@example.test',
    target: null,
  }
}

/** Bind the held list to a fake connection and return what tells it a frame. */
function bound(): (flows: unknown[]) => void {
  const listeners: ((signal: { type: string; data: unknown }) => void)[] = []
  bindProfileFlows({
    on: (_event: string, listener: (signal: never) => void) => {
      listeners.push(
        listener as (signal: { type: string; data: unknown }) => void,
      )

      return () => undefined
    },
  } as unknown as HilosConnection)

  return (flows) => {
    for (const listener of listeners) {
      listener({
        type: SIGNAL_PROFILE_FLOWS,
        data: profileFlowsSchema.parse({ flows }),
      })
    }
  }
}

const tell = bound()

/** Bind the session's send line to a fake connection and return what tells it a frame. */
function boundLine(): (line: Record<string, unknown>) => void {
  const listeners: ((signal: { type: string; data: unknown }) => void)[] = []
  bindCodeSendProgress({
    on: (_event: string, listener: (signal: never) => void) => {
      listeners.push(
        listener as (signal: { type: string; data: unknown }) => void,
      )

      return () => undefined
    },
  } as unknown as HilosConnection)

  return (line) => {
    for (const listener of listeners) {
      listener({ type: SIGNAL_CODE_SEND_PROGRESS, data: line })
    }
  }
}

const showLine = boundLine()

/** The password window's line of one send, as the session holder publishes it. */
function passwordLine(ticket: string, state: string) {
  return {
    state,
    channel: 'email',
    purpose: 'change_password',
    ticket,
    message: null,
  }
}

/** The list the server tells the session when a step lands, before it answers. */
const FRAME_AFTER: Record<string, unknown[]> = {
  profile_change_password_code_request: [record('code_sent')],
  profile_change_password_code_confirm: [record('code_proven')],
  profile_change_password: [],
  hilos_profile_flow_cancel: [],
}

function setup(extra: Record<string, unknown> = {}) {
  tell([])
  const answers: Record<string, unknown> = {
    hilos_step_up_start: SKIP,
    profile_change_password_open: OPENING,
    profile_change_password_code_request: SEND_REPLY,
    ...extra,
  }
  const dispatch = vi.fn(
    (
      name: string,
      payload: unknown,
      options: { replySchema?: { parse(value: unknown): unknown } } = {},
    ): { done: Promise<{ reply: unknown }> } => {
      void payload
      const answer = answers[name] ?? []
      if (answer instanceof Promise)
        return { done: answer as Promise<{ reply: unknown }> }
      if (typeof answer === 'string')
        return { done: Promise.reject(new ActionError(name, 'fail', answer)) }
      const frame =
        name === 'profile_change_password_code_request' &&
        (answer as { expiresAt?: number | null }).expiresAt === null
          ? undefined
          : FRAME_AFTER[name]
      if (frame !== undefined) tell(frame)
      return {
        done: Promise.resolve({
          reply: options.replySchema?.parse(answer) ?? answer,
        }),
      }
    },
  )
  const actions = { dispatch } as unknown as ActionLifecycle
  return {
    flow: createHilosProfilePasswordChangeFlow({ actions }),
    actions,
    dispatch,
    answers,
  }
}

/** Let every answer already on its way land. */
function settled(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, 0))
}

/** Complete or interrupt one action independently of the session frames. */
function pendingSend() {
  let answer!: (value: { reply: unknown }) => void
  let reject!: (error: ActionError) => void
  const done = new Promise<{ reply: unknown }>((resolve, fail) => {
    answer = resolve
    reject = fail
  })
  return { done, answer, reject }
}

describe('password change', () => {
  it('keeps a locally held code step and clears the field before requesting again', async () => {
    const { flow, dispatch } = setup({
      profile_change_password_code_request: HELD_REPLY,
    })
    await flow.open()
    await flow.sendCode()
    expect(flow.step.get()).toBe('code')
    tell([])
    expect(flow.step.get()).toBe('code')

    flow.code.set('123456')
    await flow.sendAgain()
    expect(flow.code.get()).toBe('')
    expect(
      dispatch.mock.calls.filter(
        ([name]) => name === 'profile_change_password_code_request',
      ),
    ).toHaveLength(2)
  })

  it('hides the line of an earlier window until its own send is told', async () => {
    showLine(passwordLine('earlier-send', 'sent'))
    const { flow } = setup()
    await flow.open()

    await flow.sendCode()

    // The answer can land before the line of the new send does; until it does,
    // the window must not draw the green line of the earlier window's code.
    expect(flow.step.get()).toBe('code')
    expect(flow.sendProgress.get()).toBeNull()
    showLine(passwordLine('this-send', 'queued'))
    expect(flow.sendProgress.get()?.ticket).toBe('this-send')
    showLine({ state: null, message: null })
  })

  it('lets a record that exists close the window even after a held repeat', async () => {
    const { flow } = setup({
      profile_change_password_code_request: HELD_REPLY,
    })
    await flow.open()
    await flow.sendCode()
    tell([record('code_sent')])

    await flow.sendAgain()
    expect(flow.step.get()).toBe('code')
    // Discarded in another tab: the record the window stood on is gone.
    tell([])

    expect(flow.step.get()).toBe('closed')
  })

  it('carries exactly the four action payloads', async () => {
    const world = setup()
    const actions = createHilosProfilePasswordChangeActions(world)
    await actions.open().done
    await actions.requestCode().done
    await actions.confirmCode('123456').done
    await actions.change(' secret ', false).done
    expect(
      world.dispatch.mock.calls.map(([name, payload]) => [name, payload]),
    ).toEqual([
      ['profile_change_password_open', {}],
      ['profile_change_password_code_request', {}],
      ['profile_change_password_code_confirm', { code: '123456' }],
      // The save carries no code: the session keeps the proof of it.
      [
        'profile_change_password',
        { newPassword: ' secret ', signOutOthers: false },
      ],
    ])
  })
  it('asks for operation proof before opening the code destination', async () => {
    const { flow, dispatch } = setup({ hilos_step_up_start: ASK })
    await flow.open()
    expect(flow.step.get()).toBe('step-up')
    expect(dispatch).toHaveBeenCalledTimes(1)
    flow.stepUp.password.set('current')
    await flow.confirmStepUp()
    expect(flow.step.get()).toBe('start')
    expect(dispatch).toHaveBeenCalledWith(
      'hilos_step_up_confirm',
      expect.objectContaining({
        operation: 'change_password',
        password: 'current',
      }),
    )
  })
  it('shows a refused opening and dispatches no operation action', async () => {
    const { flow, dispatch } = setup({
      hilos_step_up_start: 'Not available under impersonation',
    })
    await flow.open()
    expect(flow.step.get()).toBe('refused')
    expect(flow.refusal.get()).toBe('Not available under impersonation')
    expect(dispatch).toHaveBeenCalledTimes(1)
  })
  it('walks code and password, snapshots the choice and starts again without step-up', async () => {
    const { flow, dispatch } = setup()
    await flow.open()
    expect(flow.step.get()).toBe('start')
    expect(flow.signOutOthers.get()).toBe(true)
    expect(flow.asksBeforeClosing.get()).toBe(false)
    await flow.sendCode()
    expect(flow.asksBeforeClosing.get()).toBe(true)
    flow.code.set('123456')
    await flow.confirmCode()
    expect(flow.step.get()).toBe('password')
    flow.newPassword.set('new-secret')
    flow.signOutOthers.set(false)
    await flow.save()
    flow.signOutOthers.set(true)
    expect(flow.step.get()).toBe('done')
    expect(flow.signedOutOthers.get()).toBe(false)
    expect(flow.asksBeforeClosing.get()).toBe(false)
    await flow.again()
    expect(flow.step.get()).toBe('start')
    expect(flow.code.get()).toBe('')
    expect(
      dispatch.mock.calls.filter(([name]) => name === 'hilos_step_up_start'),
    ).toHaveLength(1)
  })
  it('goes straight to password without an address and sends no code', async () => {
    const { flow, dispatch } = setup({
      profile_change_password_open: { channel: null, destination: null },
    })
    await flow.open()
    expect(flow.step.get()).toBe('password')
    flow.code.set('not an address proof')
    flow.newPassword.set('new-secret')
    await flow.save()
    expect(dispatch).toHaveBeenLastCalledWith('profile_change_password', {
      newPassword: 'new-secret',
      signOutOthers: true,
    })
  })
  it('opens on the step the session already reached', async () => {
    const { flow } = setup()
    tell([record('code_proven')])
    await flow.open()
    expect(flow.step.get()).toBe('password')
    expect(flow.asksBeforeClosing.get()).toBe(true)
  })
  it('moves the open window when another tab moves the flow', async () => {
    const { flow } = setup()
    await flow.open()
    expect(flow.step.get()).toBe('start')
    tell([record('code_sent')])
    expect(flow.step.get()).toBe('code')
    flow.code.set('12')
    tell([record('code_proven')])
    expect(flow.step.get()).toBe('password')
    expect(flow.newPassword.get()).toBe('')
    tell([])
    // Saved or discarded in the other tab: nothing is left for this window.
    expect(flow.step.get()).toBe('closed')
  })
  it('follows no flow when a code has nowhere to go', async () => {
    const { flow } = setup({
      profile_change_password_open: { channel: null, destination: null },
    })
    await flow.open()
    tell([record('code_sent')])
    tell([])
    expect(flow.step.get()).toBe('password')
  })
  it('discards the flow for the whole session and leaves it alone on leaving', async () => {
    const { flow, dispatch } = setup()
    await flow.open()
    await flow.sendCode()
    flow.close()
    await settled()
    expect(dispatch).toHaveBeenLastCalledWith('hilos_profile_flow_cancel', {
      operation: 'change_password',
    })
    expect(flow.step.get()).toBe('closed')

    tell([record('code_sent')])
    await flow.open()
    expect(flow.step.get()).toBe('code')
    const sent = dispatch.mock.calls.length
    flow.dispose()
    expect(flow.step.get()).toBe('closed')
    expect(dispatch.mock.calls).toHaveLength(sent)
  })
  it('keeps every refused step and its fields for another submit', async () => {
    const { flow, answers } = setup({
      profile_change_password_code_request: 'Send cap reached',
    })
    await flow.open()
    await flow.sendCode()
    expect(flow.step.get()).toBe('start')
    expect(flow.refusal.get()).toBe('Send cap reached')
    answers.profile_change_password_code_request = []
    await flow.sendCode()
    flow.code.set('000000')
    answers.profile_change_password_code_confirm = 'Invalid or expired code'
    await flow.confirmCode()
    expect(flow.step.get()).toBe('code')
    expect(flow.code.get()).toBe('000000')
    answers.profile_change_password_code_confirm = []
    await flow.confirmCode()
    flow.newPassword.set('short')
    answers.profile_change_password = 'Password must be at least 8 characters'
    await flow.save()
    expect(flow.step.get()).toBe('password')
    expect(flow.newPassword.get()).toBe('short')
    expect(flow.code.get()).toBe('000000')
    expect(flow.refusal.get()).toBe('Password must be at least 8 characters')
  })
  it('does not dispatch empty fields and prevents a second save in flight', async () => {
    const { flow, dispatch } = setup({
      profile_change_password_open: { channel: null, destination: null },
    })
    await flow.open()
    await flow.save()
    expect(dispatch).toHaveBeenCalledTimes(2)
    let resolve!: (value: { reply: unknown }) => void
    dispatch.mockImplementationOnce(() => ({
      done: new Promise((done) => {
        resolve = done
      }),
    }))
    flow.newPassword.set('secret')
    const first = flow.save()
    await flow.save()
    expect(dispatch).toHaveBeenCalledTimes(3)
    resolve({ reply: [] })
    await first
    expect(flow.step.get()).toBe('done')
  })
  it.each(['open', 'send', 'confirm', 'save'] as const)(
    'ignores a late %s reply after the window is let go',
    async (at) => {
      const { flow, dispatch } = setup()
      if (at !== 'open') await flow.open()
      if (at === 'confirm' || at === 'save') await flow.sendCode()
      flow.code.set('123456')
      if (at === 'save') {
        await flow.confirmCode()
        flow.newPassword.set('secret')
      }
      let resolve!: (value: { reply: unknown }) => void
      dispatch.mockImplementationOnce(() => ({
        done: new Promise((done) => {
          resolve = done
        }),
      }))
      const pending =
        at === 'open'
          ? flow.open()
          : at === 'send'
            ? flow.sendCode()
            : at === 'confirm'
              ? flow.confirmCode()
              : flow.save()
      flow.dispose()
      resolve({ reply: at === 'open' ? SKIP : at === 'send' ? SEND_REPLY : [] })
      await pending
      expect(flow.step.get()).toBe('closed')
      expect(flow.opening.get()).toBeNull()
      expect(flow.newPassword.get()).toBe('')
      expect(flow.refusal.get()).toBeNull()
    },
  )
  it('toasts the late refusal of a save whose window closed (HIL-2657)', async () => {
    const { flow, dispatch } = setup()
    await flow.open()
    await flow.sendCode()
    flow.code.set('123456')
    await flow.confirmCode()
    flow.newPassword.set('secret')
    let refuse!: (error: ActionError) => void
    dispatch.mockImplementationOnce(() => ({
      done: new Promise((_done, fail) => {
        refuse = fail
      }),
    }))
    const pending = flow.save()
    flow.close()
    refuse(
      new ActionError('profile_change_password', 'fail', 'Password refused.'),
    )
    await pending
    expect(flow.step.get()).toBe('closed')
    expect(flow.refusal.get()).toBeNull()
    expect(
      hilosToasts.toasts
        .get()
        .map(({ message, severity }) => ({ message, severity })),
    ).toEqual([{ message: 'Password refused.', severity: 'error' }])
    hilosToasts.clear()
  })
})

afterEach(() => showLine({ state: null, message: null }))

describe.each(['password'])('send-progress visibility: %s', () => {
  function line(
    ticket: string,
    state = CODE_SEND_STATE_SENT,
    purpose = PASSWORD_CHANGE_OPERATION,
  ) {
    return { ticket, state, purpose, channel: 'email', message: null }
  }

  async function openWindow() {
    const world = setup()
    await world.flow.open()
    const action = 'profile_change_password_code_request'
    const send = () => world.flow.sendCode()
    const tellStep = () => tell([record(PROFILE_FLOW_STEP_CODE_SENT)])
    const repeat = () => world.flow.sendAgain()
    const queue = (request: ReturnType<typeof pendingSend>) => {
      world.answers[action] = request.done
    }
    const dispose = () => world.flow.dispose()
    const rejectOther = () => {
      world.dispatch.mockImplementationOnce(() => ({
        done: Promise.reject(
          new ActionError('confirmation', 'fail', 'Wrong code'),
        ),
      }))
      world.flow.code.set('123456')
      return world.flow.confirmCode()
    }
    const reopen = async () => {
      world.flow.dispose()
      await world.flow.open()
    }
    return {
      flow: world.flow,
      action,
      send,
      tellStep,
      repeat,
      queue,
      dispose,
      rejectOther,
      reopen,
    }
  }

  it.each([true, false])(
    'shows each new ticket before the step frame and successful reply with sent=%s',
    async (sent) => {
      const { flow, send, tellStep, repeat, queue, dispose } =
        await openWindow()
      showLine(line('old'))
      for (const [ticket, submit] of [
        ['first', send],
        ['second', repeat],
      ] as const) {
        const request = pendingSend()
        queue(request)
        const sending = submit()
        expect(flow.sendProgress.get()).toBeNull()
        showLine(line(ticket, CODE_SEND_STATE_QUEUED))
        expect(flow.sendProgress.get()).toMatchObject(
          line(ticket, CODE_SEND_STATE_QUEUED),
        )
        tellStep()
        expect(flow.sendProgress.get()).toMatchObject(
          line(ticket, CODE_SEND_STATE_QUEUED),
        )
        request.answer({ reply: { ...SEND_REPLY, sent } })
        await sending
        expect(flow.sendProgress.get()).toMatchObject(
          line(ticket, CODE_SEND_STATE_QUEUED),
        )
      }
      dispose()
    },
  )

  it.each([true, false])(
    'waits for a new ticket across lines, steps and a successful reply with sent=%s',
    async (sent) => {
      const { flow, send, tellStep, repeat, queue, dispose } =
        await openWindow()
      showLine(line('old'))
      const first = pendingSend()
      queue(first)
      const sending = send()
      expect(flow.sendProgress.get()).toBeNull()
      showLine(line('old'))
      tellStep()
      expect(flow.sendProgress.get()).toBeNull()
      showLine(line('first', CODE_SEND_STATE_QUEUED))
      expect(flow.sendProgress.get()).toMatchObject(
        line('first', CODE_SEND_STATE_QUEUED),
      )
      tellStep()
      first.answer({ reply: { ...SEND_REPLY, sent } })
      await sending
      expect(flow.sendProgress.get()?.ticket).toBe('first')

      const second = pendingSend()
      queue(second)
      const repeating = repeat()
      second.answer({ reply: { ...SEND_REPLY, sent } })
      await repeating
      showLine(line('first'))
      tellStep()
      expect(flow.sendProgress.get()).toBeNull()
      showLine(line('second', CODE_SEND_STATE_QUEUED))
      expect(flow.sendProgress.get()).toMatchObject(
        line('second', CODE_SEND_STATE_QUEUED),
      )
      dispose()
    },
  )

  it.each(['fail', 'disconnected'] as const)(
    'restores the current session line after %s on first send and repeat',
    async (outcome) => {
      for (const attempt of ['first', 'repeat']) {
        for (const current of ['old', 'new', 'removed', 'other']) {
          const { flow, action, send, tellStep, repeat, queue, dispose } =
            await openWindow()
          if (attempt === 'repeat') {
            const initial = pendingSend()
            queue(initial)
            const sending = send()
            showLine(line('initial', CODE_SEND_STATE_QUEUED))
            tellStep()
            initial.answer({ reply: SEND_REPLY })
            await sending
          }
          showLine(line('old'))
          const request = pendingSend()
          queue(request)
          const sending = attempt === 'first' ? send() : repeat()
          expect(flow.sendProgress.get()).toBeNull()
          showLine(line('old'))
          expect(flow.sendProgress.get()).toBeNull()
          if (current === 'new') showLine(line('new', CODE_SEND_STATE_QUEUED))
          if (current === 'removed') showLine({ state: null, message: null })
          if (current === 'other')
            showLine(line('foreign', CODE_SEND_STATE_SENT, 'another_operation'))
          request.reject(new ActionError(action, outcome, 'Send refused'))
          await sending
          expect(flow.busy.get()).toBe(false)
          expect(flow.refusal.get()).not.toBeNull()
          if (current === 'old')
            expect(flow.sendProgress.get()).toMatchObject(line('old'))
          else if (current === 'new')
            expect(flow.sendProgress.get()).toMatchObject(
              line('new', CODE_SEND_STATE_QUEUED),
            )
          else expect(flow.sendProgress.get()).toBeNull()
          if (outcome === 'disconnected') {
            showLine(line('old'))
            expect(flow.sendProgress.get()).toMatchObject(line('old'))
            showLine(line('reconnected', CODE_SEND_STATE_QUEUED))
            expect(flow.sendProgress.get()).toMatchObject(
              line('reconnected', CODE_SEND_STATE_QUEUED),
            )
          }
          dispose()
          showLine({ state: null, message: null })
          tell([])
        }
      }
    },
  )
  it('keeps the old ticket hidden when confirmation fails after a successful send', async () => {
    const { flow, send, tellStep, queue, dispose, rejectOther } =
      await openWindow()
    showLine(line('old'))
    const request = pendingSend()
    queue(request)
    const sending = send()
    tellStep()
    request.answer({ reply: SEND_REPLY })
    await sending
    expect(flow.sendProgress.get()).toBeNull()
    await rejectOther()
    expect(flow.refusal.get()).not.toBeNull()
    expect(flow.sendProgress.get()).toBeNull()
    dispose()
  })

  it('ignores an interrupted send from an earlier opening', async () => {
    const { flow, action, send, queue, dispose, reopen } = await openWindow()
    showLine(line('old'))
    const earlier = pendingSend()
    queue(earlier)
    const sending = send()
    await reopen()
    const current = pendingSend()
    queue(current)
    const sendingNow = send()
    earlier.reject(new ActionError(action, 'disconnected', 'Disconnected'))
    await sending
    expect(flow.busy.get()).toBe(true)
    expect(flow.refusal.get()).toBeNull()
    expect(flow.sendProgress.get()).toBeNull()
    current.reject(new ActionError(action, 'fail', 'Send refused'))
    await sendingNow
    expect(flow.sendProgress.get()).toMatchObject(line('old'))
    dispose()
  })
})

it('proves the profile-flow discard wire contract', async () => {
  const noSession =
    'The session behind this tab could not be found; reload the page and try again'
  const discardProof =
    (reply?: 'accepted' | 'no-session'): WireContractProof =>
    async (wireCase) => {
      let flow:
        ReturnType<typeof createHilosProfilePasswordChangeFlow> | undefined
      vi.useFakeTimers()
      try {
        await sessionActionProof(
          async ({ actions, socket }) => {
            tell([record('code_sent')])
            const dispatch = vi.spyOn(actions, 'dispatch')
            flow = createHilosProfilePasswordChangeFlow({ actions })
            const opened = flow.open()
            function answerOpening(reply: unknown) {
              const action = dispatch.mock.lastCall?.[0]
              const requestId = dispatch.mock.results.at(-1)?.value.requestId
              expect(requestId).toBeDefined()
              socket.emit('message', {
                data: JSON.stringify({
                  type: SIGNAL_TYPE_ACTION_SUCCESS,
                  data: { action, requestId, reply },
                  outcome: 'success',
                  requestId,
                }),
              })
            }
            answerOpening(SKIP)
            await vi.advanceTimersByTimeAsync(0)
            answerOpening(OPENING)
            await opened

            expect(flow.step.get()).toBe('code')
            socket.send.mockClear()
            flow.close()
            expect(flow.step.get()).toBe('code')
            return dispatch.mock.results.at(-1)?.value
          },
          reply === 'no-session'
            ? {
                action: 'hilos_profile_flow_cancel',
                reason: noSession,
                errorCode: undefined,
              }
            : reply,
        )(wireCase)
        await vi.advanceTimersByTimeAsync(0)
        if (reply === 'accepted') expect(flow?.step.get()).toBe('closed')
        if (reply === 'no-session') {
          expect(flow?.step.get()).toBe('code')
          expect(flow?.refusal.get()).toBe(noSession)
        }
      } finally {
        flow?.dispose()
        vi.useRealTimers()
      }
    }

  await readWireContract('action/hilos_profile_flow_cancel.json').prove({
    request: discardProof(),
    discarded: discardProof('accepted'),
    'no-session': discardProof('no-session'),
  })
})

describe('password change wire contracts', () => {
  const EXPIRED_CONFIRMATION =
    'Your confirmation has expired. Close this window and start again.'

  it('opens password change with the available code destination', async () => {
    const send: SessionActionSender = ({ actions }) =>
      createHilosProfilePasswordChangeActions({ actions }).open()

    await readWireContract('action/profile_change_password_open.json').prove({
      request: sessionActionProof(send),
      'confirmed-email': sessionActionProof(send, {
        message: undefined,
        reply: {
          channel: 'email',
          destination: 'password-change@example.test',
        },
      }),
      'confirmed-phone': sessionActionProof(send, {
        message: undefined,
        reply: { channel: 'phone', destination: '+15551234300' },
      }),
      'no-reachable-address': sessionActionProof(send, {
        message: undefined,
        reply: { channel: null, destination: null },
      }),
      'expired-confirmation': sessionActionProof(send, {
        action: PROFILE_CHANGE_PASSWORD_OPEN_ACTION,
        reason: EXPIRED_CONFIRMATION,
        errorCode: undefined,
      }),
    })
  })

  it('requests a password change code and reads its cooldown', async () => {
    const send: SessionActionSender = ({ actions }) =>
      createHilosProfilePasswordChangeActions({ actions }).requestCode()

    await readWireContract(
      'action/profile_change_password_code_request.json',
    ).prove({
      request: sessionActionProof(send),
      'code-sent': sessionActionProof(send, {
        message: undefined,
        reply: SEND_REPLY,
      }),
      cooldown: sessionActionProof(send, {
        message: undefined,
        reply: { ...SEND_REPLY, sent: false },
      }),
      'expired-confirmation': sessionActionProof(send, {
        action: PROFILE_CHANGE_PASSWORD_CODE_REQUEST_ACTION,
        reason: EXPIRED_CONFIRMATION,
        errorCode: undefined,
      }),
    })
  })

  it('confirms the password change code', async () => {
    const send: SessionActionSender = ({ actions }) =>
      createHilosProfilePasswordChangeActions({ actions }).confirmCode('300300')

    await readWireContract(
      'action/profile_change_password_code_confirm.json',
    ).prove({
      request: sessionActionProof(send),
      confirmed: sessionActionProof(send, 'accepted'),
      'invalid-code': sessionActionProof(send, {
        action: PROFILE_CHANGE_PASSWORD_CODE_CONFIRM_ACTION,
        reason: 'Invalid or expired code',
        errorCode: undefined,
      }),
    })
  })

  it('saves the new password with the session choice', async () => {
    const send: SessionActionSender = ({ actions }) =>
      createHilosProfilePasswordChangeActions({ actions }).change(
        'a-brand-new-secret',
        true,
      )

    await readWireContract('action/profile_change_password.json').prove({
      request: sessionActionProof(send),
      changed: sessionActionProof(send, 'accepted'),
      'expired-confirmation': sessionActionProof(send, {
        action: PROFILE_CHANGE_PASSWORD_ACTION,
        reason: EXPIRED_CONFIRMATION,
        errorCode: undefined,
      }),
    })
  })
})
