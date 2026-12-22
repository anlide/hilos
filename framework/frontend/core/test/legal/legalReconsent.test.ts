import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  ActionError,
  type ActionLifecycle,
} from '../../src/connection/actionLifecycle.js'
import {
  bindLegalReconsent,
  closeLegalReconsent,
  createHilosLegalReconsentPreview,
  createHilosLegalReconsentStore,
  describeHilosLegalReconsentAccepted,
  describeHilosLegalReconsentAddress,
  describeHilosLegalReconsentChange,
  describeHilosLegalReconsentPlate,
  describeHilosLegalReconsentRefusal,
  formatHilosLegalReconsentBadge,
  hilosFrozenScreen,
  hilosLegalDaysLeft,
  hilosLegalReconsent,
  hilosLegalReconsentDue,
  hilosLegalReconsentOpen,
  hilosLegalReconsentPerson,
  hilosLegalReconsentSections,
  LEGAL_RECONSENT_COPY,
  legalReconsentContentSchema,
  legalReconsentPreviewSchema,
  openLegalReconsent,
  type HilosLegalReconsentContent,
} from '../../src/legal/legalReconsent.js'
import { createModalController } from '../../src/primitives/modal.js'
import { type HilosRouter } from '../../src/routing/HilosRouter.js'
import { bindPageTurn } from '../../src/routing/pageTurn.js'
import { bindSessionScope } from '../../src/session/sessionScope.js'
import { applyServerTime } from '../../src/session/serverClock.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { subscribeSignal } from '../../src/state/signal.js'
import { hilosToasts } from '../../src/state/toasts.js'
import {
  type HilosConnection,
  type ProjectSignal,
} from '../../src/base/index.js'
import { change, clause, current, first } from './fixtures.js'

/** One day, in ms. */
const DAY_MS = 86_400_000

/** The midnight 1 November 2026 starts at, UTC. */
const NOVEMBER_FIRST = Date.UTC(2026, 10, 1)

/** A connection double replaying handshake responses into the session scope. */
function fakeConnection() {
  const listeners: Array<(signal: ProjectSignal) => void> = []

  return {
    on(event: string, listener: (payload: never) => void): () => void {
      if (event === 'projectSignal') {
        listeners.push(listener as (signal: ProjectSignal) => void)
      }

      return () => {}
    },
    handshake(payload: Record<string, unknown>): void {
      const signal = {
        kind: 'project',
        type: 'handshake_response',
        data: payload,
        envelope: {},
      } as unknown as ProjectSignal
      for (const listener of listeners) {
        listener(signal)
      }
    },
  }
}

/**
 * A standing as the wire carries it.
 *
 * @param facts The facts that differ from a plain account.
 */
function standing(facts: Record<string, unknown> = {}) {
  return {
    shown: 'none',
    blocked: false,
    frozen: false,
    deletionEffectiveAt: null,
    deletionGraceDays: null,
    lapsed: [],
    window: [],
    mergedInto: null,
    mergedIntoName: null,
    ...facts,
  }
}

/** Terms inside their window until 10 November. */
const IN_WINDOW = { window: [{ document: 'terms', deadline: '2026-11-10' }] }

/**
 * A handshake of Bob's session, or of an anonymous one.
 *
 * @param accountStanding The standing the handshake stamps, or null for nobody.
 * @param impersonatedBy Whether Ada stands behind the session.
 */
function handshake(
  accountStanding: Record<string, unknown> | null,
  impersonatedBy = false,
) {
  return {
    data: { accountStanding },
    entities: {
      currentUser: accountStanding === null ? null : { id: 2, name: 'Bob' },
      impersonatedBy: impersonatedBy ? { id: 1, name: 'Ada' } : null,
    },
  }
}

/**
 * The content reply of a person holding the first terms.
 *
 * @param refusal What a refusal after the deadline does.
 * @param identifier The person's confirmed address, or null when absent.
 */
