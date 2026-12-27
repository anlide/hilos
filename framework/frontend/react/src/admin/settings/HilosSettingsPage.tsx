// HilosSettingsPage — the framework Hilos settings page (HilosPages.SETTINGS):
// the cataloged settings table inside the admin shell. Every row is a catalog key
// merged with its persisted override, so the key set is fixed — there is no free
// "add a setting" (data-model.md, "Cataloged tables"). A row's own actions are the
// only mutations: set a custom value on an on-default key (add-by-key), edit or
// reset an override, or delete an orphan. The ↺ beside the pencil resets
// through a confirm dialog built like the orphan delete — never in one click. The table, the frame it declares (its
// columns, search, and empty words), the row view-model, and the add/update/delete
// round-trips are the core headless's (createHilosSettingsTable /
// createHilosSettingsActions); this view owns only the markup, so a project mounts
// it by passing its HilosSettingsContext and declares the catalog on its backend.
// The edit dialog is the core row-edit session over the focused row
// (createHilosSettingEdit, rowEditSession.ts, conflict-resolution.md): it merges
// against the live row and says what happened elsewhere on one line of room held
// in advance (HilosEditNotice); this view binds the switch and the text.
// Authoritative-backend: a submit dispatches a tracked action and the dialog
// closes on its `::success` reply (useTrackedAction, step 7.4); a failure surfaces
// as a toast and leaves the dialog open with the entered value (toasts.md).
// Bootstrap classes only (styling-rules.md).
import { useContext, useEffect, useMemo, useState } from 'react'
import {
  createSignal,
  HILOS_TABLE_ACTIONS_KEY,
  HilosPages,
  type Hideable,
} from '@hilos/core/base'
import {
  SETTING_KEY_FIELD,
  SETTING_VALUE_FIELD,
  createHilosSettingDelete,
  createHilosSettingEdit,
  createHilosSettingReset,
  createHilosSettingsActions,
  createHilosSettingsTable,
  hasCustomValue,
  isOrphanSetting,
} from '@hilos/core/admin/settings'
import type {
  HilosSettingDelete,
  HilosSettingReset,
  HilosSettingRow,
  HilosSettingsContext,
} from '@hilos/core/admin/settings'

import { ConflictActions } from '../../ConflictActions.js'
import { ConflictHeader } from '../../ConflictHeader.js'
import { HilosActionError } from '../../HilosActionError.js'
import { HilosActionReason } from '../../HilosActionReason.js'
import { HilosAdminPage } from '../../HilosAdminPage.js'
import { HilosEditNotice } from '../../HilosEditNotice.js'
import { useLookOnly } from '../../hilosLookOnly.js'
import { HilosModal } from '../../HilosModal.js'
import { HilosRouterContext } from '../../hilosRouterContext.js'
import { HilosViewportTable } from '../../HilosViewportTable.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'
import { HilosSettingValueCell } from './HilosSettingValueCell.js'

/** Props for {@link HilosSettingsPage}. */
export interface HilosSettingsPageProps {
  /** The project context: scope stores and the action lifecycle. */
  context: HilosSettingsContext
}

/** Map a setting type to the value input it edits with. */
function inputType(type: string | undefined): 'text' | 'number' | 'checkbox' {
  if (type === 'boolean') {
    return 'checkbox'
  }
  if (type === 'integer' || type === 'float') {
    return 'number'
  }

  return 'text'
}

function inputStep(type: string | undefined): 'any' | undefined {
  return type === 'float' ? 'any' : undefined
}

function resetReason(row: HilosSettingRow): Hideable<string | null> {
  return hasCustomValue(row) ? null : row.resetDisabledReason
}

/**
 * The framework settings admin page: the cataloged table with per-row edit /
 * reset / delete dialogs.
 *
 * @param props The project context (scope stores + action lifecycle).
 */
export function HilosSettingsPage({ context }: HilosSettingsPageProps) {
  return (
    <HilosAdminPage page={HilosPages.SETTINGS} headKind="section">
      <HilosSettingsContent context={context} />
    </HilosAdminPage>
  )
}

