// The Maintenance Circle tab: the live verifier table and its Add/Remove dialogs.
// The core owns rows, actions and copy; this view binds its window and row focus to
// Circle and shares Maintenance's section head. Each dialog closes only on its own
// tracked answer, and no row is drawn ahead of the live table. Bootstrap classes
// only (styling-rules.md).
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import {
  createHilosMaintenanceActions,
  createHilosMaintenanceCircleRemove,
  createHilosMaintenanceCircleTable,
  HILOS_MAINTENANCE_CIRCLE_COPY,
  MAINTENANCE_CIRCLE_IDENTIFIER_FIELD,
  MAINTENANCE_CIRCLE_ONLINE_FIELD,
  type HilosMaintenanceCircleRemove as CircleRemove,
  type HilosMaintenanceCircleRemoveTarget,
  type HilosMaintenanceCircleRow,
  type HilosMaintenanceContext,
} from '@hilos/core/admin/maintenance'
import {
  HILOS_TABLE_ACTIONS_KEY,
  HilosPages,
  isHiddenValue,
} from '@hilos/core/base'

import { HilosActionError } from '../../HilosActionError.js'
import { HilosAdminPage } from '../../HilosAdminPage.js'
import { HilosEditNotice } from '../../HilosEditNotice.js'
import { HilosHiddenMark } from '../../HilosHiddenMark.js'
import { HilosHideable } from '../../HilosHideable.js'
import { HilosModal } from '../../HilosModal.js'
import { HilosViewportTable } from '../../HilosViewportTable.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useLookOnly } from '../../hilosLookOnly.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'

/** Props for {@link HilosMaintenanceCirclePage}. */
export interface HilosMaintenanceCirclePageProps {
  /** The project context: scope stores, the connection and the action lifecycle. */
  context: HilosMaintenanceContext
}

/**
 * What tells a circle row apart in its data-ids: the address, or the membership
 * id while the address is hidden — every hidden row would share one otherwise.
 *
 * @param row The circle row.
 */
function circleKey(row: HilosMaintenanceCircleRow): string {
  return isHiddenValue(row.identifier)
    ? `member-${row.memberId}`
    : row.identifier
}

/**
 * The verifier circle with dialogs that add and remove its members, each closing
 * only on the server's answer.
 *
 * @param props The project's connection, scopes and action lifecycle.
 */
