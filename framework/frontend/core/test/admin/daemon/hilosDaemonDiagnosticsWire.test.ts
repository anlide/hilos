import { expect, it } from 'vitest'

import {
  createHilosDaemonEnvKeysTable,
  createHilosDaemonEnvMismatchTable,
  createHilosDaemonEnvOrphansTable,
  createHilosDaemonHttpRoutesTable,
  createHilosDaemonPlacementView,
  daemonEnvMismatchNodes,
  readHilosDaemonEnvMismatchSummary,
  readHilosDaemonEnvOrphansPage,
  readHilosDaemonEnvPage,
  readHilosDaemonHttpSummary,
  readHilosDaemonNodeHeading,
  readHilosDaemonOverview,
  readHilosDaemonWebsockets,
} from '../../../src/admin/daemon/index.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { computedSignal } from '../../../src/state/signal.js'
import {
  checkWindow,
  diagnosticClusterTabs,
  diagnosticNodeTabs,
  heading,
  nodeId,
  provePage,
  workers,
} from './daemonWireFixture.js'

it('reads placement totals and locates the instance on its reported node', () =>
  provePage(
    'page/hilos_daemon_placement.json',
    HilosPages.DAEMON_PLACEMENT,
    'Agent placement',
    'Where agent types and instances run across nodes.',
    (context, deliver) => {
      const overview = readHilosDaemonOverview(context.scopes)
      const placement = createHilosDaemonPlacementView(context, overview)
      checkWindow(
        placement,
        deliver,
        [
          {
            rowKey: 'room',
            agentType: 'room',
            placement: 'policy',
            idle: false,
            nodes: [{ nodeId, agentIds: ['room:12'] }],
            unplacedAgentIds: [],
          },
        ],
        {},
      )
      expect(placement.nodes.get()).toEqual([
        { nodeId, nodeName: 'Atlas', leader: false },
      ])
      expect(overview.get()).toEqual({
        clustered: true,
        consensus: null,
        entryPoints: null,
        placement: {
          instances: 1,
          types: 1,
          clusterTypes: 1,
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
    },
    diagnosticClusterTabs,
    'hilosDaemonPlacement',
  ))

it('reads the HTTP listener totals and both route tallies', () =>
  provePage(
    'page/hilos_daemon_http_server.json',
    HilosPages.DAEMON_HTTP_SERVER,
    'HTTP server',
    "Metrics of this node's HTTP server.",
    (context, deliver) => {
      checkWindow(createHilosDaemonHttpRoutesTable(context, nodeId), deliver, [
        {
          rowKey: 'GET/%2Fstatus',
          method: 'GET',
          path: '/status',
          agentType: null,
          requests: 8,
          serverErrors: 1,
          slowestMs: 1200,
        },
        {
          rowKey: 'unrouted',
          method: null,
          path: null,
          agentType: null,
          requests: 3,
          serverErrors: 0,
          slowestMs: 15,
        },
      ])
      expect(readHilosDaemonHttpSummary(context.scopes).get()).toEqual({
        host: 'localhost',
        port: 8080,
        countingHours: 2,
        requests: 11,
        serverErrors: 1,
        slow: 2,
      })
      expect(readHilosDaemonNodeHeading(context.scopes).get()).toEqual(heading)
    },
    diagnosticNodeTabs,
    'hilosDaemonHttpRoutes',
  ))

it('reads the socket count reported by the addressed master', () =>
  provePage(
    'page/hilos_daemon_websockets.json',
    HilosPages.DAEMON_WEBSOCKETS,
    'WebSockets',
    'WebSocket connections on this node.',
    (context, deliver) => {
      deliver()
      expect(readHilosDaemonWebsockets(context.scopes).get()).toEqual({
        connections: 5,
        dataNode: false,
      })
      expect(readHilosDaemonNodeHeading(context.scopes).get()).toEqual({
        ...heading,
        state: 'standby',
      })
    },
    diagnosticNodeTabs,
  ))

it('reads the local environment catalog and its key window', () =>
  provePage(
    'page/hilos_daemon_env.json',
    HilosPages.DAEMON_ENV,
    'Environment',
    'Environment values of one node and where they came from.',
    (context, deliver) => {
      const key = {
        rowKey: 'REGION',
        key: 'REGION',
        type: 'string',
        required: true,
        declaredBy: 'project',
        sensitive: false,
        perNode: false,
        source: 'env',
        value: { kind: 'text', text: 'west' },
        disk: null,
      } as const
      checkWindow(createHilosDaemonEnvKeysTable(context, nodeId), deliver, [
        key,
      ])
      expect(readHilosDaemonEnvPage(context.scopes).get()).toEqual({
        node: { ...heading, clock: null },
        nodeSilent: false,
        environment: { nodeId, cluster: true, keys: [key] },
      })
    },
    diagnosticNodeTabs,
    'hilosDaemonEnvKeys',
  ))

it('reads the mismatch verdict and the two node cells for the divergent key', () =>
  provePage(
    'page/hilos_daemon_env_mismatch.json',
    HilosPages.DAEMON_ENV_MISMATCH,
    'Env mismatch',
    'Environment keys whose values differ across the cluster.',
    (context, deliver) => {
      const summary = readHilosDaemonEnvMismatchSummary(context.scopes)
      const nodes = computedSignal(() => daemonEnvMismatchNodes(summary.get()))
      checkWindow(
        createHilosDaemonEnvMismatchTable(context, nodes),
        deliver,
        [
          {
            rowKey: 'REGION',
            key: 'REGION',
            kind: 'diverged',
            position: 0,
            sensitive: false,
            value: null,
            cells: [
              {
                nodeId,
                state: 'undeclared',
                type: null,
                source: null,
                digest: null,
              },
              {
                nodeId: 'node-b',
                state: 'known',
                type: 'string',
                source: 'env',
                digest: '99ca6b3def1fe064',
              },
            ],
          },
        ],
        {},
      )
      expect(summary.get()).toEqual({
        clustered: true,
        servingNodeId: nodeId,
        servingNodeName: 'Atlas',
        comparison: {
          nodes: [
            { nodeId, nodeName: 'Atlas' },
            { nodeId: 'node-b', nodeName: 'Boreal' },
          ],
          answering: [nodeId, 'node-b'],
          diverged: 1,
          sourcesDiffer: 0,
          perNode: [],
        },
      })
    },
    diagnosticClusterTabs,
    'hilosDaemonEnvMismatch',
  ))

it('opens the node-filtered orphan window with the masked value and nearest key', () =>
  provePage(
    'page/hilos_daemon_env_orphans.json',
    HilosPages.DAEMON_ENV_ORPHANS,
    'Env orphans',
    'Lines in .env that are not declared in the catalog.',
    (context, deliver) => {
      checkWindow(createHilosDaemonEnvOrphansTable(context, nodeId), deliver, [
        {
          rowKey: 'REGIN',
          key: 'REGIN',
          value: { kind: 'secret', length: 4 },
          similarTo: 'REGION',
        },
      ])
      expect(readHilosDaemonEnvOrphansPage(context.scopes).get()).toEqual({
        node: { ...heading, clock: null },
        nodeSilent: false,
      })
    },
    diagnosticNodeTabs,
    'hilosDaemonEnvOrphans',
  ))