function HilosSettingsContent({ context }: HilosSettingsPageProps) {
  const lookOnly = useLookOnly()
  const router = useContext(HilosRouterContext)
  const settings = useMemo(
    () => createHilosSettingsTable(context, router ?? undefined),
    [context, router],
  )
  const actions = useMemo(() => createHilosSettingsActions(context), [context])

  // Edit dialog: one row's custom value (or a reset back to the catalog
  // default), as the core window has it; this view binds the switch and the text.
  const editor = useMemo(
    () => createHilosSettingEdit(settings.controller, actions),
    [settings, actions],
  )
  const edit = useTrackedAction()

  const deleter = useMemo(
    () => createHilosSettingDelete(context, settings.controller, actions),
    [context, settings, actions],
  )
  const resetter = useMemo(
    () => createHilosSettingReset(context, settings.controller, actions),
    [context, settings, actions],
  )
  // Keep the row windows active for the lifetime of the table.
  useEffect(() => {
    settings.start()
    editor.start()
    deleter.start()
    resetter.start()

    return () => {
      editor.dispose()
      deleter.dispose()
      resetter.dispose()
      settings.dispose()
    }
  }, [settings, editor, deleter, resetter])

  // Remount the action runner for every opening, even for the same row.
  const [deleteOpenings] = useState(() => createSignal(0))
  const deleteOpening = useSignal(deleteOpenings)
  const [resetOpenings] = useState(() => createSignal(0))
  const resetOpening = useSignal(resetOpenings)

  const editOpen = useSignal(editor.opened)
  const editRow = useSignal(editor.row)
  const editForm = useSignal(editor.form)
  const live = useSignal(editor.state)
  const editNoticeText = useSignal(editor.noticeText)
  const editSaveLabel = useSignal(editor.saveLabel)
  const saveAvailable = useSignal(editor.saveAvailable)
  const editSaving = useSignal(editor.saving)
  const editInputType = inputType(editRow?.type)
  const editStep = inputStep(editRow?.type)
  const editValueOptions = editRow?.valueOptions ?? []
  const editHidden = editForm.hidden
  const editUseCustom = editForm.useCustom
  const editValue = editForm.text
  const editValueInvalid =
    !editHidden && editUseCustom && edit.failure?.outcome === 'fail'
  const clearEditError = edit.clearError
  useEffect(() => {
    clearEditError()
  }, [editHidden, editUseCustom, editValue, clearEditError])
  const setEditUseCustom = (on: boolean) => editor.patchForm({ useCustom: on })
  const setEditValue = (text: string) => editor.patchForm({ text })
  const editDirty = live.dirty
  const editTitle = editRow ? `Edit · ${editRow.key}` : 'Edit setting'
  const editNotice = live.notice?.kind ?? null

  function windowSaving(): boolean {
    return editor.saving.get() || deleter.saving.get() || resetter.saving.get()
  }

  function openEdit(row: HilosSettingRow): void {
    if (windowSaving()) return
    deleter.close()
    resetter.close()
    // The window takes the row into focus, so the dialog edits the latest
    // committed row and follows it from here; a row removed by someone else (now
    // a placeholder) declines to open.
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

  // Save and Enter respect the same look-only lock. The editor settles an
  // allowed submit and keeps the draft open on refusal.
  function submitEdit(): void {
    if (lookOnly.locked) {
      return
    }
    void editor.save(edit.run)
  }

  function openDelete(row: HilosSettingRow): void {
    if (windowSaving()) return
    editor.close()
    resetter.close()
    if (deleter.open(row.key)) {
      deleteOpenings.set(deleteOpenings.get() + 1)
    }
  }

  function openReset(row: HilosSettingRow): void {
    if (windowSaving()) return
    editor.close()
    deleter.close()
    if (resetter.open(row.key)) {
      resetOpenings.set(resetOpenings.get() + 1)
    }
  }

  return (
    <>
      <HilosViewportTable
        controller={settings.controller}
        cells={{
          [SETTING_KEY_FIELD]: (row) => (
            <code className="text-break">{row.key}</code>
          ),
          [SETTING_VALUE_FIELD]: (row) => (
            <HilosSettingValueCell
              value={row.value}
              type={row.type}
              valueSource={row.valueSource}
              defaultReferenceKey={row.defaultReferenceKey}
              wrap
            />
          ),
          [HILOS_TABLE_ACTIONS_KEY]: (row) => (
            <>
              <button
                type="button"
                className="btn btn-sm btn-outline-primary"
                title={
                  hasCustomValue(row) || isOrphanSetting(row)
                    ? 'Edit'
                    : 'Set custom value'
                }
                aria-label={
                  hasCustomValue(row) || isOrphanSetting(row)
                    ? 'Edit'
                    : 'Set custom value'
                }
                data-id={`hilos-settings-edit-${row.key}`}
                onClick={() => openEdit(row)}
              >
                <i
                  className={
                    hasCustomValue(row) || isOrphanSetting(row)
                      ? 'bi bi-pencil'
                      : 'bi bi-plus-lg'
                  }
                  aria-hidden="true"
                />
              </button>
              {!isOrphanSetting(row) ? (
                <>
                  <HilosActionReason reason={resetReason(row)} />
                  <button
                    type="button"
                    className="btn btn-sm btn-outline-secondary"
                    title="Reset to default"
                    aria-label="Reset to default"
                    disabled={!hasCustomValue(row)}
                    data-id={`hilos-settings-reset-${row.key}`}
                    onClick={() => openReset(row)}
                  >
                    <i
                      className="bi bi-arrow-counterclockwise"
                      aria-hidden="true"
                    />
                  </button>
                </>
              ) : null}
              {isOrphanSetting(row) ? (
                <button
                  type="button"
                  className="btn btn-sm btn-outline-danger"
                  title="Delete orphan setting"
                  aria-label="Delete orphan setting"
                  data-id={`hilos-settings-delete-${row.key}`}
                  onClick={() => openDelete(row)}
                >
                  <i className="bi bi-trash" aria-hidden="true" />
                </button>
              ) : null}
            </>
          ),
        }}
      />

      <HilosModal
        open={editOpen}
        busy={editSaving}
        confirmOnClose={editDirty}
        onClose={closeEdit}
        header={
          <div className="d-flex align-items-center gap-2 flex-grow-1">
            <div className="text-break">
              <ConflictHeader title={editTitle} conflict={live.conflict} />
            </div>
            {editRow?.type ? (
              <span
                className="font-monospace small px-1 border rounded bg-body-tertiary text-body-secondary flex-shrink-0 ms-auto"
                data-id="hilos-settings-edit-type"
              >
                {editRow.type}
              </span>
            ) : null}
          </div>
        }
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
                data-id="hilos-settings-edit-cancel"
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
                data-id="hilos-settings-edit-save"
                onClick={onSave}
              >
                {editSaveLabel}
              </LoadingButton>
            )}
          />
        )}
      >
        <div id="hilos-settings-edit-error">
          <HilosActionError action={edit} detailsTitle="Couldn't save" />
        </div>
        {editRow ? (
          <form
            onSubmit={(event) => {
              event.preventDefault()
              void submitEdit()
            }}
          >
            {isOrphanSetting(editRow) ? (
              <span
                className="badge rounded-pill bg-warning-subtle text-warning-emphasis border border-warning-subtle flex-shrink-0 mb-3"
                title="This key is not in the project catalog"
                data-id="hilos-settings-edit-orphan"
              >
                not in catalog
              </span>
            ) : null}
            {editHidden ? (
              <div className="mb-3">
                <span className="form-label d-block">{editRow.key}</span>
                <HilosSettingValueCell
                  value={editRow.value}
                  type={editRow.type}
                  valueSource={editRow.valueSource}
                  defaultReferenceKey={editRow.defaultReferenceKey}
                />
              </div>
            ) : (
              <>
                {!isOrphanSetting(editRow) ? (
                  <div className="mb-3">
                    <span className="form-label d-block">Catalog default</span>
                    <HilosSettingValueCell
                      value={editRow.defaultValue}
                      type={editRow.type}
                      valueSource={editRow.valueSource}
                      defaultReferenceKey={editRow.defaultReferenceKey}
                    />
                  </div>
                ) : null}
                {!isOrphanSetting(editRow) ? (
                  <div className="form-check form-switch mb-3">
                    <input
                      id="hilos-settings-edit-custom"
                      type="checkbox"
                      className="form-check-input"
                      data-id="hilos-settings-edit-custom"
                      checked={editUseCustom}
                      onChange={(event) =>
                        setEditUseCustom(event.target.checked)
                      }
                    />
                    <label
                      className="form-check-label"
                      htmlFor="hilos-settings-edit-custom"
                    >
                      Custom value
                    </label>
                  </div>
                ) : null}
                <div className={`mb-0${!editUseCustom ? ' opacity-50' : ''}`}>
                  {editInputType === 'checkbox' ? (
                    <div className="form-check">
                      <input
                        id="hilos-settings-edit-value"
                        type="checkbox"
                        className={`form-check-input${editValueInvalid ? ' is-invalid' : ''}`}
                        disabled={!editUseCustom}
                        aria-invalid={editValueInvalid || undefined}
                        aria-describedby={
                          editValueInvalid
                            ? 'hilos-settings-edit-error'
                            : undefined
                        }
                        data-id="hilos-settings-edit-value"
                        data-autofocus
                        checked={editValue === '1'}
                        onChange={(event) =>
                          setEditValue(event.target.checked ? '1' : '0')
                        }
                      />
                      <label
                        className="form-check-label"
                        htmlFor="hilos-settings-edit-value"
                      >
                        Enabled
                      </label>
                    </div>
                  ) : (
                    <>
                      <label
                        className="form-label"
                        htmlFor="hilos-settings-edit-value"
                      >
                        {editRow.key}
                      </label>
                      {editValueOptions.length > 0 ? (
                        <select
                          id="hilos-settings-edit-value"
                          className={`form-select${editValueInvalid ? ' is-invalid' : ''}`}
                          disabled={!editUseCustom}
                          aria-invalid={editValueInvalid || undefined}
                          aria-describedby={
                            editValueInvalid
                              ? 'hilos-settings-edit-error'
                              : undefined
                          }
                          data-id="hilos-settings-edit-value"
                          data-autofocus
                          value={editValue}
                          onChange={(event) => setEditValue(event.target.value)}
                          onKeyDown={(event) => {
                            if (
                              event.key !== 'Enter' ||
                              event.defaultPrevented ||
                              event.nativeEvent.isComposing
                            ) {
                              return
                            }
                            event.preventDefault()
                            if (!event.repeat) {
                              submitEdit()
                            }
                          }}
                        >
                          {!editValueOptions.some(
                            (option) => option.value === editValue,
                          ) ? (
                            <option value={editValue} disabled>
                              {editValue}
                            </option>
                          ) : null}
                          {editValueOptions.map((option) => (
                            <option key={option.value} value={option.value}>
                              {option.label}
                            </option>
                          ))}
                        </select>
                      ) : (
                        <input
                          id="hilos-settings-edit-value"
                          type={editInputType}
                          step={editStep}
                          className={`form-control${editValueInvalid ? ' is-invalid' : ''}`}
                          disabled={!editUseCustom}
                          aria-invalid={editValueInvalid || undefined}
                          aria-describedby={
                            editValueInvalid
                              ? 'hilos-settings-edit-error'
                              : undefined
                          }
                          data-id="hilos-settings-edit-value"
                          data-autofocus
                          value={editValue}
                          onChange={(event) => setEditValue(event.target.value)}
                        />
                      )}
                    </>
                  )}
                </div>
              </>
            )}
            <HilosEditNotice
              kind={editNotice}
              text={editNoticeText}
              dataId="hilos-settings-edit-notice"
            />
          </form>
        ) : null}
      </HilosModal>

      <SettingDeleteDialog
        key={`delete-${deleteOpening}`}
        window={deleter}
        isCurrent={() => deleteOpenings.get() === deleteOpening}
      />
      <SettingResetDialog
        key={`reset-${resetOpening}`}
        window={resetter}
        isCurrent={() => resetOpenings.get() === resetOpening}
      />
    </>
  )
}

