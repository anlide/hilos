import { useContext, useEffect, useId, useMemo, useRef, useState } from 'react'
import {
  createHilosIntegrationsServiceKeyActions,
  createHilosIntegrationsServiceKeysTable,
  HILOS_INTEGRATIONS_SERVICE_KEYS_COPY,
  SERVICE_KEY_LABEL_FIELD,
  SERVICE_KEY_SERVICE_FIELD,
  SERVICE_KEY_SOURCE_FIELD,
  type HilosIntegrationsServiceKeysContext,
  type HilosServiceKeyRow,
  type ServiceKeyResetInfo,
} from '@hilos/core/admin/integrations'
import {
  ActionError,
  computedSignal,
  createSignal,
  formatNumber,
  HILOS_TABLE_ACTIONS_KEY,
  HilosPages,
  hilosReaderDisplay,
  hilosToasts,
  subscribeSignal,
  type ActionHandle,
} from '@hilos/core/base'

import { HilosAdminPage } from '../../HilosAdminPage.js'
import { HilosFormError } from '../../HilosFormError.js'
import { HilosLink } from '../../HilosLink.js'
import { HilosModal } from '../../HilosModal.js'
import { HilosViewportTable } from '../../HilosViewportTable.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useLookOnly } from '../../hilosLookOnly.js'
import { HilosRouterContext } from '../../hilosRouterContext.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'

/** Props for {@link HilosIntegrationsSecretsPage}. */
export interface HilosIntegrationsSecretsPageProps {
  /** The project's current scopes, connection, and action lifecycle. */
  context: HilosIntegrationsServiceKeysContext
}

type ServiceKeySource = HilosServiceKeyRow['source']
type PageScope = ReturnType<
  HilosIntegrationsServiceKeysContext['scopes']['page']
>

type KeyDialog = {
  readonly kind: 'edit' | 'reset'
  readonly row: HilosServiceKeyRow
}

const copy = HILOS_INTEGRATIONS_SERVICE_KEYS_COPY
const page = HilosPages.INTEGRATIONS_SECRETS

/** Mount a live viewport for the current Service keys page scope. */
export function HilosIntegrationsSecretsPage({
  context,
}: HilosIntegrationsSecretsPageProps) {
  const scope = useSignal(
    useMemo(() => ({ get: () => context.scopes.page() }), [context]),
  )
  const [window, setWindow] = useState<ReturnType<
    typeof startServiceKeysWindow
  > | null>(null)

  useEffect(() => {
    if (scope?.key !== page) return
    const binding = startServiceKeysWindow(context, scope)
    setWindow(binding)

    return binding.dispose
  }, [context, scope])

  return (
    <HilosAdminPage
      page={HilosPages.INTEGRATIONS_SECRETS}
      headKind="section"
      tabsLabel="Integrations pages"
    >
      {window?.context === context && window.scope === scope && (
        <ServiceKeysWindow window={window} />
      )}
    </HilosAdminPage>
  )
}

function startServiceKeysWindow(
  context: HilosIntegrationsServiceKeysContext,
  scope: PageScope,
) {
  const { connection, scopes } = context
  const table = createHilosIntegrationsServiceKeysTable(context)
  const { controller } = table
  const dialog = createSignal<KeyDialog | null>(null)
  const windowReady = createSignal(false)
  const offState = connection.on('state', (state) => {
    if (state !== 'connected') windowReady.set(false)
  })
  // Reconnect alone leaves the old row in view. Wait for the controller to
  // accept a new window and renew its focus before asking the key owner.
  const offWindow = subscribeSignal(controller.appliedWindowRevision, () => {
    if (connection.state === 'connected') windowReady.set(true)
  })
  const focusedSource = computedSignal(() => {
    const row = controller.focusedRow.get()
    return row?.settable ? row.source : undefined
  })
  const resetTarget = computedSignal(() => ({
    ready: windowReady.get(),
    source: focusedSource.get(),
  }))
  table.start()

  return {
    context,
    scope,
    controller,
    dialog,
    windowReady,
    resetTarget,
    actions: createHilosIntegrationsServiceKeyActions(context),
    isCurrent: (opening: KeyDialog) =>
      dialog.get() === opening && scopes.page() === scope,
    dispose() {
      dialog.set(null)
      offState()
      offWindow()
      table.dispose()
    },
  }
}

type ServiceKeysWindowBinding = ReturnType<typeof startServiceKeysWindow>

