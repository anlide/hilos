// HilosBackupPage — the framework Hilos backup page (HilosPages.BACKUP): the
// stored-backup list inside the admin shell, with its row actions. The list is live
// — rows arrive over the socket from the backup runtime index, and a run in flight
// is not one of them: it stands as the bar above the table, with the caption the
// core assembles out of the bar's own figures (HIL-820), and the bar is read as
// well to keep the create button honest. Its actions (create, asked for its scope
// in the dialog the table's main action opens; per-row delete, per-row keep toggle,
// per-row restore) are the core headless's (createHilosBackupsActions); each
// dispatches a tracked action and surfaces the backend's failure
// (authoritative-backend). Restore is the destructive one: it is offered as a
// button only where the backend says so (everywhere but production), it confirms by
// typing the archive id, and while it runs the addressed progress frames are the
// only live thing on the page — the node is frozen and the table sends nothing.
// Once it ends, the node stands in a verification window, and the one browser that
// started the restore is offered a link to Maintenance — the backend answers
// that personally in the page-data section, so a second admin looking at the same
// page sees nothing. A pointer leads to the verifier circle in Maintenance. All
// table logic, the row view-model, and what the backup list declares about its
// frame — its search, the scope and period filters, the create button as its main
// action, its columns — are the core headless's too; this view owns only the markup
// (and the create dialog that main action opens), so a project mounts it by passing
// its HilosBackupsContext. Bootstrap classes only (styling-rules.md).
import { useCallback, useEffect, useMemo, useState } from 'react'
import {
  HILOS_BACKUP_CIRCLE_TAB_POINTER_COPY,
  HILOS_BACKUP_CIRCLE_TAB_POINTER_PATH,
  HILOS_BACKUP_MAINTENANCE_PATH,
  HILOS_BACKUP_VERIFICATION_COPY,
  HILOS_BACKUP_SCOPES,
  BACKUP_CHECKSUM_STATE_FIELD,
  BACKUP_CREATED_AT_FIELD,
  BACKUP_DURATION_SECONDS_FIELD,
  BACKUP_ENV_FIELD,
  BACKUP_KEEP_FIELD,
  BACKUP_RESTORE_OUTCOME_FIELD,
  BACKUP_SCOPE_FIELD,
  BACKUP_SHIP_STATE_FIELD,
  BACKUP_SIZE_BYTES_FIELD,
  BACKUP_STATUS_FIELD,
  backupMigrationBehind,
  backupMigrationNotes,
  createHilosBackupDelete,
  createHilosBackupsActions,
  createHilosBackupsReopenGate,
  createHilosBackupsRestoreGate,
  createHilosBackupsTable,
  formatBackupChecksum,
  formatBackupShipping,
  formatBackupDuration,
  formatBackupJournalArchiveBadge,
  formatBackupJournalArchiveBadgeName,
  formatBackupJournalArchiveMonth,
  formatBackupJournalArchiveNotice,
  formatBackupJournalArchiveReason,
  formatBackupOutOfReach,
  formatBackupRunCaption,
  formatBackupRunTitle,
  formatBackupSize,
  formatRestoreCliCommand,
  hasBackupFailureDetail,
  hasRestoreOutcome,
  isBackupChecksumMismatch,
  isBackupShipFailed,
  isBackupJournalArchiveIncomplete,
  isBackupDeletable,
  isBackupKeepable,
  isBackupMigrationRefused,
  isBackupOutOfReach,
  isBackupRestorable,
  isBackupSubsystemBusy,
  offersBackupRestore,
} from '@hilos/core/admin/backup'
import { formatHilosNodeLabel } from '@hilos/core/admin/daemon'
import {
  HILOS_TABLE_ACTIONS_KEY,
  formatMoment,
  HilosPages,
  backupProgressPercent,
  createBackupProgressClock,
  createHilosRestoreProgress,
  formatBackupProgressLabel,
  formatRestoreOutcomeLine,
  hilosReaderDisplay,
  isHiddenValue,
} from '@hilos/core/base'
import type { Hideable, HilosProgressAnchors } from '@hilos/core/base'
import type {
  HilosBackupDelete,
  HilosBackupDeleteTarget,
  HilosBackupRow,
  HilosBackupsContext,
} from '@hilos/core/admin/backup'

import { HilosActionError } from '../../HilosActionError.js'
import { HilosActionReason } from '../../HilosActionReason.js'
import { HilosAdminPage } from '../../HilosAdminPage.js'
import { HilosEditNotice } from '../../HilosEditNotice.js'
import { HilosHiddenMark } from '../../HilosHiddenMark.js'
import { HilosHideable } from '../../HilosHideable.js'
import { HilosLink } from '../../HilosLink.js'
import { HilosLongText } from '../../HilosLongText.js'
import { HilosModal } from '../../HilosModal.js'
import { HilosSwitch } from '../../HilosSwitch.js'
import { HilosViewportTable } from '../../HilosViewportTable.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useLookOnly } from '../../hilosLookOnly.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'

