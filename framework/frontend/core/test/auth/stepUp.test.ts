import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  CODE_SEND_PURPOSE_STEP_UP,
  CODE_SEND_STATE_SENT,
  CODE_SEND_STATE_QUEUED,
  bindCodeSendProgress,
  SIGNAL_CODE_SEND_PROGRESS,
} from '../../src/auth/authSendProgress.js'
import {
  createHilosStepUpStep,
  createHilosStepUpActions,
  type HilosStepUpAnswer,
  type HilosStepUpActions,
} from '../../src/auth/stepUp.js'
import {
  bindStepUpConfirmed,
  SIGNAL_STEP_UP_CONFIRMED,
  stepUpConfirmedSchema,
} from '../../src/auth/stepUpConfirmed.js'
import { ActionError } from '../../src/connection/actionLifecycle.js'
import { type HilosConnection } from '../../src/connection/HilosConnection.js'
import { hilosToasts } from '../../src/state/toasts.js'
import { turnThePage } from '../routing/turnThePage.js'
import {
  sessionActionProof,
  type SessionActionSender,
} from '../wireContract/sessionActionProof.js'
import { readWireContract } from '../wireContract/wireContract.js'

function handle(reply: unknown = {}): ReturnType<HilosStepUpActions['start']> {
  return { done: Promise.resolve({ reply }) } as ReturnType<
    HilosStepUpActions['start']
  >
}

/** A request whose answer the case gives when it chooses to. */
function pending(): {
  handle: ReturnType<HilosStepUpActions['start']>
  answer: (reply: unknown) => void
} {
  let answer: (reply: unknown) => void = () => undefined
  const done = new Promise<{ reply: unknown }>((resolve) => {
    answer = (reply) => resolve({ reply })
  })

  return {
    handle: { done } as ReturnType<HilosStepUpActions['start']>,
    answer: (reply) => answer(reply),
  }
}

/** Bind the session's confirmation frame to a fake connection and return what tells one. */
function confirmedElsewhere(): (operations: string[]) => void {
  const listeners: ((signal: { type: string; data: unknown }) => void)[] = []
  const connection = {
    on: (_event: string, listener: (signal: never) => void) => {
      listeners.push(
        listener as (signal: { type: string; data: unknown }) => void,
      )

      return () => undefined
    },
  } as unknown as HilosConnection
  bindStepUpConfirmed(connection)

  return (operations) => {
    for (const listener of listeners) {
      listener({
        type: SIGNAL_STEP_UP_CONFIRMED,
        data: stepUpConfirmedSchema.parse({ operations }),
      })
    }
  }
}

const ASK_PASSWORD = {
  required: true,
  purpose: 'change your email',
  method: 'password',
} as const

const ASK_CODE = {
  required: true,
  purpose: 'change your email',
  method: 'email_code',
  destination: 'person@example.test',
} as const

/** Feed the session's send line through its normal signal binding. */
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
  return (data) => {
    for (const listener of listeners)
      listener({ type: SIGNAL_CODE_SEND_PROGRESS, data })
  }
}

const showLine = boundLine()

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

