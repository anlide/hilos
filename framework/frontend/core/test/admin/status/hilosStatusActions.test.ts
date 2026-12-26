import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  createHilosStatusIncidentController,
  createHilosStatusState,
  HILOS_STATUS_ACTION_COPY,
  type HilosStatusIncidentOperation,
} from '../../../src/admin/status/index.js'
import { createModalController } from '../../../src/primitives/modal.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { bindAdminAccess } from '../../../src/session/adminAccess.js'
import { hilosToasts } from '../../../src/state/toasts.js'
import {
  readWireContract,
  type WireContractCase,
} from '../../wireContract/wireContract.js'
import {
  harness,
  incident,
  openStatusWireSocket,
  overview,
} from './fixtures.js'
import { turnThePage } from '../../routing/turnThePage.js'

beforeEach(() => {
  vi.useFakeTimers()
  vi.setSystemTime(1_800_000_000_000)
})
afterEach(() => {
  vi.useRealTimers()
  vi.restoreAllMocks()
})

function setup(published = false) {
  const h = harness()
  h.setOverview(
    overview({ incidents: [incident({ publishedAt: published ? 1 : null })] }),
  )
  const state = createHilosStatusState(h.context)
  state.start()
  const controller = createHilosStatusIncidentController(h.context, state)
  controller.start()
  controller.start()
  const toast = vi.spyOn(hilosToasts, 'push').mockReturnValue(1)
  return {
    ...h,
    state,
    controller,
    toast,
    answer(
      success: boolean,
      extra: Record<string, unknown> = {},
      index = h.sent.length - 1,
    ) {
      const sent = h.sent[index]!
      h.emit(success ? 'actionSuccess' : 'actionError', {
        action: sent.action,
        requestId: sent.requestId,
        ...extra,
      })
    },
    dispose() {
      controller.dispose()
      state.dispose()
      h.releaseAccess()
    },
  }
}

