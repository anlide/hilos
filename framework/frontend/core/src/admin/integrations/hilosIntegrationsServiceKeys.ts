import { z } from 'zod'
import {
  captureCurrentSocket,
  type HilosConnection,
} from '../../connection/HilosConnection.js'
import {
  type ActionHandle,
  type ActionLifecycle,
} from '../../connection/actionLifecycle.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { type Scope, type ScopeManager } from '../../state/ScopeManager.js'
import { subscribeSignal } from '../../state/signal.js'
import { bindTableViewport } from '../../subscription/bindTableViewport.js'
import {
  HILOS_TABLE_ACTIONS_KEY,
  type HilosTableColumnOf,
} from '../../table/hilosTableColumn.js'
import { TableViewportController } from '../../table/TableViewportController.js'

/** Page data containing the Section filter options in catalog order. */
export const INTEGRATIONS_SERVICE_KEYS_DATA = 'integrationsServiceKeys'
export const INTEGRATIONS_SERVICE_KEYS_TABLE = 'hilosIntegrationsServiceKeys'
export const INTEGRATIONS_SERVICE_KEY_SLOT = 'key'
export const SERVICE_KEY_FILTER_SOURCE = 'source'
export const SERVICE_KEY_FILTER_SECTION = 'section'
export const SERVICE_KEY_SECTION_NONE = 'none'
const SERVICE_KEY_SET_ACTION = 'integrations_service_key_set'
const SERVICE_KEY_RESET_INFO_ACTION = 'integrations_service_key_reset_info'
const SERVICE_KEY_RESET_ACTION = 'integrations_service_key_reset'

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
/** Row payload key of whether the key owner offers a write. */
const SERVICE_KEY_SETTABLE_FIELD = 'settable'
/** Row payload key of the known environment presence across nodes. */
const SERVICE_KEY_ENV_PRESENCE_FIELD = 'envPresence'
/** Row payload key of the Daemon page for confirmed environment differences. */
const SERVICE_KEY_DAEMON_MISMATCH_PAGE_FIELD = 'daemonMismatchPage'

const serviceKeySourceSchema = z.enum(['here', 'env', 'none'])
const serviceKeyEnvPresenceSchema = z.discriminatedUnion('state', [
  z.strictObject({ state: z.literal('pending') }),
  z
    .strictObject({
      state: z.literal('ready'),
      setNodes: z.number().int().nonnegative(),
      totalNodes: z.number().int().positive(),
      unansweredNodes: z.number().int().nonnegative(),
    })
    .refine(
      ({ setNodes, totalNodes, unansweredNodes }) =>
        setNodes <= totalNodes - unansweredNodes,
    ),
])
const serviceKeyDefaultSourceSchema = serviceKeySourceSchema.exclude(['here'])
const serviceKeyResetInfoSchema = z.discriminatedUnion('source', [
  z.strictObject({
    source: z.literal('here'),
    afterSource: serviceKeyDefaultSourceSchema,
    warning: z.string().nullable(),
  }),
  z.strictObject({
    source: serviceKeyDefaultSourceSchema,
    reason: z.string(),
  }),
])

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
  readonly settable: boolean
  readonly envPresence?: z.infer<typeof serviceKeyEnvPresenceSchema>
  readonly daemonMismatchPage?: typeof HilosPages.DAEMON_ENV_MISMATCH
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
  [SERVICE_KEY_SETTABLE_FIELD]: z.boolean(),
  [SERVICE_KEY_ENV_PRESENCE_FIELD]: serviceKeyEnvPresenceSchema.optional(),
  [SERVICE_KEY_DAEMON_MISMATCH_PAGE_FIELD]: z
    .literal(HilosPages.DAEMON_ENV_MISMATCH)
    .optional(),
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

/** Project scopes, connection, and action lifecycle for the Service keys tab. */
export interface HilosIntegrationsServiceKeysContext {
  readonly scopes: ScopeManager
  readonly connection: HilosConnection
  readonly actions: ActionLifecycle
}

/** The key owner's forecast or explanation for the requested reset. */
export type ServiceKeyResetInfo = z.infer<typeof serviceKeyResetInfoSchema>

/**
 * Read reset guidance and track write acknowledgements. The table receives
 * the committed source separately through its live subscription.
 *
 * @param context The project context providing the action lifecycle.
 */