function content(
  refusal: 'freeze' | 'remind' = 'freeze',
  identifier: string | null = 'maria@example.com',
): HilosLegalReconsentContent {
  return {
    refusal,
    identifier,
    documents: [
      {
        document: 'terms',
        standing: 'window',
        deadline: '2026-11-10',
        held: first,
        current,
        changes: [change],
        clauses: [clause],
      },
    ],
  }
}

/** Boot a session scope and the screen's binding over an answering lifecycle. */
function bind(
  dispatch = vi.fn(() => ({ done: Promise.resolve({ reply: content() }) })),
) {
  const connection = fakeConnection()
  const scopes = new ScopeManager()
  bindSessionScope(connection as unknown as HilosConnection, scopes)
  const unbind = bindLegalReconsent(scopes, {
    dispatch,
  } as unknown as ActionLifecycle)

  return { connection, scopes, dispatch, unbind }
}

describe('the re-consent window rises on a sign-in only (HIL-500)', () => {
  let unbind: (() => void) | undefined

  afterEach(() => {
    unbind?.()
    unbind = undefined
  })

  it('stays down on the first frame of a tab opened on a live sign-in', () => {
    const booted = bind()
    unbind = booted.unbind

    booted.connection.handshake(handshake(standing(IN_WINDOW)))

    expect(hilosLegalReconsentOpen.get()).toBe(false)
    expect(hilosLegalReconsentDue.get()).toEqual({
      nearestDeadline: '2026-11-10',
    })
    expect(hilosLegalReconsentPerson.get()).toEqual({
      name: 'Bob',
      impersonated: false,
    })
  })

  it('opens and reads its content when an anonymous tab signs in with something due', async () => {
    const booted = bind()
    unbind = booted.unbind
    booted.connection.handshake(handshake(null))

    booted.connection.handshake(handshake(standing(IN_WINDOW)))

    expect(hilosLegalReconsentOpen.get()).toBe(true)
    expect(booted.dispatch).toHaveBeenCalledWith(
      'hilos_legal_reconsent',
      {},
      { replySchema: legalReconsentContentSchema },
    )
    await vi.waitFor(() =>
      expect(hilosLegalReconsent.content.get()).not.toBeNull(),
    )
  })

  it('stands through the page turn of the sign-in that raised it, and a leave closes it as Later', async () => {
    const booted = bind()
    const leaves: Array<() => void> = []
    const router = {
      onLeave(listener: () => void) {
        leaves.push(listener)
        return () => {}
      },
    } as unknown as HilosRouter
    const stopTurns = bindPageTurn(
      router,
      booted.scopes,
      booted.connection as unknown as HilosConnection,
    )
    // The window as a view mounts it: closing is "Later", and the dialog starts
    // following the page turns once the view has rendered it open.
    const modal = createModalController({ onClose: closeLegalReconsent })
    const stopView = subscribeSignal(hilosLegalReconsentOpen, (open) => {
      if (open) queueMicrotask(() => modal.reset())
      else modal.release()
    })
    unbind = () => {
      stopView()
      modal.release()
      stopTurns()
      booted.unbind()
    }
    booted.connection.handshake(handshake(null))

    booted.connection.handshake(handshake(standing(IN_WINDOW)))
    await Promise.resolve()

    expect(hilosLegalReconsentOpen.get()).toBe(true)

    for (const leave of leaves) leave()

    expect(hilosLegalReconsentOpen.get()).toBe(false)
    expect(hilosLegalReconsentDue.get()).toEqual({
      nearestDeadline: '2026-11-10',
    })
    expect(booted.dispatch).toHaveBeenCalledTimes(1)
  })

  it('stays down on a sign-in with nothing due', () => {
    const booted = bind()
    unbind = booted.unbind
    booted.connection.handshake(handshake(null))

    booted.connection.handshake(handshake(standing()))

    expect(hilosLegalReconsentOpen.get()).toBe(false)
    expect(hilosLegalReconsentDue.get()).toBeNull()
  })

  it('treats a takeover starting as no entrance and hides the reminder under it', () => {
    const booted = bind()
    unbind = booted.unbind
    booted.connection.handshake(handshake(standing()))

    booted.connection.handshake(handshake(standing(IN_WINDOW), true))

    expect(hilosLegalReconsentOpen.get()).toBe(false)
    expect(hilosLegalReconsentDue.get()).toBeNull()
    expect(hilosLegalReconsentPerson.get()?.impersonated).toBe(true)
  })

  it('closes when a frame says nothing is left to decide', () => {
    const booted = bind()
    unbind = booted.unbind
    booted.connection.handshake(handshake(null))
    booted.connection.handshake(handshake(standing(IN_WINDOW)))
    expect(hilosLegalReconsentOpen.get()).toBe(true)

    booted.connection.handshake(handshake(standing()))

    expect(hilosLegalReconsentOpen.get()).toBe(false)
  })

  it('gives way to the freeze screen when the deadline passes under it', () => {
    const booted = bind()
    unbind = booted.unbind
    booted.connection.handshake(handshake(null))
    booted.connection.handshake(handshake(standing(IN_WINDOW)))

    const lapsed = [{ document: 'terms', deadline: '2026-11-10' }]
    booted.connection.handshake(
      handshake(standing({ shown: 'frozen', frozen: true, lapsed })),
    )

    expect(hilosLegalReconsentOpen.get()).toBe(false)
    expect(hilosFrozenScreen.get()).toBe(true)
    expect(hilosLegalReconsentDue.get()).toBeNull()
  })

  it('opens from the header reminder and closes on Later', () => {
    const booted = bind()
    unbind = booted.unbind
    booted.connection.handshake(handshake(standing(IN_WINDOW)))

    openLegalReconsent()
    expect(hilosLegalReconsentOpen.get()).toBe(true)
    closeLegalReconsent()

    expect(hilosLegalReconsentOpen.get()).toBe(false)
    expect(hilosLegalReconsentDue.get()).not.toBeNull()
  })
})