/** Props for {@link HilosBackupPage}. */
export interface HilosBackupPageProps {
  /** The project context: scope stores, the connection, and the action lifecycle. */
  context: HilosBackupsContext
}

/**
 * The progress bar of a running restore: a determinate bar once the run can be
 * estimated, and the indeterminate striped one until then. The caption under it names
 * the phase, the percentage, and the time left.
 *
 * A create run is not drawn here — it arrives as the table's own bar, already counted
 * on the server (HIL-820).
 *
 * @param anchors The progress anchors of the restore frame.
 * @param nowMs The current epoch milliseconds the percentage is measured against.
 * @param className Extra classes for the bar's own element (spacing at its use site).
 * @param label The accessible name of the bar, which its caption does not provide.
 */
function progressBar(
  anchors: HilosProgressAnchors,
  nowMs: number,
  className: string,
  label: string,
) {
  const percent = backupProgressPercent(anchors, nowMs)

  return (
    <>
      <div
        className={`progress ${className}`}
        role="progressbar"
        aria-label={label}
        aria-valuemin={0}
        aria-valuemax={100}
        aria-valuenow={percent ?? undefined}
        data-id="hilos-backup-progress-bar"
      >
        <div
          className={
            percent === null
              ? 'progress-bar progress-bar-striped progress-bar-animated'
              : 'progress-bar'
          }
          style={{ width: `${percent ?? 100}%` }}
        />
      </div>
      <div className="small" data-id="hilos-backup-progress-label">
        {formatBackupProgressLabel(anchors, nowMs)}
      </div>
    </>
  )
}

/**
 * The backup status cell: a success badge or a failure badge, every row having ended,
 * and beside the success of a full copy published without journal archive months, or
 * under it where the cell is tight, the badge that says how many and, being a button,
 * lists them.
 *
 * @param row The backup row to draw.
 * @param openJournalArchive Opens the dialog listing the months the copy left out.
 */
function statusCell(
  row: HilosBackupRow,
  openJournalArchive: (row: HilosBackupRow) => void,
) {
  return (
    <span className="d-inline-flex flex-wrap align-items-center gap-1">
      {row.finished === true ? (
        <span className="badge text-bg-success">{row.status}</span>
      ) : (
        <span className="badge text-bg-danger">{row.status}</span>
      )}
      {isBackupJournalArchiveIncomplete(row) ? (
        <button
          type="button"
          className="badge text-bg-warning border-0"
          title={formatBackupJournalArchiveBadgeName(row)}
          aria-label={formatBackupJournalArchiveBadgeName(row)}
          data-id={`hilos-backup-journal-archive-${row.id}`}
          onClick={() => openJournalArchive(row)}
        >
          <i className="bi bi-journal-x me-1" aria-hidden="true" />
          {formatBackupJournalArchiveBadge(row)}
        </button>
      ) : null}
    </span>
  )
}

/**
 * The class that mutes an archive another node holds. It stays in the list, muted cell
 * by cell: the row and its cells belong to the table, so the mark is worn by a wrapper
 * this page draws inside each cell. The controls take none: a button carries its own
 * color, and a wrapper around them would fold the controls a card stacks full width
 * into a single item.
 *
 * @param row The backup row the cell belongs to.
 */
function outOfReachClass(row: HilosBackupRow): string | undefined {
  return isBackupOutOfReach(row) ? 'text-body-secondary' : undefined
}

/**
 * The framework backup admin page: the searchable, sortable backup list with a
 * create dialog behind the table's main action and per-row keep / delete actions.
 *
 * @param props The project context (scope stores + action lifecycle).
 */
