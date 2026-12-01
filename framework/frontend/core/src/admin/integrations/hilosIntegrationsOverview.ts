import { z } from 'zod'
import { formatNumber } from '../../format/number.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { type ScopeManager } from '../../state/ScopeManager.js'
import { computedSignal, type ReadonlySignal } from '../../state/signal.js'

/** The page-data key of the complete Integrations overview. */
export const INTEGRATIONS_OVERVIEW_DATA = 'integrationsOverview'

/** Declared service keys and how many of them have no configured value. */
export interface HilosIntegrationsOverview {
  readonly serviceKeys: {
    readonly count: number
    readonly notSet: number
  }
}

/** The project binds its active page scopes to the overview reader. */
export interface HilosIntegrationsOverviewContext {
  readonly scopes: ScopeManager
}

/** The Service keys tile drawn from the overview counts. */
export interface HilosServiceKeysTile {
  readonly label: string
  readonly value: string
  readonly note: string
}

/** Service-key counts from the page; notSet never exceeds count. */
export const integrationsOverviewSchema = z.strictObject({
  serviceKeys: z
    .strictObject({
      count: z.number().int().nonnegative(),
      notSet: z.number().int().nonnegative(),
    })
    .refine(({ count, notSet }) => notSet <= count),
})

/**
 * Read the active Integrations page's overview without retaining missing or invalid data.
 *
 * @param context The project's page scopes.
 */
export function createHilosIntegrationsOverview(
  context: HilosIntegrationsOverviewContext,
): ReadonlySignal<HilosIntegrationsOverview | undefined> {
  const source = context.scopes.pageDataSignal(INTEGRATIONS_OVERVIEW_DATA)

  return computedSignal(() => {
    if (context.scopes.page()?.key !== HilosPages.INTEGRATIONS) return undefined
    const parsed = integrationsOverviewSchema.safeParse(source.get())

    return parsed.success ? parsed.data : undefined
  })
}

/**
 * Describe how many service keys are declared and how many still have no value.
 *
 * @param overview Validated integrations overview.
 */
export function hilosServiceKeysTile(
  overview: HilosIntegrationsOverview,
): HilosServiceKeysTile {
  const { count, notSet } = overview.serviceKeys

  return {
    label: 'Service keys',
    value: formatNumber(count),
    note: notSet === 0 ? 'All set' : `${formatNumber(notSet)} not set`,
  }
}