function ServiceKeysWindow({ window }: { window: ServiceKeysWindowBinding }) {
  const router = useContext(HilosRouterContext)!
  const dialog = useSignal(window.dialog)
  useSignal(hilosReaderDisplay)

  function openDialog(kind: KeyDialog['kind'], rowKey: string): void {
    const row = window.controller.focusRow(rowKey)
    if (row?.settable) window.dialog.set({ kind, row })
    else window.controller.releaseFocus()
  }

  function closeDialog(): void {
    window.dialog.set(null)
    window.controller.releaseFocus()
  }

  function finishDialog(opening: KeyDialog, message?: string): void {
    if (!window.isCurrent(opening)) return
    closeDialog()
    if (message !== undefined)
      hilosToasts.push(message, { severity: 'success' })
  }

  return (
    <>
      <HilosViewportTable
        controller={window.controller}
        cells={{
          [SERVICE_KEY_LABEL_FIELD]: (row) => (
            <>
              {row.label}
              <div
                className="small text-body-secondary text-break"
                data-id="integrations-service-key-code"
              >
                {row.code}
              </div>
            </>
          ),
          [SERVICE_KEY_SERVICE_FIELD]: (row) => {
            const path =
              row.sectionPage === null
                ? undefined
                : router.resolvePath(row.sectionPage, row.sectionParams)
            return (
              <>
                {row.service}
                {row.sectionLabel !== null && (
                  <div
                    className="small"
                    data-id="integrations-service-key-section"
                  >
                    {path ? (
                      <HilosLink to={path}>{row.sectionLabel}</HilosLink>
                    ) : (
                      <span className="text-body-secondary">
                        {row.sectionLabel}
                      </span>
                    )}
                  </div>
                )}
              </>
            )
          },
          [SERVICE_KEY_SOURCE_FIELD]: (row) => <ServiceKeyValue row={row} />,
          [HILOS_TABLE_ACTIONS_KEY]: (row, rowKey) =>
            row.settable && (
              <div className="d-flex justify-content-end gap-1">
                <LoadingButton
                  className="btn-sm btn-outline-primary"
                  aria-label={`${actionLabel(row)} ${row.label}`}
                  data-id="integrations-service-key-set"
                  onClick={() => openDialog('edit', rowKey)}
                >
                  <i className="bi bi-key" aria-hidden="true" />
                </LoadingButton>
                {row.source !== 'here' && (
                  <button
                    type="button"
                    className="btn btn-sm btn-outline-secondary"
                    aria-label={`Why reset is unavailable for ${row.label}`}
                    data-id="integrations-service-key-reset-info"
                    onClick={() => openDialog('reset', rowKey)}
                  >
                    <i className="bi bi-question-circle" aria-hidden="true" />
                  </button>
                )}
                <LoadingButton
                  className="btn-sm btn-outline-secondary"
                  disabled={row.source !== 'here'}
                  aria-label={`Reset ${row.label} to default`}
                  data-id="integrations-service-key-reset"
                  onClick={() => openDialog('reset', rowKey)}
                >
                  <i
                    className="bi bi-arrow-counterclockwise"
                    aria-hidden="true"
                  />
                </LoadingButton>
              </div>
            ),
        }}
      />
      {dialog?.kind === 'edit' && (
        <ServiceKeyEditor
          opening={dialog}
          window={window}
          close={closeDialog}
          finish={finishDialog}
        />
      )}
      {dialog?.kind === 'reset' && (
        <ServiceKeyReset
          opening={dialog}
          window={window}
          close={closeDialog}
          finish={finishDialog}
        />
      )}
    </>
  )
}

function actionLabel(row: HilosServiceKeyRow): string {
  return row.source === 'none' ? 'Set' : 'Replace'
}

function SourceBadge({
  source,
  dataId,
}: {
  source: ServiceKeySource
  dataId?: string
}) {
  return (
    <span
      className="badge text-bg-secondary-subtle text-secondary-emphasis"
      data-id={dataId}
    >
      {copy.sources[source]}
    </span>
  )
}

function valueStatus(row: HilosServiceKeyRow): {
  label: string
  source?: ServiceKeySource
  hasDifferences?: boolean
} {
  const { source, envPresence } = row
  if (source === 'here' || envPresence === undefined) {
    return { label: source === 'none' ? copy.notSet : copy.set, source }
  }
  if (envPresence.state === 'pending')
    return { label: 'Checking environment coverage' }

  const { setNodes, totalNodes, unansweredNodes } = envPresence
  const reportedNodes = totalNodes - unansweredNodes
  if (reportedNodes === 0) return { label: 'No nodes have reported' }
  if (unansweredNodes === 0 && (setNodes === 0 || setNodes === totalNodes)) {
    return { label: setNodes === 0 ? copy.notSet : copy.set, source }
  }

  const status =
    setNodes === 0
      ? 'Not set on reporting nodes'
      : `Set on ${formatNumber(setNodes)} of ${formatNumber(totalNodes)} nodes`
  const unanswered =
    unansweredNodes === 1
      ? '1 node has not reported'
      : `${formatNumber(unansweredNodes)} nodes have not reported`

  return {
    label: unansweredNodes === 0 ? status : `${status} · ${unanswered}`,
    source: setNodes === 0 ? undefined : source,
    hasDifferences: setNodes > 0 && setNodes < reportedNodes,
  }
}