function SettingDeleteDialog({
  window,
  isCurrent,
}: {
  window: HilosSettingDelete
  isCurrent: () => boolean
}) {
  const open = useSignal(window.openState)
  const target = useSignal(window.target)
  const saving = useSignal(window.saving)
  const submitAvailable = useSignal(window.submitAvailable)
  const notice = useSignal(window.notice)
  const action = useTrackedAction({
    isCurrent: () => isCurrent() && window.openState.get(),
  })
  const { locked } = useLookOnly()

  function confirm(): void {
    if (locked) return
    void window.submit(action.run)
  }

  return (
    <HilosModal
      open={open}
      title={target ? `Delete · ${target.key}` : 'Delete setting'}
      busy={saving}
      initialFocus="dialog"
      onClose={window.close}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            className="btn-danger"
            loading={saving}
            disabled={!submitAvailable}
            data-id="hilos-settings-delete-confirm"
            onClick={confirm}
          >
            Delete
          </LoadingButton>
        </>
      )}
    >
      <HilosActionError
        action={action}
        detailsTitle="Couldn't delete the setting"
      />
      <p className="mb-0 text-body-secondary">
        This removes the orphan row from the database. Orphan keys are not in
        the catalog.
      </p>
      {target ? (
        <p className="mb-0 mt-2">
          <code className="text-break">{target.key}</code>
        </p>
      ) : null}
      <HilosEditNotice
        kind={notice?.kind ?? null}
        text={notice?.text ?? ''}
        dataId="hilos-settings-delete-gone"
      />
    </HilosModal>
  )
}

