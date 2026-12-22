import {
  createHilosRowDelete,
  type HilosRowDelete,
} from '../../conflict/rowDelete.js'
import {
  hilosTableRowEditSource,
  type HilosActionRun,
} from '../../conflict/rowEditSession.js'
import {
  createHilosBackupsActions,
  isBackupDeletable,
  type HilosBackupRow,
  type HilosBackupsContext,
  type HilosBackupsTable,
} from './hilosBackups.js'

/** The words shown when the focused backup stops offering deletion. */
export const HILOS_BACKUP_DELETE_COPY = {
  deleted: 'This backup is no longer available to delete.',
} as const

/** The archive id shown by this opening and sent to the delete action. */
export type HilosBackupDeleteTarget = Pick<HilosBackupRow, 'id'>

/** One confirmation bound to a focused backup history row. */
export interface HilosBackupDelete extends Omit<
  HilosRowDelete<HilosBackupDeleteTarget>,
  'open' | 'submit'
> {
  open(id: string): boolean
  submit(run: HilosActionRun): Promise<void>
}

/**
 * Confirm deletion of a backup by id while watching whether it can be deleted.
 *
 * @param context The page scopes and action lifecycle.
 * @param table The backup history table that holds the row in focus.
 */
export function createHilosBackupDelete(
  context: HilosBackupsContext,
  table: HilosBackupsTable,
): HilosBackupDelete {
  const { sendBackupDelete } = createHilosBackupsActions(context)
  const deletion = createHilosRowDelete<
    HilosBackupRow,
    HilosBackupDeleteTarget
  >({
    source: hilosTableRowEditSource(table.controller, (row) => row.id),
    capture: ({ id }) => ({ id }),
    sameTarget: (opened, live) => opened.id === live.id,
    offered: isBackupDeletable,
    page: { get: () => context.scopes.page() },
    words: HILOS_BACKUP_DELETE_COPY,
  })

  return {
    ...deletion,
    submit: (run) => deletion.submit(({ id }) => sendBackupDelete(id), run),
  }
}