function ServiceKeyValue({ row }: { row: HilosServiceKeyRow }) {
  const router = useContext(HilosRouterContext)!
  const value = valueStatus(row)
  const mismatchPath =
    value.hasDifferences && row.daemonMismatchPage
      ? router.resolvePath(row.daemonMismatchPage, {})
      : undefined

  return (
    <>
      <span
        className="fst-italic small me-2"
        data-id="integrations-service-key-value"
      >
        {value.label}
      </span>{' '}
      {value.source && (
        <SourceBadge
          source={value.source}
          dataId="integrations-service-key-source"
        />
      )}
      {mismatchPath && (
        <div className="small">
          <HilosLink to={mismatchPath}>Environment differences</HilosLink>
        </div>
      )}
    </>
  )
}

type DialogProps = {
  opening: KeyDialog
  window: ServiceKeysWindowBinding
  close: () => void
  finish: (opening: KeyDialog, message?: string) => void
}

function ServiceKeyEditor({ opening, window, close, finish }: DialogProps) {
  const edit = useTrackedAction({ toast: false })
  const lookOnly = useLookOnly()
  const liveRow = useSignal(window.controller.focusedRow)
  const ready = useSignal(window.windowReady)
  const inputRef = useRef<HTMLInputElement>(null)
  const [hasDraft, setHasDraft] = useState(false)
  const submitting = useRef(false)
  const formId = useId()
  const inputId = useId()
  const hintId = useId()
  const { row } = opening
  const label = actionLabel(row)
  const available = liveRow?.settable === true

  async function submit(): Promise<void> {
    const draft = inputRef.current?.value
    if (
      !draft ||
      lookOnly.locked ||
      submitting.current ||
      !window.isCurrent(opening) ||
      !window.windowReady.get() ||
      !window.controller.focusedRow.get()?.settable
    )
      return

    submitting.current = true
    const saved = await edit.run(window.actions.sendSet(row.code, draft))
    submitting.current = false
    if (saved)
      finish(
        opening,
        `${row.label} ${row.source === 'none' ? 'set' : 'replaced'}.`,
      )
  }

  return (
    <HilosModal
      open
      title={`${label} · ${row.label}`}
      busy={edit.busy}
      onClose={close}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={edit.busy}
            data-id="integrations-service-key-cancel"
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            form={formId}
            type="submit"
            className="btn-primary"
            loading={edit.busy}
            disabled={!hasDraft || !available || !ready}
            data-id="integrations-service-key-submit"
          >
            {available ? label : 'Deleted'}
          </LoadingButton>
        </>
      )}
    >
      <form
        id={formId}
        data-id="integrations-service-key-form"
        onSubmit={(event) => {
          event.preventDefault()
          void submit()
        }}
      >
        <label htmlFor={inputId} className="form-label">
          {row.label}
        </label>
        <input
          id={inputId}
          ref={inputRef}
          onChange={(event) => setHasDraft(event.currentTarget.value !== '')}
          type="password"
          autoComplete="new-password"
          aria-describedby={hintId}
          className="form-control"
          data-id="integrations-service-key-input"
          data-autofocus
        />
        <p id={hintId} className="form-text mb-0">
          The value entered here takes precedence over the environment.
        </p>
        <p className="form-text mb-0">Used by {row.service}.</p>
        <HilosFormError
          message={edit.error}
          dataId="integrations-service-key-error"
          announce
        />
      </form>
    </HilosModal>
  )
}

type ResetTarget = ReturnType<ServiceKeysWindowBinding['resetTarget']['get']>

