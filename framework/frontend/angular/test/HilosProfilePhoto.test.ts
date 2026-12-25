import { By } from '@angular/platform-browser'
import { TestBed, type ComponentFixture } from '@angular/core/testing'
import {
  ActionError,
  createHilosProfilePhotoFlow,
  createSignal,
  HILOS_PROFILE_PHOTO_COPY as COPY,
  ScopeManager,
  type ActionLifecycle,
  type HilosConnection,
  type HilosProfilePhotoFlow,
  type HilosProfilePhotoStep,
  type HilosRowDeleteNotice,
  type ModalController,
  type WritableSignal,
} from '@hilos/core/base'
import { afterEach, expect, it, vi } from 'vitest'
import { HilosModal } from '../src/HilosModal.js'
import { HilosProfilePhoto } from '../src/profile/HilosProfilePhoto.js'

afterEach(() => {
  vi.restoreAllMocks()
  document.body.innerHTML = ''
  document.body.classList.remove('modal-open')
})

/**
 * The question before a removal, as a photo flow standing on a step offers it.
 *
 * @param step The step of the flow under the window.
 */
function removalQuestion(step: WritableSignal<HilosProfilePhotoStep>) {
  return {
    removeAvailable: createSignal(true),
    removeNotice: createSignal<HilosRowDeleteNotice | null>(null),
    askRemove: vi.fn(() => step.set('remove')),
    cancelRemove: vi.fn(() => step.set('current')),
  }
}

it('offers the picker, current-photo actions and an accessible crop canvas', async () => {
  const step = createSignal<HilosProfilePhotoStep>('pick')
  const remove = vi.fn(async () => {})
  const save = vi.fn(async () => {})
  const flow = {
    ...removalQuestion(step),
    step,
    photo: createSignal<string | null>('/photo.webp'),
    name: createSignal('Ada'),
    initials: createSignal('A'),
    preview: createSignal(null),
    crop: createSignal({ zoom: 1, centerX: 0, centerY: 0 }),
    zoom: createSignal(1),
    busy: createSignal(false),
    checking: createSignal(false),
    refusal: createSignal<string | null>(null),
    voice: createSignal(''),
    open: () => step.set('pick'),
    pick: vi.fn(async () => {}),
    setZoom: vi.fn(),
    move: vi.fn(),
    save,
    remove,
    close: () => step.set('closed'),
    dispose: vi.fn(),
  } satisfies HilosProfilePhotoFlow
  const fixture = TestBed.createComponent(HilosProfilePhoto)
  fixture.componentRef.setInput('flow', flow)
  fixture.detectChanges()
  await fixture.whenStable()
  const byId = (id: string) =>
    document.querySelector<HTMLElement>(`[data-id="${id}"]`)

  expect(byId('profile-photo-input')?.getAttribute('accept')).toBe(
    'image/jpeg,image/png,image/webp',
  )
  expect(byId('profile-photo-drop')?.textContent).toContain('up to 40 MB')
  step.set('current')
  fixture.detectChanges()
  await fixture.whenStable()
  byId('profile-photo-remove')?.click()
  expect(flow.askRemove).toHaveBeenCalledOnce()
  expect(remove).not.toHaveBeenCalled()
  step.set('crop')
  fixture.detectChanges()
  await fixture.whenStable()
  expect(byId('profile-photo-preview')?.getAttribute('aria-label')).toContain(
    'arrow keys',
  )
  byId('profile-photo-save')?.click()
  expect(save).toHaveBeenCalledOnce()

  expect(byId('profile-photo-checking')).toBeNull()
  const checkingIdle = byId('profile-photo-checking-idle')
  expect(checkingIdle).not.toBeNull()
  expect(checkingIdle?.getAttribute('aria-hidden')).toBe('true')
  expect(checkingIdle?.classList.contains('invisible')).toBe(true)

  expect(byId('profile-photo-upload-another')).toBeNull()
  const uploadAnotherIdle = byId(
    'profile-photo-upload-another-idle',
  ) as HTMLButtonElement | null
  expect(uploadAnotherIdle).not.toBeNull()
  expect(uploadAnotherIdle?.getAttribute('aria-hidden')).toBe('true')
  expect(uploadAnotherIdle?.disabled).toBe(true)
  expect(uploadAnotherIdle?.getAttribute('tabindex')).toBe('-1')
  expect(uploadAnotherIdle?.classList.contains('invisible')).toBe(true)

  flow.checking.set(true)
  fixture.detectChanges()
  await fixture.whenStable()
  expect(byId('profile-photo-checking')?.textContent).toContain('Checking')
  expect(byId('profile-photo-checking-idle')).toBeNull()
  expect(byId('profile-photo-upload-another')).toBeNull()
  expect(byId('profile-photo-upload-another-idle')).not.toBeNull()

  flow.checking.set(false)
  flow.refusal.set('Photo was rejected')
  fixture.detectChanges()
  await fixture.whenStable()
  expect(byId('profile-photo-checking')).toBeNull()
  expect(byId('profile-photo-checking-idle')).not.toBeNull()
  expect(byId('profile-photo-upload-another-idle')).toBeNull()
  const uploadAnother = byId(
    'profile-photo-upload-another',
  ) as HTMLButtonElement | null
  expect(uploadAnother).not.toBeNull()
  expect(uploadAnother?.disabled).toBe(false)

  flow.busy.set(true)
  fixture.detectChanges()
  await fixture.whenStable()
  expect(uploadAnother?.disabled).toBe(true)
  flow.busy.set(false)
  fixture.detectChanges()
  await fixture.whenStable()
  expect(uploadAnother?.disabled).toBe(false)

  const fileInput = byId('profile-photo-input') as HTMLInputElement
  const clickSpy = vi.spyOn(fileInput, 'click')
  uploadAnother?.click()
  expect(clickSpy).toHaveBeenCalledOnce()

  fileInput.dispatchEvent(new Event('change'))
  expect(flow.pick).not.toHaveBeenCalled()
  expect(byId('profile-photo-preview')).not.toBeNull()

  const file = new File(['data'], 'new.png', { type: 'image/png' })
  Object.defineProperty(fileInput, 'files', {
    value: [file],
    configurable: true,
  })
  fileInput.dispatchEvent(new Event('change'))
  expect(flow.pick).toHaveBeenCalledWith(file)
  expect(byId('profile-photo-preview')).not.toBeNull()

  fixture.destroy()
})