describe('the header reminder (HIL-500)', () => {
  let unbind: (() => void) | undefined

  afterEach(() => {
    unbind?.()
    unbind = undefined
  })

  it('stands for a lapsed document under remind, with no deadline to count', () => {
    const booted = bind()
    unbind = booted.unbind

    const lapsed = [{ document: 'terms', deadline: '2026-09-01' }]
    booted.connection.handshake(handshake(standing({ lapsed })))

    expect(hilosLegalReconsentDue.get()).toEqual({ nearestDeadline: null })
    expect(hilosFrozenScreen.get()).toBe(false)
  })

  it('stands down for a frozen and for a blocked person', () => {
    const booted = bind()
    unbind = booted.unbind
    const lapsed = [{ document: 'terms', deadline: '2026-09-01' }]

    booted.connection.handshake(
      handshake(standing({ ...IN_WINDOW, frozen: true, lapsed })),
    )
    expect(hilosLegalReconsentDue.get()).toBeNull()
    expect(hilosFrozenScreen.get()).toBe(true)

    booted.connection.handshake(
      handshake(
        standing({ ...IN_WINDOW, blocked: true, frozen: true, lapsed }),
      ),
    )
    expect(hilosLegalReconsentDue.get()).toBeNull()
    expect(hilosFrozenScreen.get()).toBe(false)
  })

  it('names the nearest deadline still ahead', () => {
    const booted = bind()
    unbind = booted.unbind

    booted.connection.handshake(
      handshake(
        standing({
          window: [
            { document: 'terms', deadline: '2026-12-01' },
            { document: 'privacy', deadline: '2026-11-10' },
          ],
        }),
      ),
    )

    expect(hilosLegalReconsentDue.get()).toEqual({
      nearestDeadline: '2026-11-10',
    })
  })

  it('counts whole days up to the deadline and never below one', () => {
    const due = { nearestDeadline: '2026-11-10' }
    expect(formatHilosLegalReconsentBadge(due, NOVEMBER_FIRST)).toBe(
      'The terms have changed — 9 days left to decide',
    )
    expect(
      formatHilosLegalReconsentBadge(due, NOVEMBER_FIRST + 9 * DAY_MS - 1),
    ).toBe('The terms have changed — 1 day left to decide')
    expect(
      formatHilosLegalReconsentBadge(due, NOVEMBER_FIRST + 20 * DAY_MS),
    ).toBe('The terms have changed — 1 day left to decide')
    expect(
      formatHilosLegalReconsentBadge({ nearestDeadline: null }, NOVEMBER_FIRST),
    ).toBe('The terms have changed — please review them')
  })

  it.each([
    ['2026-11-10', 9],
    ['2026-12-16', 45],
  ] as const)(
    'keeps the uncapped deadline rounding for %s',
    (deadline, days) => {
      vi.useFakeTimers()
      vi.setSystemTime(NOVEMBER_FIRST)
      try {
        applyServerTime(Date.now())
        expect(hilosLegalDaysLeft(deadline, Date.now())).toBe(days)

        applyServerTime(Date.now() - 300)
        expect(hilosLegalDaysLeft(deadline, Date.now())).toBe(days + 1)
        expect(
          formatHilosLegalReconsentBadge(
            { nearestDeadline: deadline },
            Date.now(),
          ),
        ).toBe(`The terms have changed — ${days + 1} days left to decide`)
        expect(hilosLegalDaysLeft(deadline, Date.now() + DAY_MS)).toBe(days)
        expect(
          hilosLegalDaysLeft(deadline, Date.now() + (days + 1) * DAY_MS),
        ).toBe(1)
      } finally {
        applyServerTime(Date.now())
        vi.useRealTimers()
      }
    },
  )
})

