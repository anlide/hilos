import {
  ActionError,
  type ActionHandle,
} from '../../connection/actionLifecycle.js'
import { createHilosRowDelete } from '../../conflict/rowDelete.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { hilosAdminAccess } from '../../session/adminAccess.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
} from '../../state/signal.js'
import { hilosToasts } from '../../state/toasts.js'
import {
  hilosStatusIncidentMomentLabels,
  type HilosStatusContext,
  type HilosStatusIncident,
  type HilosStatusState,
  type HilosStatusIncidentCard,
} from './hilosStatus.js'

export const HILOS_STATUS_CANCEL_PUBLICATION_ACTION =
  'hilos_status_cancel_publication'
export const HILOS_STATUS_PUBLISH_NOW_ACTION = 'hilos_status_publish_now'
export const HILOS_STATUS_ADD_UPDATE_ACTION = 'hilos_status_add_update'

export type HilosStatusIncidentOperation =
  'cancel-publication' | 'publish-now' | 'add-update'

/** Shared modal copy; no subscriber counts or claims of delivery. */
export const HILOS_STATUS_ACTION_COPY = {
  cancel: 'Cancel',
  updateField: 'Update',
  updatePlaceholder: 'Describe what the team knows about this outage.',
  unavailable:
    'Incident data is unavailable. Keep your draft until it returns.',
  ended: 'This incident has ended. Your draft is still available to copy.',
  suppressed: 'Publication was canceled for this incident.',
  published: 'This incident is already published.',
  unpublished: 'Updates are available after the incident is published.',
  // TODO(i18n): Local transport outcomes have no backend-authored sentence.
  unconfirmed:
    'The result is unconfirmed. The operation may have completed. Check the incident before submitting again.',
  localFailure: 'The action could not be completed. Please try again.',
  'cancel-publication': {
    title: 'Do not publish',
    confirm: 'Do not publish',
    lead: 'Checking remains until full recovery. Publication is canceled for this entire continuous incident. This cannot be undone.',
    success: 'Publication canceled.',
    refusalTitle: "Couldn't cancel publication",
  },
  'publish-now': {
    title: 'Publish the outage now',
    confirm: 'Publish now',
    lead: 'Publication cannot be undone. The incident closes automatically after full recovery.',
    success: 'Outage published.',
    refusalTitle: "Couldn't publish the outage",
  },
  'add-update': {
    title: 'Add an update',
    confirm: 'Publish update',
    lead: 'This plain-text update will be appended to the incident timeline. Published updates cannot be edited.',
    success: 'Update published.',
    refusalTitle: "Couldn't publish the update",
  },
} as const

/** Dispatchers preserve the captured target and send text as typed for backend validation. */
export interface HilosStatusActions {
  cancelPublication(incidentId: number): ActionHandle
  publishNow(incidentId: number): ActionHandle
  addUpdate(incidentId: number, text: string): ActionHandle
}

export function createHilosStatusActions(
  context: HilosStatusContext,
): HilosStatusActions {
  return {
    cancelPublication: (incidentId) =>
      context.actions.dispatch(HILOS_STATUS_CANCEL_PUBLICATION_ACTION, {
        incidentId,
      }),
    publishNow: (incidentId) =>
      context.actions.dispatch(HILOS_STATUS_PUBLISH_NOW_ACTION, { incidentId }),
    addUpdate: (incidentId, text) =>
      context.actions.dispatch(HILOS_STATUS_ADD_UPDATE_ACTION, {
        incidentId,
        text,
      }),
  }
}

/** The opening incident is a stable caption even if that incident disappears. */
export interface HilosStatusIncidentDialog {
  readonly operation: HilosStatusIncidentOperation
  readonly incident: HilosStatusIncident
}

/** One modal for the publication confirmations and the update form. */
export interface HilosStatusIncidentController {
  readonly dialog: ReadonlySignal<HilosStatusIncidentDialog | null>
  readonly target: ReadonlySignal<HilosStatusIncidentCard | null>
  readonly draft: ReadonlySignal<string>
  readonly busy: ReadonlySignal<boolean>
  readonly loading: ReadonlySignal<boolean>
  readonly error: ReadonlySignal<string | null>
  readonly failure: ReadonlySignal<ActionError | null>
  readonly unconfirmed: ReadonlySignal<boolean>
  readonly blockedReason: ReadonlySignal<string | null>
  readonly canSubmit: ReadonlySignal<boolean>
  readonly requestId: ReadonlySignal<string | null>
  start(): void
  open(operation: HilosStatusIncidentOperation, incidentId: number): void
  setDraft(text: string): void
  close(): void
  submit(): Promise<boolean>
  dispose(): void
}