it('preserves refusal slot identity and live region across error states and step transitions', async () => {
  const step = createSignal<HilosProfilePhotoStep>('pick')
  const flow = {
    ...removalQuestion(step),
    step,
    photo: createSignal<string | null>('/photo.webp'),
    name: createSignal('Ada'),
    initials: createSignal('A'),
    preview: createSignal(null),
    crop: createSignal({ zoom: 1, centerX: 0, centerY: 0 }),
    zoom: createSignal(1),
    busy: createSignal(false),
    checking: createSignal(false),
    refusal: createSignal<string | null>(null),
    voice: createSignal(''),
    open: () => step.set('pick'),
    pick: vi.fn(async () => {}),
    setZoom: vi.fn(),
    move: vi.fn(),
    save: vi.fn(async () => {}),
    remove: vi.fn(async () => {}),
    close: () => step.set('closed'),
    dispose: vi.fn(),
  } satisfies HilosProfilePhotoFlow

  const fixture = TestBed.createComponent(HilosProfilePhoto)
  fixture.componentRef.setInput('flow', flow)
  fixture.detectChanges()
  await fixture.whenStable()
  const byId = (id: string) =>
    document.querySelector<HTMLElement>(`[data-id="${id}"]`)

  const slot = byId('profile-photo-error-slot')
  if (!slot) throw new Error('Missing profile-photo-error-slot')

  expect(slot.getAttribute('role')).toBe('alert')
  expect(slot.getAttribute('aria-live')).toBe('assertive')
  expect(slot.closest('[role="dialog"][aria-modal="true"]')).not.toBeNull()
  expect(byId('profile-photo-error')).toBeNull()
  const idle = byId('profile-photo-error-idle')
  expect(idle?.getAttribute('aria-hidden')).toBe('true')
  expect(slot.querySelector('[data-id="profile-photo-error"]')).toBeNull()
  expect(slot.textContent?.trim()).toBe('')

  flow.refusal.set('Photo was rejected')
  fixture.detectChanges()
  await fixture.whenStable()

  const visibleError = byId('profile-photo-error')
  expect(visibleError).not.toBeNull()
  expect(visibleError?.textContent).toContain('Photo was rejected')
  expect(visibleError?.hasAttribute('role')).toBe(false)
  expect(visibleError?.hasAttribute('aria-live')).toBe(false)
  expect(slot.textContent).toContain('Photo was rejected')
  expect(byId('profile-photo-error-slot')).toBe(slot)
  const voice = byId('profile-photo-live-assertive')
  expect(voice?.getAttribute('role')).toBe('status')
  expect(voice?.getAttribute('aria-live')).toBe('polite')
  expect(voice?.textContent?.trim()).toBe('')

  flow.refusal.set(null)
  fixture.detectChanges()
  await fixture.whenStable()

  expect(byId('profile-photo-error')).toBeNull()
  const idleAfter = byId('profile-photo-error-idle')
  expect(idleAfter?.getAttribute('aria-hidden')).toBe('true')
  expect(slot.querySelector('[data-id="profile-photo-error"]')).toBeNull()
  expect(slot.textContent?.trim()).toBe('')
  expect(byId('profile-photo-error-slot')).toBe(slot)

  step.set('crop')
  fixture.detectChanges()
  await fixture.whenStable()
  expect(byId('profile-photo-preview')).not.toBeNull()
  expect(byId('profile-photo-error-slot')).toBe(slot)

  flow.refusal.set('Photo needs a visible face')
  fixture.detectChanges()
  await fixture.whenStable()

  const nextError = byId('profile-photo-error')
  expect(nextError?.textContent).toContain('Photo needs a visible face')
  expect(nextError?.hasAttribute('role')).toBe(false)
  expect(nextError?.hasAttribute('aria-live')).toBe(false)
  expect(slot.textContent).toContain('Photo needs a visible face')
  expect(slot.textContent).not.toContain('Photo was rejected')
  expect(byId('profile-photo-error-slot')).toBe(slot)
  expect(byId('profile-photo-live-assertive')?.textContent?.trim()).toBe('')

  flow.refusal.set(null)
  fixture.detectChanges()
  await fixture.whenStable()

  step.set('current')
  fixture.detectChanges()
  await fixture.whenStable()
  expect(byId('profile-photo-remove')).not.toBeNull()
  expect(byId('profile-photo-error-slot')).toBe(slot)

  step.set('pick')
  fixture.detectChanges()
  await fixture.whenStable()
  expect(byId('profile-photo-input')).not.toBeNull()
  expect(byId('profile-photo-error-slot')).toBe(slot)

  fixture.destroy()
})