describe('Status mutation controller', () => {
  it.each([
    [
      'cancel-publication',
      'hilos_status_cancel_publication',
      'Publication canceled.',
    ],
    ['publish-now', 'hilos_status_publish_now', 'Outage published.'],
    ['add-update', 'hilos_status_add_update', 'Update published.'],
  ] as const)(
    'tracks %s through one busy guard and closes only on ack',
    async (operation, action, success) => {
      const h = setup(operation === 'add-update')
      h.controller.open(operation, 11)
      h.controller.setDraft('  Recovery is under way.  ')
      const submit = h.controller.submit()
      expect(h.controller.busy.get()).toBe(true)
      expect(h.controller.loading.get()).toBe(false)
      expect(h.controller.canSubmit.get()).toBe(false)
      expect(h.sent).toEqual([
        {
          action,
          requestId: '1',
          data:
            operation === 'add-update'
              ? { incidentId: 11, text: '  Recovery is under way.  ' }
              : { incidentId: 11 },
        },
      ])
      expect(await h.controller.submit()).toBe(false)
      h.controller.setDraft('replacement')
      h.controller.open('cancel-publication', 11)
      expect(h.controller.dialog.get()?.operation).toBe(operation)
      expect(h.controller.draft.get()).toBe(
        operation === 'add-update' ? '  Recovery is under way.  ' : '',
      )
      vi.advanceTimersByTime(30)
      expect(h.controller.loading.get()).toBe(true)
      h.answer(true)
      expect(await submit).toBe(true)
      expect(h.controller.dialog.get()).toBeNull()
      expect(h.controller.busy.get()).toBe(false)
      expect(h.toast).toHaveBeenCalledExactlyOnceWith(success, {
        severity: 'success',
      })
      h.dispose()
    },
  )

  it('starts empty, blocks empty submits and lets the backend validate Unicode length', async () => {
    const h = setup(true)
    h.controller.open('add-update', 11)
    expect(h.controller.draft.get()).toBe('')
    h.controller.setDraft(' \n\t')
    expect(await h.controller.submit()).toBe(false)
    expect(h.sent).toEqual([])
    const text = '🙂'.repeat(5001)
    h.controller.setDraft(text)
    expect(h.controller.canSubmit.get()).toBe(true)
    const submit = h.controller.submit()
    h.answer(false, {
      reason: 'The update must contain no more than 5000 characters.',
      errorCode: 'validation',
    })
    expect(await submit).toBe(false)
    expect(h.controller.draft.get()).toBe(text)
    expect(h.controller.error.get()).toBe(
      'The update must contain no more than 5000 characters.',
    )
    expect(h.controller.failure.get()?.errorCode).toBe('validation')
    expect(h.controller.unconfirmed.get()).toBe(false)
    expect(h.controller.canSubmit.get()).toBe(true)
    h.dispose()
  })

  it('keeps the original incident id when that component gets a new incident', async () => {
    const h = setup(true)
    h.controller.open('add-update', 11)
    h.controller.setDraft('Keep this draft')
    h.setOverview(
      overview({ incidents: [incident({ incidentId: 12, publishedAt: 2 })] }),
    )
    expect(h.controller.dialog.get()?.incident.incidentId).toBe(11)
    expect(h.controller.target.get()).toBeNull()
    expect(h.controller.blockedReason.get()).toBe(
      HILOS_STATUS_ACTION_COPY.ended,
    )
    expect(h.controller.draft.get()).toBe('Keep this draft')
    expect(await h.controller.submit()).toBe(false)
    expect(h.sent).toEqual([])
    h.dispose()
  })

  it.each([
    [
      'cancel-publication',
      { publishedAt: 2 },
      HILOS_STATUS_ACTION_COPY.published,
    ],
    ['publish-now', { publishedAt: 2 }, HILOS_STATUS_ACTION_COPY.published],
    ['publish-now', { suppressedAt: 2 }, HILOS_STATUS_ACTION_COPY.suppressed],
    ['add-update', { suppressedAt: 2 }, HILOS_STATUS_ACTION_COPY.suppressed],
    ['add-update', { publishedAt: null }, HILOS_STATUS_ACTION_COPY.unpublished],
  ] as const)(
    'keeps a blocked %s dialog readable after the live state changes',
    async (operation, patch, reason) => {
      const h = setup(operation === 'add-update')
      h.controller.open(operation, 11)
      h.controller.setDraft('Copy me')
      h.setOverview(
        overview({
          incidents: [
            incident({
              publishedAt: operation === 'add-update' ? 1 : null,
              ...patch,
            }),
          ],
        }),
      )
      expect(h.controller.blockedReason.get()).toBe(reason)
      expect(h.controller.draft.get()).toBe(
        operation === 'add-update' ? 'Copy me' : '',
      )
      expect(await h.controller.submit()).toBe(false)
      expect(h.controller.dialog.get()).not.toBeNull()
      h.dispose()
    },
  )

  it('resumes confirmation when the incident list returns even after the countdown expires', async () => {
    const h = setup()
    h.controller.open('cancel-publication', 11)
    const opening = h.controller.dialog.get()
    h.setOverview(overview({ healthKnown: false, incidents: null }))
    expect(h.controller.blockedReason.get()).toBe(
      'Incident data is unavailable.',
    )
    expect(await h.controller.submit()).toBe(false)
    expect(h.sent).toEqual([])

    h.setOverview(
      overview({ incidents: [incident({ publishAt: Date.now() - 1 })] }),
    )
    expect(h.controller.target.get()?.waitingForPublication).toBe(true)
    expect(h.controller.dialog.get()).toBe(opening)
    expect(h.controller.blockedReason.get()).toBeNull()
    expect(h.controller.canSubmit.get()).toBe(true)
    const pending = h.controller.submit()
    h.answer(true)
    expect(await pending).toBe(true)

    // The reply can lead the live list. Only the server list changes the cards.
    expect(h.controller.dialog.get()).toBeNull()
    expect(h.state.cards.get()[0]?.incident.suppressedAt).toBeNull()
    h.setOverview(
      overview({ incidents: [incident({ suppressedAt: Date.now() })] }),
    )
    expect(h.state.cards.get()[0]?.suppressed).toBe(true)
    expect(h.controller.dialog.get()).toBeNull()
    h.dispose()
  })

  it('holds a confirmation through its early publication and ignores close until the reply', async () => {
    const h = setup()
    h.controller.open('publish-now', 11)
    const opening = h.controller.dialog.get()
    const target = h.controller.target.get()
    const pending = h.controller.submit()
    h.setOverview(
      overview({ incidents: [incident({ publishedAt: Date.now() })] }),
    )
    h.controller.close()
    expect(h.controller.dialog.get()).toBe(opening)
    expect(h.controller.target.get()).toEqual(target)
    expect(h.controller.blockedReason.get()).toBeNull()
    expect(h.controller.busy.get()).toBe(true)
    expect(h.controller.requestId.get()).toBe('1')
    h.answer(true)
    expect(await pending).toBe(true)
    expect(h.controller.dialog.get()).toBeNull()
    h.dispose()
  })

  it('keeps the original confirmation blocked after its incident disappears and returns', async () => {
    const h = setup()
    h.controller.open('cancel-publication', 11)
    h.setOverview(overview({ incidents: [incident({ incidentId: 12 })] }))
    expect(h.controller.blockedReason.get()).toBe('This incident has ended.')
    h.setOverview(overview({ incidents: null }))
    h.setOverview(
      overview({ incidents: [incident({ componentName: 'New caption' })] }),
    )
    expect(h.controller.blockedReason.get()).toBe('This incident has ended.')
    expect(h.controller.dialog.get()?.incident.componentName).toBe('Service')
    expect(await h.controller.submit()).toBe(false)
    expect(h.sent).toEqual([])

    h.controller.close()
    h.controller.open('cancel-publication', 11)
    expect(h.controller.dialog.get()?.incident.componentName).toBe(
      'New caption',
    )
    expect(h.controller.blockedReason.get()).toBeNull()
    expect(h.controller.canSubmit.get()).toBe(true)
    h.dispose()
  })

  it.each(['success', 'refusal'] as const)(
    'closes a pending confirmation on a page turn and leaves a new confirmation untouched by its late %s',
    async (outcome) => {
      const h = setup()
      h.controller.open('publish-now', 11)
      const first = h.controller.submit()
      turnThePage('session')
      expect(h.controller.dialog.get()).toBeNull()
      expect(h.controller.busy.get()).toBe(false)
      h.controller.open('cancel-publication', 11)
      const second = h.controller.submit()
      h.answer(
        outcome === 'success',
        { reason: 'Publication was declined.' },
        0,
      )
      expect(await first).toBe(false)
      expect(h.controller.dialog.get()?.operation).toBe('cancel-publication')
      expect(h.controller.error.get()).toBeNull()
      expect(h.controller.failure.get()).toBeNull()
      expect(h.controller.busy.get()).toBe(true)
      expect(h.controller.requestId.get()).toBe('2')
      if (outcome === 'refusal') {
        expect(h.toast).toHaveBeenCalledExactlyOnceWith(
          'Publication was declined.',
          {
            severity: 'error',
          },
        )
      } else {
        expect(h.toast).not.toHaveBeenCalled()
      }
      h.answer(true)
      expect(await second).toBe(true)
      h.dispose()
    },
  )

  it('does not merge a concurrent timeline append into the draft and preserves it through DB unavailability', async () => {
    const h = setup(true)
    h.controller.open('add-update', 11)
    h.controller.setDraft('My update')
    h.setOverview(
      overview({
        incidents: [
          incident({
            publishedAt: 1,
            updates: [
              {
                id: 4,
                kind: 'team',
                severity: 'major_outage',
                text: 'Another team member',
                at: 4,
              },
            ],
          }),
        ],
      }),
    )
    expect(h.controller.target.get()?.updates[0]?.text).toBe(
      'Another team member',
    )
    expect(h.controller.draft.get()).toBe('My update')
    expect(h.controller.canSubmit.get()).toBe(true)
    h.setOverview(overview({ healthKnown: false, incidents: null }))
    expect(h.controller.blockedReason.get()).toBe(
      HILOS_STATUS_ACTION_COPY.unavailable,
    )
    expect(await h.controller.submit()).toBe(false)
    expect(h.controller.draft.get()).toBe('My update')
    h.dispose()
  })

  it('timeout preserves the draft, gives no claim of no write, and a new explicit submit mints a new id', async () => {
    const h = setup(true)
    h.controller.open('add-update', 11)
    h.controller.setDraft('My update')
    const first = h.controller.submit()
    await vi.advanceTimersByTimeAsync(1000)
    expect(await first).toBe(false)
    expect(h.controller.unconfirmed.get()).toBe(true)
    expect(h.controller.error.get()).toBe(HILOS_STATUS_ACTION_COPY.unconfirmed)
    expect(h.controller.draft.get()).toBe('My update')
    expect(h.sent).toHaveLength(1)
    h.answer(true, {}, 0)
    await Promise.resolve()
    expect(h.controller.dialog.get()).not.toBeNull()
    expect(h.sent).toHaveLength(1)
    const second = h.controller.submit()
    expect(h.sent.map((item) => item.requestId)).toEqual(['1', '2'])
    h.answer(true)
    expect(await second).toBe(true)
    h.answer(true)
    expect(h.sent).toHaveLength(2)
    expect(
      h.toast.mock.calls.filter((call) => call[1]?.severity === 'success'),
    ).toHaveLength(1)
    h.dispose()
  })

  it('rechecks a racing publication after backend decline and preserves the diagnostic failure separately', async () => {
    const h = setup()
    h.controller.open('publish-now', 11)
    const submit = h.controller.submit()
    h.setOverview(overview({ incidents: [incident({ suppressedAt: 2 })] }))
    expect(h.controller.blockedReason.get()).toBeNull()
    h.answer(false, {
      reason: 'Publication has been canceled for this incident.',
      errorType: 'StatusRefusal',
      errorDetail: 'detail',
    })
    expect(await submit).toBe(false)
    expect(h.controller.error.get()).toBe(
      'Publication has been canceled for this incident.',
    )
    expect(h.controller.failure.get()?.errorDetail).toBe('detail')
    expect(h.controller.blockedReason.get()).toBe(
      'Publication was canceled for this incident.',
    )
    h.setOverview(overview({ incidents: [incident({ publishedAt: 3 })] }))
    expect(h.controller.blockedReason.get()).toBe(
      'Publication was canceled for this incident.',
    )
    expect(await h.controller.submit()).toBe(false)
    expect(h.sent).toHaveLength(1)
    h.dispose()
  })

  it.each([
    'cancel-publication',
    'publish-now',
    'add-update',
  ] satisfies HilosStatusIncidentOperation[])(
    'blocks forged %s submits in view mode',
    async (operation) => {
      const h = setup(operation === 'add-update')
      h.controller.open(operation, 11)
      h.controller.setDraft('draft')
      h.viewer()
      expect(h.controller.canSubmit.get()).toBe(false)
      expect(await h.controller.submit()).toBe(false)
      expect(h.sent).toEqual([])
      h.dispose()
    },
  )

  it.each(['scope', 'dispose'] as const)(
    'drops loading subscriptions and ignores late replies after %s',
    async (end) => {
      const h = setup(true)
      h.controller.open('add-update', 11)
      h.controller.setDraft('draft')
      const submit = h.controller.submit()
      if (end === 'scope') h.scopes.openPage(HilosPages.STATUS_COMPONENTS)
      else h.controller.dispose()
      expect(h.controller.dialog.get()).toBeNull()
      expect(h.controller.busy.get()).toBe(false)
      vi.advanceTimersByTime(30)
      expect(h.controller.loading.get()).toBe(false)
      h.answer(true)
      expect(await submit).toBe(false)
      expect(h.toast).not.toHaveBeenCalled()
      expect(h.controller.dialog.get()).toBeNull()
      h.dispose()
    },
  )

  it('closes on a page turn with its request in flight; the late replies touch only a toast', async () => {
    const h = setup(true)
    const modal = createModalController({
      busy: () => h.controller.busy.get(),
      onClose: () => h.controller.close(),
    })
    const reopen = (text: string) => {
      h.controller.open('add-update', 11)
      modal.reset()
      h.controller.setDraft(text)
    }

    reopen('first')
    const first = h.controller.submit()
    turnThePage('session')
    expect(h.controller.dialog.get()).toBeNull()
    expect(h.controller.busy.get()).toBe(false)
    reopen('next')
    h.answer(true, {}, 0)
    expect(await first).toBe(false)
    expect(h.controller.dialog.get()?.operation).toBe('add-update')
    expect(h.controller.draft.get()).toBe('next')
    expect(h.controller.busy.get()).toBe(false)
    expect(h.toast).not.toHaveBeenCalled()

    const second = h.controller.submit()
    turnThePage('leave')
    expect(h.controller.dialog.get()).toBeNull()
    reopen('third')
    h.answer(false, { reason: 'The incident is closed.' }, 1)
    expect(await second).toBe(false)
    expect(h.controller.dialog.get()?.operation).toBe('add-update')
    expect(h.controller.draft.get()).toBe('third')
    expect(h.controller.error.get()).toBeNull()
    expect(h.controller.failure.get()).toBeNull()
    expect(h.controller.busy.get()).toBe(false)
    expect(h.toast).toHaveBeenCalledExactlyOnceWith('The incident is closed.', {
      severity: 'error',
    })
    modal.release()
    h.dispose()
  })
})

