// Covers the delete confirmation machine (HIL-2641): opening on a target the
// source gives and declining one it does not or that offers no deletion; a
// target gone, replaced under its key or no longer offering deletion reads
// "deleted", a change to what the body named reads "conflict", a window
// without that check (a reset) stays live on an edit; "deleted" outranks
// "conflict" and a notice stays until the window is reopened; the window's own
// deletion holds its target through the echo before `::success`, closes on
// success and watches again after a refusal; a late reply of an earlier
// opening moves nothing; a new page closes the window, and so does a page
// turn; a source that is not ready is not judged.
import { describe, expect, it, vi } from 'vitest'
import {
  createHilosRowDelete,
  type HilosRowDeleteOptions,
} from '../../src/conflict/rowDelete.js'
import {
  type HilosActionRun,
  type HilosRowEditSource,
} from '../../src/conflict/rowEditSession.js'
import {
  type ActionHandle,
  type ActionResult,
} from '../../src/connection/actionLifecycle.js'
import { computedSignal, createSignal } from '../../src/state/signal.js'
import { turnThePage } from '../routing/turnThePage.js'

interface Row {
  readonly id: number
  readonly name: string
  readonly removable: boolean
}

interface Target {
  readonly id: number
  readonly name: string
}

function row(id: number, name: string, removable = true): Row {
  return { id, name, removable }
}

/** A window over a keyed source, with a controllable page, readiness and replies. */
function harness(overrides: Partial<HilosRowDeleteOptions<Row, Target>> = {}) {
  const rows = createSignal<ReadonlyMap<string, Row>>(
    new Map([
      ['1', row(1, 'Ann')],
      ['2', row(2, 'Bob')],
    ]),
  )
  const held = createSignal<string | null>(null)
  const source: HilosRowEditSource<Row> = {
    open(key) {
      const fresh = key === undefined ? undefined : rows.get().get(key)
      if (key === undefined || fresh === undefined) return null
      held.set(key)
      return fresh
    },
    live: computedSignal(() => {
      const key = held.get()
      return key === null ? undefined : rows.get().get(key)
    }),
    close: vi.fn(() => held.set(null)),
  }
  const ready = createSignal(true)
  const page = createSignal<unknown>('rules')
  const remove = createHilosRowDelete<Row, Target>({
    source,
    capture: (fresh) => ({ id: fresh.id, name: fresh.name }),
    sameTarget: (opened, live) => live.id === opened.id,
    unchanged: (opened, live) => live.name === opened.name,
    offered: (live) => live.removable,
    ready,
    page,
    words: { deleted: 'Gone.', changed: 'Changed.' },
    ...overrides,
  })
  const sent: Target[] = []
  const replies: Array<{ succeed(): void; refuse(): void }> = []
  function send(target: Target): ActionHandle {
    sent.push(target)
    let succeed!: () => void
    let refuse!: () => void
    const done = new Promise<ActionResult>((resolve, reject) => {
      succeed = () => resolve({})
      refuse = () => reject(new Error('Refused.'))
    })
    replies.push({ succeed, refuse })
    return {
      requestId: `request-${sent.length}`,
      loading: createSignal(false),
      done,
    }
  }
  const run: HilosActionRun = vi.fn((handle: ActionHandle) =>
    handle.done.then(
      () => true,
      () => false,
    ),
  )
  remove.start()

  return {
    remove,
    source,
    ready,
    page,
    sent,
    replies,
    send,
    run,
    put(key: string, next: Row | undefined) {
      const copy = new Map(rows.get())
      if (next === undefined) copy.delete(key)
      else copy.set(key, next)
      rows.set(copy)
    },
    submit() {
      return remove.submit(send, run)
    },
  }
}

const deleted = { kind: 'deleted', text: 'Gone.' }
const conflict = { kind: 'conflict', text: 'Changed.' }

