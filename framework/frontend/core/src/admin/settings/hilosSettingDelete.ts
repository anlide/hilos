import {
  createHilosRowDelete,
  type HilosRowDelete,
} from '../../conflict/rowDelete.js'
import {
  hilosTableRowEditSource,
  type HilosActionRun,
} from '../../conflict/rowEditSession.js'
import { type ReadonlySignal } from '../../state/signal.js'
import { type TableViewportController } from '../../table/TableViewportController.js'
import { withHilosRowResetShown } from '../rowResetShown.js'
import {
  isOrphanSetting,
  type HilosSettingRow,
  type HilosSettingsActions,
  type HilosSettingsContext,
} from './hilosSettings.js'

export const HILOS_SETTING_DELETE_COPY = {
  deleted: 'This setting no longer exists.',
  alreadyReset: 'Already reset elsewhere.',
} as const

export type HilosSettingDelete = Omit<
  HilosRowDelete<HilosSettingRow>,
  'submit'
> & {
  submit(run: HilosActionRun): Promise<void>
}

export type HilosSettingReset = HilosSettingDelete & {
  readonly shown: ReadonlySignal<HilosSettingRow | null>
}

/**
 * Confirm deletion of an orphan setting by key.
 *
 * @param context The page scopes.
 * @param controller The settings table that holds the row in focus.
 * @param actions The setting delete action.
 */
export function createHilosSettingDelete(
  context: Pick<HilosSettingsContext, 'scopes'>,
  controller: TableViewportController<HilosSettingRow>,
  actions: Pick<HilosSettingsActions, 'sendSettingDelete'>,
): HilosSettingDelete {
  const window = createHilosRowDelete({
    source: hilosTableRowEditSource(controller, (row) => row.key),
    capture: (row) => row,
    sameTarget: (opened, live) => live.key === opened.key,
    offered: isOrphanSetting,
    page: { get: () => context.scopes.page() },
    words: { deleted: HILOS_SETTING_DELETE_COPY.deleted },
  })

  return {
    ...window,
    submit: (run) =>
      window.submit((target) => actions.sendSettingDelete(target.key), run),
  }
}

/**
 * Confirm resetting a cataloged setting to its default.
 *
 * @param context The page scopes.
 * @param controller The settings table that holds the row in focus.
 * @param actions The setting reset action.
 */
export function createHilosSettingReset(
  context: Pick<HilosSettingsContext, 'scopes'>,
  controller: TableViewportController<HilosSettingRow>,
  actions: Pick<HilosSettingsActions, 'sendSettingReset'>,
): HilosSettingReset {
  const source = hilosTableRowEditSource(controller, (row) => row.key)
  const window = createHilosRowDelete({
    source,
    capture: (row) => row,
    sameTarget: (opened, live) => live.key === opened.key,
    offered: (live) => live.valueSource === 'override',
    page: { get: () => context.scopes.page() },
    words: { deleted: HILOS_SETTING_DELETE_COPY.alreadyReset },
  })

  return withHilosRowResetShown(window, source.live, (target) =>
    actions.sendSettingReset(target.key),
  )
}