describe('the screen content (HIL-500)', () => {
  it('reads both reply shapes and refuses a standing it does not know', () => {
    expect(legalReconsentContentSchema.safeParse(content()).success).toBe(true)
    const withoutIdentifier: Record<string, unknown> = { ...content() }
    delete withoutIdentifier.identifier
    expect(
      legalReconsentContentSchema.safeParse(withoutIdentifier).success,
    ).toBe(false)
    expect(
      legalReconsentContentSchema.safeParse({ ...content(), identifier: null })
        .success,
    ).toBe(true)
    expect(
      legalReconsentContentSchema.safeParse({
        ...content(),
        documents: [{ ...content().documents[0], standing: 'covered' }],
      }).success,
    ).toBe(false)
    const preview = {
      document: 'privacy',
      standing: null,
      deadline: null,
      held: null,
      current: first,
      changes: [],
      clauses: [clause],
    }
    expect(legalReconsentPreviewSchema.safeParse(preview).success).toBe(true)
    expect(
      hilosLegalReconsentSections(legalReconsentPreviewSchema.parse(preview)),
    ).toHaveLength(1)
  })

  it('describes the person address when present or resolves to null', () => {
    expect(describeHilosLegalReconsentAddress(content())).toBe(
      'maria@example.com',
    )
    expect(describeHilosLegalReconsentAddress(null)).toBeNull()
    const preview = {
      document: 'privacy' as const,
      standing: null,
      deadline: null,
      held: null,
      current: first,
      changes: [],
      clauses: [clause],
    }
    expect(describeHilosLegalReconsentAddress(preview)).toBeNull()
    expect(
      describeHilosLegalReconsentAddress(content('freeze', null)),
    ).toBeNull()
  })

  it('describes the plates of the window, the freeze and the preview', () => {
    const [section] = content().documents
    expect(
      describeHilosLegalReconsentPlate(section!, 'window', NOVEMBER_FIRST),
    ).toMatchObject({
      tone: 'warning',
      text: '9 days left',
      detail: 'until 10.11.2026',
    })
    const lapsed = { ...section!, standing: 'lapsed' as const }
    expect(
      describeHilosLegalReconsentPlate(lapsed, 'window', NOVEMBER_FIRST),
    ).toMatchObject({
      tone: 'secondary',
      text: 'deadline passed 10.11.2026',
    })
    expect(
      describeHilosLegalReconsentPlate(lapsed, 'frozen', NOVEMBER_FIRST),
    ).toMatchObject({
      tone: 'info',
      icon: 'bi-snow',
      text: 'account frozen · deadline passed 10.11.2026',
    })
    const substantial = { ...current, significance: 'substantial' as const }
    expect(
      describeHilosLegalReconsentPlate(
        { ...lapsed, deadline: substantial.effectiveOn, current: substantial },
        'preview',
        NOVEMBER_FIRST,
      ),
    ).toMatchObject({ text: 'No window · in force since 27.09.2026' })
    expect(
      describeHilosLegalReconsentPlate(
        { ...section!, current: { ...substantial, effectiveOn: '2026-11-10' } },
        'preview',
        NOVEMBER_FIRST,
      ),
    ).toMatchObject({ text: '9 days left · until 10.11.2026' })
    expect(
      describeHilosLegalReconsentPlate(section!, 'preview', NOVEMBER_FIRST),
    ).toMatchObject({ text: 'Editorial · nobody is asked to accept it' })
    expect(
      describeHilosLegalReconsentPlate(
        { ...section!, held: null, standing: null },
        'preview',
        NOVEMBER_FIRST,
      ),
    ).toBeNull()
    const expiredDeadline = '2026-10-10'
    expect(
      describeHilosLegalReconsentPlate(
        {
          ...lapsed,
          deadline: expiredDeadline,
          current: { ...substantial, effectiveOn: expiredDeadline },
        },
        'preview',
        NOVEMBER_FIRST,
      ),
    ).toMatchObject({ text: 'deadline passed 10.10.2026' })
  })

  it('says what the person accepted and what changed since', () => {
    const [section] = content().documents
    expect(describeHilosLegalReconsentAccepted(section!)).toBe(
      'You accepted the revision of 17.09.2026. Since then 1 clause changed — the rest is as before.',
    )
    expect(
      describeHilosLegalReconsentAccepted({ ...section!, changes: [] }),
    ).toContain('Since then 0 clauses changed')
    expect(describeHilosLegalReconsentChange(change)).toEqual({
      clauseKey: 'standard.retention',
      icon: 'bi-clock-history',
      statement: 'Project retention',
      kind: 'Changed',
      before: 'Wording changed',
    })
    expect(
      describeHilosLegalReconsentChange({
        ...change,
        before: { ...clause, statement: 'Kept for a year' },
      }).before,
    ).toBe('Before: Kept for a year')
    expect(
      describeHilosLegalReconsentChange({
        ...change,
        kind: 'removed',
        after: null,
      }),
    ).toMatchObject({
      kind: 'Removed',
      statement: 'Project retention',
      before: null,
    })
  })

  it('words the refusal step by the setting', () => {
    expect(describeHilosLegalReconsentRefusal(content('freeze'))).toBe(
      'After 10.11.2026 you will not be able to use the product until you accept. Sign-in, your data and its export stay.',
    )
    expect(describeHilosLegalReconsentRefusal(content('remind'))).toBe(
      'Nothing changes: this reminder will keep coming back.',
    )
  })
})

