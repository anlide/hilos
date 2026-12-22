// The controller owns the marks and sends the declared bulk operations.
// The confirmation outlives the selection strip so the reader can see why its
// captured selection became unavailable. HilosTableLive shows the run and its
// report. The panel is internal to the SDK's table bar.
import { useEffect, useMemo, useState } from 'react'
import {
  createHilosTableSelectionConfirm,
  type HilosTableSelectionConfirm,
  type HilosTableSelectionConfirmTarget,
  type TableViewportController,
} from '@hilos/core/base'

import { HilosActionError } from './HilosActionError.js'
import { HilosEditNotice } from './HilosEditNotice.js'
import { HilosModal } from './HilosModal.js'
import { LoadingButton } from './LoadingButton.js'
import { useLookOnly } from './hilosLookOnly.js'
import { useSignal } from './useSignal.js'
import { useTrackedAction } from './useTrackedAction.js'

/** Props for {@link HilosTableSelection}. */
export interface HilosTableSelectionProps<R> {
  /** The headless server-windowed controller the panel reads and drives. */
  controller: TableViewportController<R>
  /**
   * Whether the panel stands in place of the bar's controls. The bar works it out,
   * because the same answer decides which of the two strips it draws.
   */
  shown: boolean
}

/**
 * The selection panel of a table that declared bulk operations.
 *
 * @param props The controller and whether the panel shows.
 */
export function HilosTableSelection<R>({
  controller,
  shown,
}: HilosTableSelectionProps<R>) {
  // The declaration does not change over the life of a table, so its operations are
  // read once rather than wrapped in a signal (tableFrame.ts, HilosTableFrameState).
  const bulkActions = controller.frame.declaration.bulkActions ?? []

  const target = useSignal(controller.selection.target)
  const count = useSignal(controller.selection.count)
  const bulkProgress = useSignal(controller.progress.bulk)
  const lookOnly = useLookOnly()

  const confirmation = useMemo(
    () => createHilosTableSelectionConfirm(controller),
    [controller],
  )
  useEffect(() => {
    confirmation.start()
    return confirmation.dispose
  }, [confirmation])

  // The choice by condition says words and not a number: the size of a large set is
  // a ceiling rather than a count, so "12 480 marked" would be a lie, while what is
  // on this page is the truth about what is on screen (Flow F3).
  const byFilter = target?.kind === 'filter'
  const countLabel = byFilter
    ? 'All rows matching the filter'
    : `${count} marked on this page`

  // The button the mockup pins to the right, away from the two that only narrow or
  // drop the choice: the destructive operation where the page declared one, and the
  // first operation otherwise — the shape of the row is the same either way.
  const pinnedKey = (
    bulkActions.find((action) => action.danger === true) ?? bulkActions[0]
  )?.key

  return (
    <>
      <div
        className={`d-flex flex-column gap-2 p-2 rounded border bg-body-tertiary${
          shown ? '' : ' invisible'
        }`}
        aria-hidden={shown ? undefined : true}
        role="group"
        aria-label="Selection"
        data-id="hilos-table-selection"
      >
        <div className="d-flex align-items-center flex-wrap gap-2">
          <span
            className="small fw-medium"
            data-id="hilos-table-selection-count"
          >
            {countLabel}
          </span>

          {/* Gone in the choice by condition: there it is already pressed, and
              a second press would change nothing (Flow F3). */}
          {!byFilter ? (
            <button
              type="button"
              className="btn btn-sm btn-outline-secondary"
              data-id="hilos-table-select-all-filtered"
              onClick={() => controller.selectAllByFilter()}
            >
              Select all matching the filter
            </button>
          ) : null}

          {/* While a run is going the server refuses a second one on this table,
              and a button whose only outcome is a refusal is not a button. It is
              a courtesy and not a guarantee: a refusal that arrives anyway is
              still shown (Flow F5). In the page's area of a takeover that only
              looks an operation is an action the server refuses, so it stands
              disabled too (HIL-1170); marking rows, "Select all matching the
              filter" and "Clear" stay live — they are this window's own state. */}
          {bulkActions.map((action) => (
            <button
              key={action.key}
              type="button"
              className={[
                'btn btn-sm',
                action.danger === true
                  ? 'btn-outline-danger'
                  : 'btn-outline-secondary',
                action.key === pinnedKey ? 'ms-auto' : '',
              ]
                .filter(Boolean)
                .join(' ')}
              disabled={bulkProgress !== null || lookOnly.locked}
              aria-describedby={lookOnly.describedBy}
              data-id={`hilos-table-bulk-${action.key}`}
              onClick={() => confirmation.open(action)}
            >
              {action.label}
            </button>
          ))}

          <button
            type="button"
            className="btn btn-sm btn-link text-decoration-none"
            data-id="hilos-table-selection-clear"
            onClick={() => controller.clearSelection()}
          >
            Clear
          </button>
        </div>
      </div>

      {/* Outside the div above on purpose: the dialog outlives the strip, so that a
          panel going away under the reader cannot take an open dialog — and the
          page's scroll lock — with it. */}
      <BulkConfirmWindow confirmation={confirmation} />
    </>
  )
}

function BulkConfirmWindow({
  confirmation,
}: {
  confirmation: HilosTableSelectionConfirm
}) {
  const target = useSignal(confirmation.target)
  const [opening, setOpening] = useState({ target, key: 0 })
  if (opening.target !== target) {
    setOpening({ target, key: opening.key + 1 })
  }
  return target === null ? null : (
    <BulkConfirmDialog
      key={opening.key}
      confirmation={confirmation}
      held={target}
    />
  )
}

function BulkConfirmDialog({
  confirmation,
  held,
}: {
  confirmation: HilosTableSelectionConfirm
  held: HilosTableSelectionConfirmTarget
}) {
  const { action, target } = held
  const saving = useSignal(confirmation.saving)
  const submitAvailable = useSignal(confirmation.submitAvailable)
  const notice = useSignal(confirmation.notice)
  const { locked } = useLookOnly()
  const tracked = useTrackedAction({
    isCurrent: () => confirmation.target.get() === held,
  })
  const confirmBody =
    target.kind === 'filter'
      ? 'Every row matching the current filter will be affected, including rows that are not on this page'
      : `${target.rowKeys.length} ${target.rowKeys.length === 1 ? 'row' : 'rows'} on this page will be affected`

  return (
    <HilosModal
      open
      title={action.label}
      initialFocus="dialog"
      busy={saving}
      onClose={confirmation.close}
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
            className={action.danger === true ? 'btn-danger' : 'btn-primary'}
            loading={saving}
            disabled={!submitAvailable}
            data-id="hilos-table-bulk-confirm"
            onClick={() => {
              if (!locked && confirmation.target.get() === held) {
                void confirmation.submit(tracked.run)
              }
            }}
          >
            {action.label}
          </LoadingButton>
        </>
      )}
    >
      <HilosActionError
        action={tracked}
        detailsTitle={action.refusalTitle ?? ''}
      />
      <p className="mb-0">{confirmBody}</p>
      <HilosEditNotice
        kind={notice?.kind ?? null}
        text={notice?.text ?? ''}
        dataId="hilos-table-bulk-notice"
      />
    </HilosModal>
  )
}
