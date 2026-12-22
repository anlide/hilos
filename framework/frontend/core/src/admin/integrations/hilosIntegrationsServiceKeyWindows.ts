import {
  captureCurrentSocket,
  ownsTableWindow,
} from '../../connection/HilosConnection.js'
import {
  ActionError,
  type ActionHandle,
} from '../../connection/actionLifecycle.js'
import { createHilosRowDelete } from '../../conflict/rowDelete.js'
import { hilosTableRowEditSource } from '../../conflict/rowEditSession.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { hilosAdminAccess } from '../../session/adminAccess.js'
import { hilosTakeoverViewOnly } from '../../session/impersonation.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
} from '../../state/signal.js'
import { hilosToasts } from '../../state/toasts.js'
import { applyingTableWindow } from '../../table/tableWindowApplication.js'
import {
  createHilosIntegrationsServiceKeyActions,
  HILOS_INTEGRATIONS_SERVICE_KEYS_COPY as copy,
  INTEGRATIONS_SERVICE_KEYS_TABLE,
  serviceKeysSubscriptionConfirmed,
  type createHilosIntegrationsServiceKeysTable,
  type HilosIntegrationsServiceKeysContext,
  type HilosServiceKeyRow,
  type ServiceKeyResetInfo,
} from './hilosIntegrationsServiceKeys.js'

type Dialog = Readonly<{
  kind: 'edit' | 'explain'
  rowKey: string
  row: HilosServiceKeyRow
}>
type ResetPreview = Extract<ServiceKeyResetInfo, { source: 'here' }>

/** Readable dialog state and user intents for the Service keys table. */
export interface HilosIntegrationsServiceKeyWindows {
  readonly editing: ReadonlySignal<HilosServiceKeyRow | null>
  /** The open reset or explanation row with its display source. */
  readonly resetting: ReadonlySignal<HilosServiceKeyRow | null>
  readonly busy: ReadonlySignal<boolean>
  readonly draft: ReadonlySignal<string>
  readonly editTitle: ReadonlySignal<string>
  readonly editLabel: ReadonlySignal<string>
  readonly editError: ReadonlySignal<string | null>
  /** Whether the editor is actionable, independently of the button's loading state. */
  readonly canSubmitEdit: ReadonlySignal<boolean>
  readonly resetTitle: ReadonlySignal<string>
  readonly resetSource: ReadonlySignal<HilosServiceKeyRow['source'] | undefined>
  readonly resetInfo: ReadonlySignal<ServiceKeyResetInfo | null>
  readonly resetPreview: ReadonlySignal<ResetPreview | null>
  readonly resetError: ReadonlySignal<string | null>
  readonly resetUnavailable: ReadonlySignal<string | null>
  readonly readingReset: ReadonlySignal<boolean>
  readonly showResetConfirmation: ReadonlySignal<boolean>
  /** Whether the preview can be confirmed, independently of the button's loading state. */
  readonly canConfirmReset: ReadonlySignal<boolean>
  openEditor(rowKey: string): void
  openReset(rowKey: string): void
  openExplanation(rowKey: string): void
  updateDraft(value: string): void
  submitEdit(): Promise<void>
  submitReset(): Promise<void>
  close(): void
  dispose(): void
}

/**
 * Follow the live key for each opening and correlate actions to that opening.
 * Bind before the table starts so the initial snapshot can make the window ready.
 *
 * @param context The project actions, connection, and active Service keys scope.
 * @param table The Service keys table that owns this window and its focus.
 */
