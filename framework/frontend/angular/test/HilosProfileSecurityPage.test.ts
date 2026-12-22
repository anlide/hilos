// Covers what the Angular security page view owns (HIL-1138): connecting an app
// is a protected operation, so the modal opens on the server's word - at the
// confirmation step for the first app, at the name when no step is needed - and
// a second app is still asked for a code from the connected one after the name.
// While the opening, the confirmation or the next opening is out the button that
// sent it is locked at once and keeps its look until its spinner comes, and a
// repeat sends nothing; an empty code or codes not marked saved turn the submit
// off at once (HIL-1768).
// Turned off by the administrator (HIL-1303), the page is one plate, beside a
// removal that stands. Enrollment, codes and wait close when it turns off;
// Remove app and Request removal stay open with their invalidation notice.
import { TestBed, type ComponentFixture } from '@angular/core/testing'
import { By } from '@angular/platform-browser'
import {
  ActionError,
  bindCodeSendProgress,
  CODE_SEND_PURPOSE_STEP_UP,
  CODE_SEND_STATE_FAILED,
  CODE_SEND_STATE_QUEUED,
  CODE_SEND_STATE_SENT,
  createSignal,
  ScopeManager,
  SIGNAL_CODE_SEND_PROGRESS,
  type HilosConnection,
  type HilosSecondFactorContext,
  type ProjectSignal,
} from '@hilos/core/base'
import { type ModalController } from '@hilos/core/base'
import { afterEach, expect, it, vi } from 'vitest'
import { profileSectionFixture } from '../../core/test/profile/profileSectionFixture.js'
import { turnThePage } from '../../test-support/pageTurnFixtures.js'
import { HilosProfileSecurityPage } from '../src/profile/HilosProfileSecurityPage.js'
import { HILOS_ROUTER } from '../src/hilosRouterToken.js'
import { HilosModal } from '../src/HilosModal.js'

afterEach(() => {
  vi.useRealTimers()
  tellSend({ state: null })
})

