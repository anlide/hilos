import { z } from 'zod'
import { type HilosConnection } from '../../connection/HilosConnection.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { type ScopeManager } from '../../state/ScopeManager.js'
import { subscribeSignal } from '../../state/signal.js'
import { bindTableViewport } from '../../subscription/bindTableViewport.js'
import { type HilosTableColumnOf } from '../../table/hilosTableColumn.js'
import { TableViewportController } from '../../table/TableViewportController.js'

/** Page data containing the Section filter options in catalog order. */
export const INTEGRATIONS_SERVICE_KEYS_DATA = 'integrationsServiceKeys'
export const INTEGRATIONS_SERVICE_KEYS_TABLE = 'hilosIntegrationsServiceKeys'
export const INTEGRATIONS_SERVICE_KEY_SLOT = 'key'
export const SERVICE_KEY_FILTER_SOURCE = 'source'
export const SERVICE_KEY_FILTER_SECTION = 'section'
export const SERVICE_KEY_SECTION_NONE = 'none'

/** Row payload key of the declared service key code. */
const SERVICE_KEY_CODE_FIELD = 'code'
/** Row payload key of the service key label. */
export const SERVICE_KEY_LABEL_FIELD = 'label'
/** Row payload key of the service that uses the key. */
export const SERVICE_KEY_SERVICE_FIELD = 'service'
/** Row payload key of the page that uses the key. */
const SERVICE_KEY_SECTION_PAGE_FIELD = 'sectionPage'
/** Row payload key of the route parameters for that page. */
const SERVICE_KEY_SECTION_PARAMS_FIELD = 'sectionParams'
/** Row payload key of the label for that page. */
const SERVICE_KEY_SECTION_LABEL_FIELD = 'sectionLabel'
/** Row payload key of the top-level section used by the filter. */
const SERVICE_KEY_SECTION_FIELD = 'section'
/** Row payload key of where the key is configured. */
export const SERVICE_KEY_SOURCE_FIELD = 'source'

const serviceKeySourceSchema = z.enum(['here', 'env', 'none'])

/** One declared service key and its configuration status. */
export interface HilosServiceKeyRow {
  readonly code: string
  readonly label: string
  readonly service: string
  readonly sectionPage: string | null
  readonly sectionParams: Record<string, string>
  readonly sectionLabel: string | null
  readonly section: string
  readonly source: z.infer<typeof serviceKeySourceSchema>
}

/** Exact shape of the inline key slot sent in every snapshot and update. */
export const serviceKeyRowSchema = z.strictObject({
  [SERVICE_KEY_CODE_FIELD]: z.string(),
  [SERVICE_KEY_LABEL_FIELD]: z.string(),
  [SERVICE_KEY_SERVICE_FIELD]: z.string(),
  [SERVICE_KEY_SECTION_PAGE_FIELD]: z.string().nullable(),
  [SERVICE_KEY_SECTION_PARAMS_FIELD]: z.record(z.string(), z.string()),
  [SERVICE_KEY_SECTION_LABEL_FIELD]: z.string().nullable(),
  [SERVICE_KEY_SECTION_FIELD]: z.string(),
  [SERVICE_KEY_SOURCE_FIELD]: serviceKeySourceSchema,
})

/** Section facet options sent with the page response. */
export const integrationsServiceKeysDataSchema = z.strictObject({
  sections: z.array(z.strictObject({ value: z.string(), label: z.string() })),
})

export const HILOS_INTEGRATIONS_SERVICE_KEYS_COPY = {
  key: 'Key',
  usedFor: 'Used for',
  value: 'Value',
  search: 'Key or service…',
  source: 'Source',
  section: 'Section',
  set: 'Set',
  notSet: 'Not set',
  sources: { here: 'Set here', env: 'From env', none: 'Not set' },
} as const

/** Page scopes and connection used by the service keys table. */
export interface HilosIntegrationsServiceKeysContext {
  readonly scopes: ScopeManager
  readonly connection: HilosConnection
}

/**
 * Bind the service keys viewport, leaving the opening order to the server.
 * The SDK view will mount this controller when the Service keys tab is built.
 */
export function createHilosIntegrationsServiceKeysTable(
  context: HilosIntegrationsServiceKeysContext,
): {
  readonly controller: TableViewportController<HilosServiceKeyRow>
  start(): void
  dispose(): void
} {
  const { connection, scopes } = context
  const page = HilosPages.INTEGRATIONS_SECRETS
  const tableKey = INTEGRATIONS_SERVICE_KEYS_TABLE
  const source = scopes.pageDataSignal(INTEGRATIONS_SERVICE_KEYS_DATA)
  const copy = HILOS_INTEGRATIONS_SERVICE_KEYS_COPY
  const columns: readonly HilosTableColumnOf<HilosServiceKeyRow>[] = [
    {
      key: SERVICE_KEY_LABEL_FIELD,
      label: copy.key,
      sortable: true,
      card: 'title',
      reads: [SERVICE_KEY_CODE_FIELD],
      source: INTEGRATIONS_SERVICE_KEY_SLOT,
    },
    {
      key: SERVICE_KEY_SERVICE_FIELD,
      label: copy.usedFor,
      reads: [
        SERVICE_KEY_SECTION_PAGE_FIELD,
        SERVICE_KEY_SECTION_PARAMS_FIELD,
        SERVICE_KEY_SECTION_LABEL_FIELD,
      ],
      source: INTEGRATIONS_SERVICE_KEY_SLOT,
    },
    {
      key: SERVICE_KEY_SOURCE_FIELD,
      label: copy.value,
      source: INTEGRATIONS_SERVICE_KEY_SLOT,
    },
  ]
  const controller = new TableViewportController<HilosServiceKeyRow>({
    resolve: (row) =>
      serviceKeyRowSchema.parse(row.slots[INTEGRATIONS_SERVICE_KEY_SLOT]),
    sendViewport: (descriptor) =>
      connection.sendTableViewport(page, tableKey, descriptor),
    sendRendered: (rendered) =>
      connection.sendTableRendered(page, tableKey, rendered),
    sendFacets: (facets) => connection.sendTableFacets(page, tableKey, facets),
    frame: {
      columns,
      search: { placeholder: copy.search },
      filters: [
        {
          kind: 'select',
          key: SERVICE_KEY_FILTER_SOURCE,
          label: copy.source,
          options: () =>
            serviceKeySourceSchema.options.map((value) => ({
              value,
              label: copy.sources[value],
            })),
        },
        {
          kind: 'select',
          key: SERVICE_KEY_FILTER_SECTION,
          label: copy.section,
          options: () => {
            const parsed = integrationsServiceKeysDataSchema.safeParse(
              source.get(),
            )

            return parsed.success ? parsed.data.sections : []
          },
        },
      ],
    },
  })

  let offScope: (() => void) | undefined
  let offViewport: (() => void) | undefined
  let disposed = false
  const dispose = (): void => {
    if (disposed) return
    disposed = true
    offScope?.()
    offViewport?.()
    controller.dispose()
  }

  return {
    controller,
    start() {
      if (disposed || offScope !== undefined) return
      const scope = scopes.page()
      // Stop observing the old rows before the binder sees the replacement scope.
      offScope = subscribeSignal({ get: () => scopes.page() }, (current) => {
        if (current !== scope) dispose()
      })
      const unbind = bindTableViewport(
        connection,
        scopes,
        { page, tableKey },
        controller,
      )
      // Binding can synchronously replay the first window and trigger navigation.
      if (disposed) unbind()
      else offViewport = unbind
    },
    dispose,
  }
}