export function createHilosIntegrationsServiceKeyWindows(
  context: HilosIntegrationsServiceKeysContext,
  table: Pick<
    ReturnType<typeof createHilosIntegrationsServiceKeysTable>,
    'controller' | 'viewportSent' | typeof serviceKeysSubscriptionConfirmed
  >,
): HilosIntegrationsServiceKeyWindows {
  const { connection, scopes } = context
  const {
    controller,
    viewportSent,
    [serviceKeysSubscriptionConfirmed]: subscriptionConfirmed,
  } = table
  const { sendSet, sendResetInfo, sendReset } =
    createHilosIntegrationsServiceKeyActions(context)
  const scope = scopes.page()
  let disposed = false
  const isCurrent = () =>
    !disposed &&
    scope?.key === HilosPages.INTEGRATIONS_SECRETS &&
    scopes.page() === scope &&
    connection[ownsTableWindow](INTEGRATIONS_SERVICE_KEYS_TABLE, controller)
  const canWrite = () =>
    hilosAdminAccess.get() === 'full' && !hilosTakeoverViewOnly.get()

  const dialog = createSignal<Dialog | null>(null)
  const draft = createSignal('')
  const editBusy = createSignal(false)
  const writeError = createSignal<string | null>(null)
  const windowReady = createSignal(false)
  const resetDeleteReason = createSignal<string | null>(null)
  const heldReset = createSignal<{
    preview: ResetPreview
    row: HilosServiceKeyRow
  } | null>(null)
  const resetReadResult = createSignal<{
    info: ServiceKeyResetInfo
    revision: number
  } | null>(null)
  const resetInfoError = createSignal<string | null>(null)
  const readingReset = createSignal(false)
  let resetRead = 0
  let observedResetOpening: HilosServiceKeyRow | null = null

  const resetFocus = hilosTableRowEditSource(controller, (row) => row.code)
  const resetSourceAdapter = {
    ...resetFocus,
    live: computedSignal(() => {
      const live = resetFocus.live.get()
      return live?.settable ? live : undefined
    }),
  }
  const openingReset = createSignal(false)
  const resetReady = computedSignal(
    () => windowReady.get() || openingReset.get(),
  )
  const resetDelete = createHilosRowDelete<
    HilosServiceKeyRow,
    HilosServiceKeyRow
  >({
    source: resetSourceAdapter,
    capture: (row) => row,
    sameTarget: (opened, live) => live.code === opened.code,
    offered: (live) => live.settable && live.source === 'here',
    ready: resetReady,
    page: { get: () => scopes.page() },
    words: { deleted: copy.alreadyReset },
  })
  resetDelete.start()
  const busy = computedSignal(() => editBusy.get() || resetDelete.saving.get())

  const edit = computedSignal(() => {
    const current = dialog.get()
    return current?.kind === 'edit' ? current : null
  })
  const explanation = computedSignal(() => {
    const current = dialog.get()
    return current?.kind === 'explain' ? current : null
  })
  const reset = computedSignal(
    () => resetDelete.target.get() ?? explanation.get()?.row ?? null,
  )
  const editing = computedSignal(() => edit.get()?.row ?? null)
  const focused = computedSignal(() => {
    const live = controller.focusedRow.get()
    return live?.settable && live.code === dialog.get()?.row.code
      ? live
      : undefined
  })
  const editAvailable = computedSignal(() => {
    const current = edit.get()
    return (
      current !== null &&
      windowReady.get() &&
      focused.get() !== undefined &&
      controller.rows
        .get()
        .some(
          (row) =>
            row.rowKey === current.rowKey &&
            row.row !== null &&
            row.pending !== 'remove',
        )
    )
  })
  const editTitle = computedSignal(() => {
    const row = editing.get()
    if (!row) return ''

    return `${row.source === 'none' ? copy.set : copy.replace} · ${row.label}`
  })
  const editLabel = computedSignal(() => {
    const row = editing.get()
    if (!row) return ''
    if (!editAvailable.get()) return copy.deleted

    return row.source === 'none' ? copy.set : copy.replace
  })
  const canSubmitEdit = computedSignal(
    () => editAvailable.get() && canWrite() && draft.get() !== '',
  )

  const resetTitle = computedSignal(() => {
    const current = reset.get()
    if (!current) return ''
    const title = resetDelete.target.get()
      ? copy.resetToDefault
      : copy.whyResetUnavailable

    return `${title} · ${current.label}`
  })
  const resetSource = computedSignal(() => {
    if (resetDelete.saving.get()) return heldReset.get()?.row.source
    if (resetDelete.target.get()) return resetSourceAdapter.live.get()?.source
    return explanation.get() ? focused.get()?.source : undefined
  })
  const resetInfo = computedSignal(() => {
    if (resetDelete.saving.get()) return heldReset.get()?.preview ?? null
    const result = resetReadResult.get()
    return result?.revision === controller.appliedWindowRevision.get()
      ? result.info
      : null
  })
  const resetting = computedSignal(() => {
    if (resetDelete.saving.get()) return heldReset.get()?.row ?? null
    const opening = reset.get()
    if (!opening) return null

    const liveSource = resetSource.get()
    const source =
      explanation.get() && liveSource !== undefined
        ? (resetInfo.get()?.source ?? liveSource)
        : liveSource
    return source === undefined || source === opening.source
      ? opening
      : { ...opening, source }
  })
  const resetUnavailable = computedSignal(() => {
    if (resetDelete.target.get()) return resetDeleteReason.get()
    return explanation.get() && focused.get() === undefined
      ? copy.keyUnavailable
      : null
  })
  const resetPreview = computedSignal(() => {
    const info = resetInfo.get()
    return resetDelete.target.get() && info?.source === 'here' ? info : null
  })
  const showResetConfirmation = computedSignal(
    () =>
      resetDelete.target.get() !== null &&
      (resetInfo.get() === null || resetPreview.get() !== null),
  )
  const canConfirmReset = computedSignal(
    () =>
      resetDelete.saving.get() ||
      (resetDelete.submitAvailable.get() &&
        resetPreview.get() !== null &&
        canWrite()),
  )
  const resetError = computedSignal(
    () => writeError.get() ?? resetInfoError.get(),
  )

  const clearResetInfo = () => {
    resetRead += 1
    resetReadResult.set(null)
    resetInfoError.set(null)
    readingReset.set(false)
  }

  function suspendWindow(): void {
    windowReady.set(false)
    if (!resetDelete.saving.get()) clearResetInfo()
  }

  function clearWindow(): void {
    observedResetOpening = null
    draft.set('')
    writeError.set(null)
    heldReset.set(null)
    resetDeleteReason.set(null)
    clearResetInfo()
  }

  function closeDialog(): void {
    if (dialog.get() === null) return
    dialog.set(null)
    editBusy.set(false)
    clearWindow()
    controller.releaseFocus()
  }

  function close(): void {
    // The modal guards user gestures while busy and still closes on a page turn.
    if (resetDelete.openState.get()) resetDelete.close()
    else closeDialog()
  }

  function open(kind: Dialog['kind'] | 'reset', rowKey: string): void {
    if (busy.get() || !isCurrent() || (kind !== 'explain' && !canWrite()))
      return
    close()
    if (kind === 'reset') {
      const fresh = controller.applyAndResolve(rowKey)
      if (!fresh?.settable || !isCurrent()) return
      if (fresh.source === 'here') {
        // Rows can be available before the window revision is confirmed.
        // The opening can take focus then, and reads still wait for windowReady.
        openingReset.set(true)
        try {
          resetDelete.open(rowKey)
        } finally {
          openingReset.set(false)
        }
        return
      }
      kind = 'explain'
    }

    const row = controller.focusRow(rowKey)
    if (
      !isCurrent() ||
      !row?.settable ||
      (kind === 'explain' && row.source === 'here')
    ) {
      if (row !== null) controller.releaseFocus()
      return
    }

    dialog.set({ kind, rowKey, row })
  }

  function currentResetWindowRevision(): number | undefined {
    if (
      !isCurrent() ||
      connection.state !== 'connected' ||
      controller[applyingTableWindow].get() ||
      !windowReady.get() ||
      controller.hasPendingWindowRequest ||
      resetUnavailable.get() !== null
    )
      return

    return controller.appliedWindowRevision.get()
  }

  async function readResetInfo(sourceChanged = false): Promise<void> {
    if (resetDelete.saving.get()) return
    clearResetInfo()
    const opening = reset.get()
    const revision = currentResetWindowRevision()
    if (!opening || revision === undefined || busy.get()) return

    const read = resetRead
    const ownsSocket = connection[captureCurrentSocket]()
    const source = resetSource.get()
    const acceptsReply = () =>
      ownsSocket() &&
      reset.get() === opening &&
      resetRead === read &&
      currentResetWindowRevision() === revision &&
      resetSource.get() === source

    if (sourceChanged) {
      // A snapshot publishes focus before its revision. Let the revision
      // read supersede this one if both came from the same publication.
      await Promise.resolve()
      if (!acceptsReply() || busy.get()) return
    }

    readingReset.set(true)
    try {
      const { reply } = await sendResetInfo(opening.code).done
      if (!acceptsReply()) return
      if (reply === undefined) resetInfoError.set(copy.resetReadFailed)
      else resetReadResult.set({ info: reply, revision })
    } catch (error) {
      if (acceptsReply()) {
        resetInfoError.set(
          error instanceof ActionError && error.outcome === 'fail'
            ? error.message
            : copy.resetReadFailed,
        )
      }
    } finally {
      if (acceptsReply()) readingReset.set(false)
    }
  }

  async function writeEdit(
    opening: Dialog,
    send: () => ActionHandle,
    successText: string,
  ): Promise<void> {
    if (busy.get()) return

    const acceptsReply = () => isCurrent() && dialog.get() === opening
    editBusy.set(true)
    writeError.set(null)
    try {
      await send().done
      if (!acceptsReply()) return
      closeDialog()
      hilosToasts.push(successText, { severity: 'success' })
    } catch (error) {
      const message = describeWriteError(error)
      // A window closed or opened anew while the write travelled: the refusal
      // still reaches the person who wrote, and no window shows it.
      if (!acceptsReply()) {
        hilosToasts.push(message, { severity: 'error' })
        return
      }
      writeError.set(message)
      editBusy.set(false)
    }
  }

  const stops = [
    subscribeSignal(resetDelete.openState, (open) => {
      if (!open) clearWindow()
    }),
    subscribeSignal(resetDelete.notice, (notice) => {
      if (notice?.kind === 'deleted' && resetDeleteReason.get() === null) {
        resetDeleteReason.set(
          resetSourceAdapter.live.get() === undefined
            ? copy.keyUnavailable
            : copy.alreadyReset,
        )
      }
    }),
    subscribeSignal({ get: () => scopes.page() }, dispose),
    subscribeSignal(viewportSent, suspendWindow),
    subscribeSignal(controller[applyingTableWindow], (applying) => {
      if (applying) suspendWindow()
    }),
    subscribeSignal(subscriptionConfirmed, (confirmed) => {
      if (!confirmed) suspendWindow()
    }),
    subscribeSignal(controller.frame.refusal, (reason) => {
      if (reason !== null) suspendWindow()
    }),
    subscribeSignal(controller.frozenSince, (since) => {
      if (since !== null) suspendWindow()
    }),
    subscribeSignal(controller.appliedWindowRevision, () => {
      if (
        !isCurrent() ||
        !subscriptionConfirmed.get() ||
        connection.state !== 'connected' ||
        controller.hasPendingWindowRequest
      )
        return

      windowReady.set(true)
      if (reset.get()) void readResetInfo()
    }),
    subscribeSignal(resetSource, () => {
      const opening = reset.get()
      const sourceChanged = opening === observedResetOpening
      observedResetOpening = opening
      if (opening) void readResetInfo(sourceChanged)
    }),
  ]

  function dispose(): void {
    if (disposed) return
    disposed = true
    resetDelete.dispose()
    for (const stop of stops) stop()
    closeDialog()
  }

  return {
    editing,
    resetting,
    busy,
    draft,
    editTitle,
    editLabel,
    editError: writeError,
    canSubmitEdit,
    resetTitle,
    resetSource,
    resetInfo,
    resetPreview,
    resetError,
    resetUnavailable,
    readingReset,
    showResetConfirmation,
    canConfirmReset,
    openEditor: (rowKey) => open('edit', rowKey),
    openReset: (rowKey) => open('reset', rowKey),
    openExplanation: (rowKey) => open('explain', rowKey),
    updateDraft(value) {
      if (isCurrent() && edit.get() !== null) draft.set(value)
    },
    async submitEdit() {
      const opening = edit.get()
      if (!opening || !isCurrent() || !canSubmitEdit.get()) return

      const value = draft.get()
      const outcome = opening.row.source === 'none' ? 'set' : 'replaced'
      await writeEdit(
        opening,
        () => sendSet(opening.row.code, value),
        `${opening.row.label} ${outcome}.`,
      )
    },
    async submitReset() {
      const preview = resetPreview.get()
      const row = resetSourceAdapter.live.get()
      if (
        !resetDelete.canSubmit.get() ||
        !preview ||
        !row ||
        !canWrite() ||
        currentResetWindowRevision() === undefined
      )
        return

      const held = { preview, row }
      heldReset.set(held)
      writeError.set(null)
      const acceptsReply = () => isCurrent() && heldReset.get() === held
      let successMessage: string | undefined
      let refused = false
      try {
        await resetDelete.submit(
          (target) =>
            sendReset(
              target.code,
              preview.afterSource,
              preview.warning !== null,
            ),
          async (handle) => {
            try {
              const { message } = await handle.done
              if (!acceptsReply()) return false
              successMessage = message
              return true
            } catch (error) {
              const message = describeWriteError(error)
              if (!acceptsReply()) {
                hilosToasts.push(message, { severity: 'error' })
                return false
              }
              writeError.set(message)
              resetReadResult.set(null)
              refused = true
              return false
            }
          },
        )
      } finally {
        if (heldReset.get() === held) {
          heldReset.set(null)
          if (refused && resetUnavailable.get() === null) void readResetInfo()
        }
      }
      if (successMessage !== undefined)
        hilosToasts.push(successMessage, { severity: 'success' })
    },
    close,
    dispose,
  }
}

function describeWriteError(error: unknown): string {
  if (!(error instanceof ActionError))
    return 'The action failed. Please try again.'
  switch (error.outcome) {
    case 'timeout':
      return 'The action timed out. Please try again.'
    case 'disconnected':
      return 'The connection dropped before the action completed. Please try again.'
    case 'invalid-reply':
      return 'The server answered in a form this page could not read. Please try again.'
    case 'fail':
      return error.message
  }
}