describe('the acceptance (HIL-500)', () => {
  it('preserves a server refusal while reading the current terms', async () => {
    const dispatch = vi.fn(() => ({
      done: Promise.reject(
        new ActionError(
          'hilos_legal_reconsent',
          'fail',
          'These revisions are temporarily unavailable.',
        ),
      ),
    }))
    const store = createHilosLegalReconsentStore({
      actions: { dispatch } as unknown as ActionLifecycle,
    })
    await store.load()
    expect(store.error.get()).toBe(
      'These revisions are temporarily unavailable.',
    )
    expect(store.content.get()).toBeNull()
    expect(store.loading.get()).toBe(false)
  })

  it('sends the revisions in force of every document shown and reports success', async () => {
    const onAccepted = vi.fn()
    const dispatch = vi.fn((action: string) => ({
      done: Promise.resolve(
        action === 'hilos_legal_reconsent' ? { reply: content() } : {},
      ),
    }))
    const store = createHilosLegalReconsentStore(
      { actions: { dispatch } as unknown as ActionLifecycle },
      { onAccepted },
    )
    await store.load()

    expect(await store.accept()).toBe(true)

    expect(dispatch).toHaveBeenLastCalledWith('hilos_legal_accept', {
      acceptedRevisions: { terms: current.revisionId },
    })
    expect(onAccepted).toHaveBeenCalledOnce()
    expect(store.busy.get()).toBe(false)
  })

  it('shows the refusal and reads the content again when the terms moved', async () => {
    const refusal = new ActionError(
      'hilos_legal_accept',
      'fail',
      'The terms were updated while you were reading. Review the differences and accept again.',
    )
    const dispatch = vi
      .fn()
      .mockReturnValueOnce({ done: Promise.resolve({ reply: content() }) })
      .mockReturnValueOnce({ done: Promise.reject(refusal) })
      .mockReturnValueOnce({ done: Promise.resolve({ reply: content() }) })
    const store = createHilosLegalReconsentStore({
      actions: { dispatch } as unknown as ActionLifecycle,
    })
    await store.load()
    store.show({ kind: 'refuse' })

    expect(await store.accept()).toBe(false)

    expect(store.error.get()).toBe(
      'The terms were updated while you were reading. Review the differences and accept again.',
    )
    expect(dispatch).toHaveBeenCalledTimes(3)
    expect(store.content.get()).not.toBeNull()
    expect(store.view.get()).toEqual({ kind: 'changes' })
    expect(store.busy.get()).toBe(false)
  })

  it('refuses to accept before anything was read', async () => {
    const dispatch = vi.fn()
    const store = createHilosLegalReconsentStore({
      actions: { dispatch } as unknown as ActionLifecycle,
    })

    expect(await store.accept()).toBe(false)
    expect(dispatch).not.toHaveBeenCalled()
  })

  it('drops a read that answers after the screen was reset', async () => {
    let answer!: (value: { reply: HilosLegalReconsentContent }) => void
    const dispatch = vi.fn(() => ({
      done: new Promise((resolve) => {
        answer = resolve
      }),
    }))
    const store = createHilosLegalReconsentStore({
      actions: { dispatch } as unknown as ActionLifecycle,
    })
    const read = store.load()
    store.reset()
    answer({ reply: content() })
    await read

    expect(store.content.get()).toBeNull()
    expect(store.loading.get()).toBe(false)
  })

  it('reports a failed read with its own words', async () => {
    const dispatch = vi.fn(() => ({ done: Promise.reject(new Error('gone')) }))
    const store = createHilosLegalReconsentStore({
      actions: { dispatch } as unknown as ActionLifecycle,
    })

    await store.load()

    expect(store.error.get()).toBe('The terms could not be loaded.')
  })
})

