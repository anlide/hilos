// HilosSecurityOauthProviderPage — the framework Hilos OAuth provider page
// (HilosPages.SECURITY_OAUTH_PROVIDER, HIL-286): one provider's fields inside the
// admin shell. The route {providerId} names the provider; the fields and providers
// tables are global, so the core headless presets their provider filter from the
// route and the server narrows both windows to it (createHilosOAuthProviderFields /
// createHilosOAuthProviderSummary). A provider the project does not declare narrows
// them to nothing, and the page says "provider not found". Each non-secret field
// shows its effective value and where it comes from and can be edited or reset
// to env / the recipe — the ↺ asks first, in a confirm dialog built like the
// settings orphan delete. The client secret is write-only — shown as set / not
// set and kept in Integrations, never read back or edited here. The provider's
// recipe is shown as reference, without actions. Writes are tracked actions
// (createHilosSecurityOauthActions): the value redraws from the reactive table after
// the backend echo, never optimistically, and a refusal surfaces with the backend's
// domain phrase. Editing happens in a modal — inline forms are forbidden
// (rules-and-violations.md section E) — and the modal holds its row in focus and
// merges against it through the shared row-edit helper (rowEdit.ts,
// conflict-resolution.md), saying what happened elsewhere on one line of room
// held in advance (HilosEditNotice). Bootstrap classes only
// (styling-rules.md).
import { useContext, useEffect, useMemo, useState } from 'react'
import {
  HILOS_TABLE_ACTIONS_KEY,
  HILOS_INTEGRATIONS_SECRET_POINTER_COPY,
  HilosPages,
  hilosRoutedPages,
  resolveMountedHilosPath,
  computedSignal,
} from '@hilos/core/base'
import {
  createHilosOAuthProviderFields,
  createHilosOAuthProviderSummary,
  createHilosOauthProviderFieldEdit,
  createHilosSecurityOauthActions,
  hilosOauthFieldDisplayValue,
  hilosOAuthProviderKey,
} from '@hilos/core/admin/security'
import type {
  HilosOAuthFieldRow,
  HilosSecurityOauthContext,
} from '@hilos/core/admin/security'

import { ConflictActions } from '../../ConflictActions.js'
import { ConflictHeader } from '../../ConflictHeader.js'
import { HilosActionError } from '../../HilosActionError.js'
import { HilosActionReason } from '../../HilosActionReason.js'
import { HilosAdminPage } from '../../HilosAdminPage.js'
import { HilosEditNotice } from '../../HilosEditNotice.js'
import { HilosHideable } from '../../HilosHideable.js'
import { HilosLink } from '../../HilosLink.js'
import { HilosModal } from '../../HilosModal.js'
import { HilosViewportTable } from '../../HilosViewportTable.js'
import { HilosRouterContext } from '../../hilosRouterContext.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'

/** Props for {@link HilosSecurityOauthProviderPage}. */
export interface HilosSecurityOauthProviderPageProps {
  /** The project context: connection, scope stores, and the action lifecycle. */
  context: HilosSecurityOauthContext
}

/** The source badge label: where a value comes from. */
const SOURCE_LABEL: Record<string, string> = {
  db: 'Set in admin',
  env: 'From env',
  default: 'Default',
}

/** What the reset dialog shows as the value now. */
function resetNowText(row: HilosOAuthFieldRow): string {
  return hilosOauthFieldDisplayValue(row.value)
}

/**
 * The framework OAuth provider page: the provider's fields table with non-secret
 * field edit and reset dialogs, secret status and a Service keys link, and its
 * recipe as reference.
 *
 * @param props The project context (connection, scope stores, action lifecycle).
 */
