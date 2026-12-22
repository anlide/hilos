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
  type HilosOAuthRedirectRow,
  type HilosSecurityOauthActions,
  type HilosSecurityOauthContext,
} from './hilosSecurityOauth.js'

export const HILOS_OAUTH_RESET_COPY = {
  alreadyReset: 'Already reset elsewhere.',
} as const

export type HilosOauthRedirectReset = Omit<
  HilosRowDelete<HilosOAuthRedirectRow>,
  'submit'
> & {
  readonly shown: ReadonlySignal<HilosOAuthRedirectRow | null>
  submit(run: HilosActionRun): Promise<void>
}

export type HilosOauthProviderFieldReset = Omit<
  HilosRowDelete<HilosOAuthFieldRow>,
  'submit'
> & {
  readonly shown: ReadonlySignal<HilosOAuthFieldRow | null>
  submit(run: HilosActionRun): Promise<void>
}

/**
 * Confirm resetting the stored OAuth return address.
 *
 * @param context The page scopes.
 * @param controller The return-address table that holds the row in focus.
 * @param actions The return-address reset action.
 */
export function createHilosOauthRedirectReset(
  context: Pick<HilosSecurityOauthContext, 'scopes'>,
  controller: TableViewportController<HilosOAuthRedirectRow>,
  actions: Pick<HilosSecurityOauthActions, 'sendRedirectReset'>,
): HilosOauthRedirectReset {
  const source = hilosTableRowEditSource(controller, (row) => row.key)
  const window = createHilosRowDelete({
    source,
    capture: (row) => row,
    offered: (live) => live.source === 'db',
    page: { get: () => context.scopes.page() },
    words: { deleted: HILOS_OAUTH_RESET_COPY.alreadyReset },
  })

  return withHilosRowResetShown(window, source.live, () =>
    actions.sendRedirectReset(),
  )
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