describe('createHilosStepUpStep', () => {
  it.each([true, false])(
    'disposes an unresolved opening without late mutation (required: %s)',
    async (required) => {
      const request = pending()
      const passed = vi.fn()
      const step = createHilosStepUpStep(
        { start: () => request.handle, confirm: () => handle() },
        passed,
      )
      const opening = step.open('change_name')
      step.dispose()
      request.answer({ ...ASK_PASSWORD, required })
      expect(await opening).toBe('refused')
      expect(step.opening.get()).toBeNull()
      expect(step.busy.get()).toBe(false)
      expect(passed).not.toHaveBeenCalled()
    },
  )

  it('releases its live confirmation listener and forgets secrets on disposal', async () => {
    const tell = confirmedElsewhere()
    const passed = vi.fn()
    const step = createHilosStepUpStep(
      { start: () => handle(ASK_PASSWORD), confirm: () => handle() },
      passed,
    )
    await step.open('change_name')
    step.password.set('secret')
    step.code.set('123456')
    step.dispose()
    tell(['change_name'])
    expect(passed).not.toHaveBeenCalled()
    expect(step.password.get()).toBe('')
    expect(step.code.get()).toBe('')
    await step.open('change_name')
    tell(['change_name'])
    expect(passed).toHaveBeenCalledTimes(1)
  })

  it('ignores confirmation completion after disposal', async () => {
    const request = pending()
    const step = createHilosStepUpStep(
      { start: () => handle(ASK_PASSWORD), confirm: () => request.handle },
      vi.fn(),
    )
    await step.open('change_name')
    step.password.set('secret')
    const confirmation = step.confirm()
    step.dispose()
    request.answer({})
    expect(await confirmation).toBe(false)
    expect(step.opening.get()).toBeNull()
    expect(step.refusal.get()).toBeNull()
    expect(step.busy.get()).toBe(false)
  })

  it('restarts a code send without leaving the step and passes an already confirmed operation', async () => {
    const passed = vi.fn()
    const start = vi
      .fn()
      .mockReturnValueOnce(
        handle({
          required: true,
          purpose: 'change your email',
          method: 'email_code',
          destination: 'person@example.test',
          send: {
            sent: true,
            resendAt: 1_900_000_000_000,
            expiresAt: 1_900_000_600_000,
          },
        }),
      )
      .mockReturnValueOnce(
        handle({ required: false, purpose: 'change your email' }),
      )
    const step = createHilosStepUpStep(
      { start, confirm: () => handle() },
      passed,
    )

    expect(await step.open('change_email')).toBe('ask')
    step.code.set('123456')
    await step.sendAgain()

    expect(step.code.get()).toBe('')
    expect(start).toHaveBeenCalledTimes(2)
    expect(start).toHaveBeenLastCalledWith('change_email')
    expect(passed).toHaveBeenCalledOnce()
    expect(step.opening.get()?.required).toBe(false)
  })

  it('lets a repeated send answered after the step reopened write nothing over it', async () => {
    const passed = vi.fn()
    let answerRepeat: (value: { reply: unknown }) => void = () => undefined
    const start = vi
      .fn()
      .mockReturnValueOnce(
        handle({
          required: true,
          purpose: 'block this account',
          method: 'email_code',
          destination: 'first@example.test',
        }),
      )
      .mockReturnValueOnce({
        done: new Promise((resolve) => {
          answerRepeat = resolve
        }),
      })
      .mockReturnValueOnce(
        handle({
          required: true,
          purpose: 'merge these accounts',
          method: 'email_code',
          destination: 'second@example.test',
        }),
      )
    const step = createHilosStepUpStep(
      { start, confirm: () => handle() },
      passed,
    )

    await step.open('block_account')
    const repeat = step.sendAgain()
    expect(await step.open('merge_accounts')).toBe('ask')
    // The first window's repeat comes back after the step was opened again for
    // another operation, saying that operation needs no confirmation any more.
    answerRepeat({ reply: { required: false, purpose: 'block this account' } })
    await repeat

    expect(step.opening.get()?.destination).toBe('second@example.test')
    expect(step.busy.get()).toBe(false)
    expect(passed).not.toHaveBeenCalled()
  })

  it('opens on skip or ask from the server reply', async () => {
    const skip = createHilosStepUpStep({
      start: () => handle({ required: false, purpose: 'change your email' }),
      confirm: () => handle(),
    })
    expect(await skip.open('change_email')).toBe('skip')

    const ask = createHilosStepUpStep({
      start: () =>
        handle({
          required: true,
          purpose: 'change your name',
          method: 'password',
        }),
      confirm: () => handle(),
    })
    expect(await ask.open('change_name')).toBe('ask')
    expect(ask.opening.get()?.method).toBe('password')
  })

  it('keeps an opening refusal for the modal', async () => {
    const step = createHilosStepUpStep({
      start: () =>
        ({
          done: Promise.reject(
            new ActionError('hilos_step_up_start', 'fail', 'No proof'),
          ),
        }) as ReturnType<HilosStepUpActions['start']>,
      confirm: () => handle(),
    })

    expect(await step.open('change_name')).toBe('refused')
    expect(step.refusal.get()).toBe('No proof')
  })

  it('sends every proof field and leaves typed input in place on refusal', async () => {
    const confirm = vi.fn(() => handle())
    const step = createHilosStepUpStep({
      start: () =>
        handle({
          required: true,
          purpose: 'change your name',
          method: 'password',
        }),
      confirm,
    })
    await step.open('change_name')
    step.password.set('secret')

    expect(await step.confirm()).toBe(true)
    expect(confirm).toHaveBeenCalledWith('change_name', {
      method: 'password',
      code: '',
      backupCode: false,
      password: 'secret',
      passkey: null,
    })
  })

  it('does not submit when the required credential is empty and preserves refusal', async () => {
    const confirm = vi
      .fn()
      .mockImplementationOnce(() => ({
        done: Promise.reject(
          new ActionError(
            'hilos_step_up_confirm',
            'fail',
            'Incorrect password',
          ),
        ),
      }))
      .mockImplementation(() => handle())

    const step = createHilosStepUpStep({
      start: (operation) =>
        handle({
          required: true,
          purpose: 'confirm identity',
          method:
            operation === 'op_password'
              ? 'password'
              : operation === 'op_email'
                ? 'email_code'
                : 'second_factor',
        }),
      confirm: confirm as unknown as HilosStepUpActions['confirm'],
    })

    await step.open('op_password')
    step.password.set('wrong')
    expect(await step.confirm()).toBe(false)
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(step.refusal.get()).toBe('Incorrect password')

    step.password.set('')
    expect(await step.confirm()).toBe(false)
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(step.refusal.get()).toBe('Incorrect password')

    await step.open('op_email')
    expect(step.refusal.get()).toBeNull()
    step.code.set('   ')
    expect(await step.confirm()).toBe(false)
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(step.refusal.get()).toBeNull()

    await step.open('op_2fa')
    step.code.set('')
    expect(await step.confirm()).toBe(false)
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(step.refusal.get()).toBeNull()

    step.code.set('123456')
    expect(await step.confirm()).toBe(true)
    expect(confirm).toHaveBeenCalledTimes(2)
  })

  it('does not submit when the browser passkey request is refused', async () => {
    const confirm = vi.fn(() => handle())
    const step = createHilosStepUpStep({
      start: () =>
        handle({
          required: true,
          purpose: 'change your name',
          method: 'passkey',
          signedChallenge: 'signed',
          publicKeyOptions: { challenge: 'AA' },
        }),
      confirm,
    })
    await step.open('change_name')

    expect(await step.confirm()).toBe(false)
    expect(confirm).not.toHaveBeenCalled()
    expect(step.refusal.get()).toBe('The device key was not confirmed')
  })
})