/** Draft/busy/error state belongs to this mount, never to a DB or RT truth source. */
export function createHilosStatusIncidentController(
  context: HilosStatusContext,
  state: HilosStatusState,
): HilosStatusIncidentController {
  const actions = createHilosStatusActions(context)
  const dialog = createSignal<HilosStatusIncidentDialog | null>(null)
  const draft = createSignal('')
  const updating = createSignal(false)
  const loading = createSignal(false)
  const error = createSignal<string | null>(null)
  const failure = createSignal<ActionError | null>(null)
  const requestId = createSignal<string | null>(null)
  const unconfirmed = createSignal(false)
  let off: (() => void) | undefined
  let offLoading: (() => void) | undefined
  let round = 0
  let disposed = false
  const page = { get: () => context.scopes.page() }
  let openedScope = page.get()
  const cards = state.cards
  const publicationId = createSignal<string | undefined>(undefined)
  const publicationReady = computedSignal(
    () => state.overview.get()?.incidents != null,
  )
  const publicationRow = (key: string | undefined) =>
    cards.get().find(({ incident }) => String(incident.incidentId) === key)
  const publicationLive = computedSignal(() =>
    publicationRow(publicationId.get()),
  )
  const publicationBlock = createSignal<string | null>(null)
  const publication = createHilosRowDelete({
    source: {
      open(key) {
        const row = publicationRow(key)
        if (row === undefined) return null
        publicationId.set(key)
        return row
      },
      live: publicationLive,
      close() {
        publicationId.set(undefined)
      },
    },
    capture: (card) => card,
    sameTarget: (opened, live) =>
      opened.incident.incidentId === live.incident.incidentId,
    offered: (card) => card.canPublishNow,
    ready: publicationReady,
    page,
    words: { deleted: 'This incident has ended.' },
  })
  const busy = computedSignal(() => updating.get() || publication.saving.get())
  const target = computedSignal(() => {
    if (publication.saving.get()) {
      const captured = publication.target.get()
      return captured === null
        ? null
        : { ...captured, ...hilosStatusIncidentMomentLabels(captured.incident) }
    }
    const id = dialog.get()?.incident.incidentId
    return (
      cards.get().find(({ incident }) => incident.incidentId === id) ?? null
    )
  })
  const blockedReason = computedSignal(() => {
    const current = dialog.get()
    if (current === null) return null
    if (current.operation !== 'add-update') {
      if (publication.saving.get()) return null
      return (
        publicationBlock.get() ??
        (publicationReady.get() ? null : 'Incident data is unavailable.')
      )
    }
    if (!publicationReady.get()) return HILOS_STATUS_ACTION_COPY.unavailable
    const incident = target.get()?.incident
    if (incident === undefined) return HILOS_STATUS_ACTION_COPY.ended
    if (incident.suppressedAt !== null)
      return HILOS_STATUS_ACTION_COPY.suppressed
    return incident.publishedAt === null
      ? HILOS_STATUS_ACTION_COPY.unpublished
      : null
  })
  const canSubmit = computedSignal(() => {
    const current = dialog.get()
    if (
      disposed ||
      current === null ||
      openedScope !== page.get() ||
      hilosAdminAccess.get() !== 'full' ||
      busy.get() ||
      blockedReason.get() !== null
    )
      return false
    return current.operation === 'add-update'
      ? draft.get().trim().length > 0
      : publication.submitAvailable.get()
  })
  const reset = (): void => {
    round++
    offLoading?.()
    offLoading = undefined
    dialog.set(null)
    draft.set('')
    updating.set(false)
    loading.set(false)
    error.set(null)
    failure.set(null)
    requestId.set(null)
    unconfirmed.set(false)
    publicationBlock.set(null)
  }
  const run = async (
    operation: HilosStatusIncidentOperation,
    started: number,
    handle: ActionHandle,
  ): Promise<boolean> => {
    const isCurrent = () =>
      !disposed && started === round && openedScope === page.get()
    try {
      if (isCurrent()) {
        error.set(null)
        failure.set(null)
        unconfirmed.set(false)
        requestId.set(handle.requestId)
        loading.set(handle.loading.get())
        offLoading = subscribeSignal(handle.loading, (value) =>
          loading.set(value),
        )
      }
      const result = await handle.done
      if (!isCurrent()) return false
      hilosToasts.push(
        result.message ?? HILOS_STATUS_ACTION_COPY[operation].success,
        { severity: 'success' },
      )
      return true
    } catch (caught) {
      const actionFailure = caught instanceof ActionError ? caught : null
      const uncertain =
        actionFailure?.outcome === 'timeout' ||
        actionFailure?.outcome === 'disconnected' ||
        actionFailure?.outcome === 'invalid-reply'
      const message =
        actionFailure?.outcome === 'fail'
          ? actionFailure.message
          : uncertain
            ? HILOS_STATUS_ACTION_COPY.unconfirmed
            : HILOS_STATUS_ACTION_COPY.localFailure
      // The refusal reaches the person whether or not its opening is still here.
      hilosToasts.push(message, { severity: 'error' })
      if (isCurrent()) {
        failure.set(actionFailure)
        unconfirmed.set(uncertain)
        error.set(message)
      }
      return false
    } finally {
      if (isCurrent()) {
        offLoading?.()
        offLoading = undefined
        loading.set(false)
      }
    }
  }
  return {
    dialog,
    target,
    draft,
    busy,
    loading,
    error,
    failure,
    requestId,
    unconfirmed,
    blockedReason,
    canSubmit,
    start() {
      if (disposed || off !== undefined) return
      const stops = [
        subscribeSignal(page, () => {
          if (dialog.get()?.operation === 'add-update') reset()
        }),
        subscribeSignal(publication.openState, (opened) => {
          const current = dialog.get()
          if (!opened && current !== null && current.operation !== 'add-update')
            reset()
        }),
        subscribeSignal(publication.notice, (notice) => {
          // Keep the reason for the first definitive loss, even if the list changes again.
          if (notice === null || publicationBlock.get() !== null) return
          const incident = publicationLive.get()?.incident
          if (incident?.suppressedAt != null) {
            publicationBlock.set(HILOS_STATUS_ACTION_COPY.suppressed)
          } else if (incident?.publishedAt != null) {
            publicationBlock.set(HILOS_STATUS_ACTION_COPY.published)
          } else {
            publicationBlock.set(notice.text)
          }
        }),
      ]
      off = () => stops.forEach((stop) => stop())
      publication.start()
    },
    open(operation, incidentId) {
      if (
        disposed ||
        off === undefined ||
        busy.get() ||
        page.get()?.key !== HilosPages.STATUS
      )
        return
      const incident = state.overview
        .get()
        ?.incidents?.find((item) => item.incidentId === incidentId)
      if (incident === undefined) return
      reset()
      if (operation === 'add-update') publication.close()
      else if (!publication.open(String(incidentId))) return
      openedScope = page.get()
      dialog.set({ operation, incident })
    },
    setDraft(text) {
      if (dialog.get()?.operation === 'add-update' && !busy.get())
        draft.set(text)
    },
    close() {
      if (dialog.get()?.operation === 'add-update') reset()
      else publication.close()
    },
    async submit() {
      const current = dialog.get()
      if (current === null || !canSubmit.get()) return false
      const started = ++round
      if (current.operation === 'add-update') {
        updating.set(true)
        const saved = await run(
          current.operation,
          started,
          actions.addUpdate(current.incident.incidentId, draft.get()),
        )
        if (dialog.get() !== current) return false
        if (saved) reset()
        else updating.set(false)
        return saved
      }
      if (!publication.canSubmit.get()) return false
      let saved = false
      await publication.submit(
        ({ incident }) =>
          current.operation === 'publish-now'
            ? actions.publishNow(incident.incidentId)
            : actions.cancelPublication(incident.incidentId),
        async (handle) => {
          saved = await run(current.operation, started, handle)
          return saved
        },
      )
      return saved
    },
    dispose() {
      disposed = true
      off?.()
      off = undefined
      publication.dispose()
      reset()
    },
  }
}