function statusWireAction(
  operation: HilosStatusIncidentOperation,
  incidentId: number,
  draft = '',
) {
  const { context, socket } = openStatusWireSocket()
  const page = context.scopes.openPage(HilosPages.STATUS)
  page.data.set(
    'status',
    overview({
      incidents: [
        incident({
          incidentId,
          publishedAt: operation === 'add-update' ? 1_800_000_000_000 : null,
        }),
      ],
    }),
  )
  const user = { type: 'users', id: '1' }
  context.scopes.session.data.set('currentUser', user)
  context.scopes.session.entities.upsert(user, { admin: true })
  const releaseAccess = bindAdminAccess(context.scopes)
  const state = createHilosStatusState(context)
  state.start()
  const controller = createHilosStatusIncidentController(context, state)
  controller.start()
  controller.open(operation, incidentId)
  controller.setDraft(draft)
  return {
    context,
    socket,
    controller,
    dispose() {
      controller.dispose()
      state.dispose()
      releaseAccess()
      context.connection.close()
    },
  }
}

function proveStatusAction(
  operation: HilosStatusIncidentOperation,
  action: string,
  incidentId: number,
  draft = '',
) {
  return {
    request: async (wire: WireContractCase) => {
      const { socket, controller, dispose } = statusWireAction(
        operation,
        incidentId,
        draft,
      )
      const pending = controller.submit()
      try {
        expect(socket.send).toHaveBeenCalledTimes(1)
        wire.expectSent(String(socket.send.mock.lastCall?.[0]))
      } finally {
        dispose()
        await pending
      }
    },
    success: (message: string) => async (wire: WireContractCase) => {
      const { context, socket, controller, dispose } = statusWireAction(
        operation,
        incidentId,
        draft,
      )
      const received = vi.fn()
      context.connection.on('actionSuccess', received)
      const pending = controller.submit()
      try {
        socket.emit('message', { data: wire.text })
        expect(received).toHaveBeenCalledExactlyOnceWith(
          expect.objectContaining({ action, requestId: '1', message }),
        )
        expect(await pending).toBe(true)
        expect(controller.dialog.get()).toBeNull()
      } finally {
        dispose()
        await pending
      }
    },
    refusal: (reason: string) => async (wire: WireContractCase) => {
      const { context, socket, controller, dispose } = statusWireAction(
        operation,
        incidentId,
        draft,
      )
      const received = vi.fn()
      context.connection.on('actionError', received)
      const pending = controller.submit()
      try {
        socket.emit('message', { data: wire.text })
        expect(received).toHaveBeenCalledExactlyOnceWith(
          expect.objectContaining({ action, requestId: '1', reason }),
        )
        expect(await pending).toBe(false)
        expect(controller.failure.get()).toMatchObject({
          action,
          message: reason,
          outcome: 'fail',
        })
        expect(controller.dialog.get()?.incident.incidentId).toBe(incidentId)
        expect(controller.draft.get()).toBe(draft)
      } finally {
        dispose()
        await pending
      }
    },
  }
}