describe('a confirmation step passed in another tab of the session', () => {
  it('passes the step asking for that operation, once', async () => {
    const tell = confirmedElsewhere()
    const passed = vi.fn()
    const step = createHilosStepUpStep(
      { start: () => handle(ASK_PASSWORD), confirm: () => handle() },
      passed,
    )
    expect(await step.open('change_email')).toBe('ask')
    step.password.set('typed')

    tell(['change_email', 'export_data'])
    tell(['change_email'])

    expect(passed).toHaveBeenCalledOnce()
    // Silently: what the person typed is left alone.
    expect(step.password.get()).toBe('typed')
  })

  it('leaves a step asking for another operation alone', async () => {
    const tell = confirmedElsewhere()
    const passed = vi.fn()
    const step = createHilosStepUpStep(
      { start: () => handle(ASK_PASSWORD), confirm: () => handle() },
      passed,
    )
    await step.open('delete_account')

    tell(['change_email'])

    expect(passed).not.toHaveBeenCalled()
  })

  it('does not pass on what was told before the step asked', async () => {
    const tell = confirmedElsewhere()
    const passed = vi.fn()
    const opening = pending()
    const step = createHilosStepUpStep(
      { start: () => opening.handle, confirm: () => handle() },
      passed,
    )

    tell(['change_email'])
    const outcome = step.open('change_email')
    // The opening is in flight: its answer decides, and a frame held from
    // before is no word on now.
    tell(['change_email'])
    opening.answer(ASK_PASSWORD)

    expect(await outcome).toBe('ask')
    expect(passed).not.toHaveBeenCalled()
  })

  it('lets the answer of its own Send again decide while it is in flight', async () => {
    const tell = confirmedElsewhere()
    const passed = vi.fn()
    const repeat = pending()
    const start = vi
      .fn()
      .mockReturnValueOnce(handle(ASK_CODE))
      .mockReturnValueOnce(repeat.handle)
    const step = createHilosStepUpStep(
      { start, confirm: () => handle() },
      passed,
    )
    await step.open('change_email')

    const again = step.sendAgain()
    tell(['change_email'])
    repeat.answer({ required: false, purpose: 'change your email' })
    await again

    // Passed once, by the answer, and not a second time by the frame.
    expect(passed).toHaveBeenCalledOnce()
    tell(['change_email'])
    expect(passed).toHaveBeenCalledOnce()
  })

  it('lets the answer of its own Confirm decide, and stops listening once it passed', async () => {
    const tell = confirmedElsewhere()
    const passed = vi.fn()
    const confirming = pending()
    const step = createHilosStepUpStep(
      {
        start: () => handle(ASK_PASSWORD),
        confirm: () =>
          confirming.handle as unknown as ReturnType<
            HilosStepUpActions['confirm']
          >,
      },
      passed,
    )
    await step.open('change_email')
    step.password.set('secret')

    const confirmed = step.confirm()
    tell(['change_email'])
    confirming.answer({})

    expect(await confirmed).toBe(true)
    tell(['change_email'])
    expect(passed).not.toHaveBeenCalled()
  })

  it('stops listening for the earlier operation once opened again', async () => {
    const tell = confirmedElsewhere()
    const passed = vi.fn()
    const step = createHilosStepUpStep(
      { start: () => handle(ASK_PASSWORD), confirm: () => handle() },
      passed,
    )
    await step.open('change_email')
    await step.open('delete_account')

    tell(['change_email'])
    expect(passed).not.toHaveBeenCalled()

    tell(['delete_account'])
    expect(passed).toHaveBeenCalledOnce()
  })

  it('passes again on the same list once the step asks again', async () => {
    const tell = confirmedElsewhere()
    const passed = vi.fn()
    const step = createHilosStepUpStep(
      { start: () => handle(ASK_PASSWORD), confirm: () => handle() },
      passed,
    )
    await step.open('change_email')
    tell(['change_email'])
    await step.open('change_email')
    tell(['change_email'])

    expect(passed).toHaveBeenCalledTimes(2)
  })
})

