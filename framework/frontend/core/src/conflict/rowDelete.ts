// The confirmation of a deletion: the one machine every delete window over a
// live target is (docs/agents/frontend/rules-and-violations.md, section E, "A
// deletion's target goes away while its confirmation is open"). It holds what
// each such window used to write by hand: the target taken from a source on
// open and the snapshot of what the body names, the watch over the live target
// — gone, replaced or no longer offering deletion reads "deleted", a change to
// what the body named reads "conflict", "deleted" outranks "conflict" and a
// notice stays until the window closes — the window's own deletion in flight
// holding its target through the echo that comes before `::success`, the verdict
// the red button's look reads and the verdict its submit reads, and the opening
// a late reply belongs to. A page change closes the window, its own deletion in
// flight included: a turn of the page-turn counter, like a new value of the
// page option. A window's own part — where its target comes from, what its
// body names, its words, its action — comes in as options and as the send. It
// merges nothing: an edit window takes createHilosRowEdit.
//
// Core signals only (state/signal.ts): the three view layers mirror them
// through their own bridge and keep the markup, nothing else.

import { type ActionHandle } from '../connection/actionLifecycle.js'
import { hilosPageTurn } from '../routing/pageTurn.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
  type Unsubscribe,
} from '../state/signal.js'
import {
  type HilosActionRun,
  type HilosRowEditSource,
} from './rowEditSession.js'

/** The one line a delete window says about its target, and its kind. */
export interface HilosRowDeleteNotice {
  /** `deleted` when the target is gone, `conflict` when what the body named changed. */
  readonly kind: 'deleted' | 'conflict'
  /** The window's own words for it. */
  readonly text: string
}

/** What a delete window hands the machine: its source, its snapshot, its checks and its words. */
export interface HilosRowDeleteOptions<R, T> {
  /** Where the target comes from, and how it reads live while the window is open. */
  readonly source: HilosRowEditSource<R>
  /**
   * What the body will name to the person — the snapshot taken on open.
   *
   * @param row The fresh row the window opens on.
   */
  readonly capture: (row: R) => T
  /**
   * Whether the live row is still the target the window opened on, and not
   * another row standing under its key; true by default. False reads "deleted".
   *
   * @param opened The snapshot taken on open.
   * @param live The row as it stands now.
   */
  readonly sameTarget?: (opened: T, live: R) => boolean
  /**
   * Whether what the body named on open still stands; false reads "conflict".
   * A reset has none: its body follows the live value, so an edit does not
   * disable it.
   *
   * @param opened The snapshot taken on open.
   * @param live The row as it stands now.
   */
  readonly unchanged?: (opened: T, live: R) => boolean
  /**
   * Whether the target still offers deletion; true by default. A target that
   * does not is not opened on, and one that stops reads "deleted".
   *
   * @param live The row as it stands now.
   */
  readonly offered?: (live: R) => boolean
  /**
   * Whether the source can be read now — false while the page state reloads.
   * While false the window does not open, does not judge its target, and its
   * red button is off unless its own deletion is in flight; true by default.
   */
  readonly ready?: ReadonlySignal<boolean>
  /**
   * The page the window belongs to: a new value closes the window. A turn of
   * the page-turn counter closes it as well, with or without this.
   */
  readonly page?: ReadonlySignal<unknown>
  /** The window's words: `deleted` for a gone target, `changed` for a changed one. */
  readonly words: { readonly deleted: string; readonly changed?: string }
}

/** One delete confirmation over one live target: its state as signals, its moves as methods. */
export interface HilosRowDelete<T> {
  /** Whether the window is open. */
  readonly openState: ReadonlySignal<boolean>
  /** The snapshot the body names; null while the window is closed. */
  readonly target: ReadonlySignal<T | null>
  /** True while the window's own deletion is in flight. */
  readonly saving: ReadonlySignal<boolean>
  /**
   * Fit to submit regardless of a request in flight: the red button's look. It
   * stays true while the window's own deletion is in flight, through the echo
   * of that deletion.
   */
  readonly submitAvailable: ReadonlySignal<boolean>
  /** Fit to submit with no request in flight: the submit handler's guard. */
  readonly canSubmit: ReadonlySignal<boolean>
  /** Why the red button is off, or null while there is nothing to say. */
  readonly notice: ReadonlySignal<HilosRowDeleteNotice | null>
  /** Watch the page, the page turns and the target — on mount of the view. */
  start(): void
  /**
   * Open on a fresh target; an open window closes first. Nothing opens while a
   * deletion is in flight, while the source is not ready, or on a target the
   * source does not give or that does not offer deletion.
   *
   * @param key The target's key, for a source that holds many rows.
   * @returns Whether the window opened.
   */
  open(key?: string): boolean
  /**
   * Send the deletion of the captured target when the window can submit. The
   * success closes the window; after a refusal it watches the target again. A
   * reply that belongs to an earlier opening closes and changes nothing.
   *
   * @param send Dispatch the window's own action for the captured target.
   * @param run The view layer's runner of the tracked action.
   */
  submit(send: (target: T) => ActionHandle, run: HilosActionRun): Promise<void>
  /** Close the window and let the target go; nothing closes during the window's own deletion. */
  close(): void
  /** Stop watching and close — on unmount of the view. */
  dispose(): void
}

