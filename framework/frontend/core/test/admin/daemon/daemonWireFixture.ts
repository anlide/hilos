import { expect, vi } from 'vitest'

import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import type { TableViewportController } from '../../../src/table/TableViewportController.js'
import { readWireContract } from '../../wireContract/wireContract.js'
import { openWirePage } from '../../wireContract/wireSocket.js'

export const nodeId = 'node-a'
export const daemon = { page: HilosPages.DAEMON, label: 'Daemon' }
export const node = { page: HilosPages.DAEMON_NODE, label: 'Node' }
export const daemonLead =
  'Nodes and their processes, with agent placement across them.'
export const nodeLead =
  'One node: processor, memory, environment summary, and maintenance.'
const clock = {
  reference: false,
  offsetMs: null,
  measuredAt: null,
  thresholdMs: null,
  beyond: false,
}
export const heading = {
  clustered: true,
  name: 'Atlas',
  role: 'master',
  state: null,
  silentSince: null,
  clock,
}
export const workers = [{ index: 2, kind: 'regular', agentCount: 1 }]

export const processTabs = [
  { page: HilosPages.DAEMON_WORKERS, label: 'Workers' },
  { page: HilosPages.DAEMON_AGENTS, label: 'Agents' },
  { page: HilosPages.DAEMON_CRON, label: 'Cron' },
]
export const diagnosticNodeTabs = [
  { page: HilosPages.DAEMON_WEBSOCKETS, label: 'WebSockets' },
  { page: HilosPages.DAEMON_HTTP_SERVER, label: 'HTTP' },
  { page: HilosPages.DAEMON_ENV, label: 'Environment' },
  { page: HilosPages.DAEMON_ENV_ORPHANS, label: 'Env orphans' },
]
export const diagnosticClusterTabs = [
  { page: HilosPages.DAEMON_PLACEMENT, label: 'Agent placement' },
  { page: HilosPages.DAEMON_ENV_MISMATCH, label: 'Env mismatch' },
]

function isNodePage(page: string) {
  return (
    page !== daemon.page &&
    !diagnosticClusterTabs.some((tab) => tab.page === page)
  )
}

export function openDaemonPage(
  page: string,
  address = nodeId,
  reportedTable?: string,
) {
  const params = isNodePage(page) ? { nodeId: address } : {}
  const window = {
    filter: isNodePage(page) ? { node: address } : {},
    limit: 7,
    sort: null,
    anchor: null,
    anchorDirection: 'after' as const,
  }
  const opened = openWirePage(page, params, {
    tableWindows: reportedTable
      ? { [reportedTable]: { ...window, pageIndex: null } }
      : {},
  })
  expect(
    JSON.parse(String(opened.socket.send.mock.lastCall?.[0])),
  ).toMatchObject({
    type: 'page_subscribe',
    page,
    ...(isNodePage(page) ? { params } : {}),
    ...(reportedTable ? { tableWindows: { [reportedTable]: window } } : {}),
  })
  return opened
}

type DaemonPage = ReturnType<typeof openDaemonPage>

export function provePage(
  file: string,
  page: string,
  label: string,
  lead: string,
  check: (context: DaemonPage, deliver: () => void) => void,
  tabs: readonly { page: string; label: string }[] = page === daemon.page
    ? []
    : processTabs,
  reportedTable?: string,
) {
  return readWireContract(file).prove({
    admin: (sample) => {
      expect(sample.from).toBe('server')
      const context = openDaemonPage(page, nodeId, reportedTable)
      try {
        check(context, () => context.deliver(sample.text))
        expect(context.scopes.page()).toBe(context.scope)
        const addressed = isNodePage(page)
        const owner = addressed ? node : daemon
        expect(pageIdentity(context.scopes).get()).toEqual({
          label,
          lead,
          children: [],
          breadcrumb: [
            { page: HilosPages.DASHBOARD, label: 'Hilos' },
            daemon,
            ...(addressed ? [node] : []),
          ],
          pageHeadOwner: {
            ...owner,
            lead: addressed ? nodeLead : daemonLead,
            icon: null,
          },
          pageTabs: [{ page: owner.page, label: 'Overview' }, ...tabs],
        })
      } finally {
        context.close()
      }
    },
  })
}

export function checkWindow<R extends { rowKey: string }>(
  table: {
    controller: TableViewportController<R>
    start(): void
    dispose(): void
  },
  deliver: () => void,
  rows: readonly R[],
  filter: Record<string, string> = { node: nodeId },
) {
  const receive = vi.spyOn(table.controller, 'ingestSubscriptionWindow')
  table.start()
  try {
    deliver()
    expect(receive).toHaveBeenCalledWith(
      expect.any(Array),
      rows.length,
      true,
      { rowKey: rows[0]?.rowKey },
      { rowKey: rows.at(-1)?.rowKey },
      7,
      undefined,
      filter,
      [],
      0,
      { hasRowsBefore: false, hasRowsAfter: false },
    )
    expect(table.controller.frame.body.get()).toBe('rows')
    expect(table.controller.rows.get().map((entry) => entry.row)).toEqual(rows)
  } finally {
    table.dispose()
  }
}