export function HilosBackupPage({ context }: HilosBackupPageProps) {
  useSignal(hilosReaderDisplay)
  // Create dialog: the table's main action opens it, the scope is picked inside, and
  // the command leaves from its confirm button as a tracked action. Its state stands
  // above the table factory because the opener goes into it as an argument — and the
  // opener is memoized on the one stable piece of the tracked action, so the factory
  // does not rebuild the table on every render. Opening resets the scope to the first
  // one on purpose — a choice remembered from a minute ago is the very slip the
  // dialog exists to prevent — and clears the last refusal, which otherwise stands as
  // the first line of the body while the dialog is open.
  const [createOpen, setCreateOpen] = useState(false)
  const [createScope, setCreateScope] = useState(HILOS_BACKUP_SCOPES[0].value)
  const create = useTrackedAction()
  const clearCreateError = create.clearError
  const openCreate = useCallback(() => {
    clearCreateError()
    setCreateScope(HILOS_BACKUP_SCOPES[0].value)
    setCreateOpen(true)
  }, [clearCreateError])
  const backups = useMemo(
    () => createHilosBackupsTable(context, { openCreate }),
    [context, openCreate],
  )
  const backupDelete = useMemo(
    () => createHilosBackupDelete(context, backups),
    [context, backups],
  )
  const actions = useMemo(() => createHilosBackupsActions(context), [context])
  const restoreProgress = useMemo(
    () => createHilosRestoreProgress(context.connection),
    [context],
  )
  const restoreGate = useSignal(
    useMemo(() => createHilosBackupsRestoreGate(context), [context]),
  )
  // Whether THIS browser is the one that may end the verification window a restore left
  // the node in. Personal to the subscription, so a second admin's tab reads false.
  const reopenOffered = useSignal(
    useMemo(() => createHilosBackupsReopenGate(context), [context]),
  )
  const restoreStatus = useSignal(restoreProgress.status)
  // The ticker of the restore panel: its percentage moves with wall time, while its
  // addressed frame only speaks on a change of phase. The create run needs none of it —
  // its figures arrive counted on the table's bar.
  const progressClock = useMemo(() => createBackupProgressClock(), [])
  const progressNow = useSignal(progressClock.now)
  // The bar lives outside the window, so the button stays honest on every page of the
  // list rather than only on the one the run happened to be shown on.
  const tableProgress = useSignal(backups.controller.progress.table)
  const subsystemBusy = isBackupSubsystemBusy(tableProgress, restoreStatus)

  // Bind the server-windowed table to the connection on mount, request the first
  // window, and unbind on unmount. The restore frames are addressed to this
  // connection and start arriving the moment it asks for a run.
  useEffect(() => {
    backups.start()
    backupDelete.start()
    restoreProgress.start()

    return () => {
      backupDelete.dispose()
      backups.dispose()
      restoreProgress.dispose()
      progressClock.dispose()
    }
  }, [backups, backupDelete, restoreProgress, progressClock])

  function closeCreate(): void {
    setCreateOpen(false)
  }

  async function submitCreate(): Promise<void> {
    if (create.busy) {
      return
    }
    if (await create.run(actions.sendBackupCreate(createScope))) {
      closeCreate()
    }
  }

  // Keep toggle: a per-row switch dispatched as a tracked action; the row stays
  // authoritative (the switch reflects the live row's keep, never an optimistic flip).
  const keep = useTrackedAction()
  const [keepPendingId, setKeepPendingId] = useState<string | null>(null)

  async function toggleKeep(row: HilosBackupRow, next: boolean): Promise<void> {
    if (keep.busy) {
      return
    }
    setKeepPendingId(row.id)
    await keep.run(actions.sendBackupSetKeep(row.id, next))
    setKeepPendingId(null)
  }

  // Failure-detail dialog: a read-only view of a failed backup's stored reason. It
  // holds a snapshot of the row it opened on, so a parallel delete or rotation does
  // not close it; the text is already in the row, so there is no server request.
  const [detailsOpen, setDetailsOpen] = useState(false)
  const [detailsRow, setDetailsRow] = useState<HilosBackupRow | null>(null)

  function openDetails(row: HilosBackupRow): void {
    setDetailsRow(row)
    setDetailsOpen(true)
  }

  function closeDetails(): void {
    setDetailsOpen(false)
  }

  // Copy-failure dialog: why the last copy of an archive off the machine did not make
  // it. The word stays in the cell; the reason is one click away rather than in a title
  // no phone and no screen reader reaches.
  const [shipErrorOpen, setShipErrorOpen] = useState(false)
  const [shipErrorRow, setShipErrorRow] = useState<HilosBackupRow | null>(null)

  function openShipError(row: HilosBackupRow): void {
    setShipErrorRow(row)
    setShipErrorOpen(true)
  }

  // Journal archive dialog: the months a completed full copy was published without,
  // each with why its file was not taken. The status stays success; the badge beside it
  // or under it, itself the button, is what says the copy is short of them.
  const [journalArchiveOpen, setJournalArchiveOpen] = useState(false)
  const [journalArchiveRow, setJournalArchiveRow] =
    useState<HilosBackupRow | null>(null)

  function openJournalArchive(row: HilosBackupRow): void {
    setJournalArchiveRow(row)
    setJournalArchiveOpen(true)
  }

  // Restore dialog: the destructive one. Confirmation is typing the archive's id —
  // the one barrier muscle memory cannot pass, and the one that makes the operator
  // read WHICH archive they picked, since the likely mistake here is restoring the
  // wrong one rather than clicking the wrong button.
  const [restoreOpen, setRestoreOpen] = useState(false)
  const [restoreRow, setRestoreRow] = useState<HilosBackupRow | null>(null)
  // The migration notes the confirmation lists — one word when they are hidden.
  const restoreNotes = restoreRow ? backupMigrationNotes(restoreRow) : []
  const [restoreTyped, setRestoreTyped] = useState('')
  const restore = useTrackedAction()
  const restoreConfirmed = restoreRow !== null && restoreTyped === restoreRow.id

  function openRestore(row: HilosBackupRow): void {
    restore.clearError()
    setRestoreRow(row)
    setRestoreTyped('')
    setRestoreOpen(true)
  }

  function closeRestore(): void {
    setRestoreOpen(false)
  }

  async function submitRestore(): Promise<void> {
    if (!restoreRow || restore.busy || !restoreConfirmed) {
      return
    }
    if (await restore.run(actions.sendBackupRestore(restoreRow.id))) {
      closeRestore()
    }
  }

  /**
   * Why an archive cannot be restored right now, or null when it can.
   *
   * @param row The backup row the button belongs to.
   */
  function restoreBlockedReason(row: HilosBackupRow): Hideable<string> | null {
    // An archive on another node's disk is out of reach whatever else is true of it.
    const outOfReach = formatBackupOutOfReach(row)
    if (outOfReach !== null) {
      return outOfReach
    }
    if (isBackupChecksumMismatch(row)) {
      return 'This archive does not match its recorded checksum'
    }
    // What makes the archive unusable forever comes before what the subsystem is
    // doing right now: waiting for the current run would not make this one restorable.
    if (isBackupMigrationRefused(row)) {
      return (
        row.restoreMigrationNotice ??
        'This archive was taken on newer code; there is no downgrade path'
      )
    }
    // The shared predicate has the last word on whether the archive may be replayed at
    // all: a rule added there and not worded here must still disable the button.
    if (!isBackupRestorable(row)) {
      return 'This archive cannot be restored'
    }

    return subsystemBusy
      ? 'The backup subsystem is busy; wait for the current run to end'
      : null
  }

  // CLI instruction dialog: what the production surface offers instead of a button.
  const [cliOpen, setCliOpen] = useState(false)
  const [cliRow, setCliRow] = useState<HilosBackupRow | null>(null)
  // The migration notes the command dialog lists — one word when they are hidden.
  const cliNotes = cliRow ? backupMigrationNotes(cliRow) : []

  function openCli(row: HilosBackupRow): void {
    setCliRow(row)
    setCliOpen(true)
  }

  // Restore-outcome dialog: how the last restore of this archive ended, read from
  // the row, so it survives the reload the successful path ends with.
  const [outcomeOpen, setOutcomeOpen] = useState(false)
  const [outcomeRow, setOutcomeRow] = useState<HilosBackupRow | null>(null)

  function openOutcome(row: HilosBackupRow): void {
    setOutcomeRow(row)
    setOutcomeOpen(true)
  }

  return (
    <HilosAdminPage page={HilosPages.BACKUP} headKind="section">
      {restoreStatus ? (
        <div
          className={`alert ${
            restoreStatus.outcome === 'error'
              ? 'alert-danger'
              : restoreStatus.outcome === 'success'
                ? 'alert-success'
                : 'alert-info'
          }`}
          role="status"
          data-id="hilos-backup-restore-phase"
        >
          <div className="fw-semibold">
            Restore {restoreStatus.backupId} · {restoreStatus.phase}
          </div>
          {restoreStatus.outcome === 'success' ? (
            <div className="small">
              {formatRestoreOutcomeLine(restoreStatus)}
            </div>
          ) : null}
          {restoreStatus.outcome === 'error' ? (
            <div className="small">
              <div>{restoreStatus.failureReason}</div>
              {restoreStatus.databaseTouched ? (
                <div>
                  The database was already being replaced when this failed.
                </div>
              ) : null}
              {!restoreStatus.rehydrateComplete ? (
                <div>
                  The system stays closed: not every process re-read the
                  replaced database. Open it in Maintenance (
                  <code>{HILOS_BACKUP_MAINTENANCE_PATH}</code>) or from the CLI
                  with <code>php cli.php protected-mode:open</code>.
                </div>
              ) : null}
            </div>
          ) : null}
          {restoreStatus.outcome === null
            ? progressBar(
                restoreStatus,
                progressNow,
                'mt-2',
                'Restore progress',
              )
            : null}
        </div>
      ) : null}

      {reopenOffered ? (
        <div
          className="alert alert-warning"
          role="status"
          data-id="hilos-backup-reopen-panel"
        >
          <div className="fw-semibold">
            {HILOS_BACKUP_VERIFICATION_COPY.title}
          </div>
          <div className="small">{HILOS_BACKUP_VERIFICATION_COPY.body}</div>
          <HilosLink
            to={HILOS_BACKUP_MAINTENANCE_PATH}
            className="btn btn-warning btn-sm mt-2"
            data-id="hilos-backup-reopen"
          >
            {HILOS_BACKUP_VERIFICATION_COPY.button}
            <i className="bi bi-box-arrow-up-right ms-1" aria-hidden="true" />
          </HilosLink>
        </div>
      ) : null}

      <div className="card mb-3" data-id="hilos-backup-circle-pointer">
        <div className="card-body d-flex flex-wrap align-items-start gap-3">
          <i
            className="bi bi-people fs-3 text-body-secondary"
            aria-hidden="true"
          />
          <div className="flex-grow-1">
            <div className="fw-semibold">
              {HILOS_BACKUP_CIRCLE_TAB_POINTER_COPY.title}
            </div>
            <div className="small text-body-secondary">
              {HILOS_BACKUP_CIRCLE_TAB_POINTER_COPY.body}
            </div>
          </div>
          <HilosLink
            to={HILOS_BACKUP_CIRCLE_TAB_POINTER_PATH}
            className="btn btn-outline-primary btn-sm text-nowrap"
            data-id="hilos-backup-circle-pointer-open"
          >
            {HILOS_BACKUP_CIRCLE_TAB_POINTER_COPY.open}
            <i className="bi bi-box-arrow-up-right ms-1" aria-hidden="true" />
          </HilosLink>
        </div>
      </div>

      <HilosViewportTable
        controller={backups.controller}
        tableProgress={(progress) => {
          const title = formatBackupRunTitle(progress)
          return (
            <>
              {title ? <strong>{title}</strong> : null}
              {title ? ' — ' : null}
              {formatBackupRunCaption(progress, false)}
            </>
          )
        }}
        tableProgressAnnouncement={formatBackupRunCaption}
        cells={{
          [BACKUP_CREATED_AT_FIELD]: (row) => (
            <span
              className={outOfReachClass(row)}
              data-id="hilos-backup-created-at"
            >
              <span className="text-nowrap">
                {formatMoment(row.createdAt, { kind: 'dateTime' }) ?? '—'}
              </span>
              {row.holderNode !== null ? (
                <>
                  {' '}
                  <span
                    className="badge text-bg-secondary"
                    title={formatBackupOutOfReach(row) ?? undefined}
                    data-id={`hilos-backup-holder-${row.id}`}
                  >
                    {formatHilosNodeLabel(row.holderNode, row.holderNodeName)}
                  </span>
                  <span className="visually-hidden">
                    {formatBackupOutOfReach(row)}
                  </span>
                </>
              ) : null}
            </span>
          ),
          [BACKUP_ENV_FIELD]: (row) => (
            <span className={outOfReachClass(row)}>{row.env || '—'}</span>
          ),
          [BACKUP_SCOPE_FIELD]: (row) => (
            <span className={outOfReachClass(row)}>
              <code>{row.scope || '—'}</code>
            </span>
          ),
          [BACKUP_SIZE_BYTES_FIELD]: (row) => (
            <span className={outOfReachClass(row)}>
              {formatBackupSize(row)}
            </span>
          ),
          [BACKUP_CHECKSUM_STATE_FIELD]: (row) => (
            <span className={outOfReachClass(row)}>
              <span
                data-id="hilos-backup-checksum"
                className={
                  isBackupChecksumMismatch(row)
                    ? 'text-danger fw-semibold'
                    : undefined
                }
              >
                {formatBackupChecksum(row)}
              </span>
            </span>
          ),
          [BACKUP_SHIP_STATE_FIELD]: (row) => (
            <span className={outOfReachClass(row)}>
              <span
                data-id="hilos-backup-shipping"
                className={
                  isBackupShipFailed(row)
                    ? 'text-danger fw-semibold'
                    : undefined
                }
              >
                {formatBackupShipping(row)}
              </span>
              {isBackupShipFailed(row) && row.shipError !== null ? (
                <button
                  type="button"
                  className="btn btn-sm btn-outline-secondary ms-1"
                  title="Why the copy failed"
                  aria-label="Why the copy failed"
                  data-id={`hilos-backup-ship-why-${row.id}`}
                  onClick={() => openShipError(row)}
                >
                  <i className="bi bi-question-circle" aria-hidden="true" />
                </button>
              ) : null}
            </span>
          ),
          [BACKUP_DURATION_SECONDS_FIELD]: (row) => (
            <span className={outOfReachClass(row)}>
              {formatBackupDuration(row)}
            </span>
          ),
          [BACKUP_STATUS_FIELD]: (row) => (
            <div className={outOfReachClass(row)}>
              {statusCell(row, openJournalArchive)}
            </div>
          ),
          [BACKUP_RESTORE_OUTCOME_FIELD]: (row) => (
            <span className={outOfReachClass(row)}>
              {hasRestoreOutcome(row) ? (
                <button
                  type="button"
                  className="btn btn-sm p-0 border-0 bg-transparent"
                  title={`Show how the restore of ${row.id} ended`}
                  data-id={`hilos-backup-restore-outcome-${row.id}`}
                  onClick={() => openOutcome(row)}
                >
                  <span
                    className={`badge ${
                      row.restoreOutcome === 'success'
                        ? 'text-bg-success'
                        : 'text-bg-danger'
                    }`}
                  >
                    {row.restoreOutcome}
                  </span>
                </button>
              ) : row.restorePhase ? (
                <span className="badge text-bg-info">{row.restorePhase}</span>
              ) : /* What happened to this archive outranks what could: the badge
              speaks only where no restore of it has anything to report. */
              isBackupMigrationRefused(row) ? (
                <span
                  className="badge text-bg-danger"
                  data-id={`hilos-backup-migration-${row.id}`}
                >
                  incompatible
                </span>
              ) : backupMigrationBehind(row) !== null ? (
                <span
                  className="badge text-bg-warning"
                  data-id={`hilos-backup-migration-${row.id}`}
                >
                  +{backupMigrationBehind(row)} migrations
                </span>
              ) : (
                <span className="text-body-secondary">—</span>
              )}
            </span>
          ),
          [BACKUP_KEEP_FIELD]: (row) => (
            <div className={outOfReachClass(row)}>
              {isBackupKeepable(row) ? (
                <div className="d-inline-block">
                  <HilosSwitch
                    className="m-0"
                    checked={row.keep}
                    busy={keep.busy && keepPendingId === row.id}
                    disabled={keep.busy}
                    aria-label={
                      row.keep ? 'Unpin from rotation' : 'Pin out of rotation'
                    }
                    title={
                      row.keep ? 'Unpin from rotation' : 'Pin out of rotation'
                    }
                    dataId={`hilos-backup-keep-${row.id}`}
                    onToggle={(next) => void toggleKeep(row, next)}
                  />
                </div>
              ) : (
                <span className="text-body-secondary">—</span>
              )}
            </div>
          ),
          [HILOS_TABLE_ACTIONS_KEY]: (row) => {
            const restoreOffered = offersBackupRestore(row)
            const showRestore = restoreOffered && restoreGate.uiEnabled
            const restoreReason = showRestore ? restoreBlockedReason(row) : null

            return (
              <>
                {hasBackupFailureDetail(row) ? (
                  <button
                    type="button"
                    className="btn btn-sm btn-outline-secondary"
                    title="Show failure reason"
                    aria-label="Show failure reason"
                    data-id={`hilos-backup-details-${row.id}`}
                    onClick={() => openDetails(row)}
                  >
                    <i
                      className="bi bi-exclamation-circle"
                      aria-hidden="true"
                    />
                  </button>
                ) : null}
                {showRestore ? (
                  <>
                    {/* A disabled action never shows its title. The shared opener
                  reads this helper's sentence without knowing its cases. */}
                    <HilosActionReason
                      reason={restoreReason}
                      label="Why this backup cannot be restored"
                      title={`Cannot restore · ${row.id}`}
                    />
                    <button
                      type="button"
                      className="btn btn-sm btn-outline-warning"
                      disabled={restoreReason !== null}
                      title="Restore this backup"
                      aria-label="Restore this backup"
                      data-id={`hilos-backup-restore-${row.id}`}
                      onClick={() => openRestore(row)}
                    >
                      <i
                        className="bi bi-arrow-counterclockwise"
                        aria-hidden="true"
                      />
                    </button>
                  </>
                ) : null}
                {restoreOffered && !restoreGate.uiEnabled ? (
                  <button
                    type="button"
                    className="btn btn-sm btn-outline-secondary"
                    title="How to restore this backup"
                    aria-label="How to restore this backup"
                    data-id={`hilos-backup-restore-cli-${row.id}`}
                    onClick={() => openCli(row)}
                  >
                    <i className="bi bi-terminal" aria-hidden="true" />
                  </button>
                ) : null}
                {isBackupDeletable(row) ? (
                  <button
                    type="button"
                    className="btn btn-sm btn-outline-danger"
                    title="Delete backup"
                    aria-label="Delete backup"
                    data-id={`hilos-backup-delete-${row.id}`}
                    onClick={() => backupDelete.open(row.id)}
                  >
                    <i className="bi bi-trash" aria-hidden="true" />
                  </button>
                ) : null}
              </>
            )
          },
        }}
      />

      <BackupDeleteWindow backupDelete={backupDelete} />

      <HilosModal
        open={detailsOpen}
        title={
          detailsRow ? `Backup failed · ${detailsRow.id}` : 'Backup failed'
        }
        initialFocus="dialog"
        onClose={closeDetails}
        actions={({ requestClose }) => (
          <button
            type="button"
            className="btn btn-secondary"
            data-id="hilos-backup-details-close"
            onClick={requestClose}
          >
            Close
          </button>
        )}
      >
        <HilosHideable value={detailsRow?.failureReason ?? ''}>
          {(value) => (
            <HilosLongText
              kind="prose"
              text={value}
              dataId="hilos-backup-details-text"
            />
          )}
        </HilosHideable>
      </HilosModal>

      <HilosModal
        open={shipErrorOpen}
        title={
          shipErrorRow ? `Copy failed · ${shipErrorRow.id}` : 'Copy failed'
        }
        initialFocus="dialog"
        onClose={() => setShipErrorOpen(false)}
        actions={({ requestClose }) => (
          <button
            type="button"
            className="btn btn-secondary"
            onClick={requestClose}
          >
            Close
          </button>
        )}
      >
        <HilosHideable value={shipErrorRow?.shipError ?? ''}>
          {(value) => (
            <HilosLongText
              kind="prose"
              text={value}
              dataId="hilos-backup-ship-error-text"
            />
          )}
        </HilosHideable>
      </HilosModal>

      <HilosModal
        open={journalArchiveOpen}
        title={
          journalArchiveRow
            ? `Journal incomplete · ${journalArchiveRow.id}`
            : 'Journal incomplete'
        }
        initialFocus="dialog"
        onClose={() => setJournalArchiveOpen(false)}
        actions={({ requestClose }) => (
          <button
            type="button"
            className="btn btn-secondary"
            data-id="hilos-backup-journal-archive-close"
            onClick={requestClose}
          >
            Close
          </button>
        )}
      >
        {journalArchiveRow !== null ? (
          <>
            <p className="mb-2">
              {formatBackupJournalArchiveNotice(journalArchiveRow)}
            </p>
            <ul
              className="list-group"
              data-id="hilos-backup-journal-archive-months"
            >
              {journalArchiveRow.journalArchiveOmissions.map((omission) => (
                <li
                  key={omission.month}
                  className="list-group-item d-flex justify-content-between gap-3 px-2 py-1"
                >
                  <span className="fw-medium">
                    {formatBackupJournalArchiveMonth(omission)}
                  </span>
                  <span className="text-body-secondary text-end">
                    {formatBackupJournalArchiveReason(omission)}
                  </span>
                </li>
              ))}
            </ul>
          </>
        ) : null}
      </HilosModal>

      <HilosModal
        open={restoreOpen}
        title={restoreRow ? `Restore · ${restoreRow.id}` : 'Restore backup'}
        busy={restore.busy}
        onClose={closeRestore}
        actions={({ requestClose }) => (
          <>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={restore.busy}
              data-id="hilos-backup-restore-cancel"
              onClick={requestClose}
            >
              Cancel
            </button>
            <LoadingButton
              className="btn-warning"
              loading={restore.busy}
              disabled={!restoreConfirmed}
              data-id="hilos-backup-restore-confirm"
              onClick={() => void submitRestore()}
            >
              Restore
            </LoadingButton>
          </>
        )}
      >
        <HilosActionError
          action={restore}
          detailsTitle="Couldn't start the restore"
        />
        <p className="mb-2">
          This overwrites every database of this installation with the contents
          of the archive. Everyone else is shown a maintenance screen until it
          ends, and if the system does not come back on its own it is reopened
          from the CLI.
        </p>
        {restoreRow ? (
          <p className="mb-2 text-body-secondary">
            Archive taken in{' '}
            <code>{restoreRow.env || 'an unnamed environment'}</code> → this
            installation is <code>{restoreGate.targetEnv || 'unnamed'}</code>
          </p>
        ) : null}
        {isHiddenValue(restoreNotes) ? (
          <p className="mb-2" data-id="hilos-backup-migration-notes">
            <HilosHiddenMark />
          </p>
        ) : restoreNotes.length > 0 ? (
          <ul
            className="mb-2 ps-3 text-body-secondary"
            data-id="hilos-backup-migration-notes"
          >
            {restoreNotes.map((note) => (
              <li key={note}>{note}</li>
            ))}
          </ul>
        ) : null}
        <label className="form-label" htmlFor="hilos-backup-restore-id">
          Type the archive id to confirm
        </label>
        <input
          id="hilos-backup-restore-id"
          type="text"
          className="form-control"
          autoComplete="off"
          disabled={restore.busy}
          placeholder={restoreRow?.id}
          data-id="hilos-backup-restore-id"
          data-autofocus
          value={restoreTyped}
          onChange={(event) => setRestoreTyped(event.target.value)}
        />
      </HilosModal>

      <HilosModal
        open={cliOpen}
        title={cliRow ? `How to restore · ${cliRow.id}` : 'How to restore'}
        copyText={cliRow ? formatRestoreCliCommand(cliRow) : ''}
        initialFocus="dialog"
        onClose={() => setCliOpen(false)}
        actions={({ requestClose }) => (
          <button
            type="button"
            className="btn btn-primary"
            onClick={requestClose}
          >
            Close
          </button>
        )}
      >
        <p className="mb-2 text-body-secondary">
          Restoring is not offered from the browser on this environment. Run
          this on the machine that hosts the installation:
        </p>
        <HilosLongText
          kind="output"
          text={cliRow ? formatRestoreCliCommand(cliRow) : ''}
          dataId="hilos-backup-restore-cli-text"
        />
        {/* What the "why" dialog of a dark restore button says where there is a
        button: an operator on production learns of an incompatible archive here, not
        from the command refusing after they have walked to the terminal. */}
        {isHiddenValue(cliNotes) ? (
          <p className="mt-2 mb-0" data-id="hilos-backup-migration-cli-notes">
            <HilosHiddenMark />
          </p>
        ) : cliNotes.length > 0 ? (
          <ul
            className="mt-2 mb-0 ps-3 text-body-secondary"
            data-id="hilos-backup-migration-cli-notes"
          >
            {cliNotes.map((note) => (
              <li key={note}>{note}</li>
            ))}
          </ul>
        ) : null}
      </HilosModal>

      <HilosModal
        open={outcomeOpen}
        title={
          outcomeRow ? `Restore · ${outcomeRow.id}` : 'Restore of this backup'
        }
        initialFocus="dialog"
        onClose={() => setOutcomeOpen(false)}
        actions={({ requestClose }) => (
          <button
            type="button"
            className="btn btn-secondary"
            onClick={requestClose}
          >
            Close
          </button>
        )}
      >
        <p className="mb-2" data-id="hilos-backup-restore-outcome-finished">
          Finished{' '}
          {formatMoment(outcomeRow?.restoreFinishedAt ?? '', {
            kind: 'dateTime',
          }) ?? '—'}{' '}
          · <span className="fw-semibold">{outcomeRow?.restoreOutcome}</span>
        </p>
        {outcomeRow?.restoreDatabaseTouched ? (
          <p className="mb-2">
            The database was already being replaced when this run ended.
          </p>
        ) : null}
        <HilosHideable
          value={outcomeRow?.restoreFailureReason || 'No failure recorded.'}
        >
          {(value) => (
            <HilosLongText
              kind="prose"
              text={value}
              dataId="hilos-backup-restore-outcome-text"
            />
          )}
        </HilosHideable>
      </HilosModal>

      <HilosModal
        open={createOpen}
        title="Create backup"
        busy={create.busy}
        onClose={closeCreate}
        actions={({ requestClose }) => (
          <>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={create.busy}
              data-id="hilos-backup-create-cancel"
              onClick={requestClose}
            >
              Cancel
            </button>
            <LoadingButton
              className="btn-primary"
              loading={create.busy}
              data-id="hilos-backup-create-confirm"
              onClick={() => void submitCreate()}
            >
              Create
            </LoadingButton>
          </>
        )}
      >
        <HilosActionError
          action={create}
          detailsTitle="Couldn't start the backup"
        />
        <label className="form-label" htmlFor="hilos-backup-create-scope">
          Scope
        </label>
        <select
          id="hilos-backup-create-scope"
          className="form-select"
          disabled={create.busy}
          data-id="hilos-backup-create-scope"
          data-autofocus
          value={createScope}
          onChange={(event) => setCreateScope(event.target.value)}
        >
          {HILOS_BACKUP_SCOPES.map((scope) => (
            <option key={scope.value} value={scope.value}>
              {scope.label}
            </option>
          ))}
        </select>
      </HilosModal>
    </HilosAdminPage>
  )
}

