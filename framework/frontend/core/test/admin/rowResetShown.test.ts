import { describe, expect, it } from 'vitest'
import { createHilosRowResetShown } from '../../src/admin/rowResetShown.js'
import { createSignal } from '../../src/state/signal.js'

function harness() {
  const target = createSignal<string | null>('opened')
  const openState = createSignal(true)
  const saving = createSignal(false)
  const live = createSignal<string | undefined>('latest')
  const display = createHilosRowResetShown({ target, openState, saving }, live)

  return { target, openState, saving, live, ...display }
}

describe('createHilosRowResetShown', () => {
  it('follows changes while idle and uses the captured target if the live row disappears', () => {
    const { live, target, openState, shown } = harness()
    expect(shown.get()).toBe('latest')
    live.set('edited')
    expect(shown.get()).toBe('edited')
    live.set(undefined)
    expect(shown.get()).toBe(target.get())
    openState.set(false)
    expect(shown.get()).toBeNull()
  })

  it('holds the live value until a refusal makes the row live again', () => {
    const { live, saving, shown, hold } = harness()
    const finish = hold()
    saving.set(true)
    live.set('echo')
    expect(shown.get()).toBe('latest')
    saving.set(false)
    finish()
    expect(shown.get()).toBe('echo')
  })

  it('holds the captured target if the live row is unavailable when held', () => {
    const { target, live, saving, shown, hold, release } = harness()
    live.set(undefined)
    hold()
    saving.set(true)
    target.set('changed')
    expect(shown.get()).toBe('opened')
    release()
    expect(shown.get()).toBe('changed')
  })

  it('clears the held value on close and ignores the earlier release after reopening', () => {
    const { openState, target, live, saving, shown, hold } = harness()
    const finishPrevious = hold()
    saving.set(true)
    openState.set(false)
    expect(shown.get()).toBeNull()

    target.set('reopened')
    openState.set(true)
    expect(shown.get()).toBe('reopened')
    saving.set(false)
    live.set('new live value')
    const finishCurrent = hold()
    saving.set(true)
    live.set('new echo')
    finishPrevious()
    expect(shown.get()).toBe('new live value')
    finishCurrent()
    expect(shown.get()).toBe('reopened')
  })
})