describe.each(['read', 'preview'] as const)(
  're-consent %s load failures',
  (kind) => {
    /** Drive either existing read surface through the same failure scenarios. */
    function setupLoad(dispatch: ReturnType<typeof vi.fn>) {
      const context = { actions: { dispatch } as unknown as ActionLifecycle }
      if (kind === 'read') {
        const store = createHilosLegalReconsentStore(context)
        return { ...store, open: store.load, close: store.reset }
      }
      const preview = createHilosLegalReconsentPreview(context)
      return { ...preview, open: () => preview.open('terms') }
    }

    it.each([
      'timeout',
      'disconnected',
      'invalid-reply',
      'exception',
      'missing',
    ] as const)('keeps the local fallback for %s', async (outcome) => {
      const dispatch = vi.fn(() => ({
        done:
          outcome === 'missing'
            ? Promise.resolve({})
            : Promise.reject(
                outcome === 'exception'
                  ? new Error('Internal exception detail')
                  : new ActionError(
                      'hilos_legal_reconsent',
                      outcome,
                      'Internal transport detail',
                    ),
              ),
      }))
      const store = setupLoad(dispatch)
      await store.open()
      expect(store.error.get()).toBe('The terms could not be loaded.')
      expect(store.loading.get()).toBe(false)
    })

    it.each([false, true])(
      'ignores an old refusal after closing, reopened=%s',
      async (reopened) => {
        let rejectOld!: (reason: unknown) => void
        const dispatch = vi
          .fn()
          .mockReturnValueOnce({
            done: new Promise((_, reject) => {
              rejectOld = reject
            }),
          })
          .mockReturnValueOnce({
            done: Promise.resolve({
              reply: kind === 'read' ? content() : content().documents[0],
            }),
          })
        const store = setupLoad(dispatch)
        const old = store.open()
        store.close()
        if (reopened) await store.open()
        rejectOld(
          new ActionError('hilos_legal_reconsent', 'fail', 'Old refusal'),
        )
        await old
        expect(store.error.get()).toBeNull()
        expect(store.loading.get()).toBe(false)
      },
    )
  },
)