export function HilosMaintenanceCirclePage({
  context,
}: HilosMaintenanceCirclePageProps) {
  // The add dialog. It closes on the server's word only: a refusal keeps it open with
  // what was typed, and the named row arrives over the live table, not from here.
  const [circleAddOpen, setCircleAddOpen] = useState(false)
  const [circleAddIdentifier, setCircleAddIdentifier] = useState('')
  const circleAdd = useTrackedAction()
  // Guard before creating the handle: tracked busy state follows the next render.
  const circleAddSending = useRef(false)
  const clearCircleAddError = circleAdd.clearError
  const openCircleAdd = useCallback(() => {
    clearCircleAddError()
    setCircleAddIdentifier('')
    setCircleAddOpen(true)
  }, [clearCircleAddError])
  const circle = useMemo(
    () =>
      createHilosMaintenanceCircleTable(
        context,
        { openAdd: openCircleAdd },
        HilosPages.MAINTENANCE_CIRCLE,
      ),
    [context, openCircleAdd],
  )
  const actions = useMemo(
    () => createHilosMaintenanceActions(context),
    [context],
  )
  const remove = useMemo(
    () => createHilosMaintenanceCircleRemove(context, circle, actions),
    [context, circle, actions],
  )

  useEffect(() => {
    circle.start()
    remove.start()

    return () => {
      remove.dispose()
      circle.dispose()
    }
  }, [circle, remove])

  function closeCircleAdd(): void {
    setCircleAddOpen(false)
  }

  async function submitCircleAdd(): Promise<void> {
    if (circleAddSending.current || circleAddIdentifier.trim() === '') {
      return
    }
    circleAddSending.current = true
    try {
      if (
        await circleAdd.run(
          actions.sendMaintenanceCircleAdd(circleAddIdentifier),
        )
      ) {
        closeCircleAdd()
      }
    } finally {
      circleAddSending.current = false
    }
  }

  return (
    <HilosAdminPage
      page={HilosPages.MAINTENANCE_CIRCLE}
      headKind="section"
      tabsLabel="Maintenance pages"
    >
      <HilosViewportTable
        dataId="hilos-maintenance-circle-table"
        controller={circle.controller}
        cells={{
          [MAINTENANCE_CIRCLE_IDENTIFIER_FIELD]: (row) => (
            <span data-id={`hilos-maintenance-circle-row-${circleKey(row)}`}>
              <HilosHideable value={row.identifier} />
            </span>
          ),
          [MAINTENANCE_CIRCLE_ONLINE_FIELD]: (row) => (
            <span
              className={row.online ? 'text-success' : 'text-body-secondary'}
              data-id={`hilos-maintenance-circle-online-${circleKey(row)}`}
            >
              {row.online
                ? HILOS_MAINTENANCE_CIRCLE_COPY.online
                : HILOS_MAINTENANCE_CIRCLE_COPY.offline}
            </span>
          ),
          [HILOS_TABLE_ACTIONS_KEY]: (row) => (
            <button
              type="button"
              className="btn btn-sm btn-outline-danger"
              title={HILOS_MAINTENANCE_CIRCLE_COPY.removeTitle}
              aria-label={HILOS_MAINTENANCE_CIRCLE_COPY.removeTitle}
              data-id={`hilos-maintenance-circle-remove-${circleKey(row)}`}
              onClick={() => remove.open(row.memberId)}
            >
              <i className="bi bi-trash" aria-hidden="true" />
            </button>
          ),
        }}
      />

      <HilosModal
        open={circleAddOpen}
        title={HILOS_MAINTENANCE_CIRCLE_COPY.addTitle}
        busy={circleAdd.busy}
        onClose={closeCircleAdd}
        actions={({ requestClose }) => (
          <>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={circleAdd.busy}
              data-id="hilos-maintenance-circle-add-cancel"
              onClick={requestClose}
            >
              Cancel
            </button>
            <LoadingButton
              className="btn-primary"
              type="submit"
              form="hilos-maintenance-circle-add-form"
              loading={circleAdd.busy}
              disabled={circleAddIdentifier.trim() === ''}
              data-id="hilos-maintenance-circle-add-confirm"
            >
              {HILOS_MAINTENANCE_CIRCLE_COPY.addConfirm}
            </LoadingButton>
          </>
        )}
      >
        <form
          id="hilos-maintenance-circle-add-form"
          onSubmit={(event) => {
            event.preventDefault()
            void submitCircleAdd()
          }}
        >
          <HilosActionError
            action={circleAdd}
            detailsTitle={HILOS_MAINTENANCE_CIRCLE_COPY.addRefusalTitle}
          />
          <p className="mb-2 text-body-secondary">
            {HILOS_MAINTENANCE_CIRCLE_COPY.addLead}
          </p>
          <label
            className="form-label"
            htmlFor="hilos-maintenance-circle-add-field"
          >
            {HILOS_MAINTENANCE_CIRCLE_COPY.addField}
          </label>
          <input
            id="hilos-maintenance-circle-add-field"
            type="text"
            className="form-control"
            autoComplete="off"
            placeholder={HILOS_MAINTENANCE_CIRCLE_COPY.addPlaceholder}
            disabled={circleAdd.busy}
            data-id="hilos-maintenance-circle-add-field"
            data-autofocus
            value={circleAddIdentifier}
            onChange={(event) => setCircleAddIdentifier(event.target.value)}
          />
        </form>
      </HilosModal>

      <CircleRemoveWindow remove={remove} />
    </HilosAdminPage>
  )
}

function CircleRemoveWindow({ remove }: { remove: CircleRemove }) {
  const target = useSignal(remove.target)
  const [opening, setOpening] = useState({ target, key: 0 })
  if (opening.target !== target) {
    setOpening({ target, key: opening.key + 1 })
  }

  return target ? (
    <CircleRemoveDialog key={opening.key} remove={remove} target={target} />
  ) : null
}

function CircleRemoveDialog({
  remove,
  target,
}: {
  remove: CircleRemove
  target: HilosMaintenanceCircleRemoveTarget
}) {
  const copy = HILOS_MAINTENANCE_CIRCLE_COPY
  const saving = useSignal(remove.saving)
  const submitAvailable = useSignal(remove.submitAvailable)
  const notice = useSignal(remove.notice)
  const { locked } = useLookOnly()
  const action = useTrackedAction({
    isCurrent: () => remove.target.get() === target,
  })

  return (
    <HilosModal
      open
      title={copy.removeTitle}
      busy={saving}
      initialFocus="dialog"
      onClose={remove.close}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            data-id="hilos-maintenance-circle-remove-cancel"
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            className="btn-danger"
            loading={saving}
            disabled={!submitAvailable}
            data-id="hilos-maintenance-circle-remove-confirm"
            onClick={() => {
              if (!locked && remove.target.get() === target) {
                void remove.submit(action.run)
              }
            }}
          >
            {copy.removeConfirm}
          </LoadingButton>
        </>
      )}
    >
      <HilosActionError
        action={action}
        detailsTitle={copy.removeRefusalTitle}
      />
      <p className="mb-0">
        {copy.removeAskBefore}{' '}
        {isHiddenValue(target.identifier) ? (
          <HilosHiddenMark />
        ) : (
          <code>{target.identifier}</code>
        )}{' '}
        {copy.removeAskAfter}
      </p>
      <p className="mb-0 mt-2 text-body-secondary">{copy.removeNote}</p>
      <HilosEditNotice
        kind={notice?.kind ?? null}
        text={notice?.text ?? ''}
        dataId="hilos-maintenance-circle-remove-notice"
      />
    </HilosModal>
  )
}