describe('a step whose page turned (HIL-2657)', () => {
  afterEach(() => hilosToasts.clear())

  /** The toasts shown so far, by their words, severity and repeats. */
  function toasts(): { message: string; severity: string; repeats: number }[] {
    return hilosToasts.toasts
      .get()
      .map(({ message, severity, repeats }) => ({ message, severity, repeats }))
  }

  /**
   * A step with one request of `at` in flight and the means to refuse it.
   *
   * @param at The request left in flight: the opening, Send again or Confirm.
   */
  async function inFlight(at: 'open' | 'sendAgain' | 'confirm'): Promise<{
    step: ReturnType<typeof createHilosStepUpStep>
    asked: Promise<unknown>
    refuse: (reason: string) => void
  }> {
    const request = pendingSend()
    const waiting = { done: request.done } as ReturnType<
      HilosStepUpActions['start']
    >
    const start = vi.fn<HilosStepUpActions['start']>(() => handle(ASK_CODE))
    const step = createHilosStepUpStep({
      start,
      confirm: () =>
        waiting as unknown as ReturnType<HilosStepUpActions['confirm']>,
    })
    if (at !== 'open') await step.open('change_email')
    if (at !== 'confirm') start.mockReturnValueOnce(waiting)
    step.code.set('123456')
    const asked =
      at === 'open'
        ? step.open('change_email')
        : at === 'sendAgain'
          ? step.sendAgain()
          : step.confirm()

    return {
      step,
      asked,
      refuse: (reason) =>
        request.reject(
          new ActionError(
            at === 'confirm' ? 'hilos_step_up_confirm' : 'hilos_step_up_start',
            'fail',
            reason,
          ),
        ),
    }
  }

  it.each(['open', 'sendAgain', 'confirm'] as const)(
    'toasts the refusal of %s answered after the turn, and the next opening starts clean',
    async (at) => {
      const { step, asked, refuse } = await inFlight(at)
      expect(step.busy.get()).toBe(true)

      turnThePage()
      expect(step.busy.get()).toBe(false)
      refuse('Too many attempts')
      await asked

      expect(step.refusal.get()).toBeNull()
      expect(toasts()).toEqual([
        { message: 'Too many attempts', severity: 'error', repeats: 1 },
      ])
      expect(await step.open('change_email')).toBe('ask')
      expect(step.refusal.get()).toBeNull()
      expect(toasts()).toHaveLength(1)
    },
  )

  it.each(['open', 'sendAgain', 'confirm'] as const)(
    'keeps the refusal of %s of the opening still current in the step, with no toast',
    async (at) => {
      const { step, asked, refuse } = await inFlight(at)

      refuse('Too many attempts')
      await asked

      expect(step.refusal.get()).toBe('Too many attempts')
      expect(toasts()).toEqual([])
    },
  )

  it('toasts the refusal of an opening answered after the step was opened again', async () => {
    const first = pendingSend()
    const start = vi
      .fn<HilosStepUpActions['start']>()
      .mockReturnValueOnce({ done: first.done } as ReturnType<
        HilosStepUpActions['start']
      >)
      .mockReturnValueOnce(handle(ASK_PASSWORD))
    const step = createHilosStepUpStep({ start, confirm: () => handle() })
    const earlier = step.open('change_email')
    expect(await step.open('delete_account')).toBe('ask')

    first.reject(new ActionError('hilos_step_up_start', 'fail', 'No proof'))

    expect(await earlier).toBe('refused')
    expect(step.refusal.get()).toBeNull()
    expect(step.opening.get()?.method).toBe('password')
    expect(toasts()).toEqual([
      { message: 'No proof', severity: 'error', repeats: 1 },
    ])
  })

  it('toasts a device key not confirmed after the turn', async () => {
    const confirm = vi.fn(() => handle())
    const step = createHilosStepUpStep({
      start: () =>
        handle({
          required: true,
          purpose: 'change your name',
          method: 'passkey',
          signedChallenge: 'signed',
          publicKeyOptions: { challenge: 'AA' },
        }),
      confirm,
    })
    await step.open('change_name')
    const confirmation = step.confirm()

    turnThePage()

    expect(await confirmation).toBe(false)
    expect(confirm).not.toHaveBeenCalled()
    expect(step.refusal.get()).toBeNull()
    expect(toasts()).toEqual([
      {
        message: 'The device key was not confirmed',
        severity: 'error',
        repeats: 1,
      },
    ])
  })

  it('stops a step asking with nothing in flight from passing, and asks again once opened again', async () => {
    const tell = confirmedElsewhere()
    const passed = vi.fn()
    const confirm = vi.fn(() => handle())
    const step = createHilosStepUpStep(
      { start: () => handle(ASK_PASSWORD), confirm },
      passed,
    )
    await step.open('change_email')

    turnThePage()
    tell(['change_email'])
    expect(passed).not.toHaveBeenCalled()

    expect(await step.open('change_email')).toBe('ask')
    step.password.set('secret')
    expect(await step.confirm()).toBe(true)
    expect(confirm).toHaveBeenCalledOnce()
    expect(toasts()).toEqual([])
  })

  it('leaves a disposed step to the next opening it is given', async () => {
    const step = createHilosStepUpStep({
      start: () => handle(ASK_PASSWORD),
      confirm: () => handle(),
    })
    await step.open('change_email')
    step.dispose()
    turnThePage()

    expect(await step.open('change_email')).toBe('ask')
    step.password.set('secret')
    expect(await step.confirm()).toBe(true)
  })
})