describe('the acceptance guards (HIL-500)', () => {
  it('sends nothing when nothing is left to accept', async () => {
    const empty = { ...content(), documents: [] }
    const dispatch = vi.fn(() => ({ done: Promise.resolve({ reply: empty }) }))
    const store = createHilosLegalReconsentStore({
      actions: { dispatch } as unknown as ActionLifecycle,
    })
    await store.load()

    expect(await store.accept()).toBe(false)
    expect(dispatch).toHaveBeenCalledTimes(1)
  })

  describe('an acceptance whose screen closed before the answer (HIL-2657)', () => {
    afterEach(() => hilosToasts.clear())

    /** The toasts shown so far, by their words, severity and repeats. */
    function toasts(): {
      message: string
      severity: string
      repeats: number
    }[] {
      return hilosToasts.toasts.get().map(({ message, severity, repeats }) => ({
        message,
        severity,
        repeats,
      }))
    }

    /**
     * Read the screen and accept, leaving the acceptance's answer out.
     *
     * @returns The screen, its acceptance and the means to refuse it.
     */
    async function accepting(): Promise<{
      store: ReturnType<typeof createHilosLegalReconsentStore>
      dispatch: ReturnType<typeof vi.fn>
      acceptance: Promise<boolean>
      refuse: (reason: unknown) => void
    }> {
      let refuse!: (reason: unknown) => void
      const dispatch = vi
        .fn()
        .mockReturnValueOnce({ done: Promise.resolve({ reply: content() }) })
        .mockReturnValueOnce({
          done: new Promise((_, reject) => {
            refuse = reject
          }),
        })
        .mockReturnValueOnce({ done: Promise.resolve({ reply: content() }) })
      const store = createHilosLegalReconsentStore({
        actions: { dispatch } as unknown as ActionLifecycle,
      })
      await store.load()

      return { store, dispatch, acceptance: store.accept(), refuse }
    }

    it('leaves the screen closed and toasts the refusal in the words of its plate', async () => {
      const { store, dispatch, acceptance, refuse } = await accepting()
      store.reset()

      refuse(new ActionError('hilos_legal_accept', 'fail', 'Refused'))

      expect(await acceptance).toBe(false)
      expect(store.error.get()).toBeNull()
      expect(store.content.get()).toBeNull()
      expect(dispatch).toHaveBeenCalledTimes(2)
      expect(toasts()).toEqual([
        { message: 'Refused', severity: 'error', repeats: 1 },
      ])
    })

    it('toasts a refusal without words and leaves a reopened screen clean', async () => {
      const { store, acceptance, refuse } = await accepting()
      store.reset()
      await store.load()

      refuse(new Error('socket closed'))

      expect(await acceptance).toBe(false)
      expect(store.error.get()).toBeNull()
      expect(store.busy.get()).toBe(false)
      expect(store.content.get()).not.toBeNull()
      expect(toasts()).toEqual([
        {
          message: LEGAL_RECONSENT_COPY.loadFailed,
          severity: 'error',
          repeats: 1,
        },
      ])
    })

    it('keeps the refusal of the open screen in its plate, with no toast', async () => {
      const { store, acceptance, refuse } = await accepting()

      refuse(new ActionError('hilos_legal_accept', 'fail', 'Refused'))

      expect(await acceptance).toBe(false)
      expect(store.error.get()).toBe('Refused')
      expect(toasts()).toEqual([])
    })
  })

  it('keeps a new acceptance busy when an earlier window is accepted', async () => {
    let acceptOld!: () => void
    let acceptNew!: () => void
    const onAccepted = vi.fn()
    const dispatch = vi
      .fn()
      .mockReturnValueOnce({ done: Promise.resolve({ reply: content() }) })
      .mockReturnValueOnce({
        done: new Promise<void>((resolve) => {
          acceptOld = resolve
        }),
      })
      .mockReturnValueOnce({ done: Promise.resolve({ reply: content() }) })
      .mockReturnValueOnce({
        done: new Promise<void>((resolve) => {
          acceptNew = resolve
        }),
      })
    const store = createHilosLegalReconsentStore(
      { actions: { dispatch } as unknown as ActionLifecycle },
      { onAccepted },
    )
    await store.load()
    const oldAcceptance = store.accept()
    store.reset()
    await store.load()
    const newAcceptance = store.accept()

    acceptOld()

    expect(await oldAcceptance).toBe(false)
    expect(onAccepted).not.toHaveBeenCalled()
    expect(store.busy.get()).toBe(true)

    acceptNew()

    expect(await newAcceptance).toBe(true)
    expect(onAccepted).toHaveBeenCalledOnce()
    expect(store.busy.get()).toBe(false)
  })
})