async function settle(fixture: ComponentFixture<unknown>): Promise<void> {
  fixture.detectChanges()
  for (let tick = 0; tick < 10; tick += 1) await Promise.resolve()
  fixture.detectChanges()
  await fixture.whenStable()
}

function node(id: string): HTMLElement {
  return document.querySelector<HTMLElement>(`[data-id="${id}"]`)!
}

function attemptClose(
  fixture: ComponentFixture<unknown>,
  cancel = 'profile-photo-cancel',
): void {
  node(cancel).click()
  node('modal-close').click()
  node('modal').dispatchEvent(
    new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
  )
  node('modal').click()
  const modal = fixture.debugElement.query(By.directive(HilosModal))
    .componentInstance as unknown as { modal: ModalController }
  modal.modal.requestClose()
  fixture.detectChanges()
}

it.each(['busy', 'checking'] as const)(
  'guards the picker and canvas while %s, including a drag already in progress',
  async (lock) => {
    const step = createSignal<HilosProfilePhotoStep>('pick')
    const flow = {
      ...removalQuestion(step),
      step,
      photo: createSignal<string | null>('/photo.webp'),
      name: createSignal('Ada'),
      initials: createSignal('A'),
      preview: createSignal(null),
      crop: createSignal({ zoom: 2, centerX: 80, centerY: 70 }),
      zoom: createSignal(2),
      busy: createSignal(false),
      checking: createSignal(false),
      refusal: createSignal<string | null>('Photo was rejected'),
      voice: createSignal(''),
      open: () => step.set('pick'),
      pick: vi.fn(async () => {}),
      setZoom: vi.fn(),
      move: vi.fn(),
      save: vi.fn(async () => {}),
      remove: vi.fn(async () => {}),
      close: vi.fn(() => step.set('closed')),
      dispose: vi.fn(),
    } satisfies HilosProfilePhotoFlow
    const fixture = TestBed.createComponent(HilosProfilePhoto)
    fixture.componentRef.setInput('flow', flow)
    await settle(fixture)

    const input = node('profile-photo-input') as HTMLInputElement
    const openPicker = vi.spyOn(input, 'click').mockImplementation(() => {})
    const file = new File(['picture'], 'photo.png', { type: 'image/png' })
    Object.defineProperty(input, 'files', { value: [file] })
    const dropZone = node('profile-photo-drop')
    flow[lock].set(true)
    await settle(fixture)

    expect(input.matches(':disabled')).toBe(true)
    expect(node('profile-photo-choose').matches(':disabled')).toBe(true)
    node('profile-photo-choose').dispatchEvent(new MouseEvent('click'))
    input.dispatchEvent(new Event('change'))
    const drop = new Event('drop', { cancelable: true })
    Object.defineProperty(drop, 'dataTransfer', { value: { files: [file] } })
    dropZone.dispatchEvent(drop)
    expect(drop.defaultPrevented).toBe(true)
    expect(openPicker).not.toHaveBeenCalled()
    expect(flow.pick).not.toHaveBeenCalled()
    attemptClose(fixture)
    expect(flow.close).not.toHaveBeenCalled()

    flow[lock].set(false)
    await settle(fixture)
    node('profile-photo-choose').click()
    input.dispatchEvent(new Event('change'))
    expect(openPicker).toHaveBeenCalledOnce()
    expect(flow.pick).toHaveBeenCalledWith(file)

    step.set('crop')
    await settle(fixture)
    const canvas = node('profile-photo-preview') as HTMLCanvasElement
    const range = node('profile-photo-zoom') as HTMLInputElement
    const errorSlot = node('profile-photo-error-slot')
    const capture = vi.fn()
    canvas.setPointerCapture = capture
    vi.spyOn(canvas, 'getBoundingClientRect').mockReturnValue(
      new DOMRect(0, 0, 128, 128),
    )
    const pointer = (type: string, x: number): void => {
      const event = new MouseEvent(type, { clientX: x, clientY: 10 })
      Object.defineProperty(event, 'pointerId', { value: 1 })
      canvas.dispatchEvent(event)
    }
    expect(canvas.tabIndex).toBe(0)
    expect(canvas.hasAttribute('aria-disabled')).toBe(false)
    pointer('pointerdown', 10)
    pointer('pointermove', 20)
    expect(flow.move).toHaveBeenCalledWith(10, 0, 128)
    flow.move.mockClear()
    capture.mockClear()
    const crop = flow.crop.get()
    flow[lock].set(true)
    await settle(fixture)

    expect(node('profile-photo-preview')).toBe(canvas)
    expect(canvas.tabIndex).toBe(-1)
    expect(canvas.getAttribute('aria-disabled')).toBe('true')
    expect(range.matches(':disabled')).toBe(true)
    expect(range.value).toBe('2')
    expect(node('profile-photo-cancel').matches(':disabled')).toBe(true)
    expect(node('modal-close').matches(':disabled')).toBe(true)
    expect(node('profile-photo-save').matches(':disabled')).toBe(
      lock === 'checking',
    )
    expect(node('profile-photo-upload-another').matches(':disabled')).toBe(true)
    pointer('pointermove', 30)
    pointer('pointerdown', 40)
    canvas.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'ArrowRight', cancelable: true }),
    )
    range.dispatchEvent(new Event('input'))
    node('profile-photo-upload-another').dispatchEvent(new MouseEvent('click'))
    expect(capture).not.toHaveBeenCalled()
    expect(flow.move).not.toHaveBeenCalled()
    expect(flow.setZoom).not.toHaveBeenCalled()
    expect(openPicker).toHaveBeenCalledOnce()
    expect(flow.crop.get()).toBe(crop)
    expect(node('profile-photo-error-slot')).toBe(errorSlot)
    expect(errorSlot.textContent).toContain('Photo was rejected')
    attemptClose(fixture)
    expect(flow.close).not.toHaveBeenCalled()
    expect(node('modal-confirm')).toBeNull()

    pointer('pointercancel', 40)
    flow[lock].set(false)
    await settle(fixture)
    pointer('pointermove', 50)
    expect(flow.move).not.toHaveBeenCalled()
    expect(node('profile-photo-preview')).toBe(canvas)
    expect(canvas.tabIndex).toBe(0)
    expect(canvas.hasAttribute('aria-disabled')).toBe(false)
    expect(range.matches(':disabled')).toBe(false)
    expect(node('profile-photo-cancel').matches(':disabled')).toBe(false)
    canvas.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowLeft' }))
    range.value = '3'
    range.dispatchEvent(new Event('input'))
    pointer('pointerdown', 10)
    pointer('pointermove', 20)
    pointer('pointerup', 20)
    pointer('pointermove', 30)
    expect(flow.move).toHaveBeenCalledTimes(2)
    expect(flow.move).toHaveBeenCalledWith(-8, 0, 128)
    expect(flow.setZoom).toHaveBeenCalledWith(3)
    expect(capture).toHaveBeenCalledOnce()

    step.set('current')
    flow[lock].set(true)
    await settle(fixture)
    expect(node('profile-photo-upload-another').matches(':disabled')).toBe(true)
    expect(node('profile-photo-remove').matches(':disabled')).toBe(true)
    node('profile-photo-remove').click()
    expect(flow.askRemove).not.toHaveBeenCalled()
    expect(flow.remove).not.toHaveBeenCalled()
    flow[lock].set(false)
    await settle(fixture)
    node('profile-photo-cancel').click()
    expect(flow.close).toHaveBeenCalledOnce()
    fixture.destroy()
  },
)

