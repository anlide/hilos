import { useContext, useEffect, useId, useMemo, useState } from 'react'
import {
  createHilosIntegrationsServiceKeyWindows,
  createHilosIntegrationsServiceKeysTable,
  HILOS_INTEGRATIONS_SERVICE_KEYS_COPY,
  hilosServiceKeySectionSearch,
  hilosServiceKeyValue,
  SERVICE_KEY_LABEL_FIELD,
  SERVICE_KEY_SERVICE_FIELD,
  SERVICE_KEY_SOURCE_FIELD,
  type HilosIntegrationsServiceKeysContext,
  type HilosServiceKeyRow,
} from '@hilos/core/admin/integrations'
import {
  HILOS_TABLE_ACTIONS_KEY,
  HilosPages,
  hilosReaderDisplay,
  hilosRoutedPages,
  resolveMountedHilosPath,
} from '@hilos/core/base'

import { HilosAdminPage } from '../../HilosAdminPage.js'
import { HilosEditNotice } from '../../HilosEditNotice.js'
import { HilosFormError } from '../../HilosFormError.js'
import { HilosLink } from '../../HilosLink.js'
import { HilosModal } from '../../HilosModal.js'
import { HilosViewportTable } from '../../HilosViewportTable.js'
import { LoadingButton } from '../../LoadingButton.js'
import { HilosRouterContext } from '../../hilosRouterContext.js'
import { useSignal } from '../../useSignal.js'

/** Props for {@link HilosIntegrationsSecretsPage}. */
export interface HilosIntegrationsSecretsPageProps {
  /** The project's current scopes, connection, and action lifecycle. */
  context: HilosIntegrationsServiceKeysContext
}

type ServiceKeySource = HilosServiceKeyRow['source']
type PageScope = ReturnType<
  HilosIntegrationsServiceKeysContext['scopes']['page']
>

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
  const table = createHilosIntegrationsServiceKeysTable(context)
  const windows = createHilosIntegrationsServiceKeyWindows(context, table)
  table.start()

  return {
    context,
    scope,
    table,
    windows,
    dispose() {
      windows.dispose()
      table.dispose()
    },
  }
}

type ServiceKeysWindowBinding = ReturnType<typeof startServiceKeysWindow>