function ServiceKeyReset({ opening, window, close, finish }: DialogProps) {
  const reset = useTrackedAction({ toast: false })
  const lookOnly = useLookOnly()
  const target = useSignal(window.resetTarget)
  const [retry, setRetry] = useState(0)
  const request = useRef<{
    target: ResetTarget
    retry: number
    handle: ActionHandle<ServiceKeyResetInfo>
  } | null>(null)
  const [result, setResult] = useState<{
    target: ResetTarget
    retry: number
    info?: ServiceKeyResetInfo
    error?: string
  } | null>(null)
  const submitting = useRef(false)
  const { row } = opening
  const openedForReset = row.source === 'here'
  const unavailable =
    target.source === undefined
      ? 'This key is no longer available.'
      : openedForReset && target.source !== 'here'
        ? 'Already reset elsewhere.'
        : null
  const guidance =
    result?.target === target && result.retry === retry ? result : null
  const info = guidance?.info
  const currentSource = info?.source ?? target.source
  const preview = openedForReset && info?.source === 'here' ? info : undefined
  const showConfirmation =
    openedForReset && (info === undefined || preview !== undefined)

  useEffect(() => {
    if (
      !target.ready ||
      unavailable !== null ||
      submitting.current ||
      !window.isCurrent(opening)
    )
      return
    let current = true
    // StrictMode can replay this effect while the first read is still pending.
    if (request.current?.target !== target || request.current.retry !== retry) {
      request.current = {
        target,
        retry,
        handle: window.actions.sendResetInfo(row.code),
      }
    }
    const accept = () =>
      current &&
      window.isCurrent(opening) &&
      window.resetTarget.get() === target
    void request.current.handle.done.then(
      ({ reply }) => {
        if (accept()) {
          setResult({ target, retry, info: reply })
        }
      },
      (error: unknown) => {
        if (accept()) {
          const message =
            error instanceof ActionError && error.outcome === 'fail'
              ? error.message
              : 'Could not read reset details. Please try again.'
          setResult({ target, retry, error: message })
        }
      },
    )
    return () => {
      current = false
    }
  }, [opening, retry, row.code, target, unavailable, window])

  async function submit(): Promise<void> {
    if (
      !preview ||
      lookOnly.locked ||
      submitting.current ||
      !window.isCurrent(opening) ||
      window.resetTarget.get() !== target
    )
      return

    submitting.current = true
    const handle = window.actions.sendReset(
      row.code,
      preview.afterSource,
      preview.warning !== null,
    )
    const succeeded = await reset.run(handle)
    submitting.current = false
    if (succeeded) {
      finish(opening, (await handle.done).message)
    } else if (window.isCurrent(opening)) {
      setRetry((previous) => previous + 1)
    }
  }

  const title = openedForReset ? 'Reset to default' : 'Why reset is unavailable'
  const reading = unavailable === null && guidance === null && !reset.busy

  return (
    <HilosModal
      open
      title={`${title} · ${row.label}`}
      busy={reset.busy}
      initialFocus="dialog"
      onClose={close}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={reset.busy}
            data-id="integrations-service-key-reset-close"
            onClick={requestClose}
          >
            {showConfirmation ? 'Cancel' : 'Close'}
          </button>
          {showConfirmation && (
            <LoadingButton
              className="btn-danger"
              loading={reset.busy}
              disabled={preview === undefined || unavailable !== null}
              data-id="integrations-service-key-reset-confirm"
              onClick={() => void submit()}
            >
              Reset
            </LoadingButton>
          )}
        </>
      )}
    >
      <div data-id="integrations-service-key-reset-dialog">
        {reading ? (
          <div role="status" className="mb-3 text-body-secondary">
            Loading reset details…
          </div>
        ) : unavailable || info?.source === 'here' ? (
          <>
            {preview && (
              <p className="mb-2">This removes the key value set here.</p>
            )}
            {currentSource && (
              <dl className="row mb-2">
                <ResetSource label="Current" source={currentSource} />
                {preview && (
                  <ResetSource
                    label="After reset"
                    source={preview.afterSource}
                  />
                )}
              </dl>
            )}
            {unavailable && <p className="mb-2">{unavailable}</p>}
            {preview?.warning != null && (
              <p className="alert alert-warning small py-2 mb-2">
                {preview.warning}
              </p>
            )}
          </>
        ) : info ? (
          <p className="mb-2">{info.reason}</p>
        ) : null}
        <HilosFormError
          message={reset.error ?? guidance?.error ?? null}
          dataId="integrations-service-key-reset-error"
          announce
        />
      </div>
    </HilosModal>
  )
}

function ResetSource({
  label,
  source,
}: {
  label: string
  source: ServiceKeySource
}) {
  return (
    <>
      <dt className="col-4 fw-normal text-body-secondary">{label}</dt>
      <dd className="col-8">
        <span className="fst-italic me-2">
          {source === 'none' ? copy.notSet : copy.set}
        </span>{' '}
        <SourceBadge source={source} />
      </dd>
    </>
  )
}