function SettingResetDialog({
  window,
  isCurrent,
}: {
  window: HilosSettingReset
  isCurrent: () => boolean
}) {
  const open = useSignal(window.openState)
  const target = useSignal(window.target)
  const shown = useSignal(window.shown)
  const saving = useSignal(window.saving)
  const submitAvailable = useSignal(window.submitAvailable)
  const notice = useSignal(window.notice)
  const action = useTrackedAction({
    isCurrent: () => isCurrent() && window.openState.get(),
  })
  const { locked } = useLookOnly()

  function confirm(): void {
    if (locked) return
    void window.submit(action.run)
  }

  return (
    <HilosModal
      open={open}
      title={target ? `Reset · ${target.key}` : 'Reset setting'}
      busy={saving}
      initialFocus="dialog"
      onClose={window.close}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            className="btn-danger"
            loading={saving}
            disabled={!submitAvailable}
            data-id="hilos-settings-reset-confirm"
            onClick={confirm}
          >
            Reset
          </LoadingButton>
        </>
      )}
    >
      <HilosActionError
        action={action}
        detailsTitle="Couldn't reset the setting"
      />
      {shown ? (
        <dl className="row mb-0">
          <dt className="col-4">Now</dt>
          <dd className="col-8" data-id="hilos-settings-reset-now">
            <HilosSettingValueCell
              value={shown.value}
              type={shown.type}
              valueSource={shown.valueSource}
              defaultReferenceKey={shown.defaultReferenceKey}
            />
          </dd>
          <dt className="col-4">Back to</dt>
          <dd className="col-8" data-id="hilos-settings-reset-default">
            <HilosSettingValueCell
              value={shown.defaultValue}
              type={shown.type}
              valueSource={
                shown.defaultReferenceKey !== null ? 'reference' : 'default'
              }
              defaultReferenceKey={shown.defaultReferenceKey}
            />
          </dd>
        </dl>
      ) : null}
      <HilosEditNotice
        kind={notice?.kind ?? null}
        text={notice?.text ?? ''}
        dataId="hilos-settings-reset-gone"
      />
    </HilosModal>
  )
}