function ServiceKeysWindow({ window }: { window: ServiceKeysWindowBinding }) {
  const router = useContext(HilosRouterContext)!
  const { table, windows } = window
  const editing = useSignal(windows.editing)
  const resetting = useSignal(windows.resetting)
  const mountedPages = useSignal(hilosRoutedPages)
  useSignal(hilosReaderDisplay)

  return (
    <>
      <HilosViewportTable
        controller={table.controller}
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
                : resolveMountedHilosPath(
                    router.resolvePath,
                    mountedPages,
                    row.sectionPage,
                    row.sectionParams,
                  )
            return (
              <>
                {row.service}
                {row.sectionLabel !== null && (
                  <div
                    className="small"
                    data-id="integrations-service-key-section"
                  >
                    {path ? (
                      <HilosLink
                        to={path}
                        search={hilosServiceKeySectionSearch(row)}
                      >
                        {row.sectionLabel}
                      </HilosLink>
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
          [SERVICE_KEY_SOURCE_FIELD]: (row) => (
            <ServiceKeyValue
              row={row}
              mountedPages={mountedPages}
              resolvePath={router.resolvePath}
            />
          ),
          [HILOS_TABLE_ACTIONS_KEY]: (row, rowKey) =>
            row.settable && (
              <div className="d-flex justify-content-end gap-1">
                <LoadingButton
                  className="btn-sm btn-outline-primary"
                  aria-label={`${actionLabel(row)} ${row.label}`}
                  data-id="integrations-service-key-set"
                  onClick={() => windows.openEditor(rowKey)}
                >
                  <i className="bi bi-key" aria-hidden="true" />
                </LoadingButton>
                {row.source !== 'here' && (
                  <button
                    type="button"
                    className="btn btn-sm btn-outline-secondary"
                    aria-label={`${copy.whyResetUnavailable} for ${row.label}`}
                    data-id="integrations-service-key-reset-info"
                    onClick={() => windows.openExplanation(rowKey)}
                  >
                    <i className="bi bi-question-circle" aria-hidden="true" />
                  </button>
                )}
                <LoadingButton
                  className="btn-sm btn-outline-secondary"
                  disabled={row.source !== 'here'}
                  aria-label={`Reset ${row.label} to default`}
                  data-id="integrations-service-key-reset"
                  onClick={() => windows.openReset(rowKey)}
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
      {editing && <ServiceKeyEditor row={editing} windows={windows} />}
      {resetting && <ServiceKeyReset row={resetting} windows={windows} />}
    </>
  )
}

function actionLabel(row: HilosServiceKeyRow): string {
  return row.source === 'none' ? copy.set : copy.replace
}

function SourceBadge({ label, dataId }: { label: string; dataId?: string }) {
  return (
    <span
      className="badge text-bg-secondary-subtle text-secondary-emphasis"
      data-id={dataId}
    >
      {label}
    </span>
  )
}

function ServiceKeyValue({
  row,
  mountedPages,
  resolvePath,
}: {
  row: HilosServiceKeyRow
  mountedPages: ReadonlySet<string>
  resolvePath: (
    page: string,
    params?: Record<string, string>,
  ) => string | undefined
}) {
  const value = hilosServiceKeyValue(row, mountedPages, resolvePath)

  return (
    <>
      <span
        className="fst-italic small me-2"
        data-id="integrations-service-key-value"
      >
        {value.label}
      </span>{' '}
      {value.sourceLabel && (
        <SourceBadge
          label={value.sourceLabel}
          dataId="integrations-service-key-source"
        />
      )}
      {value.mismatchPath && (
        <div className="small">
          <HilosLink to={value.mismatchPath}>
            {copy.environmentDifferences}
          </HilosLink>
        </div>
      )}
    </>
  )
}

function ServiceKeyEditor({
  row,
  windows,
}: {
  row: HilosServiceKeyRow
  windows: ServiceKeysWindowBinding['windows']
}) {
  const busy = useSignal(windows.busy)
  const title = useSignal(windows.editTitle)
  const label = useSignal(windows.editLabel)
  const error = useSignal(windows.editError)
  const canSubmit = useSignal(windows.canSubmitEdit)
  const formId = useId()
  const inputId = useId()
  const hintId = useId()

  return (
    <HilosModal
      open
      title={title}
      busy={busy}
      onClose={windows.close}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={busy}
            data-id="integrations-service-key-cancel"
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            form={formId}
            type="submit"
            className="btn-primary"
            loading={busy}
            disabled={!canSubmit}
            data-id="integrations-service-key-submit"
          >
            {label}
          </LoadingButton>
        </>
      )}
    >
      <form
        id={formId}
        data-id="integrations-service-key-form"
        onSubmit={(event) => {
          event.preventDefault()
          void windows.submitEdit()
        }}
      >
        <label htmlFor={inputId} className="form-label">
          {row.label}
        </label>
        <input
          id={inputId}
          onChange={(event) => windows.updateDraft(event.currentTarget.value)}
          type="password"
          autoComplete="new-password"
          aria-describedby={hintId}
          className="form-control"
          data-id="integrations-service-key-input"
          data-autofocus
        />
        <p id={hintId} className="form-text mb-0">
          {copy.valuePrecedence}
        </p>
        <p className="form-text mb-0">{copy.usedBy(row.service)}</p>
        <HilosFormError
          message={error}
          dataId="integrations-service-key-error"
          announce
        />
      </form>
    </HilosModal>
  )
}

function ServiceKeyReset({
  row,
  windows,
}: {
  row: HilosServiceKeyRow
  windows: ServiceKeysWindowBinding['windows']
}) {
  const busy = useSignal(windows.busy)
  const title = useSignal(windows.resetTitle)
  const resetConfirmationOpen = title.startsWith(`${copy.resetToDefault} · `)
  const liveSource = useSignal(windows.resetSource)
  const info = useSignal(windows.resetInfo)
  const preview = useSignal(windows.resetPreview)
  const error = useSignal(windows.resetError)
  const unavailable = useSignal(windows.resetUnavailable)
  const reading = useSignal(windows.readingReset)
  const showConfirmation = useSignal(windows.showResetConfirmation)
  const canConfirm = useSignal(windows.canConfirmReset)

  return (
    <HilosModal
      open
      title={title}
      busy={busy}
      initialFocus="dialog"
      onClose={windows.close}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={busy}
            data-id="integrations-service-key-reset-close"
            onClick={requestClose}
          >
            {showConfirmation ? 'Cancel' : 'Close'}
          </button>
          {showConfirmation && (
            <LoadingButton
              className="btn-danger"
              loading={busy}
              disabled={!canConfirm}
              data-id="integrations-service-key-reset-confirm"
              onClick={() => void windows.submitReset()}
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
            {copy.loadingReset}
          </div>
        ) : unavailable || info?.source === 'here' ? (
          <>
            {preview && <p className="mb-2">{copy.removingValue}</p>}
            {liveSource !== undefined && (
              <dl className="row mb-2">
                <ResetSource label={copy.current} source={row.source} />
                {preview && (
                  <ResetSource
                    label={copy.afterReset}
                    source={preview.afterSource}
                  />
                )}
              </dl>
            )}
            {unavailable && !resetConfirmationOpen && (
              <p className="mb-2">{unavailable}</p>
            )}
            {preview?.warning !== null && preview?.warning !== undefined && (
              <p className="alert alert-warning small py-2 mb-2">
                {preview.warning}
              </p>
            )}
          </>
        ) : info ? (
          <p className="mb-2">{info.reason}</p>
        ) : null}
        {resetConfirmationOpen && (
          <HilosEditNotice
            kind={unavailable ? 'deleted' : null}
            text={unavailable ?? ''}
            dataId="integrations-service-key-reset-notice"
          />
        )}
        <HilosFormError
          message={error}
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
        <SourceBadge label={copy.sources[source]} />
      </dd>
    </>
  )
}
