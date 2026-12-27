import { z } from 'zod'
import {
  captureCurrentSocket,
  ownsTableWindow,
  type HilosConnection,
} from '../../connection/HilosConnection.js'
import {
  type ActionHandle,
  type ActionLifecycle,
} from '../../connection/actionLifecycle.js'
import { formatNumber } from '../../format/number.js'
import { type HilosPathResolver } from '../../routing/hilosAdmin.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { resolveMountedHilosPath } from '../../routing/routedPages.js'
import { type Scope, type ScopeManager } from '../../state/ScopeManager.js'
import {
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
} from '../../state/signal.js'
import { bindTableViewportInternal } from '../../subscription/bindTableViewport.js'
import {
  HILOS_TABLE_ACTIONS_KEY,
  type HilosTableColumnOf,
} from '../../table/hilosTableColumn.js'
import { TableViewportController } from '../../table/TableViewportController.js'
import { INTEGRATIONS_SERVICE_KEYS_TABLE } from '../../table/tableWindowApplication.js'

/** Page data containing the Section filter options in catalog order. */
export const INTEGRATIONS_SERVICE_KEYS_DATA = 'integrationsServiceKeys'
export { INTEGRATIONS_SERVICE_KEYS_TABLE }
export const INTEGRATIONS_SERVICE_KEY_SLOT = 'key'
export const SERVICE_KEY_FILTER_SOURCE = 'source'
export const SERVICE_KEY_FILTER_SECTION = 'section'
const SERVICE_KEY_SET_ACTION = 'integrations_service_key_set'
const SERVICE_KEY_RESET_INFO_ACTION = 'integrations_service_key_reset_info'
const SERVICE_KEY_RESET_ACTION = 'integrations_service_key_reset'

/** Internal confirmation that this subscription has answered for the Service keys table. */
export const serviceKeysSubscriptionConfirmed = Symbol(
  'serviceKeysSubscriptionConfirmed',
)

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

/** One declared service key and its configuration status. */
export type HilosServiceKeyRow = Readonly<z.infer<typeof serviceKeyRowSchema>>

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
  replace: 'Replace',
  deleted: 'Deleted',
  sources: { here: 'Set here', env: 'From env', none: 'Not set' },
  resetToDefault: 'Reset to default',
  whyResetUnavailable: 'Why reset is unavailable',
  keyUnavailable: 'This key is no longer available.',
  alreadyReset: 'Already reset elsewhere.',
  valuePrecedence:
    'The value entered here takes precedence over the environment.',
  usedBy: (service: string) => `Used by ${service}.`,
  loadingReset: 'Loading reset details…',
  removingValue: 'This removes the key value set here.',
  resetReadFailed: 'Could not read reset details. Please try again.',
  current: 'Current',
  afterReset: 'After reset',
  environmentDifferences: 'Environment differences',
} as const

/**
 * Describe a key's source and environment coverage for the table or a card.
 *
 * @param row The validated service-key row.
 * @param mountedPages The keys from the outlet's view map.
 * @param resolvePath The app router's path resolver.
 */
export function hilosServiceKeyValue(
  row: HilosServiceKeyRow,
  mountedPages: ReadonlySet<string>,
  resolvePath: HilosPathResolver,
): { label: string; sourceLabel?: string; mismatchPath?: string } {
  const { envPresence, source, daemonMismatchPage } = row
  const copy = HILOS_INTEGRATIONS_SERVICE_KEYS_COPY
  const sourceLabel = copy.sources[source]
  if (source === 'here' || envPresence === undefined) {
    return { label: source === 'none' ? copy.notSet : copy.set, sourceLabel }
  }
  if (envPresence.state === 'pending') {
    return { label: 'Checking environment coverage' }
  }

  const { setNodes, totalNodes, unansweredNodes } = envPresence
  const reportedNodes = totalNodes - unansweredNodes
  if (reportedNodes === 0) return { label: 'No nodes have reported' }
  if (unansweredNodes === 0 && (setNodes === 0 || setNodes === totalNodes)) {
    return { label: setNodes === 0 ? copy.notSet : copy.set, sourceLabel }
  }

  const status =
    setNodes === 0
      ? 'Not set on reporting nodes'
      : `Set on ${formatNumber(setNodes)} of ${formatNumber(totalNodes)} nodes`
  const unanswered =
    unansweredNodes === 1
      ? '1 node has not reported'
      : `${formatNumber(unansweredNodes)} nodes have not reported`
  const mismatchPath =
    setNodes > 0 && setNodes < reportedNodes && daemonMismatchPage !== undefined
      ? resolveMountedHilosPath(
          resolvePath,
          mountedPages,
          daemonMismatchPage,
          {},
        )
      : undefined

  return {
    label: unansweredNodes === 0 ? status : `${status} · ${unanswered}`,
    sourceLabel: setNodes === 0 ? undefined : sourceLabel,
    mismatchPath,
  }
}

/** Settings search query prefilled when following a model service key to Settings. */
export const HILOS_MODEL_SERVICE_KEY_SETTINGS_SEARCH = 'moderation.'