it.each(['busy', 'checking'] as const)(
  'tracks a drag paused by %s without accumulating a jump once freed',
  async (lock) => {
    const step = createSignal<HilosProfilePhotoStep>('crop')
    const flow = {
      ...removalQuestion(step),
      step,
      photo: createSignal<string | null>('/photo.webp'),
      name: createSignal('Ada'),
      initials: createSignal('A'),
      preview: createSignal(null),
      crop: createSignal({ zoom: 2, centerX: 80, centerY: 70 }),
      zoom: createSignal(2),
      busy: createSignal(false),
      checking: createSignal(false),
      refusal: createSignal<string | null>('Photo was rejected'),
      voice: createSignal(''),
      open: () => step.set('pick'),
      pick: vi.fn(async () => {}),
      setZoom: vi.fn(),
      move: vi.fn(),
      save: vi.fn(async () => {}),
      remove: vi.fn(async () => {}),
      close: vi.fn(() => step.set('closed')),
      dispose: vi.fn(),
    } satisfies HilosProfilePhotoFlow
    const fixture = TestBed.createComponent(HilosProfilePhoto)
    fixture.componentRef.setInput('flow', flow)
    await settle(fixture)

    const canvas = node('profile-photo-preview') as HTMLCanvasElement
    canvas.setPointerCapture = vi.fn()
    vi.spyOn(canvas, 'getBoundingClientRect').mockReturnValue(
      new DOMRect(0, 0, 128, 128),
    )
    const pointer = (type: string, x: number, y: number): void => {
      const event = new MouseEvent(type, { clientX: x, clientY: y })
      Object.defineProperty(event, 'pointerId', { value: 1 })
      canvas.dispatchEvent(event)
    }

    pointer('pointerdown', 10, 10)
    flow[lock].set(true)
    await settle(fixture)
    pointer('pointermove', 30, 20)
    expect(flow.move).not.toHaveBeenCalled()
    flow[lock].set(false)
    await settle(fixture)
    pointer('pointermove', 33, 24)
    expect(flow.move).toHaveBeenCalledOnce()
    expect(flow.move).toHaveBeenLastCalledWith(3, 4, 128)
    fixture.destroy()
  },
)

