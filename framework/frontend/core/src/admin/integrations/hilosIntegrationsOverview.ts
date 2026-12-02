import { z } from 'zod'
import { formatNumber } from '../../format/number.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { type ScopeManager } from '../../state/ScopeManager.js'
import { computedSignal, type ReadonlySignal } from '../../state/signal.js'

/** The page-data key of the complete Integrations overview. */
export const INTEGRATIONS_OVERVIEW_DATA = 'integrationsOverview'

const envCoverageSchema = z.enum(['pending', 'partial', 'complete'])

/** Declared service keys, their configuration counts, and environment coverage. */
export interface HilosIntegrationsOverview {
  readonly serviceKeys: {
    readonly count: number
    readonly notSet: number
    readonly notOnAllNodes?: number
    readonly envCoverage?: z.infer<typeof envCoverageSchema>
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
      notOnAllNodes: z.number().int().nonnegative().optional(),
      envCoverage: envCoverageSchema.optional(),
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
 * Describe the service-key counts and any gaps in environment coverage.
 *
 * @param overview Validated integrations overview.
 */
export function hilosServiceKeysTile(
  overview: HilosIntegrationsOverview,
): HilosServiceKeysTile {
  const { count, notSet, notOnAllNodes = 0, envCoverage } = overview.serviceKeys
  const notes: string[] = []

  if (notSet > 0) notes.push(`${formatNumber(notSet)} not set`)
  if (notOnAllNodes > 0) {
    notes.push(`${formatNumber(notOnAllNodes)} set on some nodes`)
  }
  if (envCoverage === 'pending') notes.push('Checking environment coverage')
  if (envCoverage === 'partial') notes.push('Some nodes have not reported')

  return {
    label: 'Service keys',
    value: formatNumber(count),
    note: notes.length === 0 ? 'All set' : notes.join(' · '),
  }
}