afterEach(() => showLine({ state: null, message: null }))

describe('step-up send-progress visibility', () => {
  function line(
    ticket: string,
    state = CODE_SEND_STATE_SENT,
    purpose = CODE_SEND_PURPOSE_STEP_UP,
  ) {
    return { ticket, state, purpose, channel: 'email', message: null }
  }

  it('waits for a new ticket when the opening or repeat answer arrives first', async () => {
    const first = pendingSend()
    const second = pendingSend()
    const start = vi.fn().mockReturnValueOnce(first).mockReturnValueOnce(second)
    const step = createHilosStepUpStep({ start, confirm: () => handle() })
    showLine(line('old'))
    const opening = step.open('change_email')
    expect(step.sendProgress.get()).toBeNull()
    showLine(line('old'))
    first.answer({ reply: ASK_CODE })
    expect(await opening).toBe('ask')
    expect(step.sendProgress.get()).toBeNull()
    showLine(line('first', CODE_SEND_STATE_QUEUED))
    expect(step.sendProgress.get()).toMatchObject(
      line('first', CODE_SEND_STATE_QUEUED),
    )

    const repeating = step.sendAgain()
    expect(step.sendProgress.get()).toBeNull()
    showLine(line('first'))
    expect(step.sendProgress.get()).toBeNull()
    showLine(line('second', CODE_SEND_STATE_QUEUED))
    expect(step.sendProgress.get()).toMatchObject(
      line('second', CODE_SEND_STATE_QUEUED),
    )
    second.answer({ reply: ASK_CODE })
    await repeating
    expect(step.sendProgress.get()?.ticket).toBe('second')
    step.dispose()
  })

  it.each(['fail', 'disconnected'] as const)(
    'restores the session line after %s on opening and repeat',
    async (outcome) => {
      for (const attempt of ['opening', 'repeat']) {
        for (const current of ['old', 'new', 'removed', 'other']) {
          const request = pendingSend()
          const start = vi.fn()
          if (attempt === 'repeat') start.mockReturnValueOnce(handle(ASK_CODE))
          start.mockReturnValueOnce(request)
          const step = createHilosStepUpStep({ start, confirm: () => handle() })
          if (attempt === 'repeat') await step.open('change_email')
          showLine(line('old'))
          const sending =
            attempt === 'opening' ? step.open('change_email') : step.sendAgain()
          expect(step.sendProgress.get()).toBeNull()
          showLine(line('old'))
          expect(step.sendProgress.get()).toBeNull()
          if (current === 'new') showLine(line('new', CODE_SEND_STATE_QUEUED))
          if (current === 'removed') showLine({ state: null, message: null })
          if (current === 'other')
            showLine(line('foreign', CODE_SEND_STATE_SENT, 'another_operation'))
          request.reject(
            new ActionError('hilos_step_up_start', outcome, 'Send refused'),
          )
          await sending
          expect(step.busy.get()).toBe(false)
          expect(step.refusal.get()).not.toBeNull()
          if (current === 'old')
            expect(step.sendProgress.get()).toMatchObject(line('old'))
          else if (current === 'new')
            expect(step.sendProgress.get()).toMatchObject(
              line('new', CODE_SEND_STATE_QUEUED),
            )
          else expect(step.sendProgress.get()).toBeNull()
          if (outcome === 'disconnected') {
            showLine(line('old'))
            expect(step.sendProgress.get()).toMatchObject(line('old'))
            showLine(line('reconnected', CODE_SEND_STATE_QUEUED))
            expect(step.sendProgress.get()).toMatchObject(
              line('reconnected', CODE_SEND_STATE_QUEUED),
            )
          }
          step.dispose()
          showLine({ state: null, message: null })
        }
      }
    },
  )

  it('keeps the new opening hidden when an earlier send is rejected late', async () => {
    const earlier = pendingSend()
    const current = pendingSend()
    const start = vi
      .fn()
      .mockReturnValueOnce(handle(ASK_CODE))
      .mockReturnValueOnce(earlier)
      .mockReturnValueOnce(current)
    const step = createHilosStepUpStep({ start, confirm: () => handle() })
    await step.open('change_email')
    showLine(line('old'))
    const repeating = step.sendAgain()
    const opening = step.open('delete_account')
    earlier.reject(
      new ActionError('hilos_step_up_start', 'disconnected', 'Disconnected'),
    )
    await repeating
    expect(step.busy.get()).toBe(true)
    expect(step.refusal.get()).toBeNull()
    expect(step.sendProgress.get()).toBeNull()
    current.answer({ reply: ASK_CODE })
    await opening
    expect(step.sendProgress.get()).toBeNull()
    showLine(line('current', CODE_SEND_STATE_QUEUED))
    expect(step.sendProgress.get()?.ticket).toBe('current')
    step.dispose()
  })

  it('leaves a hidden ticket hidden when code confirmation fails', async () => {
    const step = createHilosStepUpStep({
      start: () => handle(ASK_CODE),
      confirm: () =>
        ({
          done: Promise.reject(
            new ActionError('hilos_step_up_confirm', 'fail', 'Wrong code'),
          ),
        }) as ReturnType<HilosStepUpActions['confirm']>,
    })
    showLine(line('old'))
    await step.open('change_email')
    step.code.set('123456')
    expect(await step.confirm()).toBe(false)
    expect(step.sendProgress.get()).toBeNull()
    step.dispose()
  })
})

