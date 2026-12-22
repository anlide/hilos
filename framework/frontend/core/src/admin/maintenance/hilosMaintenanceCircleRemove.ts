import {
  createHilosRowDelete,
  type HilosRowDelete,
} from '../../conflict/rowDelete.js'
import {
  hilosTableRowEditSource,
  type HilosActionRun,
} from '../../conflict/rowEditSession.js'
import { hilosAdminAccess } from '../../session/adminAccess.js'
import { isHiddenValue } from '../../state/hiddenValue.js'
import {
  createHilosMaintenanceActions,
  HILOS_MAINTENANCE_CIRCLE_COPY,
  type HilosMaintenanceActions,
  type HilosMaintenanceCircleRow,
  type HilosMaintenanceCircleTable,
  type HilosMaintenanceContext,
} from './hilosMaintenance.js'

/** The membership to remove and the address shown when the confirmation opened. */
export type HilosMaintenanceCircleRemoveTarget = Pick<
  HilosMaintenanceCircleRow,
  'memberId' | 'identifier'
>

/** One confirmation bound to the verifier circle's page and focused row. */
export interface HilosMaintenanceCircleRemove extends Omit<
  HilosRowDelete<HilosMaintenanceCircleRemoveTarget>,
  'open' | 'submit'
> {
  open(memberId: number): boolean
  submit(run: HilosActionRun): Promise<void>
}

/**
 * Confirm a removal by membership id while watching the address named on open.
 *
 * @param context The page scopes and action lifecycle.
 * @param table The verifier circle table that holds the row in focus.
 * @param actions The maintenance sender, defaulting to the context's own actions.
 */
export function createHilosMaintenanceCircleRemove(
  context: HilosMaintenanceContext,
  table: HilosMaintenanceCircleTable,
  actions: Pick<
    HilosMaintenanceActions,
    'sendMaintenanceCircleRemove'
  > = createHilosMaintenanceActions(context),
): HilosMaintenanceCircleRemove {
  const remove = createHilosRowDelete<
    HilosMaintenanceCircleRow,
    HilosMaintenanceCircleRemoveTarget
  >({
    source: hilosTableRowEditSource(table.controller, (row) =>
      String(row.memberId),
    ),
    capture: ({ memberId, identifier }) => ({ memberId, identifier }),
    sameTarget: (opened, live) => opened.memberId === live.memberId,
    unchanged: (opened, live) =>
      Object.is(opened.identifier, live.identifier) ||
      (hilosAdminAccess.get() !== 'full' && isHiddenValue(live.identifier)),
    page: { get: () => context.scopes.page() },
    words: {
      deleted: HILOS_MAINTENANCE_CIRCLE_COPY.removeGone,
      changed: HILOS_MAINTENANCE_CIRCLE_COPY.removeChanged,
    },
  })

  return {
    ...remove,
    open: (memberId) => remove.open(String(memberId)),
    submit: (run) =>
      remove.submit(
        ({ memberId }) => actions.sendMaintenanceCircleRemove(memberId),
        run,
      ),
  }
}