describe('Status incident wire contracts', () => {
  it('sends publication cancellation and reads the correlated replies', async () => {
    const proof = proveStatusAction(
      'cancel-publication',
      'hilos_status_cancel_publication',
      1,
    )
    await readWireContract('action/hilos_status_cancel_publication.json').prove(
      {
        request: proof.request,
        success: proof.success('Publication canceled.'),
        ended: proof.refusal('This incident has already ended.'),
      },
    )
  })

  it('sends immediate publication and reads the correlated replies', async () => {
    const action = 'hilos_status_publish_now'
    const proof = proveStatusAction('publish-now', action, 1)
    const canceled = proveStatusAction('publish-now', action, 2)
    await readWireContract('action/hilos_status_publish_now.json').prove({
      request: proof.request,
      success: proof.success('Outage published.'),
      'canceled-request': canceled.request,
      canceled: canceled.refusal('Publication of this incident was canceled.'),
    })
  })

  it('sends a team update and reads the correlated replies', async () => {
    const proof = proveStatusAction(
      'add-update',
      'hilos_status_add_update',
      1,
      '  Service is recovering. Спасибо!  ',
    )
    await readWireContract('action/hilos_status_add_update.json').prove({
      unpublished: proof.refusal(
        'Publish this incident before adding a team update.',
      ),
      request: proof.request,
      success: proof.success('Update published.'),
    })
  })
})
