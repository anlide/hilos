import { describe, expect, it, onTestFinished } from 'vitest'

import {
  createHilosDaemonAgentRestart,
  createHilosDaemonAgentsTable,
  createHilosDaemonCronTable,
  createHilosDaemonOverview,
  createHilosDaemonWorkersTable,
  readDaemonCronReported,
  readDaemonProcessesReported,
  readHilosDaemonNodeHeading,
  readHilosDaemonNodeOverview,
} from '../../../src/admin/daemon/index.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { readWireContract } from '../../wireContract/wireContract.js'
import {
  checkWindow,
  daemon,
  daemonLead,
  heading,
  node,
  nodeId,
  nodeLead,
  openDaemonPage,
  processTabs,
  provePage,
  workers,
} from './daemonWireFixture.js'

describe('Daemon page wire contracts', () => {
  it('opens the cluster overview with its reported worker and placement', () =>
    provePage(
      'page/hilos_daemon.json',
      daemon.page,
      daemon.label,
      daemonLead,
      (context, deliver) => {
        const model = createHilosDaemonOverview(context)
        deliver()
        expect(model.overview.get()).toEqual({
          clustered: true,
          consensus: null,
          entryPoints: null,
          placement: {
            instances: 1,
            types: 0,
            clusterTypes: 0,
            unplacedTypes: null,
          },
          nodes: [
            {
              nodeId,
              nodeName: 'Atlas',
              online: true,
              role: 'master',
              state: null,
              silentSince: null,
              clock: heading.clock,
              workers,
              measurements: null,
              standing: null,
            },
          ],
        })
        expect(model.database.get()).toBeNull()
      },
    ))

  it('reads the overview for the addressed node', () =>
    provePage(
      'page/hilos_daemon_node.json',
      node.page,
      node.label,
      nodeLead,
      (context, deliver) => {
        deliver()
        expect(readHilosDaemonNodeHeading(context.scopes).get()).toEqual(
          heading,
        )
        expect(readHilosDaemonNodeOverview(context.scopes).get()).toEqual({
          nodeId,
          online: true,
          workers,
          workerRestarts24h: 0,
          uptimeMinutes: null,
          measurements: null,
          standing: null,
          environment: null,
          environmentComparison: {
            answeringNodes: 0,
            divergedKeys: null,
            sourcesDifferKeys: null,
          },
        })
      },
    ))

  it('opens the worker window with its process and hosted agent', () =>
    provePage(
      'page/hilos_daemon_workers.json',
      HilosPages.DAEMON_WORKERS,
      'Workers',
      'Workers of one node and the agents running on them.',
      (context, deliver) => {
        checkWindow(createHilosDaemonWorkersTable(context, nodeId), deliver, [
          {
            rowKey: 'regular:2',
            index: 2,
            kind: 'regular',
            pid: 4321,
            memoryBytes: 8192,
            busyAgentId: null,
            busyWhat: null,
            busyUntilMs: null,
            agentCount: 1,
            agentIds: ['room:12'],
            logStream: 'worker-regular-2.log',
          },
        ])
        expect(readHilosDaemonNodeHeading(context.scopes).get()).toEqual(
          heading,
        )
        expect(readDaemonProcessesReported(context.scopes).get()).toBe(true)
      },
      processTabs,
      'hilosDaemonWorkers',
    ))

  it('opens the agents window with placement and restart availability', () =>
    provePage(
      'page/hilos_daemon_agents.json',
      HilosPages.DAEMON_AGENTS,
      'Agents',
      'Agent instances on this node, their workers and sources.',
      (context, deliver) => {
        checkWindow(createHilosDaemonAgentsTable(context, nodeId), deliver, [
          {
            rowKey: 'room:12',
            agentId: 'room:12',
            restarting: false,
            restartDisabledReason: null,
            restartUnavailableReason:
              'Node data is unavailable; wait for it to refresh.',
            workerIndex: 2,
            workerKind: 'regular',
            placement: 'policy',
            idle: false,
            ownsRt: [],
            ownsDb: [],
            logStream: 'agent-room_12.log',
          },
        ])
        expect(readHilosDaemonNodeHeading(context.scopes).get()).toEqual(
          heading,
        )
        expect(readDaemonProcessesReported(context.scopes).get()).toBe(true)
      },
      processTabs,
      'hilosDaemonAgents',
    ))

  it('opens the cron window with the next run of the daemon rule', () =>
    provePage(
      'page/hilos_daemon_cron.json',
      HilosPages.DAEMON_CRON,
      'Cron',
      "The node's schedule: daemon and agent rules, and their runs.",
      (context, deliver) => {
        checkWindow(createHilosDaemonCronTable(context, nodeId), deliver, [
          {
            rowKey: '/cleanup',
            name: 'cleanup',
            agentId: null,
            expression: '*/5 * * * *',
            lastRunAt: null,
            nextRunAt: 300000,
            idleReason: null,
          },
        ])
        expect(readHilosDaemonNodeHeading(context.scopes).get()).toEqual(
          heading,
        )
        expect(readDaemonCronReported(context.scopes).get()).toBe(true)
      },
      processTabs,
      'hilosDaemonCron',
    ))
})

function sendRestart() {
  const context = openDaemonPage(HilosPages.DAEMON_AGENTS, 'standalone')
  onTestFinished(context.close)
  context.scope.data.set('node', { ...heading, clustered: false, clock: null })
  const { controller } = createHilosDaemonAgentsTable(context, 'standalone')
  controller.ingestSubscriptionWindow(
    [
      {
        rowKey: 'replica',
        slots: {
          agent: {
            agentId: 'replica',
            restarting: false,
            restartDisabledReason: null,
            workerIndex: 2,
            workerKind: 'regular',
            placement: 'node',
          },
        },
      },
    ],
    1,
    true,
    null,
    null,
    25,
    undefined,
    { node: 'standalone' },
    [],
  )
  const restart = createHilosDaemonAgentRestart(
    context,
    controller,
    'standalone',
  )
  restart.open('replica')
  const handle = restart.sendRestart()
  expect(restart.canSubmit.get()).toBe(false)
  return { context, handle, restart }
}

it('correlates the agent restart with the worker outcome or refusal', () =>
  readWireContract('action/hilos_daemon_agent_restart.json').prove({
    request: (sample) => {
      const { context } = sendRestart()
      expect(sample.from).toBe('browser')
      sample.expectSent(String(context.socket.send.mock.lastCall?.[0]))
    },
    restarted: async (sample) => {
      const { context, handle, restart } = sendRestart()
      expect(sample.from).toBe('server')
      expect(sample.frame.requestId).toBe(handle.requestId)
      expect(sample.frame.data).toHaveProperty('requestId', handle.requestId)
      context.deliver(sample.text)
      await expect(handle.done).resolves.toMatchObject({
        message: 'Agent replica restarted on node standalone.',
      })
      expect(restart.canSubmit.get()).toBe(true)
    },
    refused: async (sample) => {
      const { context, handle, restart } = sendRestart()
      expect(sample.from).toBe('server')
      expect(sample.frame.requestId).toBe(handle.requestId)
      expect(sample.frame.data).toHaveProperty('requestId', handle.requestId)
      context.deliver(sample.text)
      await expect(handle.done).rejects.toMatchObject({
        action: 'hilos_daemon_agent_restart',
        outcome: 'fail',
        message: 'Agent replica is not running on node standalone',
      })
      expect(restart.opened.get()).toBe(true)
      expect(restart.canSubmit.get()).toBe(true)
    },
  }))
