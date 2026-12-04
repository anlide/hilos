import {
  useCallback,
  useContext,
  useEffect,
  useId,
  useMemo,
  useRef,
} from 'react'
import {
  CHANGE_LOG_OVERVIEW_SECTION,
  CHANGE_LOG_RETENTION_COPY,
  CHANGE_LOG_RETENTION_HEADING,
  CHANGE_LOG_RETENTION_OPTIONS,
  CHANGE_LOG_SECTION_NOTE,
  CHANGE_LOG_TILE_ARCHIVE_LABEL,
  CHANGE_LOG_TILE_JOURNAL_LABEL,
  CHANGE_LOG_TILE_TRACKED_LABEL,
  CHANGE_LOG_TILE_TRACKED_NOTE,
  changeLogJournalNote,
  changeLogRetentionNotice,
  createHilosChangeLogRetentionActions,
  createHilosChangeLogRetentionEdit,
  formatChangeLogArchive,
  formatChangeLogCoverage,
  formatChangeLogEntries,
  formatChangeLogRetention,
  readHilosChangeLogOverview,
  type HilosChangeLogOverview,
  type HilosChangeLogReceiptContext,
  type HilosChangeLogRetentionNotice,
} from '@hilos/core/admin/change-log'
import {
  HilosPages,
  computedSignal,
  focusInitial,
  hilosReaderDisplay,
  hilosTabLinks,
  isHiddenValue,
  type ReadonlySignal,
} from '@hilos/core/base'

import { ConflictActions } from '../../ConflictActions.js'
import { ConflictHeader } from '../../ConflictHeader.js'
import { HilosActionError } from '../../HilosActionError.js'
import { HilosAdminPage } from '../../HilosAdminPage.js'
import { HilosEditNotice } from '../../HilosEditNotice.js'
import { HilosHiddenMark } from '../../HilosHiddenMark.js'
import { HilosHideable } from '../../HilosHideable.js'
import { HilosLink } from '../../HilosLink.js'
import { HilosModal } from '../../HilosModal.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useLookOnly } from '../../hilosLookOnly.js'
import { HilosRouterContext } from '../../hilosRouterContext.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'

/** Props for {@link HilosChangeLogPage}. */
export interface HilosChangeLogPageProps {
  /** The project's connection, page scope, and tracked actions. */
  context: HilosChangeLogReceiptContext
}

/**
 * The Change Log overview, archive figures, and database retention rule.
 *
 * @param props The project context (connection, page scope, tracked actions).
 */
export function HilosChangeLogPage({ context }: HilosChangeLogPageProps) {
  const router = useContext(HilosRouterContext)
  if (!router) {
    throw new Error('HilosChangeLogPage requires a provided Hilos router.')
  }
  const identity = useSignal(router.pageIdentity)
  const route = useSignal(router.currentRoute)
  const tabs = hilosTabLinks(
    identity?.pageTabs ?? [],
    route.params,
    router.resolvePath,
  )
  const feedPath = tabs.find(
    (tab) => tab.page === HilosPages.CHANGE_LOG_FEED,
  )?.to
  const archivePath = tabs.find(
    (tab) => tab.page === HilosPages.CHANGE_LOG_ARCHIVE,
  )?.to
  const tablesPath = tabs.find(
    (tab) => tab.page === HilosPages.CHANGE_LOG_TABLES,
  )?.to
  useSignal(hilosReaderDisplay)
  const overviewSignal = useMemo(() => {
    const section = context.scopes.pageDataSignal(CHANGE_LOG_OVERVIEW_SECTION)
    return computedSignal(() => readHilosChangeLogOverview(section.get()))
  }, [context.scopes])
  const overview = useSignal(overviewSignal)
  const archive = formatChangeLogArchive(overview?.archive)
  const tileClassName =
    'd-block border rounded-3 p-3 h-100 text-body text-decoration-none'
  const journalTile = (
    <>
      <div className="d-flex align-items-center gap-2 text-body-secondary mb-1">
        <i className="bi bi-database" aria-hidden="true" />
        <span className="small">{CHANGE_LOG_TILE_JOURNAL_LABEL}</span>
      </div>
      <div className="fs-4 lh-1 mb-1" data-id="hilos-change-log-tile-journal">
        {overview ? formatChangeLogEntries(overview.journalEntries) : '—'}
      </div>
      <div className="small text-body-secondary">
        {overview ? changeLogJournalNote(overview) : '—'}
      </div>
    </>
  )
  const archiveTile = (
    <>
      <div className="d-flex align-items-center gap-2 text-body-secondary mb-1">
        <i className="bi bi-archive" aria-hidden="true" />
        <span className="small">{CHANGE_LOG_TILE_ARCHIVE_LABEL}</span>
      </div>
      <div className="fs-4 lh-1 mb-1" data-id="hilos-change-log-tile-archive">
        {archive.count}
      </div>
      {archive.databaseNote && (
        <div className="small text-body-secondary">{archive.databaseNote}</div>
      )}
      {archive.fileNote && (
        <div className="small text-body-secondary">{archive.fileNote}</div>
      )}
    </>
  )
  const trackedTile = (
    <>
      <div className="d-flex align-items-center gap-2 text-body-secondary mb-1">
        <i className="bi bi-table" aria-hidden="true" />
        <span className="small">{CHANGE_LOG_TILE_TRACKED_LABEL}</span>
      </div>
      <div className="fs-4 lh-1 mb-1" data-id="hilos-change-log-tile-tracked">
        {overview ? formatChangeLogCoverage(overview) : '—'}
      </div>
      <div className="small text-body-secondary">
        {CHANGE_LOG_TILE_TRACKED_NOTE}
      </div>
    </>
  )

  return (
    <HilosAdminPage
      page={HilosPages.CHANGE_LOG}
      headKind="section"
      tabsLabel="Change Log pages"
    >
      <p className="text-body-secondary">{CHANGE_LOG_SECTION_NOTE}</p>

      <div className="row row-cols-1 row-cols-sm-3 g-3 mb-4">
        <div className="col">
          {feedPath === undefined ? (
            <div className="border rounded-3 p-3 h-100">{journalTile}</div>
          ) : (
            <HilosLink
              to={feedPath}
              className={tileClassName}
              data-id="hilos-change-log-link-feed"
            >
              {journalTile}
            </HilosLink>
          )}
        </div>
        <div className="col">
          {archivePath === undefined ? (
            <div className={tileClassName}>{archiveTile}</div>
          ) : (
            <HilosLink
              to={archivePath}
              className={tileClassName}
              aria-label={CHANGE_LOG_TILE_ARCHIVE_LABEL}
              data-id="hilos-change-log-link-archive"
            >
              {archiveTile}
            </HilosLink>
          )}
        </div>
        <div className="col">
          {tablesPath === undefined ? (
            <div className="border rounded-3 p-3 h-100">{trackedTile}</div>
          ) : (
            <HilosLink
              to={tablesPath}
              className={tileClassName}
              data-id="hilos-change-log-link-tables"
            >
              {trackedTile}
            </HilosLink>
          )}
        </div>
      </div>
      <ChangeLogRetention context={context} overviewSignal={overviewSignal} />
    </HilosAdminPage>
  )
}