export function HilosSecurityOauthProviderPage({
  context,
}: HilosSecurityOauthProviderPageProps) {
  const router = useContext(HilosRouterContext)
  const routedPages = useSignal(hilosRoutedPages)
  if (!router) {
    throw new Error(
      'HilosSecurityOauthProviderPage requires a provided router: <HilosRouterContext.Provider value={router}>.',
    )
  }
  const integrationsSecretsPath = resolveMountedHilosPath(
    router.resolvePath,
    routedPages,
    HilosPages.INTEGRATIONS_SECRETS,
  )

  // Both tables follow the full key restored from the route name. Navigation
  // sets their provider filter again and asks the server for its windows.
  const providerSignal = useMemo(
    () =>
      computedSignal(() =>
        hilosOAuthProviderKey(
          (router.currentRoute.get().params.providerId as string | undefined) ??
            '',
        ),
      ),
    [router],
  )
  const providerKey = useSignal(providerSignal)

  const summary = useMemo(
    () => createHilosOAuthProviderSummary(context, providerSignal),
    [context, providerSignal],
  )
  const fields = useMemo(
    () => createHilosOAuthProviderFields(context, providerSignal),
    [context, providerSignal],
  )
  const actions = useMemo(
    () => createHilosSecurityOauthActions(context),
    [context],
  )

  // Edit dialog: one non-secret field of the provider, as the core window has
  // it; this view binds the input.
  const editor = useMemo(
    () => createHilosOauthProviderFieldEdit(fields.controller, actions),
    [fields, actions],
  )

  useEffect(() => {
    summary.start()
    fields.start()
    editor.start()

    return () => {
      editor.dispose()
      summary.dispose()
      fields.dispose()
    }
  }, [summary, fields, editor])

  const summaryRows = useSignal(summary.controller.rows)
  const summaryLoaded = useSignal(summary.controller.loaded)
  // The route provider's own row, or null until it arrives (or when it is not declared).
  const provider = summaryRows[0]?.row ?? null
  // A provider the project does not declare: the window came back empty.
  const notFound = summaryLoaded && summaryRows.length === 0

  const editOpen = useSignal(editor.opened)
  const editSaving = useSignal(editor.saving)
  const editRow = useSignal(editor.row)
  const editForm = useSignal(editor.form)
  const live = useSignal(editor.state)
  const editNoticeText = useSignal(editor.noticeText)
  const editSaveLabel = useSignal(editor.saveLabel)
  const saveAvailable = useSignal(editor.saveAvailable)
  const edit = useTrackedAction()
  const editValue = editForm.value
  const setEditValue = (value: string) => editor.setForm({ value })
  const editNotice = live.notice?.kind ?? null
  const editTitle = editRow ? `Edit · ${editRow.label}` : 'Edit field'

  // The live row the open reset dialog is about: the row the table holds in
  // focus, which the server follows wherever it goes; undefined once the row is
  // gone.
  const liveRow = useSignal(fields.controller.focusedRow)

  // Reset dialog: one field back to env / the recipe, only on confirm. It reads
  // the same live row the edit dialog does — one dialog is open at a time, and the
  // focus is one.
  const [resetOpen, setResetOpen] = useState(false)
  const [resetRow, setResetRow] = useState<HilosOAuthFieldRow | null>(null)
  const reset = useTrackedAction()
  const resetShown = liveRow ?? resetRow
  const resetGone = liveRow === undefined || liveRow.source !== 'db'

  /** Whether a stored value is in force — the only one a reset removes. */
  function canReset(row: HilosOAuthFieldRow): boolean {
    return !row.secret && row.source === 'db'
  }

  /** Why the reset is unavailable, or null while it is available. */
  function resetReason(row: HilosOAuthFieldRow) {
    return canReset(row) ? null : row.resetDisabledReason
  }

  // A provider without its client id is not offered at sign-in, so resetting it
  // may take the provider off the sign-in page.
  const resetStopsSignIn =
    !resetGone &&
    provider?.configured === true &&
    resetShown !== null &&
    resetShown.field === 'client_id' &&
    !resetShown.defaultSetState

  function openEdit(row: HilosOAuthFieldRow): void {
    if (row.secret) {
      return
    }
    // The window takes the row into focus, so the dialog edits the latest
    // committed row and follows it from here; a row that is gone declines to open.
    edit.clearError()
    editor.open(row.key)
  }

  function closeEdit(): void {
    editor.close()
  }

  function acceptMine(): void {
    editor.keepMine()
  }

  function acceptTheirs(): void {
    editor.takeTheirs()
  }

  // Save and Enter go through the window's one door: it refuses, closes an
  // unchanged draft, or dispatches the tracked action and closes on its
  // `::success` reply; a failure stays open with the entered value.
  function submitEdit(): void {
    void editor.save(edit.run)
  }

  function openReset(row: HilosOAuthFieldRow): void {
    if (row.secret) {
      return
    }
    // Flush pending and take the row into focus; a row that is gone declines to
    // open.
    const fresh = fields.controller.focusRow(row.key)
    if (!fresh) {
      return
    }
    reset.clearError()
    setResetRow(fresh)
    setResetOpen(true)
  }

  function closeReset(): void {
    setResetOpen(false)
    fields.controller.releaseFocus()
  }

  async function submitReset(): Promise<void> {
    if (!resetRow || reset.busy || resetGone) {
      return
    }
    if (
      await reset.run(
        actions.sendProviderReset(resetRow.providerKey, resetRow.field),
      )
    ) {
      closeReset()
    }
  }

  return (
    <HilosAdminPage page={HilosPages.SECURITY_OAUTH_PROVIDER}>
      {notFound ? (
        <div
          className="alert alert-warning"
          role="status"
          data-id="hilos-oauth-provider-not-found"
        >
          Provider not found. This application declares no OAuth provider{' '}
          <code>{providerKey}</code>.
        </div>
      ) : (
        <>
          <p className="text-body-secondary mb-3">
            <span className="fw-semibold text-body">{provider?.label}</span>
            <code className="ms-2 small">{providerKey}</code>
          </p>

          <HilosViewportTable
            controller={fields.controller}
            cells={{
              field: (row) => (
                <>
                  <div className="fw-semibold">{row.label}</div>
                  <code className="small text-body-secondary">{row.field}</code>
                </>
              ),
              value: (row) =>
                row.secret ? (
                  <>
                    <span
                      className="text-body-secondary fst-italic"
                      data-id={`hilos-oauth-field-value-${row.field}`}
                    >
                      {row.setState ? 'Set' : 'Not set'}
                    </span>{' '}
                    <span className="small text-body-secondary">
                      {HILOS_INTEGRATIONS_SECRET_POINTER_COPY.field}
                    </span>
                  </>
                ) : (
                  <span data-id={`hilos-oauth-field-value-${row.field}`}>
                    {hilosOauthFieldDisplayValue(row.value)}
                  </span>
                ),
              source: (row) => (
                <span className="badge text-bg-secondary-subtle text-secondary-emphasis">
                  {SOURCE_LABEL[row.source] ?? row.source}
                </span>
              ),
              [HILOS_TABLE_ACTIONS_KEY]: (row) =>
                row.secret ? (
                  integrationsSecretsPath ? (
                    <HilosLink
                      to={integrationsSecretsPath}
                      className="btn btn-sm btn-outline-secondary text-nowrap"
                      data-id={`hilos-oauth-field-integrations-${row.field}`}
                    >
                      <i
                        className="bi bi-box-arrow-up-right me-1"
                        aria-hidden="true"
                      />
                      Integrations
                    </HilosLink>
                  ) : null
                ) : (
                  <>
                    <button
                      type="button"
                      className="btn btn-sm btn-outline-primary"
                      title="Edit"
                      aria-label={`Edit ${row.label}`}
                      data-id={`hilos-oauth-field-edit-${row.field}`}
                      onClick={() => openEdit(row)}
                    >
                      <i className="bi bi-pencil" aria-hidden="true" />
                    </button>
                    <HilosActionReason reason={resetReason(row)} />
                    <button
                      type="button"
                      className="btn btn-sm btn-outline-secondary"
                      title="Reset to default"
                      aria-label="Reset to default"
                      disabled={!canReset(row)}
                      data-id={`hilos-oauth-field-reset-${row.field}`}
                      onClick={() => openReset(row)}
                    >
                      <i
                        className="bi bi-arrow-counterclockwise"
                        aria-hidden="true"
                      />
                    </button>
                  </>
                ),
            }}
          />

          {provider ? (
            <section
              className="card mt-4"
              aria-labelledby="hilos-oauth-recipe-heading"
              data-id="hilos-oauth-recipe"
            >
              <div className="card-body">
                <h2 id="hilos-oauth-recipe-heading" className="h6 mb-1">
                  Recipe
                </h2>
                <p className="small text-body-secondary mb-3">
                  {provider.builtIn
                    ? 'Shipped by Hilos for this provider. It is not edited here.'
                    : 'Declared by this application for a provider Hilos ships no recipe for.'}
                </p>
                <dl className="row small mb-0">
                  <dt className="col-sm-4">Authorization endpoint</dt>
                  <dd className="col-sm-8">
                    <code>{provider.authorizeUrl}</code>
                  </dd>
                  <dt className="col-sm-4">Token endpoint</dt>
                  <dd className="col-sm-8">
                    <code>{provider.tokenUrl}</code>
                  </dd>
                  <dt className="col-sm-4">Userinfo endpoint</dt>
                  <dd className="col-sm-8">
                    <code>{provider.userInfoUrl}</code>
                  </dd>
                  <dt className="col-sm-4">Account id field</dt>
                  <dd className="col-sm-8">
                    <code>{provider.subjectKey}</code>
                  </dd>
                  <dt className="col-sm-4">Email field</dt>
                  <dd className="col-sm-8">
                    <code>{provider.emailKey}</code>
                  </dd>
                  <dt className="col-sm-4">Name field</dt>
                  <dd className="col-sm-8 mb-0">
                    <code>{provider.nameKey}</code>
                  </dd>
                </dl>
              </div>
            </section>
          ) : null}
        </>
      )}

      <HilosModal
        open={editOpen}
        busy={editSaving}
        confirmOnClose={live.dirty}
        aria-label={editTitle}
        onClose={closeEdit}
        header={<ConflictHeader title={editTitle} conflict={live.conflict} />}
        actions={({ requestClose }) => (
          <ConflictActions
            conflict={live.conflict}
            disableSave={!saveAvailable}
            saveLabel={editSaveLabel}
            onSave={() => void submitEdit()}
            onAcceptMine={acceptMine}
            onAcceptTheirs={acceptTheirs}
            cancelButton={
              <button
                type="button"
                className="btn btn-secondary"
                disabled={editSaving}
                onClick={requestClose}
              >
                Cancel
              </button>
            }
            saveButton={({ disabled, onSave }) => (
              <LoadingButton
                className="btn-primary"
                loading={edit.busy}
                disabled={disabled}
                data-id="hilos-oauth-field-save"
                onClick={onSave}
              >
                {editSaveLabel}
              </LoadingButton>
            )}
          />
        )}
      >
        <HilosActionError action={edit} detailsTitle="Couldn't save" />
        {editRow ? (
          <form
            onSubmit={(event) => {
              event.preventDefault()
              void submitEdit()
            }}
          >
            <label className="form-label" htmlFor="hilos-oauth-field-input">
              {editRow.label}
            </label>
            <input
              id="hilos-oauth-field-input"
              type="text"
              autoComplete="off"
              className="form-control"
              data-id="hilos-oauth-field-input"
              data-autofocus
              value={editValue}
              onChange={(event) => setEditValue(event.target.value)}
            />
            <HilosEditNotice
              kind={editNotice}
              text={editNoticeText}
              dataId="hilos-oauth-field-edit-notice"
            />
          </form>
        ) : null}
      </HilosModal>

      <HilosModal
        open={resetOpen}
        title={resetRow ? `Reset · ${resetRow.label}` : 'Reset field'}
        busy={reset.busy}
        initialFocus="dialog"
        onClose={closeReset}
        actions={({ requestClose }) => (
          <>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={reset.busy}
              onClick={requestClose}
            >
              Cancel
            </button>
            <LoadingButton
              className="btn-danger"
              loading={reset.busy}
              disabled={resetGone}
              data-id="hilos-oauth-field-reset-confirm"
              onClick={() => void submitReset()}
            >
              Reset
            </LoadingButton>
          </>
        )}
      >
        <HilosActionError
          action={reset}
          detailsTitle="Couldn't reset the field"
        />
        {resetShown ? (
          <dl className="row mb-0">
            <dt className="col-4">Now</dt>
            <dd
              className="col-8 text-break"
              data-id="hilos-oauth-field-reset-now"
            >
              {resetNowText(resetShown)}
            </dd>
            <dt className="col-4">Back to</dt>
            <dd
              className="col-8 text-break"
              data-id="hilos-oauth-field-reset-default"
            >
              <HilosHideable value={resetShown.defaultValue}>
                {(value) => hilosOauthFieldDisplayValue(value)}
              </HilosHideable>{' '}
              <span className="badge text-bg-secondary-subtle text-secondary-emphasis ms-2">
                {SOURCE_LABEL[resetShown.defaultSource] ??
                  resetShown.defaultSource}
              </span>
            </dd>
          </dl>
        ) : null}
        <div className="hilos-stack mt-2 text-body-secondary">
          <p className="mb-0 invisible" aria-hidden="true" inert>
            After this reset, sign-in with {provider?.label} stops being
            offered.
          </p>
          {resetStopsSignIn ? (
            <p className="mb-0" data-id="hilos-oauth-field-reset-signin">
              After this reset, sign-in with {provider?.label} stops being
              offered.
            </p>
          ) : null}
        </div>
        {resetGone ? (
          <p
            className="mb-0 mt-2 text-body-secondary"
            data-id="hilos-oauth-field-reset-gone"
          >
            Already reset elsewhere.
          </p>
        ) : null}
      </HilosModal>
    </HilosAdminPage>
  )
}