const MODEL_SERVICE_KEY_CODES: ReadonlySet<string> = new Set([
  'LLM_EXTERNAL_API_KEY',
  'LLM_OPENAI_API_KEY',
  'LLM_CLAUDE_API_KEY',
])

/**
 * Return the opening Settings search query for a model service key, or
 * undefined for every other service key.
 *
 * @param row The validated service-key row.
 */
export function hilosServiceKeySectionSearch(
  row: HilosServiceKeyRow,
): string | undefined {
  return row.sectionPage === HilosPages.SETTINGS &&
    MODEL_SERVICE_KEY_CODES.has(row.code)
    ? HILOS_MODEL_SERVICE_KEY_SETTINGS_SEARCH
    : undefined
}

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
 *
 * @param context The connection, scopes and actions for this view.
 */
export function createHilosIntegrationsServiceKeysTable(
  context: HilosIntegrationsServiceKeysContext,
): {
  readonly controller: TableViewportController<HilosServiceKeyRow>
  /** Latest accepted viewport send that was still waiting for its own window. */
  readonly viewportSent: ReadonlySignal<string | null>
  readonly [serviceKeysSubscriptionConfirmed]: ReadonlySignal<boolean>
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
  let sentWindowRequest:
    { requestId: string; ownsSocket: () => boolean } | undefined
  let focusedSocket: (() => boolean) | undefined
  let queuedRefresh: (() => void) | undefined
  const viewportSent = createSignal<string | null>(null)
  const subscriptionConfirmed = createSignal(false)
  const ownsWindow = (): boolean =>
    scope?.key === page &&
    scopes.page() === scope &&
    connection[ownsTableWindow](tableKey, controller)
  const canSendViewport = () => !disposed && ownsWindow()
  const hasConfirmedWindow = () => ownsWindow() && subscriptionConfirmed.get()

  const controller = new TableViewportController<HilosServiceKeyRow>({
    resolve: (row) =>
      serviceKeyRowSchema.parse(row.slots[INTEGRATIONS_SERVICE_KEY_SLOT]),
    sendViewport: (descriptor) => {
      if (!canSendViewport()) {
        controller.resetWindowRequests()
        return
      }
      const ownsSocket = connection[captureCurrentSocket]()
      const sent = connection.sendTableViewport(page, tableKey, descriptor)
      const { requestId } = descriptor
      if (
        !canSendViewport() ||
        !ownsSocket() ||
        requestId === undefined ||
        !controller.acceptsWindowResponse(requestId)
      ) {
        return
      }

      if (sent) {
        sentWindowRequest = { requestId, ownsSocket }
        queuedRefresh = undefined
        viewportSent.set(requestId)
        return
      }

      // The server may have installed the preceding ask, whose reply we no longer match.
      if (
        sentWindowRequest?.ownsSocket() &&
        sentWindowRequest.requestId !==
          controller.lastAppliedWindowRequestId.get()
      ) {
        const refresh = () => {
          if (queuedRefresh !== refresh) return
          queuedRefresh = undefined
          if (
            canSendViewport() &&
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
      sentWindowRequest = undefined
      controller.resetWindowRequests()
    },
    sendRendered: (rendered) => {
      if (hasConfirmedWindow())
        connection.sendTableRendered(page, tableKey, rendered)
    },
    sendFacets: (facets) => {
      if (hasConfirmedWindow())
        connection.sendTableFacets(page, tableKey, facets)
    },
    sendFocus: (rowKey) => {
      if (!ownsWindow()) return
      if (rowKey === '') {
        const ownsSocket = focusedSocket
        focusedSocket = undefined
        if (ownsSocket?.()) connection.sendTableRowFocus(page, tableKey, rowKey)
      } else if (subscriptionConfirmed.get()) {
        const ownsSocket = connection[captureCurrentSocket]()
        if (connection.sendTableRowFocus(page, tableKey, rowKey)) {
          focusedSocket = ownsSocket
        }
      }
    },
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

  const offAppliedWindow = subscribeSignal(
    controller.appliedWindowRevision,
    () => {
      if (controller.hasPendingWindowRequest) return
      sentWindowRequest = undefined
      queuedRefresh = undefined
    },
  )
  let offScope: (() => void) | undefined
  let offViewport: (() => void) | undefined
  const dispose = (): void => {
    if (disposed) return
    disposed = true
    offAppliedWindow()
    offScope?.()
    controller.releaseFocus()
    offViewport?.()
    controller.dispose()
  }

  return {
    controller,
    viewportSent,
    [serviceKeysSubscriptionConfirmed]: subscriptionConfirmed,
    start() {
      if (disposed || offScope !== undefined) return
      scope = scopes.page()
      // Stop observing the old rows before the binder sees the replacement scope.
      offScope = subscribeSignal({ get: () => scopes.page() }, (current) => {
        if (current !== scope) dispose()
      })
      const unbind = bindTableViewportInternal(
        connection,
        scopes,
        { page, tableKey },
        controller,
        {},
        subscriptionConfirmed,
      )
      // Binding can synchronously replay the first window and trigger navigation.
      if (disposed) unbind()
      else offViewport = unbind
    },
    dispose,
  }
}