export function createHilosIntegrationsServiceKeyActions(
  context: HilosIntegrationsServiceKeysContext,
): {
  sendSet(code: string, value: string): ActionHandle
  sendResetInfo(code: string): ActionHandle<ServiceKeyResetInfo>
  sendReset(
    code: string,
    expectedAfterSource: z.infer<typeof serviceKeyDefaultSourceSchema>,
    warningShown: boolean,
  ): ActionHandle
} {
  return {
    sendSet(code, value) {
      return context.actions.dispatch(SERVICE_KEY_SET_ACTION, { code, value })
    },
    sendResetInfo(code) {
      return context.actions.dispatch(
        SERVICE_KEY_RESET_INFO_ACTION,
        { code },
        { replySchema: serviceKeyResetInfoSchema },
      )
    },
    sendReset(code, expectedAfterSource, warningShown) {
      return context.actions.dispatch(SERVICE_KEY_RESET_ACTION, {
        code,
        expectedAfterSource,
        warningShown,
      })
    },
  }
}

/**
 * Bind the service keys viewport, leaving the opening order to the server.
 * The SDK view will mount this controller when the Service keys tab is built.
 *
 * @param context The connection, scopes and actions for this view.
 * @param onViewportSent Invalidates the reset preview on handoff and opts into
 * refreshing the window when a declined send supersedes an unanswered request.
 */
export function createHilosIntegrationsServiceKeysTable(
  context: HilosIntegrationsServiceKeysContext,
  onViewportSent?: () => void,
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
      reads: [
        SERVICE_KEY_ENV_PRESENCE_FIELD,
        SERVICE_KEY_DAEMON_MISMATCH_PAGE_FIELD,
      ],
      source: INTEGRATIONS_SERVICE_KEY_SLOT,
    },
    {
      key: HILOS_TABLE_ACTIONS_KEY,
      label: '',
      reads: [
        SERVICE_KEY_CODE_FIELD,
        SERVICE_KEY_LABEL_FIELD,
        SERVICE_KEY_SERVICE_FIELD,
        SERVICE_KEY_SOURCE_FIELD,
        SERVICE_KEY_SETTABLE_FIELD,
      ],
      source: INTEGRATIONS_SERVICE_KEY_SLOT,
      cellClass: 'text-end text-nowrap',
    },
  ]
  let scope: Scope | undefined
  let disposed = false
  let sentRequestId: string | undefined
  let queuedRefresh: (() => void) | undefined
  const ownsScope = () =>
    !disposed && scope?.key === page && scopes.page() === scope

  const controller = new TableViewportController<HilosServiceKeyRow>({
    resolve: (row) =>
      serviceKeyRowSchema.parse(row.slots[INTEGRATIONS_SERVICE_KEY_SLOT]),
    sendViewport: (descriptor) => {
      const ownsSocket = onViewportSent && connection[captureCurrentSocket]()
      const sent = connection.sendTableViewport(page, tableKey, descriptor)
      const { requestId } = descriptor
      if (
        onViewportSent === undefined ||
        !ownsScope() ||
        !ownsSocket?.() ||
        requestId === undefined ||
        !controller.acceptsWindowResponse(requestId)
      ) {
        return
      }

      if (sent) {
        sentRequestId = requestId
        queuedRefresh = undefined
        onViewportSent()
        return
      }

      // The server may have installed the preceding ask, whose reply we no longer match.
      if (
        sentRequestId !== undefined &&
        sentRequestId !== controller.lastAppliedWindowRequestId.get()
      ) {
        const refresh = () => {
          if (queuedRefresh !== refresh) return
          queuedRefresh = undefined
          if (
            ownsScope() &&
            ownsSocket() &&
            connection.state === 'connected' &&
            !connection.protectedMode.active &&
            !controller.hasPendingWindowRequest &&
            controller.lastAppliedWindowRequestId.get() === null
          ) {
            controller.refresh()
          }
        }
        queuedRefresh = refresh
        queueMicrotask(refresh)
      }
      // Cancel only this unsent ask. A declined recovery has no preceding handoff to retry.
      sentRequestId = undefined
      controller.resetWindowRequests()
    },
    sendRendered: (rendered) =>
      connection.sendTableRendered(page, tableKey, rendered),
    sendFacets: (facets) => connection.sendTableFacets(page, tableKey, facets),
    sendFocus: (rowKey) => connection.sendTableRowFocus(page, tableKey, rowKey),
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

  const offAppliedWindow =
    onViewportSent &&
    subscribeSignal(controller.appliedWindowRevision, () => {
      if (controller.hasPendingWindowRequest) return
      sentRequestId = undefined
      queuedRefresh = undefined
    })
  let offScope: (() => void) | undefined
  let offViewport: (() => void) | undefined
  const dispose = (): void => {
    if (disposed) return
    disposed = true
    offAppliedWindow?.()
    offScope?.()
    offViewport?.()
    controller.dispose()
  }

  return {
    controller,
    start() {
      if (disposed || offScope !== undefined) return
      scope = scopes.page()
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