function noticeClass(notice: HilosChangeLogRetentionNotice): string {
  return notice.kind === 'transfer' ? 'alert-warning' : 'alert-secondary'
}

function ChangeLogRetention({
  context,
  overviewSignal,
}: {
  context: HilosChangeLogReceiptContext
  overviewSignal: ReadonlySignal<HilosChangeLogOverview | null>
}) {
  const editor = useMemo(
    () =>
      createHilosChangeLogRetentionEdit(
        overviewSignal,
        createHilosChangeLogRetentionActions(context),
      ),
    [context, overviewSignal],
  )
  useEffect(() => {
    editor.start()
    return () => editor.dispose()
  }, [editor])

  const action = useTrackedAction()
  const { locked } = useLookOnly()
  const fieldId = useId()
  const overview = useSignal(overviewSignal)
  const open = useSignal(editor.opened)
  const row = useSignal(editor.row)
  const { retentionMonths: term } = useSignal(editor.form)
  const live = useSignal(editor.state)
  const noticeText = useSignal(editor.noticeText)
  const saveLabel = useSignal(editor.saveLabel)
  const saveAvailable = useSignal(editor.saveAvailable)
  const saving = useSignal(editor.saving)
  const currentTerm = overview?.retentionMonths
  const preview = overview?.retentionPreview
  const notice = changeLogRetentionNotice(term, currentTerm, preview)

  const focusedSave = useRef<HTMLButtonElement | null>(null)
  // React releases the enabled ref before applying the new disabled state.
  const enabledSaveRef = useCallback((button: HTMLButtonElement | null) => {
    if (button === null) return
    focusedSave.current = null
    return () => {
      if (!button.disabled && button.ownerDocument.activeElement === button) {
        focusedSave.current = button
      }
    }
  }, [])

  // The disabled ref attaches after the dialog's focus targets are updated.
  const disabledSaveRef = useCallback((button: HTMLButtonElement | null) => {
    if (button === null) return
    const wasFocused = focusedSave.current === button
    focusedSave.current = null
    const { activeElement, body } = button.ownerDocument
    if (
      wasFocused &&
      button.disabled &&
      (activeElement === button ||
        activeElement === body ||
        activeElement === null)
    ) {
      const dialog = button.closest<HTMLElement>('[role="dialog"]')
      if (dialog) focusInitial(dialog)
    }
  }, [])

  // The invisible twins hold the tallest preview that a term can show.
  const noticeReserve = new Map<string, HilosChangeLogRetentionNotice>()
  for (const option of CHANGE_LOG_RETENTION_OPTIONS) {
    const twin = changeLogRetentionNotice(option.months, currentTerm, preview)
    if (twin !== null) noticeReserve.set(twin.text, twin)
  }

  function submitEdit(): void {
    if (!locked) void editor.save(action.run)
  }

  return (
    <>
      <h2 className="h6 text-uppercase text-body-secondary mb-2">
        {CHANGE_LOG_RETENTION_HEADING}
      </h2>
      <div className="d-flex flex-wrap align-items-center gap-3 border rounded-3 p-3">
        <i className="bi bi-hourglass text-body-secondary" aria-hidden="true" />
        <p
          id="hilos-change-log-retention-rule"
          className="fw-semibold small mb-0 flex-grow-1"
          data-id="hilos-change-log-retention-rule"
        >
          <HilosHideable value={currentTerm}>
            {formatChangeLogRetention}
          </HilosHideable>
        </p>
        <button
          type="button"
          className="btn btn-sm btn-outline-secondary text-nowrap"
          aria-describedby="hilos-change-log-retention-rule"
          data-id="hilos-change-log-retention-edit"
          disabled={currentTerm === undefined}
          onClick={() => {
            action.clearError()
            editor.open()
          }}
        >
          {CHANGE_LOG_RETENTION_COPY.edit}
        </button>
      </div>
      <HilosModal
        open={open}
        confirmOnClose={live.dirty}
        busy={saving}
        aria-label={CHANGE_LOG_RETENTION_COPY.title}
        onClose={() => editor.close()}
        header={
          <ConflictHeader
            title={CHANGE_LOG_RETENTION_COPY.title}
            conflict={live.conflict}
          />
        }
        actions={({ requestClose }) => (
          <ConflictActions
            conflict={live.conflict}
            disableChoices={saving}
            disableSave={!saveAvailable}
            saveLabel={saveLabel}
            onSave={submitEdit}
            onAcceptMine={() => {
              if (!editor.saving.get()) editor.keepMine()
            }}
            onAcceptTheirs={() => {
              if (!editor.saving.get()) editor.takeTheirs()
            }}
            cancelButton={
              <button
                type="button"
                className="btn btn-secondary"
                disabled={saving}
                onClick={requestClose}
              >
                Cancel
              </button>
            }
            saveButton={({ disabled, onSave }) => (
              <LoadingButton
                ref={disabled ? disabledSaveRef : enabledSaveRef}
                className="btn-primary"
                loading={action.busy}
                disabled={disabled}
                data-id="hilos-change-log-retention-save"
                onClick={onSave}
              >
                {saveLabel}
              </LoadingButton>
            )}
          />
        )}
      >
        <HilosActionError action={action} detailsTitle="Couldn't save" />
        {row && (
          <form
            onSubmit={(event) => {
              event.preventDefault()
              submitEdit()
            }}
          >
            <p className="small">{CHANGE_LOG_RETENTION_COPY.intro}</p>
            {typeof currentTerm === 'number' && (
              <p
                className="small text-body-secondary mb-2"
                data-id="hilos-change-log-retention-current"
              >
                {CHANGE_LOG_RETENTION_COPY.current(currentTerm)}
              </p>
            )}
            {isHiddenValue(term) ? (
              <div className="mb-3">
                <HilosHiddenMark />
              </div>
            ) : (
              <fieldset className="d-flex flex-column gap-1 mb-3">
                <legend className="visually-hidden">
                  {CHANGE_LOG_RETENTION_COPY.title}
                </legend>
                {CHANGE_LOG_RETENTION_OPTIONS.map(({ months, label }) => (
                  <div className="form-check" key={months}>
                    <input
                      id={`${fieldId}-${months}`}
                      className="form-check-input"
                      type="radio"
                      name="hilos-change-log-retention"
                      value={months}
                      checked={term === months}
                      data-id={`hilos-change-log-retention-option-${months}`}
                      data-autofocus={term === months ? true : undefined}
                      onChange={() => {
                        if (!editor.saving.get()) {
                          editor.patchForm({ retentionMonths: months })
                        }
                      }}
                      onKeyDown={(event) => {
                        if (event.key === 'Enter') {
                          event.preventDefault()
                          event.currentTarget.form?.requestSubmit()
                        }
                      }}
                    />
                    <label
                      className="form-check-label"
                      htmlFor={`${fieldId}-${months}`}
                    >
                      {label}
                    </label>
                  </div>
                ))}
              </fieldset>
            )}
            <div className="hilos-stack mb-3" role="status" aria-live="polite">
              {Array.from(noticeReserve.values(), (twin) => (
                <div
                  key={twin.text}
                  className={`alert small py-2 mb-0 invisible ${noticeClass(twin)}`}
                  aria-hidden="true"
                  inert
                >
                  {twin.kind === 'transfer' && (
                    <i className="bi bi-truck me-1" aria-hidden="true" />
                  )}
                  {twin.text}
                </div>
              ))}
              {notice ? (
                <div
                  className={`alert small py-2 mb-0 ${noticeClass(notice)}`}
                  data-id="hilos-change-log-retention-notice"
                  data-kind={notice.kind}
                >
                  {notice.kind === 'transfer' && (
                    <i className="bi bi-truck me-1" aria-hidden="true" />
                  )}
                  {notice.text}
                </div>
              ) : (
                <div className="bg-body-tertiary rounded" />
              )}
            </div>
            <HilosEditNotice
              kind={live.notice?.kind ?? null}
              text={noticeText}
              dataId="hilos-change-log-retention-conflict"
            />
          </form>
        )}
      </HilosModal>
    </>
  )
}