/**
 * Create one delete confirmation over a source of targets.
 *
 * @param options What is the window's own.
 */
export function createHilosRowDelete<R, T>(
  options: HilosRowDeleteOptions<R, T>,
): HilosRowDelete<T> {
  const { source, capture, words } = options
  const unchanged = options.unchanged
  if (unchanged !== undefined && words.changed === undefined) {
    throw new Error(
      'A delete window that judges a change to its target owes words.changed',
    )
  }
  const sameTarget = options.sameTarget ?? (() => true)
  const offered = options.offered ?? (() => true)
  const ready = options.ready ?? createSignal(true)
  const page = options.page ?? createSignal<unknown>(undefined)
  const openState = createSignal(false)
  const target = createSignal<T | null>(null)
  const saving = createSignal(false)
  const notice = createSignal<HilosRowDeleteNotice | null>(null)
  // The page and the page turn the window opened on, and the number of the
  // opening a reply belongs to.
  let openedPage: unknown
  let openedTurn = 0
  let generation = 0
  let teardown: Unsubscribe[] = []

  const submitAvailable = computedSignal(() => {
    const captured = target.get()
    if (
      !openState.get() ||
      captured === null ||
      page.get() !== openedPage ||
      hilosPageTurn.get().count !== openedTurn ||
      notice.get() !== null
    ) {
      return false
    }
    // The window's own deletion holds its target: the echo is not judged.
    if (saving.get()) return true
    if (!ready.get()) return false
    const live = source.live.get()

    return (
      live !== undefined &&
      sameTarget(captured, live) &&
      offered(live) &&
      (unchanged?.(captured, live) ?? true)
    )
  })
  const canSubmit = computedSignal(() => submitAvailable.get() && !saving.get())

  function reset(): void {
    generation++
    openedPage = undefined
    const held = openState.get()
    openState.set(false)
    target.set(null)
    saving.set(false)
    notice.set(null)
    if (held) source.close()
  }

  function observe(): void {
    const captured = target.get()
    if (!openState.get() || captured === null || saving.get()) return
    if (!ready.get()) return
    const live = source.live.get()
    if (live === undefined || !sameTarget(captured, live) || !offered(live)) {
      notice.set({ kind: 'deleted', text: words.deleted })
    } else if (
      unchanged !== undefined &&
      !unchanged(captured, live) &&
      notice.get()?.kind !== 'deleted'
    ) {
      notice.set({ kind: 'conflict', text: words.changed! })
    }
  }

  return {
    openState,
    target,
    saving,
    submitAvailable,
    canSubmit,
    notice,
    start() {
      if (teardown.length > 0) return
      if (
        openState.get() &&
        (page.get() !== openedPage || hilosPageTurn.get().count !== openedTurn)
      ) {
        reset()
      }
      observe()
      teardown = [
        subscribeSignal(page, reset),
        subscribeSignal(hilosPageTurn, reset),
        subscribeSignal(ready, observe),
        subscribeSignal(source.live, observe),
      ]
    },
    open(key) {
      if (saving.get()) return false
      reset()
      if (!ready.get()) return false
      const fresh = source.open(key)
      if (fresh === null) return false
      if (!offered(fresh)) {
        source.close()
        return false
      }
      openedPage = page.get()
      openedTurn = hilosPageTurn.get().count
      target.set(capture(fresh))
      openState.set(true)

      return true
    },
    async submit(send, run) {
      if (!canSubmit.get()) return
      const captured = target.get()!
      const attempt = generation
      saving.set(true)
      try {
        const success = await run(send(captured))
        if (generation === attempt && success) reset()
      } finally {
        // A late reply must not close or change a replacement window; after a
        // refusal the window watches its target again.
        if (generation === attempt) {
          saving.set(false)
          observe()
        }
      }
    },
    close() {
      if (!saving.get()) reset()
    },
    dispose() {
      for (const off of teardown.splice(0)) off()
      reset()
    },
  }
}