function BackupDeleteWindow({
  backupDelete,
}: {
  backupDelete: HilosBackupDelete
}) {
  const target = useSignal(backupDelete.target)
  const [opening, setOpening] = useState({ target, key: 0 })
  if (opening.target !== target) {
    setOpening({ target, key: opening.key + 1 })
  }

  return target ? (
    <BackupDeleteDialog
      key={opening.key}
      backupDelete={backupDelete}
      target={target}
    />
  ) : null
}

function BackupDeleteDialog({
  backupDelete,
  target,
}: {
  backupDelete: HilosBackupDelete
  target: HilosBackupDeleteTarget
}) {
  const saving = useSignal(backupDelete.saving)
  const submitAvailable = useSignal(backupDelete.submitAvailable)
  const notice = useSignal(backupDelete.notice)
  const { locked } = useLookOnly()
  const action = useTrackedAction({
    isCurrent: () => backupDelete.target.get() === target,
  })

  return (
    <HilosModal
      open
      title={`Delete · ${target.id}`}
      busy={saving}
      initialFocus="dialog"
      onClose={backupDelete.close}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            data-id="hilos-backup-delete-cancel"
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            className="btn-danger"
            loading={saving}
            disabled={!submitAvailable}
            data-id="hilos-backup-delete-confirm"
            onClick={() => {
              if (!locked && backupDelete.target.get() === target) {
                void backupDelete.submit(action.run)
              }
            }}
          >
            Delete
          </LoadingButton>
        </>
      )}
    >
      <HilosActionError
        action={action}
        detailsTitle="Couldn't delete the backup"
      />
      <p className="mb-0 text-body-secondary">
        This permanently deletes the backup archive and its metadata. A pinned
        backup is deleted too — the pin only protects it from rotation.
      </p>
      <p className="mb-0 mt-2">
        <code>{target.id}</code>
      </p>
      <HilosEditNotice
        kind={notice?.kind ?? null}
        text={notice?.text ?? ''}
        dataId="hilos-backup-delete-notice"
      />
    </HilosModal>
  )
}