/**
 * The window over a stub flow standing on a step.
 *
 * @param at The step the window stands at.
 */
async function photoWindow(at: HilosProfilePhotoStep) {
  const step = createSignal<HilosProfilePhotoStep>(at)
  const flow = {
    ...removalQuestion(step),
    step,
    photo: createSignal<string | null>('/photo.webp'),
    name: createSignal('Ada'),
    initials: createSignal('A'),
    preview: createSignal(null),
    crop: createSignal({ zoom: 1, centerX: 0, centerY: 0 }),
    zoom: createSignal(1),
    busy: createSignal(false),
    checking: createSignal(false),
    refusal: createSignal<string | null>(null),
    voice: createSignal(''),
    open: () => step.set('pick'),
    pick: vi.fn(async () => {}),
    setZoom: vi.fn(),
    move: vi.fn(),
    save: vi.fn(async () => {}),
    remove: vi.fn(async () => {}),
    close: vi.fn(() => step.set('closed')),
    dispose: vi.fn(),
  } satisfies HilosProfilePhotoFlow
  const fixture = TestBed.createComponent(HilosProfilePhoto)
  document.body.append(fixture.nativeElement as HTMLElement)
  fixture.componentRef.setInput('flow', flow)
  await settle(fixture)

  return { flow, fixture }
}