/** A section with no app connected yet, as the group frame carries it. */
const SECTION_OFF = {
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

/** The section with one app connected. */
const SECTION_ON = {
  ...SECTION_OFF,
  authenticators: [{ id: 1, label: 'Phone', createdAt: 0, lastUsedAt: null }],
  backupCodesLeft: 10,
  backupCodesTotal: 10,
}

/** The replies the server gives, by action name. */
const REPLIES: Record<string, unknown> = {
  hilos_step_up_start: { required: false, purpose: 'add an authenticator app' },
  profile_second_factor_enroll_start: {
    authenticatorId: 3,
    secret: 'JBSWY3DPEHPK3PXP',
    otpauthUri: 'otpauth://totp/Hilos:a@b.test?secret=JBSWY3DPEHPK3PXP',
  },
}

function setup(
  replies: Record<string, unknown> = REPLIES,
  section: object = SECTION_OFF,
) {
  const listeners = new Set<(signal: ProjectSignal) => void>()
  const dispatch = vi.fn((action: string) => {
    const reply = replies[action]

    return {
      requestId: action,
      loading: createSignal(false),
      // A reply given as a promise is held until it settles.
      done:
        reply instanceof Promise
          ? reply.then((settled: unknown) => ({ reply: settled }))
          : Promise.resolve({ reply }),
    }
  })
  const context = {
    actions: { dispatch },
    connection: {
      on: (_: string, handler: (signal: ProjectSignal) => void) => {
        listeners.add(handler)
        return () => listeners.delete(handler)
      },
    },
    scopes: new ScopeManager(),
  } as unknown as HilosSecondFactorContext
  const router = profileSectionFixture(context.scopes, 'hilos_profile_security')
  TestBed.configureTestingModule({
    providers: [{ provide: HILOS_ROUTER, useValue: router }],
  })
  const fixture = TestBed.createComponent(HilosProfileSecurityPage)
  fixture.componentRef.setInput('context', context)
  fixture.detectChanges()
  const push = (next: object): void => {
    for (const listener of [...listeners])
      listener({
        kind: 'project',
        type: 'hilos_second_factor_state',
        data: next,
      } as unknown as ProjectSignal)
    fixture.detectChanges()
  }
  push(section)
  const node = (id: string) =>
    (fixture.nativeElement as HTMLElement).querySelector<HTMLElement>(
      `[data-id="${id}"]`,
    )
  const fill = (id: string, value: string) => {
    const input = node(id) as HTMLInputElement
    input.value = value
    input.dispatchEvent(new Event('input', { bubbles: true }))
    fixture.detectChanges()
  }
  const refreshContext = () => {
    fixture.componentRef.setInput('context', { ...context })
    fixture.detectChanges()
  }
  return { dispatch, fill, fixture, node, push, refreshContext }
}

/**
 * Let the answers the page awaits arrive, and draw what they changed.
 *
 * @param fixture The page under test.
 */
async function settle(fixture: ComponentFixture<unknown>): Promise<void> {
  await fixture.whenStable()
  fixture.detectChanges()
}

/**
 * Let the answers the page awaits arrive under a fake clock, and draw what they
 * changed.
 *
 * @param fixture The page under test.
 */
async function flush(fixture: ComponentFixture<unknown>): Promise<void> {
  for (let tick = 0; tick < 10; tick += 1) await Promise.resolve()
  fixture.detectChanges()
}

/**
 * Let the fake clock run and draw what the timers decided.
 *
 * @param fixture The page under test.
 * @param ms How far the clock moves.
 */
function wait(fixture: ComponentFixture<unknown>, ms: number): void {
  vi.advanceTimersByTime(ms)
  fixture.detectChanges()
}

/** A reply the test holds out until it settles it. */
function held(): {
  reply: Promise<unknown>
  reject: (reason: unknown) => void
  settle: (reply: unknown) => void
} {
  let settle!: (reply: unknown) => void
  let reject!: (reason: unknown) => void
  const reply = new Promise<unknown>((resolve, refuse) => {
    settle = resolve
    reject = refuse
  })

  return { reply, reject, settle }
}

/**
 * Tell the session's send line as the server frames it, through the binding the
 * application boots with; the binding is let go once the frame is in, and a
 * null state takes the line away.
 *
 * @param line The frame's fields beside its message, which is none.
 * @param fixture The page to draw once the frame is in, when there is one.
 */
function tellSend(
  line: Record<string, unknown>,
  fixture?: ComponentFixture<unknown>,
): void {
  const sendListeners: ((signal: { type: string; data: unknown }) => void)[] =
    []
  const unbind = bindCodeSendProgress({
    on: (_event: string, listener: (signal: never) => void) => {
      sendListeners.push(
        listener as (signal: { type: string; data: unknown }) => void,
      )
      return () => undefined
    },
  } as unknown as HilosConnection)
  for (const listener of sendListeners)
    listener({
      type: SIGNAL_CODE_SEND_PROGRESS,
      data: { message: null, ...line },
    })
  unbind()
  fixture?.detectChanges()
}

/**
 * One frame of the confirmation's send line.
 *
 * @param ticket The send the line follows.
 * @param state The step the send reached.
 * @param more The provider's detail, when the frame carries one.
 */
function confirmationLine(
  ticket: string,
  state: string,
  more: Record<string, unknown> = {},
): Record<string, unknown> {
  return {
    state,
    channel: 'email',
    purpose: CODE_SEND_PURPOSE_STEP_UP,
    ticket,
    ...more,
  }
}

/**
 * What the connect window's calm region says now, past the template's own
 * spacing.
 *
 * @param node The page's element lookup.
 */
function calmText(
  node: (id: string) => HTMLElement | null,
): string | undefined {
  return node('profile-2fa-enroll-live-polite')!.textContent?.trim()
}

/**
 * The block's element-host, or else its root, or else the first thing inside
 * either, that matches the selector: the host and the root of a block are the
 * likeliest places for a voice to return.
 *
 * @param block The root of a step-up or send block, drawn inside its host.
 * @param selector What a live voice looks like.
 */
function selfOrInside(block: Element, selector: string): Element | null {
  const host = block.closest('hilos-step-up-step, hilos-send-progress') ?? block
  return host.matches(selector) ? host : host.querySelector(selector)
}

/** A confirmation that emailed its code, whose resend gate opens in a minute. */
const EMAIL_STEP = {
  required: true,
  purpose: 'add an authenticator app',
  method: 'email_code',
  destination: 'a@example.test',
  send: { sent: true, resendAt: Date.now() + 60_000, expiresAt: null },
}

function attemptClose(
  fixture: ComponentFixture<unknown>,
  node: (id: string) => HTMLElement | null,
  cancel: HTMLElement,
): void {
  node('modal-close')!.click()
  cancel.click()
  node('modal')!.dispatchEvent(
    new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
  )
  node('modal')!.click()
  const modal = fixture.debugElement.query(By.directive(HilosModal))
    .componentInstance as unknown as { modal: ModalController }
  modal.modal.requestClose()
  fixture.detectChanges()
}

/**
 * What a button tells a sighted person and a screen reader now.
 *
 * @param button The button to read.
 */
function buttonState(button: HTMLElement) {
  return {
    nativeDisabled: (button as HTMLButtonElement).disabled,
    disabledLook: button.classList.contains('disabled'),
    spinner:
      button.querySelector('[data-id="loading-button-spinner"]') !== null,
    ariaBusy: button.getAttribute('aria-busy'),
    ariaDisabled: button.getAttribute('aria-disabled'),
  }
}

const RESTING = {
  nativeDisabled: false,
  disabledLook: false,
  spinner: false,
  ariaBusy: null,
  ariaDisabled: null,
}
const OFF = { ...RESTING, nativeDisabled: true, ariaDisabled: 'true' }
const LOCKED = { ...RESTING, ariaBusy: 'true', ariaDisabled: 'true' }
const SPINNING = { ...LOCKED, disabledLook: true, spinner: true }

/**
 * Send the enrolment form the way Enter does: past its buttons.
 *
 * @param node The page's element lookup.
 */
function submitEnrolment(node: (id: string) => HTMLElement | null): void {
  node('profile-2fa-enroll')!.dispatchEvent(
    new Event('submit', { cancelable: true }),
  )
}

it('asks the server before the modal opens and starts at the name when no step is needed', async () => {
  const { dispatch, fixture, node } = setup()
  node('profile-2fa-add')!.click()
  await settle(fixture)
  expect(dispatch).toHaveBeenCalledWith(
    'hilos_step_up_start',
    { operation: 'add_authenticator_app' },
    expect.anything(),
  )
  expect(node('profile-2fa-enroll-label')).not.toBeNull()
  expect(node('step-up')).toBeNull()
  fixture.destroy()
})

it('opens at the confirmation step for the first app and moves to the name once confirmed', async () => {
  const { dispatch, fill, fixture, node } = setup({
    ...REPLIES,
    hilos_step_up_start: {
      required: true,
      purpose: 'add an authenticator app',
      method: 'password',
    },
  })
  node('profile-2fa-add')!.click()
  await settle(fixture)
  expect(
    (fixture.nativeElement as HTMLElement).querySelector('.modal-title')
      ?.textContent,
  ).toBe("Confirm it's you")
  expect(node('profile-2fa-enroll-label')).toBeNull()
  fill('step-up-password', 'secret')
  submitEnrolment(node)
  await settle(fixture)
  expect(dispatch).toHaveBeenLastCalledWith('hilos_step_up_confirm', {
    operation: 'add_authenticator_app',
    method: 'password',
    code: '',
    backupCode: false,
    password: 'secret',
    passkey: null,
  })
  expect(node('profile-2fa-enroll-label')).not.toBeNull()
  fixture.destroy()
})

it('keeps Add an authenticator app live-looking while it asks, dims it only with its spinner and asks once', async () => {
  vi.useFakeTimers()
  const answer = held()
  const { dispatch, fixture, node } = setup({
    ...REPLIES,
    hilos_step_up_start: answer.reply,
  })
  const openings = () =>
    dispatch.mock.calls.filter(([action]) => action === 'hilos_step_up_start')
  const add = node('profile-2fa-add')!
  add.click()
  await flush(fixture)
  expect(openings()).toHaveLength(1)
  expect(buttonState(add)).toEqual(LOCKED)

  wait(fixture, 299)
  expect(buttonState(add)).toEqual(LOCKED)
  add.click()
  await flush(fixture)
  expect(openings()).toHaveLength(1)
  wait(fixture, 1)
  expect(buttonState(add)).toEqual(SPINNING)

  answer.settle({ required: false, purpose: 'add an authenticator app' })
  await flush(fixture)
  expect(node('profile-2fa-enroll-label')).not.toBeNull()
  expect(buttonState(add)).toEqual(RESTING)
  fixture.destroy()
})

it('keeps Confirm live-looking while the confirmation is out, dims it only with its spinner and sends it once', async () => {
  vi.useFakeTimers()
  const answer = held()
  const { dispatch, fill, fixture, node } = setup({
    ...REPLIES,
    hilos_step_up_start: {
      required: true,
      purpose: 'add an authenticator app',
      method: 'password',
    },
    hilos_step_up_confirm: answer.reply,
  })
  node('profile-2fa-add')!.click()
  await flush(fixture)
  const confirms = () =>
    dispatch.mock.calls.filter(([action]) => action === 'hilos_step_up_confirm')
  fill('step-up-password', 'secret')
  submitEnrolment(node)
  await flush(fixture)
  const confirm = node('profile-2fa-enroll-submit')!
  expect(confirms()).toHaveLength(1)
  expect(buttonState(confirm)).toEqual(LOCKED)

  wait(fixture, 299)
  expect(buttonState(confirm)).toEqual(LOCKED)
  submitEnrolment(node)
  confirm.click()
  await flush(fixture)
  expect(confirms()).toHaveLength(1)
  wait(fixture, 1)
  expect(buttonState(confirm)).toEqual(SPINNING)

  answer.settle(undefined)
  await flush(fixture)
  expect(node('profile-2fa-enroll-label')).not.toBeNull()
  expect(buttonState(node('profile-2fa-enroll-submit')!)).toEqual(RESTING)
  fixture.destroy()
})

it('keeps Connect another live-looking while the next opening is out, dims it only with its spinner and asks once', async () => {
  vi.useFakeTimers()
  const replies: Record<string, unknown> = {
    ...REPLIES,
    profile_second_factor_enroll_confirm: {},
  }
  const { dispatch, fill, fixture, node } = setup(replies)
  node('profile-2fa-add')!.click()
  await flush(fixture)
  submitEnrolment(node)
  await flush(fixture)
  fill('profile-2fa-enroll-code', '123456')
  submitEnrolment(node)
  await flush(fixture)
  const more = node('profile-2fa-enroll-submit')!
  expect(more.textContent?.trim()).toBe('Connect another')
  const openings = () =>
    dispatch.mock.calls.filter(([action]) => action === 'hilos_step_up_start')
  expect(openings()).toHaveLength(1)

  const answer = held()
  replies['hilos_step_up_start'] = answer.reply
  more.click()
  await flush(fixture)
  expect(openings()).toHaveLength(2)
  expect(buttonState(more)).toEqual(LOCKED)

  wait(fixture, 299)
  expect(buttonState(more)).toEqual(LOCKED)
  more.click()
  submitEnrolment(node)
  await flush(fixture)
  expect(openings()).toHaveLength(2)
  wait(fixture, 1)
  expect(buttonState(more)).toEqual(SPINNING)

  answer.settle({ required: false, purpose: 'add an authenticator app' })
  await flush(fixture)
  expect(node('profile-2fa-enroll-label')).not.toBeNull()
  expect(buttonState(node('profile-2fa-enroll-submit')!)).toEqual(RESTING)
  fixture.destroy()
})

it('turns the submit off at once for an empty code and for codes not marked saved', async () => {
  const { dispatch, fill, fixture, node } = setup(
    {
      ...REPLIES,
      profile_second_factor_enroll_confirm: {
        backupCodes: ['1111-2222', '3333-4444'],
      },
    },
    SECTION_OFF,
  )
  node('profile-2fa-add')!.click()
  await settle(fixture)
  submitEnrolment(node)
  await settle(fixture)
  expect(buttonState(node('profile-2fa-enroll-submit')!)).toEqual(OFF)
  submitEnrolment(node)
  await settle(fixture)
  expect(
    dispatch.mock.calls.filter(
      ([action]) => action === 'profile_second_factor_enroll_confirm',
    ),
  ).toHaveLength(0)

  fill('profile-2fa-enroll-code', '123456')
  expect(buttonState(node('profile-2fa-enroll-submit')!)).toEqual(RESTING)
  submitEnrolment(node)
  await settle(fixture)
  expect(node('backup-codes')).not.toBeNull()
  expect(buttonState(node('profile-2fa-enroll-submit')!)).toEqual(OFF)

  node('backup-codes-saved')!.click()
  fixture.detectChanges()
  expect(buttonState(node('profile-2fa-enroll-submit')!)).toEqual(RESTING)
  fixture.destroy()
})

it('turns the submit off at once for an empty code from the connected app', async () => {
  const { fill, fixture, node } = setup(REPLIES, SECTION_ON)
  node('profile-2fa-add')!.click()
  await settle(fixture)
  submitEnrolment(node)
  await settle(fixture)
  expect(node('profile-2fa-proof')).not.toBeNull()
  expect(buttonState(node('profile-2fa-enroll-submit')!)).toEqual(OFF)

  fill('profile-2fa-proof', '654321')
  expect(buttonState(node('profile-2fa-enroll-submit')!)).toEqual(RESTING)
  fixture.destroy()
})

it('asks a second app for a code from the connected one after the name, as before', async () => {
  const { dispatch, fill, fixture, node } = setup(REPLIES, SECTION_ON)
  node('profile-2fa-add')!.click()
  await settle(fixture)
  fill('profile-2fa-enroll-label', 'Work phone')
  submitEnrolment(node)
  await settle(fixture)
  expect(node('profile-2fa-proof')).not.toBeNull()
  expect(dispatch).toHaveBeenCalledTimes(1)
  fixture.destroy()
})

it('switches between the empty paragraph and the apps list when factors change', () => {
  const { node, push } = setup(REPLIES, SECTION_OFF)

  const off = node('profile-2fa-off')
  expect(off).not.toBeNull()
  expect(off?.tagName).toBe('P')
  expect(off?.textContent?.replace(/\s+/g, ' ').trim()).toBe(
    'Two-step verification is off. Connect an authenticator app to turn it on.',
  )
  expect(off?.closest('ul')).toBeNull()
  expect(off?.closest('.list-group')).toBeNull()
  expect(node('profile-2fa-apps')).toBeNull()
  expect(node('profile-2fa-codes-left')).toBeNull()
  expect(node('profile-2fa-add')).not.toBeNull()

  push(SECTION_ON)

  expect(node('profile-2fa-off')).toBeNull()
  const apps = node('profile-2fa-apps')
  expect(apps).not.toBeNull()
  expect(apps?.tagName).toBe('UL')
  expect(node('profile-2fa-app-1')).not.toBeNull()
  expect(node('profile-2fa-codes-left')).not.toBeNull()
  expect(node('profile-2fa-add')).not.toBeNull()

  push(SECTION_OFF)

  const offRestored = node('profile-2fa-off')
  expect(offRestored).not.toBeNull()
  expect(offRestored?.tagName).toBe('P')
  expect(offRestored?.textContent?.replace(/\s+/g, ' ').trim()).toBe(
    'Two-step verification is off. Connect an authenticator app to turn it on.',
  )
  expect(offRestored?.closest('ul')).toBeNull()
  expect(offRestored?.closest('.list-group')).toBeNull()
  expect(node('profile-2fa-apps')).toBeNull()
  expect(node('profile-2fa-codes-left')).toBeNull()
  expect(node('profile-2fa-add')).not.toBeNull()
})

it('is one plate while turned off, saying the apps are kept, with no apps, codes, wait or buttons', () => {
  const { node } = setup(REPLIES, { ...SECTION_ON, enabled: false })

  expect(node('hilos-2fa-turned-off')?.textContent?.trim()).toBe(
    'Your administrator turned two-step verification off. Your apps and backup codes are kept and will work again when it is turned back on.',
  )
  for (const id of [
    'profile-2fa-apps',
    'profile-2fa-off',
    'profile-2fa-codes-left',
    'profile-2fa-add',
    'profile-2fa-wait',
    'profile-2fa-reset-request',
  ]) {
    expect(node(id)).toBeNull()
  }
})

it('says only the first sentence while turned off with no app connected', () => {
  const { node } = setup(REPLIES, { ...SECTION_OFF, enabled: false })

  expect(node('hilos-2fa-turned-off')?.textContent?.trim()).toBe(
    'Your administrator turned two-step verification off.',
  )
  for (const id of [
    'profile-2fa-apps',
    'profile-2fa-off',
    'profile-2fa-codes-left',
    'profile-2fa-add',
    'profile-2fa-wait',
    'profile-2fa-reset-request',
  ]) {
    expect(node(id)).toBeNull()
  }
})

it('keeps a removal that stands beside the plate, with its date and Cancel', () => {
  const { node } = setup(REPLIES, {
    ...SECTION_ON,
    enabled: false,
    reset: { requestedAt: 0, effectiveAt: 86_400_000 },
  })

  expect(node('hilos-2fa-turned-off')).not.toBeNull()
  expect(node('profile-2fa-reset-pending')?.textContent).toContain(
    'Two-step verification will be removed on',
  )
  expect(node('profile-2fa-reset-cancel')).not.toBeNull()
})

it('closes an open codes window when it turns off, and is the whole page again when it turns back on', () => {
  const { fixture, node, push } = setup(REPLIES, SECTION_ON)
  node('profile-2fa-codes-show')!.click()
  fixture.detectChanges()
  expect(node('profile-2fa-proof')).not.toBeNull()

  push({ ...SECTION_ON, enabled: false })

  expect(node('modal')).toBeNull()
  expect(node('hilos-2fa-turned-off')).not.toBeNull()

  push(SECTION_ON)
  expect(node('hilos-2fa-turned-off')).toBeNull()
  expect(node('profile-2fa-apps')).not.toBeNull()
})

it('closes enrollment when it turns off', async () => {
  const { fixture, node, push } = setup(REPLIES, SECTION_ON)
  node('profile-2fa-add')!.click()
  await settle(fixture)
  expect(node('modal')).not.toBeNull()

  push({ ...SECTION_ON, enabled: false })

  expect(node('modal')).toBeNull()
  fixture.destroy()
})

it('closes the wait window when it turns off', () => {
  const { fixture, node, push } = setup(REPLIES, SECTION_ON)
  node('profile-2fa-wait-edit')!.click()
  fixture.detectChanges()
  expect(node('modal')).not.toBeNull()

  push({ ...SECTION_ON, enabled: false })

  expect(node('modal')).toBeNull()
  fixture.destroy()
})

it('keeps the last-app warning and proof through a context refresh and a live app change', () => {
  const { fill, fixture, node, push, refreshContext } = setup(
    REPLIES,
    SECTION_ON,
  )
  node('profile-2fa-remove-1')!.click()
  fixture.detectChanges()
  fill('profile-2fa-proof', '654321')
  const modal = node('modal')

  refreshContext()
  expect(node('modal')).toBe(modal)
  expect((node('profile-2fa-proof') as HTMLInputElement).value).toBe('654321')
  expect(
    (node('profile-2fa-remove-submit') as HTMLButtonElement).disabled,
  ).toBe(false)

  push({
    ...SECTION_ON,
    authenticators: [
      ...SECTION_ON.authenticators,
      { id: 2, label: 'Tablet', createdAt: 0, lastUsedAt: null },
    ],
  })

  expect(node('modal')).toBe(modal)
  expect(node('profile-2fa-remove-last')?.textContent).toContain(
    'This is your last app',
  )
  expect(node('profile-2fa-remove-notice')?.textContent).toContain(
    'Your authenticator apps changed. Close this window and confirm again.',
  )
  expect(
    (node('profile-2fa-remove-submit') as HTMLButtonElement).disabled,
  ).toBe(true)
  turnThePage()
  fixture.detectChanges()
  expect(node('modal')).toBeNull()
  fixture.destroy()
})

it('keeps the removal date through a context refresh and a live wait change', () => {
  const { fixture, node, push, refreshContext } = setup(REPLIES, SECTION_ON)
  node('profile-2fa-reset-request')!.click()
  fixture.detectChanges()
  const modal = node('modal')
  const date = node('profile-2fa-reset-date')?.textContent
  expect(date).toBeTruthy()

  refreshContext()
  expect(node('modal')).toBe(modal)
  expect(node('profile-2fa-reset-date')?.textContent).toBe(date)
  expect((node('profile-2fa-reset-submit') as HTMLButtonElement).disabled).toBe(
    false,
  )

  push({
    ...SECTION_ON,
    resetWait: { ...SECTION_ON.resetWait, days: 12 },
  })

  expect(node('modal')).toBe(modal)
  expect(node('profile-2fa-reset-date')?.textContent).toBe(date)
  expect(node('profile-2fa-reset-notice')?.textContent).toContain(
    'The wait before removal changed. Close this window and confirm again.',
  )
  expect((node('profile-2fa-reset-submit') as HTMLButtonElement).disabled).toBe(
    true,
  )
  turnThePage('session')
  fixture.detectChanges()
  expect(node('modal')).toBeNull()
  fixture.destroy()
})

it('keeps app removal open when the factor turns off in flight and reports the refusal', async () => {
  const answer = held()
  const replies: Record<string, unknown> = {
    ...REPLIES,
    profile_second_factor_remove: answer.reply,
  }
  const { fill, fixture, node, push } = setup(replies, SECTION_ON)
  node('profile-2fa-remove-1')!.click()
  await settle(fixture)
  fill('profile-2fa-proof', '654321')
  node('profile-2fa-remove-submit')!.click()
  await flush(fixture)
  const modal = node('modal')

  push({ ...SECTION_ON, enabled: false })

  expect(node('modal')).toBe(modal)
  expect(node('profile-2fa-remove-notice')).toBeNull()
  answer.reject(
    new ActionError(
      'profile_second_factor_remove',
      'fail',
      'The app could not be removed',
    ),
  )
  await flush(fixture)

  expect(node('modal')).toBe(modal)
  expect(node('profile-2fa-remove-notice')?.textContent).toContain(
    'This authenticator app can no longer be removed.',
  )
  expect(
    (node('profile-2fa-remove-submit') as HTMLButtonElement).disabled,
  ).toBe(true)
  fixture.destroy()
})

it('keeps Request removal open when the factor turns off in flight and reports the refusal', async () => {
  const answer = held()
  const replies: Record<string, unknown> = {
    ...REPLIES,
    profile_second_factor_reset_request: answer.reply,
  }
  const { fixture, node, push } = setup(replies, SECTION_ON)
  node('profile-2fa-reset-request')!.click()
  await settle(fixture)
  node('profile-2fa-reset-submit')!.click()
  await flush(fixture)
  const modal = node('modal')

  push({ ...SECTION_ON, enabled: false })

  expect(node('modal')).toBe(modal)
  expect(node('profile-2fa-reset-notice')).toBeNull()
  answer.reject(
    new ActionError(
      'profile_second_factor_reset_request',
      'fail',
      'The removal could not be requested',
    ),
  )
  await flush(fixture)

  expect(node('modal')).toBe(modal)
  expect(node('profile-2fa-reset-notice')?.textContent).toContain(
    'Two-step verification removal can no longer be requested.',
  )
  expect((node('profile-2fa-reset-submit') as HTMLButtonElement).disabled).toBe(
    true,
  )
  fixture.destroy()
})

it('locks enrollment during separate step-up and the primary request, preserving the label after refusal', async () => {
  const stepUp = held()
  const enrollment = held()
  const replies: Record<string, unknown> = {
    ...REPLIES,
    hilos_step_up_start: {
      required: true,
      purpose: 'add an authenticator app',
      method: 'password',
    },
    hilos_step_up_confirm: stepUp.reply,
    profile_second_factor_enroll_start: enrollment.reply,
  }
  const { dispatch, fill, fixture, node } = setup(replies)
  node('profile-2fa-add')!.click()
  await settle(fixture)
  fill('step-up-password', 'secret')
  const stepUpField = node('step-up-password') as HTMLInputElement
  const stepUpCancel = node('modal')!.querySelector(
    '.modal-footer .btn-secondary',
  ) as HTMLButtonElement
  const form = node('profile-2fa-enroll')!

  submitEnrolment(node)
  await flush(fixture)

  expect(stepUpField.matches(':disabled')).toBe(true)
  expect(stepUpField.value).toBe('secret')
  expect(stepUpCancel.matches(':disabled')).toBe(true)
  expect(node('modal-close')!.matches(':disabled')).toBe(true)
  expect(
    dispatch.mock.calls.some(
      ([action]) => action === 'profile_second_factor_enroll_start',
    ),
  ).toBe(false)
  attemptClose(fixture, node, stepUpCancel)
  expect(node('modal-confirm')).toBeNull()
  expect(node('modal')).not.toBeNull()

  stepUp.settle(undefined)
  await flush(fixture)
  await settle(fixture)
  expect(node('profile-2fa-enroll')).toBe(form)
  const label = node('profile-2fa-enroll-label') as HTMLInputElement
  fill('profile-2fa-enroll-label', 'Work phone')
  const cancel = node('modal')!.querySelector(
    '.modal-footer .btn-secondary',
  ) as HTMLButtonElement

  submitEnrolment(node)
  await flush(fixture)
  expect(label.matches(':disabled')).toBe(true)
  expect(label.value).toBe('Work phone')
  expect(node('profile-2fa-enroll')).toBe(form)
  expect(cancel.matches(':disabled')).toBe(true)
  attemptClose(fixture, node, cancel)
  expect(node('modal-confirm')).toBeNull()
  expect(node('modal')).not.toBeNull()

  enrollment.reject(
    new ActionError(
      'profile_second_factor_enroll_start',
      'fail',
      'Enrollment was refused',
    ),
  )
  await flush(fixture)
  await settle(fixture)
  expect(label.matches(':disabled')).toBe(false)
  expect(label.value).toBe('Work phone')
  expect(node('profile-2fa-enroll')).toBe(form)
  expect(cancel.matches(':disabled')).toBe(false)
  expect((fixture.nativeElement as HTMLElement).textContent).toContain(
    'Enrollment was refused',
  )
  expect(node('modal')).not.toBeNull()
  expect(node('modal-confirm')).toBeNull()

  replies.profile_second_factor_enroll_start =
    REPLIES.profile_second_factor_enroll_start
  submitEnrolment(node)
  await settle(fixture)
  expect(node('profile-2fa-enroll-secret')?.textContent).toContain(
    'JBSWY3DPEHPK3PXP',
  )
  expect(node('modal')).not.toBeNull()
  fixture.destroy()
})

it('locks the backup-codes proof while showing codes, preserves it on refusal, and retries', async () => {
  const answer = held()
  const replies: Record<string, unknown> = {
    ...REPLIES,
    profile_second_factor_codes_show: answer.reply,
  }
  const { fill, fixture, node } = setup(replies, SECTION_ON)
  node('profile-2fa-codes-show')!.click()
  await settle(fixture)
  fill('profile-2fa-proof', '654321')
  const form = node('profile-2fa-codes')!
  const proof = node('profile-2fa-proof') as HTMLInputElement
  const cancel = node('modal')!.querySelector(
    '.modal-footer .btn-secondary',
  ) as HTMLButtonElement
  form.dispatchEvent(new Event('submit', { cancelable: true }))
  await flush(fixture)

  expect(proof.matches(':disabled')).toBe(true)
  expect(proof.value).toBe('654321')
  expect(node('profile-2fa-codes')).toBe(form)
  expect(cancel.matches(':disabled')).toBe(true)
  attemptClose(fixture, node, cancel)
  expect(node('modal-confirm')).toBeNull()
  expect(node('modal')).not.toBeNull()

  answer.reject(
    new ActionError(
      'profile_second_factor_codes_show',
      'fail',
      'The codes could not be shown',
    ),
  )
  await flush(fixture)
  await settle(fixture)
  expect(proof.matches(':disabled')).toBe(false)
  expect(proof.value).toBe('654321')
  expect(node('profile-2fa-codes')).toBe(form)
  expect(cancel.matches(':disabled')).toBe(false)
  expect((fixture.nativeElement as HTMLElement).textContent).toContain(
    'The codes could not be shown',
  )
  expect(node('modal')).not.toBeNull()
  expect(node('modal-confirm')).toBeNull()

  replies.profile_second_factor_codes_show = {
    codes: [{ code: '1111-2222', used: false }],
  }
  node('profile-2fa-codes-submit')!.click()
  await settle(fixture)
  expect(node('profile-2fa-codes-list')).not.toBeNull()
  expect(node('modal')).not.toBeNull()
  fixture.destroy()
})

it('locks app removal while pending, preserves its proof after refusal, and closes on retry success', async () => {
  const answer = held()
  const replies: Record<string, unknown> = {
    ...REPLIES,
    profile_second_factor_remove: answer.reply,
  }
  const { fill, fixture, node } = setup(replies, SECTION_ON)
  node('profile-2fa-remove-1')!.click()
  await settle(fixture)
  fill('profile-2fa-proof', '654321')
  const form = node('profile-2fa-remove')!
  const proof = node('profile-2fa-proof') as HTMLInputElement
  const cancel = node('modal')!.querySelector(
    '.modal-footer .btn-secondary',
  ) as HTMLButtonElement
  node('profile-2fa-remove-submit')!.click()
  await flush(fixture)

  expect(proof.matches(':disabled')).toBe(true)
  expect(proof.value).toBe('654321')
  expect(node('profile-2fa-remove')).toBe(form)
  expect(cancel.matches(':disabled')).toBe(true)
  attemptClose(fixture, node, cancel)
  expect(node('modal-confirm')).toBeNull()
  expect(node('modal')).not.toBeNull()

  answer.reject(
    new ActionError(
      'profile_second_factor_remove',
      'fail',
      'The app could not be removed',
    ),
  )
  await flush(fixture)
  await settle(fixture)
  expect(proof.matches(':disabled')).toBe(false)
  expect(proof.value).toBe('654321')
  expect(node('profile-2fa-remove')).toBe(form)
  expect(cancel.matches(':disabled')).toBe(false)
  expect((fixture.nativeElement as HTMLElement).textContent).toContain(
    'The app could not be removed',
  )
  expect(node('modal')).not.toBeNull()
  expect(node('modal-confirm')).toBeNull()

  replies.profile_second_factor_remove = {}
  node('profile-2fa-remove-submit')!.click()
  await settle(fixture)
  expect(node('modal')).toBeNull()
  fixture.destroy()
})

it('locks the removal-wait draft while pending, preserves it on refusal, and closes on retry success', async () => {
  const answer = held()
  const replies: Record<string, unknown> = {
    ...REPLIES,
    profile_second_factor_reset_wait_set: answer.reply,
  }
  const { fill, fixture, node } = setup(replies, SECTION_ON)
  node('profile-2fa-wait-edit')!.click()
  await settle(fixture)
  fill('profile-2fa-wait-days', '10')
  const form = node('profile-2fa-wait-form')!
  const days = node('profile-2fa-wait-days') as HTMLInputElement
  const cancel = node('modal')!.querySelector(
    '.modal-footer .btn-secondary',
  ) as HTMLButtonElement
  node('profile-2fa-wait-save')!.click()
  await flush(fixture)

  expect(days.matches(':disabled')).toBe(true)
  expect(days.value).toBe('10')
  expect(node('profile-2fa-wait-form')).toBe(form)
  expect(cancel.matches(':disabled')).toBe(true)
  attemptClose(fixture, node, cancel)
  expect(node('modal-confirm')).toBeNull()
  expect(node('modal')).not.toBeNull()

  answer.reject(
    new ActionError(
      'profile_second_factor_reset_wait_set',
      'fail',
      'The wait could not be changed',
    ),
  )
  await flush(fixture)
  await settle(fixture)
  expect(days.matches(':disabled')).toBe(false)
  expect(days.value).toBe('10')
  expect(node('profile-2fa-wait-form')).toBe(form)
  expect(cancel.matches(':disabled')).toBe(false)
  expect((fixture.nativeElement as HTMLElement).textContent).toContain(
    'The wait could not be changed',
  )
  expect(node('modal')).not.toBeNull()
  expect(node('modal-confirm')).toBeNull()

  replies.profile_second_factor_reset_wait_set = {}
  node('profile-2fa-wait-save')!.click()
  await settle(fixture)
  expect(node('modal')).toBeNull()
  fixture.destroy()
})

it('locks the removal request through refusal and retry without replaying a close gesture', async () => {
  const answer = held()
  const replies: Record<string, unknown> = {
    ...REPLIES,
    profile_second_factor_reset_request: answer.reply,
  }
  const { fixture, node } = setup(replies, SECTION_ON)
  node('profile-2fa-reset-request')!.click()
  await settle(fixture)
  const cancel = node('modal')!.querySelector(
    '.modal-footer .btn-secondary',
  ) as HTMLButtonElement
  const body = node('modal')!.querySelector('.modal-body > fieldset')!
  node('profile-2fa-reset-submit')!.click()
  await flush(fixture)

  expect(body.matches(':disabled')).toBe(true)
  expect(cancel.matches(':disabled')).toBe(true)
  expect(node('modal-close')!.matches(':disabled')).toBe(true)
  attemptClose(fixture, node, cancel)
  expect(node('modal-confirm')).toBeNull()
  expect(node('modal')).not.toBeNull()

  answer.reject(
    new ActionError(
      'profile_second_factor_reset_request',
      'fail',
      'The removal could not be requested',
    ),
  )
  await flush(fixture)
  await settle(fixture)
  expect(body.matches(':disabled')).toBe(false)
  expect(cancel.matches(':disabled')).toBe(false)
  expect((fixture.nativeElement as HTMLElement).textContent).toContain(
    'The removal could not be requested',
  )
  expect(node('modal')).not.toBeNull()
  expect(node('modal-confirm')).toBeNull()

  replies.profile_second_factor_reset_request = {}
  node('profile-2fa-reset-submit')!.click()
  await settle(fixture)
  expect(node('modal')).toBeNull()
  fixture.destroy()
})

it("says the confirmation's line to its address through a region that outlives the step and falls silent at the name", async () => {
  const answer = held()
  const replies: Record<string, unknown> = {
    ...REPLIES,
    hilos_step_up_start: EMAIL_STEP,
  }
  const { dispatch, fill, fixture, node } = setup(replies)
  node('profile-2fa-add')!.click()
  await settle(fixture)
  const calm = node('profile-2fa-enroll-live-polite')!
  expect(calm.getAttribute('role')).toBe('status')
  expect(calm.getAttribute('aria-live')).toBe('polite')
  expect(calm.closest('[aria-modal="true"]')).not.toBeNull()
  expect(calmText(node)).toBe('')

  tellSend(confirmationLine('this', CODE_SEND_STATE_QUEUED), fixture)
  expect(calmText(node)).toBe('Queued for sending…')
  tellSend(confirmationLine('this', CODE_SEND_STATE_SENT), fixture)
  expect(node('profile-2fa-enroll-live-polite')).toBe(calm)
  expect(calmText(node)).toBe('Sent to a@example.test')
  tellSend(
    confirmationLine('this', CODE_SEND_STATE_FAILED, {
      detail: 'mailbox unavailable',
    }),
    fixture,
  )
  expect(calmText(node)).toBe('Could not send: mailbox unavailable')

  // The countdown and the line show on the row, which has no voice of its own.
  const row = node('step-up-send')!
  expect(row.textContent).toContain('Could not send: mailbox unavailable')
  expect(row.textContent).toContain('Send again in')
  expect(calmText(node)).not.toContain('Send again in')
  expect(
    selfOrInside(
      node('step-up')!,
      '[role="status"], [role="alert"], [aria-live]',
    ),
  ).toBeNull()

  // A refusal interrupts through its own region; the send line stays calm.
  replies.hilos_step_up_confirm = answer.reply
  fill('step-up-code', '000000')
  submitEnrolment(node)
  await flush(fixture)
  answer.reject(
    new ActionError('hilos_step_up_confirm', 'fail', 'That code is not right'),
  )
  await flush(fixture)
  await settle(fixture)
  expect(node('profile-2fa-enroll-live')!.textContent).toContain(
    'That code is not right',
  )
  expect(node('profile-2fa-enroll-live-polite')).toBe(calm)
  expect(calmText(node)).toBe('Could not send: mailbox unavailable')

  // The name follows, and the app's own code later on is typed, not sent.
  replies.hilos_step_up_confirm = []
  fill('step-up-code', '123456')
  submitEnrolment(node)
  await flush(fixture)
  await settle(fixture)
  expect(
    dispatch.mock.calls.filter(
      ([action]) => action === 'hilos_step_up_confirm',
    ),
  ).toHaveLength(2)
  expect(node('profile-2fa-enroll-label')).not.toBeNull()
  expect(node('profile-2fa-enroll-live-polite')).toBe(calm)
  expect(calmText(node)).toBe('')
  fixture.destroy()
})

it.each([
  {
    method: 'sms_code',
    destination: '+15550001111',
    said: 'Sent to +15550001111',
  },
  { method: 'second_factor', destination: undefined, said: '' },
])(
  'says the confirmation line of a $method step only when a code was sent',
  async ({ method, destination, said }) => {
    const { fixture, node } = setup(
      {
        ...REPLIES,
        hilos_step_up_start: {
          required: true,
          purpose: 'add an authenticator app',
          method,
          destination,
        },
      },
      SECTION_ON,
    )
    node('profile-2fa-add')!.click()
    await settle(fixture)
    const calm = node('profile-2fa-enroll-live-polite')!
    expect(calmText(node)).toBe('')

    tellSend(confirmationLine('this', CODE_SEND_STATE_SENT), fixture)
    expect(node('profile-2fa-enroll-live-polite')).toBe(calm)
    expect(calmText(node)).toBe(said)
    fixture.destroy()
  },
)

it('leaves the line of a closed window behind and says the next attempt in a new dialog', async () => {
  const { fixture, node } = setup({
    ...REPLIES,
    hilos_step_up_start: EMAIL_STEP,
  })
  node('profile-2fa-add')!.click()
  await settle(fixture)
  const first = node('modal')
  tellSend(confirmationLine('closed', CODE_SEND_STATE_SENT), fixture)
  expect(calmText(node)).toBe('Sent to a@example.test')

  node('modal')!
    .querySelector<HTMLElement>('.modal-footer .btn-secondary')!
    .click()
  await settle(fixture)
  expect(node('modal')).toBeNull()

  // The window opens as a new dialog; the region it projects stands in it
  // with nothing to say.
  node('profile-2fa-add')!.click()
  await settle(fixture)
  expect(node('step-up')).not.toBeNull()
  expect(node('modal')).not.toBe(first)
  expect(
    node('profile-2fa-enroll-live-polite')!.closest('[aria-modal="true"]'),
  ).toBe(node('modal'))
  expect(calmText(node)).toBe('')
  tellSend(confirmationLine('again', CODE_SEND_STATE_QUEUED), fixture)
  expect(calmText(node)).toBe('Queued for sending…')
  fixture.destroy()
})