describe('step-up wire contracts', () => {
  const operation = 'test_operation'

  it('opens the selected confirmation method or returns the reason it cannot open', async () => {
    const start =
      (key = operation): SessionActionSender =>
      ({ actions }) =>
        createHilosStepUpActions(actions).start(key)
    const opening = { required: true, purpose: 'run the test operation' }
    const send = {
      sent: true,
      resendAt: 1800000060000,
      expiresAt: 1800000300000,
    }

    await readWireContract('action/hilos_step_up_start.json').prove({
      request: sessionActionProof(start()),
      skipped: sessionActionProof(start('export_data'), {
        reply: { required: false, purpose: 'export your data' },
      }),
      'no-proof': sessionActionProof(start(), {
        action: 'hilos_step_up_start',
        reason:
          'Add a password, an email or a phone to your account to do this',
        errorCode: undefined,
      }),
      passkey: sessionActionProof(start(), {
        reply: {
          ...opening,
          method: 'passkey',
          signedChallenge:
            'ZDNkM2QzZDNkM2QzZDNkM2QzZDNkM2QzZDNkM2QzZDNkM2QzZDNkM2QzY3xzdGVwX3VwfGFhMDAwMDAwMDAwMDAwMD' +
            'AwMDAwMDAwMDAwMDA0OTV8NDk1fDE4MDAwMDAzMDA.b3n9OVgK0sx9RxiueBS2-nznhMgrX7RI5T_NuEzHEIQ',
          publicKeyOptions: {
            challenge: 'd3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3c',
            rpId: 'example.test',
            allowCredentials: [
              {
                type: 'public-key',
                id: 'Y3JlZGVudGlhbA',
                transports: ['internal'],
              },
            ],
            userVerification: 'preferred',
            timeout: 60000,
          },
        },
      }),
      sms: sessionActionProof(start(), {
        reply: {
          ...opening,
          method: 'sms_code',
          destination: '+15551234950',
          send,
        },
      }),
      email: sessionActionProof(start(), {
        reply: {
          ...opening,
          method: 'email_code',
          destination: 'step-up@example.test',
          send,
        },
      }),
      password: sessionActionProof(start(), {
        reply: { ...opening, method: 'password' },
      }),
      'second-factor': sessionActionProof(start(), {
        reply: { ...opening, method: 'second_factor' },
      }),
    })
  })

  it('confirms with the selected proof and reports a mistyped password', async () => {
    const confirm =
      (answer: HilosStepUpAnswer): SessionActionSender =>
      ({ actions }) =>
        createHilosStepUpActions(actions).confirm(operation, answer)
    const backup: HilosStepUpAnswer = {
      method: 'second_factor',
      code: 'abcde-fghjk',
      backupCode: true,
      password: '',
      passkey: null,
    }
    const password: HilosStepUpAnswer = {
      method: 'password',
      code: '',
      backupCode: false,
      password: 'correct horse battery staple',
      passkey: null,
    }

    await readWireContract('action/hilos_step_up_confirm.json').prove({
      request: sessionActionProof(confirm(backup)),
      'passkey-request': sessionActionProof(
        confirm({
          method: 'passkey',
          code: '',
          backupCode: false,
          password: '',
          passkey: {
            signedChallenge: 'sample-opening',
            credentialId: 'Y3JlZGVudGlhbA',
            authenticatorData: 'YXV0aA',
            clientDataJson: 'anNvbg',
            signature: 'c2ln',
            userHandle: null,
          },
        }),
      ),
      'password-confirmed': sessionActionProof(confirm(password), 'accepted'),
      'factor-confirmed': sessionActionProof(confirm(backup), 'accepted'),
      'incorrect-password': sessionActionProof(
        confirm({ ...password, password: 'correct horse battery stapel' }),
        {
          action: 'hilos_step_up_confirm',
          reason: 'Incorrect password',
          errorCode: undefined,
        },
      ),
    })
  })
})