it('asks for the removal in the same dialog, and Cancel leaves the question without closing it', async () => {
  const { flow, fixture } = await photoWindow('current')
  const dialog = node('modal')
  expect(dialog.getAttribute('aria-label')).toBe(COPY.title)
  const ask = node('profile-photo-remove')
  expect(ask.textContent?.trim()).toBe('Remove photo')
  expect(ask.hasAttribute('aria-label')).toBe(false)
  expect(ask.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')

  ask.click()
  await settle(fixture)

  expect(node('modal')).toBe(dialog)
  expect(dialog.getAttribute('aria-label')).toBe('Remove photo')
  expect(dialog.textContent).toContain(
    'Your photo will be removed, and your initials will be shown instead.',
  )
  expect(node('hilos-avatar-photo').getAttribute('src')).toBe('/photo.webp')
  expect(flow.remove).not.toHaveBeenCalled()

  node('profile-photo-remove-cancel').click()
  await settle(fixture)
  expect(flow.cancelRemove).toHaveBeenCalledOnce()
  expect(flow.remove).not.toHaveBeenCalled()
  expect(flow.close).not.toHaveBeenCalled()
  expect(node('modal')).toBe(dialog)
  expect(dialog.getAttribute('aria-label')).toBe(COPY.title)

  node('profile-photo-remove').click()
  await settle(fixture)
  node('profile-photo-remove-confirm').click()
  expect(flow.remove).toHaveBeenCalledOnce()
  fixture.destroy()
})

it('turns the confirmation off and says why when the photo under the question went away', async () => {
  const { flow, fixture } = await photoWindow('remove')
  const confirm = node('profile-photo-remove-confirm')
  expect(confirm.matches(':disabled')).toBe(false)
  expect(node('profile-photo-remove-notice')).toBeNull()

  flow.photo.set(null)
  flow.removeAvailable.set(false)
  flow.removeNotice.set({ kind: 'deleted', text: COPY.removeGone })
  await settle(fixture)

  expect(confirm.matches(':disabled')).toBe(true)
  expect(node('profile-photo-remove-notice').textContent).toContain(
    COPY.removeGone,
  )
  expect(node('profile-photo-remove-notice-slot').getAttribute('role')).toBe(
    'status',
  )
  expect(node('profile-photo-remove-cancel').matches(':disabled')).toBe(false)
  expect(node('hilos-avatar-photo')).toBeNull()
  confirm.click()
  expect(flow.remove).not.toHaveBeenCalled()
  fixture.destroy()
})

it('holds the question while its removal is out, and shows the refusal on it', async () => {
  const { flow, fixture } = await photoWindow('remove')
  const confirm = node('profile-photo-remove-confirm')
  flow.busy.set(true)
  await settle(fixture)

  expect(confirm.getAttribute('aria-busy')).toBe('true')
  expect(node('profile-photo-remove-cancel').matches(':disabled')).toBe(true)
  confirm.click()
  attemptClose(fixture, 'profile-photo-remove-cancel')
  expect(flow.remove).not.toHaveBeenCalled()
  expect(flow.cancelRemove).not.toHaveBeenCalled()
  expect(flow.close).not.toHaveBeenCalled()

  flow.busy.set(false)
  flow.refusal.set('Photo could not be removed.')
  await settle(fixture)
  expect(node('profile-photo-error-slot').getAttribute('role')).toBe('alert')
  expect(node('profile-photo-error').textContent).toContain(
    'Photo could not be removed.',
  )
  expect(confirm.hasAttribute('aria-busy')).toBe(false)
  confirm.click()
  expect(flow.remove).toHaveBeenCalledOnce()
  fixture.destroy()
})

it('keeps focus in the window through the question: on the dialog going in, on the button that asked coming back', async () => {
  const { flow, fixture } = await photoWindow('current')
  const dialog = node('modal')
  node('profile-photo-remove').focus()
  node('profile-photo-remove').click()
  await settle(fixture)
  expect(document.activeElement).toBe(dialog)

  node('profile-photo-remove-cancel').focus()
  node('profile-photo-remove-cancel').click()
  await settle(fixture)
  expect(document.activeElement).toBe(node('profile-photo-remove'))

  // The photo went away under the question: its button is not there to return to.
  node('profile-photo-remove').click()
  await settle(fixture)
  node('profile-photo-remove-cancel').focus()
  flow.step.set('pick')
  await settle(fixture)
  expect(document.activeElement).toBe(dialog)
  fixture.destroy()
})

it('takes focus to the dialog when a footer button goes off under it, and moves no other focus', async () => {
  const { flow, fixture } = await photoWindow('remove')
  const dialog = node('modal')
  const confirm = node('profile-photo-remove-confirm')
  const cancel = node('profile-photo-remove-cancel')

  // Its own removal only blocks the button: focus stays and comes to the retry.
  confirm.focus()
  flow.busy.set(true)
  await settle(fixture)
  expect(document.activeElement).toBe(confirm)
  flow.busy.set(false)
  await settle(fixture)
  expect(document.activeElement).toBe(confirm)

  flow.removeAvailable.set(false)
  await settle(fixture)
  expect(document.activeElement).toBe(dialog)

  flow.removeAvailable.set(true)
  await settle(fixture)
  cancel.focus()
  flow.removeAvailable.set(false)
  await settle(fixture)
  expect(document.activeElement).toBe(cancel)

  flow.checking.set(true)
  await settle(fixture)
  expect(document.activeElement).toBe(dialog)

  // A browser may drop focus from the button that went off before the view looks.
  flow.checking.set(false)
  flow.removeAvailable.set(true)
  await settle(fixture)
  confirm.focus()
  confirm.blur()
  expect(document.activeElement).toBe(document.body)
  flow.removeAvailable.set(false)
  await settle(fixture)
  expect(document.activeElement).toBe(dialog)
  fixture.destroy()
})

it('holds a real removal request on the question, unlocks on refusal and closes on its success', async () => {
  let resolve!: (value: object) => void
  let reject!: (error: unknown) => void
  let response = new Promise<object>((accept, refuse) => {
    resolve = accept
    reject = refuse
  })
  const dispatch = vi.fn(() => ({ done: response }))
  const photo = createSignal<string | null>('/photo.webp')
  const flow = createHilosProfilePhotoFlow(
    {
      connection: { on: () => () => {} } as unknown as HilosConnection,
      scopes: new ScopeManager(),
      actions: { dispatch } as unknown as ActionLifecycle,
    },
    photo,
  )
  flow.open()
  const fixture = TestBed.createComponent(HilosProfilePhoto)
  fixture.componentRef.setInput('flow', flow)
  await settle(fixture)
  node('profile-photo-remove').click()
  await settle(fixture)
  expect(flow.step.get()).toBe('remove')
  expect(dispatch).not.toHaveBeenCalled()
  const confirm = node('profile-photo-remove-confirm')
  confirm.click()
  await settle(fixture)
  expect(flow.busy.get()).toBe(true)
  expect(confirm.getAttribute('aria-busy')).toBe('true')
  attemptClose(fixture, 'profile-photo-remove-cancel')
  expect(flow.step.get()).toBe('remove')
  expect(node('profile-photo-remove-confirm')).toBe(confirm)
  expect(dispatch).toHaveBeenCalledOnce()

  reject(new ActionError('hilos_profile_photo_remove', 'fail', 'Try again'))
  await settle(fixture)
  expect(flow.busy.get()).toBe(false)
  expect(node('profile-photo-remove-confirm')).toBe(confirm)
  expect(confirm.matches(':disabled')).toBe(false)
  expect(node('profile-photo-error').textContent).toContain('Try again')
  expect(node('modal')).not.toBeNull()
  expect(node('modal-confirm')).toBeNull()
  response = new Promise<object>((accept) => {
    resolve = accept
  })
  confirm.click()
  await settle(fixture)
  expect(dispatch).toHaveBeenCalledTimes(2)
  expect(flow.busy.get()).toBe(true)
  resolve({})
  await settle(fixture)
  expect(photo.get()).toBe('/photo.webp')
  expect(node('modal')).toBeNull()
  flow.dispose()
  fixture.destroy()
})
