import {
  captureCurrentSocket,
  ownsTableWindow,
} from '../../connection/HilosConnection.js'
import {
  ActionError,
  type ActionHandle,
} from '../../connection/actionLifecycle.js'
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
  kind: 'edit' | 'reset' | 'explain'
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
  const busy = createSignal(false)
  const writeError = createSignal<string | null>(null)
  const windowReady = createSignal(false)
  const resetReadResult = createSignal<{
    info: ServiceKeyResetInfo
    revision: number
  } | null>(null)
  const resetInfoError = createSignal<string | null>(null)
  const readingReset = createSignal(false)
  let resetRead = 0
  let observedResetOpening: Dialog | null = null

  const edit = computedSignal(() => {
    const current = dialog.get()
    return current?.kind === 'edit' ? current : null
  })
  const reset = computedSignal(() => {
    const current = dialog.get()
    return current && current.kind !== 'edit' ? current : null
  })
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
    const title =
      current.kind === 'reset' ? copy.resetToDefault : copy.whyResetUnavailable

    return `${title} · ${current.row.label}`
  })
  const resetSource = computedSignal(() =>
    reset.get() ? focused.get()?.source : undefined,
  )
  const resetInfo = computedSignal(() => {
    const result = resetReadResult.get()
    return result?.revision === controller.appliedWindowRevision.get()
      ? result.info
      : null
  })
  const resetting = computedSignal(() => {
    const opening = reset.get()
    if (!opening) return null

    const liveSource = resetSource.get()
    const source =
      opening.kind === 'explain' && liveSource !== undefined
        ? (resetInfo.get()?.source ?? liveSource)
        : liveSource
    return source === undefined || source === opening.row.source
      ? opening.row
      : { ...opening.row, source }
  })
  const resetUnavailable = computedSignal(() => {
    if (!reset.get()) return null
    const source = resetSource.get()
    if (source === undefined) return copy.keyUnavailable
    if (reset.get()?.kind === 'reset' && source !== 'here')
      return copy.alreadyReset

    return null
  })
  const resetPreview = computedSignal(() => {
    const info = resetInfo.get()
    return reset.get()?.kind === 'reset' && info?.source === 'here'
      ? info
      : null
  })
  const showResetConfirmation = computedSignal(
    () =>
      reset.get()?.kind === 'reset' &&
      (resetInfo.get() === null || resetPreview.get() !== null),
  )
  const canConfirmReset = computedSignal(
    () =>
      windowReady.get() &&
      resetUnavailable.get() === null &&
      resetPreview.get() !== null &&
      canWrite(),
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
    clearResetInfo()
  }

  function close(): void {
    observedResetOpening = null
    dialog.set(null)
    draft.set('')
    busy.set(false)
    writeError.set(null)
    clearResetInfo()
    controller.releaseFocus()
  }

  function open(kind: Dialog['kind'], rowKey: string): void {
    if (!isCurrent() || (kind !== 'explain' && !canWrite())) return
    close()
    controller.focusRow(rowKey)
    const row = controller.focusedRow.get()
    if (
      !isCurrent() ||
      !row?.settable ||
      (kind === 'explain' && row.source === 'here')
    ) {
      controller.releaseFocus()
      return
    }

    dialog.set({
      kind: kind === 'reset' && row.source !== 'here' ? 'explain' : kind,
      rowKey,
      row,
    })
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
      const { reply } = await sendResetInfo(opening.row.code).done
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

  async function write(
    opening: Dialog,
    send: () => ActionHandle,
    successText?: string,
  ): Promise<void> {
    if (busy.get()) return

    const acceptsReply = () => isCurrent() && dialog.get() === opening
    busy.set(true)
    writeError.set(null)
    try {
      const { message } = await send().done
      if (!acceptsReply()) return
      close()
      const toast = successText ?? message
      if (toast !== undefined) hilosToasts.push(toast, { severity: 'success' })
    } catch (error) {
      const message = describeWriteError(error)
      // A window closed or opened anew while the write travelled: the refusal
      // still reaches the person who wrote, and no window shows it.
      if (!acceptsReply()) {
        hilosToasts.push(message, { severity: 'error' })
        return
      }
      writeError.set(message)
      if (opening.kind === 'reset') resetReadResult.set(null)
      busy.set(false)
      if (opening.kind === 'reset') void readResetInfo()
    }
  }

  const stops = [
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
    for (const stop of stops) stop()
    close()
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
      await write(
        opening,
        () => sendSet(opening.row.code, value),
        `${opening.row.label} ${outcome}.`,
      )
    },
    async submitReset() {
      const opening = reset.get()
      const preview = resetPreview.get()
      if (
        !opening ||
        !preview ||
        currentResetWindowRevision() === undefined ||
        !canConfirmReset.get()
      )
        return

      await write(opening, () =>
        sendReset(
          opening.row.code,
          preview.afterSource,
          preview.warning !== null,
        ),
      )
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
