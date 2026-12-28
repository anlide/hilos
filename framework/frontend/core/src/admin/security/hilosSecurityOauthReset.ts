import {
  createHilosRowDelete,
  type HilosRowDelete,
} from '../../conflict/rowDelete.js'
import {
  hilosTableRowEditSource,
  type HilosActionRun,
} from '../../conflict/rowEditSession.js'
import { computedSignal, type ReadonlySignal } from '../../state/signal.js'
import { type TableViewportController } from '../../table/TableViewportController.js'
import { withHilosRowResetShown } from '../rowResetShown.js'
import {
  type HilosOAuthFieldRow,
  type HilosSecurityOauthActions,
  type HilosSecurityOauthContext,
} from './hilosSecurityOauth.js'

export const HILOS_OAUTH_RESET_COPY = {
  alreadyReset: 'Already reset elsewhere.',
} as const

export type HilosOauthProviderFieldReset = Omit<
  HilosRowDelete<HilosOAuthFieldRow>,
  'submit'
> & {
  readonly shown: ReadonlySignal<HilosOAuthFieldRow | null>
  submit(run: HilosActionRun): Promise<void>
}

/**
 * Confirm resetting a stored OAuth provider field.
 *
 * @param context The page scopes.
 * @param controller The provider fields table that holds the row in focus.
 * @param actions The provider field reset action.
 * @param provider The current provider key from the route.
 */
export function createHilosOauthProviderFieldReset(
  context: Pick<HilosSecurityOauthContext, 'scopes'>,
  controller: TableViewportController<HilosOAuthFieldRow>,
  actions: Pick<HilosSecurityOauthActions, 'sendProviderReset'>,
  provider: ReadonlySignal<string>,
): HilosOauthProviderFieldReset {
  const source = hilosTableRowEditSource(controller, (row) => row.key)
  const window = createHilosRowDelete({
    source,
    capture: (row) => row,
    sameTarget: (opened, live) =>
      live.key === opened.key && live.providerKey === opened.providerKey,
    offered: (live) => !live.secret && live.source === 'db',
    page: computedSignal(() => ({
      scope: context.scopes.page(),
      provider: provider.get(),
    })),
    words: { deleted: HILOS_OAUTH_RESET_COPY.alreadyReset },
  })

  return withHilosRowResetShown(window, source.live, (target) =>
    actions.sendProviderReset(target.providerKey, target.field),
  )
}