describe('the admin preview (HIL-500)', () => {
  it('preserves the server refusal while opening a preview', async () => {
    const dispatch = vi.fn(() => ({
      done: Promise.reject(
        new ActionError(
          'hilos_legal_reconsent_preview',
          'fail',
          'This document cannot be previewed yet.',
        ),
      ),
    }))
    const preview = createHilosLegalReconsentPreview({
      actions: { dispatch } as unknown as ActionLifecycle,
    })
    await preview.open('terms')
    expect(preview.error.get()).toBe('This document cannot be previewed yet.')
    expect(preview.preview.get()).toBeNull()
    expect(preview.loading.get()).toBe(false)
  })

  it('reads one document and forgets it on close', async () => {
    const reply = {
      document: 'terms',
      standing: 'lapsed',
      deadline: '2026-09-27',
      held: first,
      current,
      changes: [change],
      clauses: [clause],
    }
    const dispatch = vi.fn(() => ({ done: Promise.resolve({ reply }) }))
    const preview = createHilosLegalReconsentPreview({
      actions: { dispatch } as unknown as ActionLifecycle,
    })

    await preview.open('terms')

    expect(dispatch).toHaveBeenCalledWith(
      'hilos_legal_reconsent_preview',
      { document: 'terms' },
      { replySchema: legalReconsentPreviewSchema },
    )
    expect(preview.preview.get()?.document).toBe('terms')
    preview.close()
    expect(preview.opened.get()).toBe(false)
    expect(preview.preview.get()).toBeNull()
  })
})