describe('createHilosRowDelete', () => {
  it('opens on a fresh target, captures what the body names and closes without sending', () => {
    const h = harness()

    expect(h.remove.open('1')).toBe(true)
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.target.get()).toEqual({ id: 1, name: 'Ann' })
    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.submitAvailable.get()).toBe(true)
    expect(h.remove.canSubmit.get()).toBe(true)

    h.remove.close()
    expect(h.remove.openState.get()).toBe(false)
    expect(h.remove.target.get()).toBeNull()
    expect(h.source.close).toHaveBeenCalledTimes(1)
    expect(h.sent).toEqual([])
  })

  it('does not open without a target, on a target that offers no deletion, or while not ready', async () => {
    const h = harness()

    expect(h.remove.open('missing')).toBe(false)
    expect(h.remove.open()).toBe(false)
    expect(h.source.close).not.toHaveBeenCalled()

    h.put('1', row(1, 'Ann', false))
    expect(h.remove.open('1')).toBe(false)
    expect(h.source.close).toHaveBeenCalledTimes(1)
    expect(h.source.live.get()).toBeUndefined()

    h.put('1', row(1, 'Ann'))
    h.ready.set(false)
    expect(h.remove.open('1')).toBe(false)
    expect(h.remove.openState.get()).toBe(false)

    await h.remove.submit(h.send, h.run)
    expect(h.run).not.toHaveBeenCalled()
  })

  it.each([
    { change: 'gone', next: undefined },
    { change: 'replaced under its key', next: row(7, 'Ann') },
    { change: 'no longer offering deletion', next: row(1, 'Ann', false) },
  ])(
    'reads deleted when the target is $change, stays open and sends nothing',
    async ({ next }) => {
      const h = harness()
      h.remove.open('1')
      const captured = h.remove.target.get()

      h.put('1', next)

      expect(h.remove.notice.get()).toEqual(deleted)
      expect(h.remove.openState.get()).toBe(true)
      expect(h.remove.target.get()).toBe(captured)
      expect(h.remove.submitAvailable.get()).toBe(false)
      expect(h.remove.canSubmit.get()).toBe(false)
      await h.submit()
      expect(h.run).not.toHaveBeenCalled()
    },
  )

  it('reads conflict when what the body named changes, and stays live on another field', () => {
    const h = harness()
    h.remove.open('1')

    h.put('1', row(1, 'Ann'))
    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.canSubmit.get()).toBe(true)

    h.put('1', row(1, 'Anna'))
    expect(h.remove.notice.get()).toEqual(conflict)
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.submitAvailable.get()).toBe(false)
  })

  it('has no conflict for a window without the check — a reset follows the live value', () => {
    const h = harness({ unchanged: undefined, words: { deleted: 'Gone.' } })
    h.remove.open('1')

    h.put('1', row(1, 'Anna'))
    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.submitAvailable.get()).toBe(true)

    h.put('1', undefined)
    expect(h.remove.notice.get()).toEqual(deleted)
  })

  it('refuses a change check without the words to say it', () => {
    expect(() => harness({ words: { deleted: 'Gone.' } })).toThrow(
      'owes words.changed',
    )
  })

  it('lets deleted outrank conflict and never downgrades it', () => {
    const h = harness()
    h.remove.open('1')

    h.put('1', row(1, 'Anna'))
    expect(h.remove.notice.get()).toEqual(conflict)
    h.put('1', undefined)
    expect(h.remove.notice.get()).toEqual(deleted)
    h.put('1', row(1, 'Annette'))
    expect(h.remove.notice.get()).toEqual(deleted)
    expect(h.remove.canSubmit.get()).toBe(false)

    // Gone and changed together: gone wins.
    h.remove.close()
    h.remove.open('2')
    h.put('2', row(9, 'Robert'))
    expect(h.remove.notice.get()).toEqual(deleted)
  })

  it.each([
    { notice: 'deleted', away: undefined },
    { notice: 'conflict', away: row(1, 'Anna') },
  ])(
    'keeps the button off after $notice when the target comes back, until reopened',
    async ({ away }) => {
      const h = harness()
      h.remove.open('1')

      h.put('1', away)
      h.put('1', row(1, 'Ann'))
      expect(h.remove.notice.get()).not.toBeNull()
      expect(h.remove.submitAvailable.get()).toBe(false)
      await h.submit()
      expect(h.run).not.toHaveBeenCalled()

      h.remove.close()
      h.remove.open('1')
      expect(h.remove.notice.get()).toBeNull()
      expect(h.remove.canSubmit.get()).toBe(true)
    },
  )

  it('holds its target through the echo of its own deletion and closes only on success', async () => {
    const h = harness()
    h.remove.open('1')

    const pending = h.submit()
    expect(h.sent).toEqual([{ id: 1, name: 'Ann' }])
    expect(h.remove.saving.get()).toBe(true)
    expect(h.remove.submitAvailable.get()).toBe(true)
    expect(h.remove.canSubmit.get()).toBe(false)

    // Locked while in flight: close, another opening and a second submit do nothing.
    h.remove.close()
    expect(h.remove.open('2')).toBe(false)
    await h.submit()
    expect(h.sent).toHaveLength(1)

    // The echo of the window's own deletion comes before `::success`.
    h.put('1', undefined)
    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.submitAvailable.get()).toBe(true)
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.target.get()).toEqual({ id: 1, name: 'Ann' })

    h.replies[0]!.succeed()
    await pending
    expect(h.remove.openState.get()).toBe(false)
    expect(h.remove.saving.get()).toBe(false)
    expect(h.remove.target.get()).toBeNull()
    expect(h.remove.notice.get()).toBeNull()
    expect(h.source.close).toHaveBeenCalledTimes(1)
  })

  it('watches its target again after a refusal', async () => {
    const h = harness()
    h.remove.open('1')

    // Alive after the refusal: the window stays open and can send again.
    const first = h.submit()
    h.replies[0]!.refuse()
    await first
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.saving.get()).toBe(false)
    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.canSubmit.get()).toBe(true)

    // Changed during the request: the refusal shows it.
    const second = h.submit()
    h.put('1', row(1, 'Anna'))
    expect(h.remove.notice.get()).toBeNull()
    h.replies[1]!.refuse()
    await second
    expect(h.remove.notice.get()).toEqual(conflict)

    // Gone during the request: the refusal shows it.
    h.remove.close()
    h.remove.open('2')
    const third = h.submit()
    h.put('2', undefined)
    expect(h.remove.notice.get()).toBeNull()
    h.replies[2]!.refuse()
    await third
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.notice.get()).toEqual(deleted)
    expect(h.remove.submitAvailable.get()).toBe(false)
  })

  it('releases its request and watches again if the send throws', async () => {
    const h = harness()
    h.remove.open('1')

    await expect(
      h.remove.submit(() => {
        throw new Error('Dispatch failed')
      }, h.run),
    ).rejects.toThrow('Dispatch failed')
    expect(h.remove.saving.get()).toBe(false)
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.canSubmit.get()).toBe(true)
  })

  it.each([true, false])(
    'lets a late reply (success %s) of an earlier opening move nothing in the current one',
    async (success) => {
      const h = harness()
      h.remove.open('1')
      const old = h.submit()

      h.remove.dispose()
      h.remove.start()
      h.remove.open('2')
      const fresh = h.submit()

      if (success) h.replies[0]!.succeed()
      else h.replies[0]!.refuse()
      await old
      expect(h.remove.openState.get()).toBe(true)
      expect(h.remove.target.get()?.id).toBe(2)
      expect(h.remove.saving.get()).toBe(true)

      h.put('2', undefined)
      expect(h.remove.notice.get()).toBeNull()

      h.replies[1]!.succeed()
      await fresh
      expect(h.remove.openState.get()).toBe(false)
    },
  )

  it('closes on a new page, even during its own deletion, and ignores the late reply', async () => {
    const h = harness()
    h.remove.open('1')
    const pending = h.submit()

    h.page.set('other rules')
    expect(h.remove.openState.get()).toBe(false)
    expect(h.remove.saving.get()).toBe(false)
    expect(h.remove.target.get()).toBeNull()
    expect(h.source.close).toHaveBeenCalledTimes(1)

    h.replies[0]!.succeed()
    await pending
    expect(h.remove.openState.get()).toBe(false)
    expect(h.remove.open('1')).toBe(true)
  })

  it('closes on a page turn, even during its own deletion, and the late replies move nothing', async () => {
    const h = harness()
    h.remove.open('1')
    const refused = h.submit()

    turnThePage()
    expect(h.remove.openState.get()).toBe(false)
    expect(h.remove.saving.get()).toBe(false)
    expect(h.remove.target.get()).toBeNull()
    expect(h.source.close).toHaveBeenCalledTimes(1)

    expect(h.remove.open('2')).toBe(true)
    const succeeded = h.submit()
    turnThePage('session')
    expect(h.remove.openState.get()).toBe(false)

    expect(h.remove.open('1')).toBe(true)
    h.replies[0]!.refuse()
    h.replies[1]!.succeed()
    await refused
    await succeeded
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.saving.get()).toBe(false)
    expect(h.remove.target.get()).toEqual({ id: 1, name: 'Ann' })
  })

  it('closes on start a window whose page turned while it was not watching', () => {
    const h = harness()
    h.remove.dispose()
    h.remove.open('1')
    turnThePage()
    expect(h.remove.submitAvailable.get()).toBe(false)
    h.remove.start()
    expect(h.remove.openState.get()).toBe(false)
  })

  it('closes on start a window whose page changed while it was not watching', () => {
    const h = harness()
    h.remove.dispose()
    h.remove.open('1')
    h.remove.start()
    h.remove.start()
    expect(h.remove.openState.get()).toBe(true)

    h.remove.dispose()
    h.remove.open('1')
    h.page.set('other rules')
    expect(h.remove.submitAvailable.get()).toBe(false)
    h.remove.start()
    expect(h.remove.openState.get()).toBe(false)
  })

  it('does not judge while the source is not ready, and judges once it is', () => {
    const h = harness()
    h.remove.open('1')

    h.ready.set(false)
    expect(h.remove.submitAvailable.get()).toBe(false)
    h.put('1', undefined)
    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.openState.get()).toBe(true)

    h.put('1', row(1, 'Ann'))
    h.ready.set(true)
    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.canSubmit.get()).toBe(true)

    h.ready.set(false)
    h.put('1', undefined)
    h.ready.set(true)
    expect(h.remove.notice.get()).toEqual(deleted)
  })

  it('keeps the button of its own deletion while the source reloads', async () => {
    const h = harness()
    h.remove.open('1')
    const pending = h.submit()

    h.ready.set(false)
    expect(h.remove.submitAvailable.get()).toBe(true)

    h.ready.set(true)
    h.replies[0]!.succeed()
    await pending
    expect(h.remove.openState.get()).toBe(false)
  })
})
