import {
  closeSync,
  existsSync,
  fstatSync,
  openSync,
  readdirSync,
  readFileSync,
  readSync,
  renameSync,
  statSync,
  unlinkSync,
  writeFileSync,
} from 'node:fs'
import { isIP } from 'node:net'
import { basename, dirname, isAbsolute, join } from 'node:path'
import { isDeepStrictEqual } from 'node:util'

import type { Browser, Expect, Page } from '@playwright/test'

import { createCommandChannel } from '../scripts/commandChannel.mjs'
import {
  i18nFixtures,
  type I18nFixtureScope,
} from '../scripts/i18nFixtures.mjs'
import {
  ANALYTICS_WRITER_TIMEOUT_MS,
  readAnalyticsBrowserSession,
} from './analytics.js'

export { shiftClusterNodeClock } from '../scripts/clusterClock.mjs'

/** Addresses supplied by the running cluster's browser harness. */
export interface ClusterBrowserStand {
  baseURL: string
  leader: string
  follower: string
  masters: readonly string[]
  slaves: readonly string[]
  nodeHosts: Readonly<Record<string, string>>
  nodeNames: Readonly<Record<string, string>>
  nodeIps: Readonly<Record<string, string>>
  nodeLogs: Readonly<Record<string, string>>
}

/** The existing inspect command lists POLICY placements, not LEADER or NODE agents. */
export interface ClusterInspection {
  leaderId: string | null
  term: number | null
  placements: readonly {
    agentId: string
    nodeId: string | null
    state: string
  }[]
  consensusRole?: string
  hasQuorum?: boolean
  placementSnapshot?: {
    leaderNodeId: string
    term: number
    records: readonly {
      agentType: string
      agentIndex: string | null
      nodeId: string | null
      state: string
    }[]
  } | null
  dbReplicasByCollection?: unknown
}

export const STAND_MASTER_COOKIE = 'hilos_stand_master'

function required(name: string, allowEmpty = false): string {
  const value = process.env[name]?.trim()
  if (value === undefined || (!allowEmpty && !value)) {
    throw new Error(
      `cluster e2e requires ${name}; run it through composer run test:cluster:e2e`,
    )
  }
  return value
}

function addressMap(name: string): Record<string, string> {
  const entries = required(name)
    .split(',')
    .map((entry) => {
      const separator = entry.indexOf('=')
      if (separator < 1 || separator === entry.length - 1) {
        throw new Error(`Invalid ${name} entry: ${entry}`)
      }
      return [entry.slice(0, separator), entry.slice(separator + 1)] as const
    })
  if (new Set(entries.map(([node]) => node)).size !== entries.length) {
    throw new Error(`Duplicate node in ${name}`)
  }
  return Object.fromEntries(entries)
}

/** Read the node-name map without requiring cluster roles or addresses. */
export function readClusterNodeNames(): Readonly<Record<string, string>> {
  const names: unknown = JSON.parse(required('CLUSTER_NODE_NAMES'))
  if (
    names === null ||
    typeof names !== 'object' ||
    Array.isArray(names) ||
    Object.keys(names).length === 0
  ) {
    throw new Error('CLUSTER_NODE_NAMES must be a nonempty node-to-name object')
  }
  const nodeNames: Record<string, string> = {}
  for (const [node, name] of Object.entries(names)) {
    if (typeof name !== 'string' || name.trim() === '') {
      throw new Error(`Invalid cluster node name for ${node}`)
    }
    nodeNames[node] = name
  }
  return nodeNames
}

/** Read the harness environment, refusing missing roles or incomplete node maps. */
export function readClusterBrowserStand(): ClusterBrowserStand {
  const baseURL = required('BASE_URL')
  if (!['http:', 'https:'].includes(new URL(baseURL).protocol)) {
    throw new Error('BASE_URL must be an HTTP address')
  }
  const leader = required('CLUSTER_LEADER')
  const follower = required('CLUSTER_FOLLOWER')
  const masters = required('CLUSTER_MASTERS').split(',')
  if (
    masters.some((node) => !node) ||
    new Set(masters).size !== masters.length ||
    !masters.includes(leader) ||
    !masters.includes(follower) ||
    leader === follower
  ) {
    throw new Error('Invalid cluster master roles')
  }
  const slaveList = required('CLUSTER_SLAVES', true)
  const slaves = slaveList === '' ? [] : slaveList.split(',')
  if (
    slaves.some((node) => !node || masters.includes(node)) ||
    new Set(slaves).size !== slaves.length
  ) {
    throw new Error('Invalid cluster slave roles')
  }
  const nodeHosts = addressMap('CLUSTER_NODE_HOSTS')
  const nodeIps = addressMap('CLUSTER_NODE_IPS')
  const nodeNames = readClusterNodeNames()
  const logs: unknown = JSON.parse(required('CLUSTER_NODE_LOGS'))
  if (logs === null || typeof logs !== 'object' || Array.isArray(logs)) {
    throw new Error('CLUSTER_NODE_LOGS must be a node-to-path object')
  }
  const nodeLogs: Record<string, string> = {}
  for (const [node, path] of Object.entries(logs)) {
    if (typeof path !== 'string' || !isAbsolute(path)) {
      throw new Error(`Invalid cluster log path for ${node}`)
    }
    nodeLogs[node] = path
  }
  const nodes = new Set([
    ...masters,
    ...slaves,
    ...Object.keys(nodeHosts),
    ...Object.keys(nodeIps),
    ...Object.keys(nodeNames),
    ...Object.keys(nodeLogs),
  ])
  for (const node of nodes) {
    if (
      !nodeHosts[node] ||
      !nodeIps[node] ||
      !nodeNames[node] ||
      !nodeLogs[node]
    ) {
      throw new Error(`Incomplete cluster address maps for ${node}`)
    }
    if (!isIP(nodeIps[node])) {
      throw new Error(`Invalid cluster IP for ${node}: ${nodeIps[node]}`)
    }
  }
  return {
    baseURL,
    leader,
    follower,
    masters,
    slaves,
    nodeHosts,
    nodeNames,
    nodeIps,
    nodeLogs,
  }
}

/**
 * Open an isolated context with its master cookie set before creating the page.
 *
 * @param browser The spec's browser.
 * @param stand The running stand's addresses and master roles.
 * @param node The master selected before the first navigation.
 */
export async function newClusterMasterPage(
  browser: Browser,
  stand: ClusterBrowserStand,
  node: string,
): Promise<Page> {
  if (!stand.masters.includes(node)) {
    throw new Error(`Not a cluster master: ${node}`)
  }
  const context = await browser.newContext({
    baseURL: stand.baseURL,
    ignoreHTTPSErrors: true,
  })
  try {
    await context.addCookies([
      { name: STAND_MASTER_COOKIE, value: node, url: stand.baseURL },
    ])
    return await context.newPage()
  } catch (error) {
    await context.close()
    throw error
  }
}

/** Steer future sockets of the context; already open sockets stay on their master. */
export async function setClusterMaster(
  page: Page,
  stand: ClusterBrowserStand,
  node: string,
): Promise<void> {
  if (!stand.masters.includes(node)) {
    throw new Error(`Not a cluster master: ${node}`)
  }
  await page
    .context()
    .addCookies([
      { name: STAND_MASTER_COOKIE, value: node, url: stand.baseURL },
    ])
}

/** Read the command host of a member of the running stand. */
export function clusterNodeHost(
  stand: ClusterBrowserStand,
  node: string,
): string {
  const host = stand.nodeHosts[node]
  if (!host) throw new Error(`No command host for cluster node ${node}`)
  return host
}

/** Bind the existing command channel to one member of the running stand. */
export function clusterCommandChannel(
  stand: ClusterBrowserStand,
  node: string,
  timeoutMs = 15_000,
) {
  const host = clusterNodeHost(stand, node)
  const port = Number(process.env.COMMAND_PORT ?? 8094)
  if (!Number.isInteger(port) || port < 1 || port > 65535) {
    throw new Error('Invalid cluster COMMAND_PORT')
  }
  return createCommandChannel({ host, port, timeoutMs })
}

/** Read a member's cluster view through its existing inspect command. */
export async function inspectClusterNode(
  stand: ClusterBrowserStand,
  node: string,
  timeoutMs?: number,
): Promise<ClusterInspection> {
  return (await clusterCommandChannel(
    stand,
    node,
    timeoutMs,
  )('test:cluster:inspect', {})) as unknown as ClusterInspection
}

/**
 * Given the leader's inspection and the scenario's candidate capacities,
 * report the held slots and what each node would hold after receiving the
 * moving agent. The policy charges one slot and excludes its old reservation.
 */
export function clusterSlotUsage(
  inspection: ClusterInspection,
  slotsByNode: Readonly<Record<string, number>>,
  movingAgentId: string,
) {
  return Object.entries(slotsByNode).map(([nodeId, capacity]) => {
    const hosted = inspection.placements.filter(
      (row) =>
        row.nodeId === nodeId &&
        (row.state === 'started' || row.state === 'placing'),
    )
    return {
      nodeId,
      capacity,
      used: hosted.length,
      placing: hosted.filter((row) => row.state === 'placing').length,
      usedAfterPlacement:
        hosted.filter((row) => row.agentId !== movingAgentId).length + 1,
    }
  })
}

/** Count settings replicas accepted by the inspected master. */
export function clusterSettingsReplicaCount(
  view: Pick<ClusterInspection, 'dbReplicasByCollection'>,
): number {
  const counts = view.dbReplicasByCollection
  // PHP serializes an empty map as an empty array.
  if (Array.isArray(counts) && counts.length === 0) return 0
  if (typeof counts !== 'object' || counts === null || Array.isArray(counts)) {
    throw new Error('Invalid cluster DB replica counts by collection')
  }
  if (!Object.hasOwn(counts, 'settings')) return 0
  const { settings } = counts as { settings: unknown }
  if (
    typeof settings !== 'number' ||
    !Number.isSafeInteger(settings) ||
    settings < 0
  ) {
    throw new Error('Invalid cluster settings replica count')
  }
  return settings
}

/** Read the sole started placement while the harness leader and term stay put. */
export async function clusterPlacementNode(
  expect: Expect,
  stand: ClusterBrowserStand,
  agentId: string,
): Promise<string> {
  const view = await inspectClusterNode(stand, stand.leader)
  await expectClusterLeaderUnchanged(expect, stand, view)
  const placements = view.placements.filter(
    (row) => row.agentId === agentId && row.state === 'started',
  )
  const nodeId = placements[0]?.nodeId
  if (placements.length !== 1 || !nodeId)
    throw new Error(
      `No started placement for ${agentId} on leader ${stand.leader}`,
    )
  return nodeId
}

/** Read a fresh follower view; a changed leader or term invalidates this scenario. */
export async function expectClusterLeaderUnchanged(
  expect: Expect,
  stand: ClusterBrowserStand,
  before: ClusterInspection,
): Promise<void> {
  expect(before.leaderId, 'The harness leader before the scenario').toBe(
    stand.leader,
  )
  expect(isElectionTerm(before.term), 'A known initial election term').toBe(
    true,
  )
  const now = await clusterCommandChannel(stand, stand.follower)(
    'test:cluster:inspect',
    {},
  )
  expect(isElectionTerm(now.term), 'A known current election term').toBe(true)
  expect(
    { leaderId: now.leaderId, term: now.term },
    'Cluster leadership must stay unchanged during the browser scenario',
  ).toEqual({ leaderId: before.leaderId, term: before.term })
}

function isElectionTerm(value: unknown): value is number {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0
}

/**
 * Ask the host harness to stop a slave between Playwright phases.
 *
 * @param stand The running stand's slave roles.
 * @param node Slave that holds the artifact under test.
 * @param reason Human-readable reason printed by the harness.
 * @param carry Data the after-loss phase needs from the live phase.
 * @param agentId If supplied, verify the current owner and a fresh start after the kill.
 */
export function requestClusterNodeStop(
  stand: ClusterBrowserStand,
  node: string,
  reason: string,
  carry: Record<string, unknown>,
  agentId?: string,
): void {
  if (!stand.slaves.includes(node)) {
    throw new Error(`A cluster browser spec may stop a slave only: ${node}`)
  }
  writeFileSync(
    required('CLUSTER_FAULT_FILE'),
    JSON.stringify({ stop: node, reason, carry, agentId }),
    'utf8',
  )
}

/** Read the values written by the live phase for the after-loss phase. */
export function readClusterCarry(): Record<string, unknown> {
  const request = JSON.parse(
    readFileSync(required('CLUSTER_FAULT_FILE'), 'utf8'),
  ) as { carry?: Record<string, unknown> }
  return request.carry ?? {}
}

const I18N_LOSS_AGENT_ID = 'hilos_i18n_library'

/** A completed i18n owner transfer reported by the host controller. */
export interface ClusterAgentLossResult {
  runId: string
  ok: true
  agentId: typeof I18N_LOSS_AGENT_ID
  stopped: string
  startedOn: string
}

function agentLossRun(): { runId: string; directory: string } {
  const runId = required('CLUSTER_I18N_LOSS_RUN_ID')
  const directory = required('CLUSTER_I18N_LOSS_CONTROL_DIR')
  if (!isAbsolute(directory) || basename(directory) !== runId) {
    throw new Error('i18n-loss control directory must belong to this run')
  }
  return { runId, directory }
}

function publishAgentLossFile(path: string, value: object): void {
  const temporary = `${path}.tmp`
  writeFileSync(temporary, JSON.stringify(value), {
    encoding: 'utf8',
    flag: 'wx',
  })
  // Hold the temporary name while checking whether another call has published.
  if (existsSync(path)) {
    unlinkSync(temporary)
    throw new Error(`i18n-loss already published ${basename(path)}`)
  }
  renameSync(temporary, path)
}

/**
 * Use the ordinary language fixture and leave ownership with the host if
 * teardown cannot reach the library during an owner loss.
 *
 * @param _fixtures The fixture's empty dependency set.
 * @param use The Playwright callback for the test's single language fixture.
 */
export async function i18nLossFixtures(
  // eslint-disable-next-line no-empty-pattern -- Playwright reads fixture dependencies from this pattern.
  {},
  use: (scope: Pick<I18nFixtureScope, 'language'>) => Promise<void>,
): Promise<void> {
  const { runId, directory } = agentLossRun()
  const path = join(directory, 'owned-language.json')
  let created = false
  await i18nFixtures({}, async (scope) => {
    await use({
      async language(options) {
        const row = await scope.language(options)
        publishAgentLossFile(path, { runId, id: row.id, code: row.code })
        created = true
        return row
      },
    })
  })
  if (created) unlinkSync(path)
}

function readAgentLossResult(
  path: string,
  runId: string,
): ClusterAgentLossResult {
  const result = JSON.parse(readFileSync(path, 'utf8')) as Record<
    string,
    unknown
  > | null
  if (result?.runId !== runId) {
    throw new Error('i18n-loss result does not belong to this run')
  }
  const fieldCount = Object.keys(result).length
  if (
    result.ok === false &&
    typeof result.error === 'string' &&
    fieldCount === 3
  ) {
    throw new Error(`i18n-loss host failed: ${result.error}`)
  }
  if (
    fieldCount !== 5 ||
    result.ok !== true ||
    result.agentId !== I18N_LOSS_AGENT_ID ||
    typeof result.stopped !== 'string' ||
    typeof result.startedOn !== 'string' ||
    result.startedOn === result.stopped
  ) {
    throw new Error(`Invalid i18n-loss host result: ${JSON.stringify(result)}`)
  }
  return {
    runId,
    ok: true,
    agentId: I18N_LOSS_AGENT_ID,
    stopped: result.stopped,
    startedOn: result.startedOn,
  }
}

/**
 * Ask the host for one i18n owner loss and wait for its transfer result.
 *
 * @param expect The spec's expect.
 * @param stand The running stand's slave roles.
 * @param node The slave currently hosting the i18n library.
 */
export async function requestClusterAgentLoss(
  expect: Expect,
  stand: Pick<ClusterBrowserStand, 'slaves'>,
  node: string,
): Promise<ClusterAgentLossResult> {
  const { runId, directory } = agentLossRun()
  const timeout = Number(required('CLUSTER_FAILOVER_TIMEOUT_MS'))
  if (!Number.isSafeInteger(timeout) || timeout <= 0) {
    throw new Error('Invalid CLUSTER_FAILOVER_TIMEOUT_MS')
  }
  if (!stand.slaves.includes(node)) {
    throw new Error(`A cluster browser spec may stop a slave only: ${node}`)
  }

  const resultPath = join(directory, 'result.json')
  const resultAlreadyPublished = existsSync(resultPath)
  if (!resultAlreadyPublished) {
    publishAgentLossFile(join(directory, 'request.json'), {
      runId,
      action: 'kill-agent-owner',
      agentId: I18N_LOSS_AGENT_ID,
      nodeId: node,
    })
    await expect
      .poll(() => existsSync(resultPath), {
        timeout,
        message: 'Waiting for the i18n-loss host result',
      })
      .toBe(true)
  }

  const result = readAgentLossResult(resultPath, runId)
  if (result.stopped !== node || !stand.slaves.includes(result.startedOn)) {
    throw new Error(`Invalid i18n-loss host result: ${JSON.stringify(result)}`)
  }
  if (resultAlreadyPublished) {
    throw new Error('i18n-loss already published result.json')
  }
  return result
}

/**
 * Confirm a successful i18n transfer after both browser checks pass.
 *
 * @param result The transfer result returned to this run's spec.
 */
export function confirmClusterAgentLoss(result: ClusterAgentLossResult): void {
  const { runId, directory } = agentLossRun()
  if (result.runId !== runId) {
    throw new Error('Cannot confirm an i18n-loss result from another run')
  }
  const published = readAgentLossResult(join(directory, 'result.json'), runId)
  if (!isDeepStrictEqual(result, published)) {
    throw new Error('Cannot confirm a different i18n-loss result')
  }
  publishAgentLossFile(join(directory, 'verified.json'), {
    runId,
    verified: true,
  })
}

const ANALYTICS_READER = 'hilos_analytics'
export const ANALYTICS_WRITER = 'hilos_analytics_writer'
const ANALYTICS_JOURNAL = 'hilos_analytics_journal'
const ANALYTICS_AGENTS = [
  ANALYTICS_READER,
  ANALYTICS_WRITER,
  ANALYTICS_JOURNAL,
] as const

/** Enumerate staging before archive, following the carrier across publication. */
function daemonJournalPaths(path: string): Map<string, string> {
  const batches = new Map<string, string>()
  for (const directory of ['staging', 'archive']) {
    const root = join(dirname(path), directory)
    let names: string[]
    try {
      names = readdirSync(root)
    } catch (error) {
      if ((error as NodeJS.ErrnoException).code === 'ENOENT') continue
      throw error
    }
    for (const name of names) {
      if (name.startsWith('.incoming-')) {
        throw new Error(`Daemon journal batch in transit: ${name}`)
      }
      if (!/^\d{4}(?:-\d{2}){5}Z$/.test(name)) continue
      const file = join(root, name, basename(path))
      if (statSync(file, { throwIfNoEntry: false })?.isFile()) {
        batches.set(name, file)
      }
    }
  }
  const ordered = new Map([...batches].sort(([a], [b]) => a.localeCompare(b)))
  if (statSync(path, { throwIfNoEntry: false })) ordered.set('active', path)
  return ordered
}

/**
 * Read a stable sequence of journal segments in append order.
 * @param path The active daemon log path in this node's mount.
 */
function daemonJournalSegments(path: string): Buffer[] {
  const files = daemonJournalPaths(path)
  if (!files.size) throw new Error(`Missing daemon journal: ${path}`)
  const segments = [...files].map(([name, file]) => {
    const descriptor = openSync(file, 'r')
    try {
      const before = fstatSync(descriptor)
      if (!before.isFile()) throw new Error(`Not a daemon log file: ${file}`)
      const body = readFileSync(descriptor)
      if (body.length < before.size) {
        throw new Error(`Incomplete daemon journal: ${file}`)
      }
      return { name, before, body }
    } finally {
      closeSync(descriptor)
    }
  })
  const latest = daemonJournalPaths(path)
  if (files.size !== latest.size) {
    throw new Error(`Daemon journal rotated while reading ${path}`)
  }
  for (const { name, before, body } of segments) {
    const file = latest.get(name)
    const after = file && statSync(file)
    if (
      !after ||
      before.dev !== after.dev ||
      before.ino !== after.ino ||
      after.size < body.length ||
      (name !== 'active' && after.size !== body.length)
    ) {
      throw new Error(
        `Daemon journal replaced or truncated while reading ${path}`,
      )
    }
  }
  return segments.map(({ body }) => body)
}

/**
 * Keep the available log bytes for an attachment, including a killed node's final line.
 * @param path The active daemon log path in this node's mount.
 */
export function readClusterNodeJournal(path: string): Buffer {
  return Buffer.concat(daemonJournalSegments(path))
}

/** Read complete records back to the latest boot, keeping each file's line boundaries. */
function currentDaemonLines(path: string): string[] {
  const later: string[][] = []
  const boot = /^\[[^\]\r\n]+\] (?:\[INFO\] )?Daemon started with epoll$/
  for (const segment of daemonJournalSegments(path).reverse()) {
    const lines = segment.toString('utf8').split('\n')
    if (lines.pop() !== '')
      throw new Error(`Incomplete daemon journal: ${path}`)
    for (let index = lines.length - 1; index >= 0; index--) {
      if (boot.test(lines[index])) {
        return lines.slice(index).concat(...later.reverse())
      }
    }
    later.push(lines)
  }
  throw new Error(`No current daemon start in ${path}`)
}

/**
 * Replay worker lifecycles in the node's current daemon.
 * @param path The node's active daemon log path.
 * @param agentIds The agent ids whose active copies are needed.
 */
export function activeClusterAgents(
  path: string,
  agentIds: readonly string[],
): readonly string[] {
  const tracked = new Set(agentIds)
  let active: { agentId: string; worker: string }[] = []
  for (const line of currentDaemonLines(path)) {
    if (/\] Daemon stopped(?: after a failure)?$/.test(line)) {
      throw new Error(`No current daemon start in ${path}`)
    }

    // A worker number can be reused, including after a death without agent stops.
    const worker = line.match(
      /\] Worker #(\d+) (?:died hosting \d+ agent\(s\):|started \[type=)/,
    )
    if (worker) {
      active = active.filter((entry) => entry.worker !== worker[1])
      continue
    }
    const agent = line.match(
      /\] Agent '([^']+)' (started|stopped) on worker #(\d+)$/,
    )
    if (agent && tracked.has(agent[1])) {
      if (agent[2] === 'started') {
        active.push({ agentId: agent[1], worker: agent[3] })
      } else {
        active = active.filter(
          (entry) => entry.agentId !== agent[1] || entry.worker !== agent[3],
        )
      }
    } else {
      const incomplete = line.match(/\] Agent '([^']+)' .* on worker #/)
      if (incomplete && tracked.has(incomplete[1])) {
        throw new Error(`Incomplete agent lifecycle record in ${path}: ${line}`)
      }
    }
  }
  return active.map((entry) => entry.agentId)
}

/** Return the read failure to the enclosing placement poll for its next observation. */
function clusterAgentCopies(
  stand: ClusterBrowserStand,
  nodes: readonly string[],
  agentIds: readonly string[],
): { node: string; agentId: string }[] | string {
  try {
    return nodes.flatMap((node) =>
      activeClusterAgents(stand.nodeLogs[node], agentIds).map((agentId) => ({
        node,
        agentId,
      })),
    )
  } catch (error) {
    return String(error)
  }
}

const PINNED_PROBE_AGENT_TYPE = 'hilos_probe_pinned'
const PINNED_PROBE_CLEANUP_TIMEOUT_MS = 6_000
const PINNED_PROBE_FAST_INSPECT_MS = 500
const PINNED_PROBE_CANCEL_ATTEMPT_MS = 2_000
const PINNED_PROBE_RETRY_INTERVAL_MS = 100

/** Find the serving leader as soon as a majority agrees on its current term. */
function inspectPinnedProbeLeader(
  stand: ClusterBrowserStand,
  timeoutMs: number,
) {
  type MasterView = { node: string; term: number; view: ClusterInspection }
  const views: MasterView[] = []
  let unanswered = stand.masters.length
  const majority = Math.floor(unanswered / 2) + 1
  let decided = false

  return new Promise<MasterView | undefined>((resolve) => {
    function inspectReplies(node: string, view?: ClusterInspection) {
      if (decided) return
      if (view && isElectionTerm(view.term)) {
        views.push({ node, term: view.term, view })
      }
      unanswered--
      const latestTerm = Math.max(...views.map(({ term }) => term))
      const current = views.filter(({ term }) => term === latestTerm)
      const leader = current.find(
        ({ node, view }) =>
          view.leaderId === node &&
          view.consensusRole === 'leader' &&
          view.hasQuorum === true,
      )
      if (
        leader &&
        current.filter(({ view }) => view.leaderId === leader.node).length >=
          majority
      ) {
        decided = true
        resolve(leader)
      } else if (unanswered === 0) {
        resolve(undefined)
      }
    }

    for (const node of stand.masters) {
      void inspectClusterNode(stand, node, timeoutMs).then(
        (view) => inspectReplies(node, view),
        () => inspectReplies(node),
      )
    }
  })
}

/**
 * Own the pinned probes that a scenario uses to steer policy placement.
 * Each place waits for a live copy. Cleanup requires a cancellation receipt
 * as well as host release in the leader snapshot and no live log copy.
 */
export function createClusterPinnedProbeScope(
  expect: Expect,
  stand: ClusterBrowserStand,
) {
  const command = clusterCommandChannel(stand, stand.leader)
  const nodes = Object.keys(stand.nodeLogs).sort()
  const issued = new Set<string>()
  const pending = new Map<
    string,
    { agentId: string; receipt?: { node: string; term: number } }
  >()

  function discardStaleReceipts(node: string, term: number) {
    for (const probe of pending.values()) {
      const { receipt } = probe
      if (receipt && (receipt.node !== node || receipt.term !== term)) {
        delete probe.receipt
      }
    }
  }

  async function inspect() {
    const view = await inspectClusterNode(stand, stand.leader)
    if (view.leaderId !== stand.leader || !isElectionTerm(view.term)) {
      throw new Error(`No placement view from cluster leader ${stand.leader}`)
    }
    return view
  }

  async function cancel(agentIndexes: readonly string[]): Promise<void> {
    const targets = [...new Set(agentIndexes)].map((agentIndex) => {
      const probe = pending.get(agentIndex)
      if (!probe) throw new Error(`No owned pinned probe ${agentIndex}`)
      return { agentIndex, probe }
    })
    if (targets.length === 0) return

    const deadline = performance.now() + PINNED_PROBE_CLEANUP_TIMEOUT_MS
    const timeLeft = () => Math.floor(deadline - performance.now())
    const errors = new Map<string, string>()

    async function confirmLeader(until: number) {
      const available = Math.floor(until - performance.now())
      if (available <= 0) return undefined
      if (available <= 2 * PINNED_PROBE_FAST_INSPECT_MS) {
        return inspectPinnedProbeLeader(stand, available)
      }
      // Refresh quickly after a disagreement, then give a slow leader time to reply.
      const leader = await inspectPinnedProbeLeader(
        stand,
        PINNED_PROBE_FAST_INSPECT_MS,
      )
      const remaining = Math.floor(until - performance.now())
      if (leader || remaining <= 0) return leader
      return inspectPinnedProbeLeader(stand, remaining)
    }

    async function releaseProbes() {
      const outstanding = targets.filter(({ agentIndex }) =>
        pending.has(agentIndex),
      )
      // Leave time for both cancellation and a fresh release observation.
      const needsReceipt = outstanding.some(({ probe }) => !probe.receipt)
      const reserve = needsReceipt ? Math.floor(timeLeft() / 2) : 0
      const inspectStartedAt = performance.now()
      const leader = await confirmLeader(deadline - reserve)
      if (!leader) return ['No confirmed leader for pinned probe cancellation']
      const { node, term } = leader
      discardStaleReceipts(node, term)
      const unconfirmed = outstanding.filter(({ probe }) => !probe.receipt)
      let after = leader
      // Budget for another leader confirmation at the observed pace.
      const releaseReserve = Math.max(
        PINNED_PROBE_FAST_INSPECT_MS,
        Math.ceil(performance.now() - inspectStartedAt),
      )
      // One lost reply must leave time for another attempt and verification.
      const cancelTimeout = Math.min(
        PINNED_PROBE_CANCEL_ATTEMPT_MS,
        timeLeft() - releaseReserve,
      )
      if (unconfirmed.length > 0 && cancelTimeout > 0) {
        const cancelOnLeader = clusterCommandChannel(stand, node, cancelTimeout)
        await Promise.all(
          unconfirmed.map(async ({ agentIndex, probe }) => {
            try {
              await cancelOnLeader('test:cluster:agent:cancel', {
                agentType: PINNED_PROBE_AGENT_TYPE,
                agentIndex,
              })
              probe.receipt = { node, term }
              errors.delete(agentIndex)
            } catch (error) {
              // An absent row can still have demand waiting outside the registry.
              errors.set(agentIndex, `${probe.agentId}: ${String(error)}`)
            }
          }),
        )
        // Without a receipt there is nothing to release. Confirm the leader
        // again on the next attempt, before sending another cancellation.
        if (outstanding.every(({ probe }) => !probe.receipt)) {
          return ['No pinned probe cancellation receipts', ...errors.values()]
        }
        const fresh = await confirmLeader(deadline)
        if (!fresh) return ['No confirmed leader for pinned probe release']
        if (fresh.node !== node || fresh.term !== term) {
          discardStaleReceipts(fresh.node, fresh.term)
          errors.clear()
          return ['Leadership changed during pinned probe cancellation']
        }
        after = fresh
      }
      const snapshot = after.view.placementSnapshot
      if (
        snapshot?.leaderNodeId !== after.node ||
        snapshot.term !== term ||
        !Array.isArray(snapshot.records)
      ) {
        return ['The current leader has yet to publish its placement snapshot']
      }
      const { records } = snapshot
      const copies = clusterAgentCopies(
        stand,
        nodes,
        outstanding.map(({ probe }) => probe.agentId),
      )
      if (!Array.isArray(copies)) return [copies]

      return outstanding.flatMap(({ agentIndex, probe }) => {
        const { agentId, receipt } = probe
        if (receipt?.node !== node || receipt.term !== term)
          return [
            errors.get(agentIndex) ?? `No cancellation receipt for ${agentId}`,
          ]
        const matching = records.filter(
          (row) =>
            row.agentType === PINNED_PROBE_AGENT_TYPE &&
            row.agentIndex === agentIndex,
        )
        // A complete snapshot can still predate this index. The tombstone with
        // no host is the published acknowledgement that its placement was released.
        const [record] = matching
        if (
          matching.length !== 1 ||
          record.state !== 'stopped' ||
          record.nodeId !== null
        )
          return [`Pinned probe ${agentId} has yet to release its placement`]
        if (
          after.view.placements.some((row) => row.agentId === agentId) ||
          copies.some((entry) => entry.agentId === agentId)
        )
          return [`Pinned probe ${agentId} is still placed or running`]
        pending.delete(agentIndex)
        return []
      })
    }

    let unresolved = ['No time left to check pinned probes']
    while (timeLeft() > 0) {
      unresolved = await releaseProbes()
      if (unresolved.length === 0) return
      const delay = Math.min(PINNED_PROBE_RETRY_INTERVAL_MS, timeLeft())
      if (delay > 0) await new Promise((resolve) => setTimeout(resolve, delay))
    }
    throw new Error(`Pinned probe cleanup failed: ${unresolved.join(', ')}`)
  }

  return {
    async place(agentIndex: string): Promise<string> {
      if (!agentIndex.trim() || issued.has(agentIndex)) {
        throw new Error(`Expected a fresh pinned probe index: ${agentIndex}`)
      }
      issued.add(agentIndex)
      const agentId = `${PINNED_PROBE_AGENT_TYPE}:${agentIndex}`
      const view = await inspect()
      if (view.placements.some((row) => row.agentId === agentId)) {
        throw new Error(`Pinned probe address is already in use: ${agentId}`)
      }
      pending.set(agentIndex, { agentId })
      await command('test:cluster:agent:place', {
        agentType: PINNED_PROBE_AGENT_TYPE,
        agentIndex,
      })
      await expectClusterSingleAgents(expect, stand, [agentId])
      return agentId
    },
    cancel,
    cleanup: () => cancel([...pending.keys()]),
  }
}

/**
 * Prove each POLICY singleton has one started placement and one live log copy
 * on that same node, checking every member journal while placement converges.
 *
 * @param expect The spec's expect.
 * @param stand The running stand's roles and readable node journals.
 * @param agentIds The POLICY singleton ids to check.
 */
export async function expectClusterSingleAgents(
  expect: Expect,
  stand: ClusterBrowserStand,
  agentIds: readonly string[],
): Promise<void> {
  const nodes = Object.keys(stand.nodeLogs).sort()
  const inspect = clusterCommandChannel(stand, stand.leader)
  await expect
    .poll(
      async () => {
        const inspection = (await inspect(
          'test:cluster:inspect',
          {},
        )) as unknown as ClusterInspection
        const active = clusterAgentCopies(stand, nodes, agentIds)
        if (!Array.isArray(active)) return active
        return agentIds.map((agentId) => {
          const placements = inspection.placements.filter(
            (placement) => placement.agentId === agentId,
          )
          const activeNodes = active
            .filter((entry) => entry.agentId === agentId)
            .map((entry) => entry.node)
          return {
            agentId,
            placements,
            activeNodes,
            matchesPlacement:
              placements.length === 1 &&
              placements[0].state === 'started' &&
              activeNodes.length === 1 &&
              activeNodes[0] === placements[0].nodeId,
          }
        })
      },
      {
        message: 'Live POLICY singletons agree with their started placements',
      },
    )
    .toMatchObject(
      agentIds.map((agentId) => ({ agentId, matchesPlacement: true })),
    )
}

/**
 * Prove each LEADER agent has one live log copy on the harness leader and none
 * on any other member, checking every member journal alongside the leader view.
 * Inspect reports POLICY placements only, so logs supply the live LEADER copies.
 *
 * @param expect The spec's expect.
 * @param stand The running stand's roles and readable node journals.
 * @param agentIds The LEADER agent ids to check.
 */
export async function expectClusterLeaderAgents(
  expect: Expect,
  stand: ClusterBrowserStand,
  agentIds: readonly string[],
): Promise<void> {
  if (agentIds.length === 0) {
    throw new Error('At least one LEADER agent id is required')
  }
  const nodes = Object.keys(stand.nodeLogs).sort()
  const inspect = clusterCommandChannel(stand, stand.leader)
  await expect
    .poll(
      async () => {
        const inspection = (await inspect(
          'test:cluster:inspect',
          {},
        )) as unknown as ClusterInspection
        const active = clusterAgentCopies(stand, nodes, agentIds)
        if (!Array.isArray(active)) return active
        return {
          leaderId: inspection.leaderId,
          agents: agentIds.map((agentId) => {
            const activeNodes = active
              .filter((entry) => entry.agentId === agentId)
              .map((entry) => entry.node)
            return {
              agentId,
              activeNodes,
              onLeaderOnly:
                activeNodes.length === 1 && activeNodes[0] === stand.leader,
            }
          }),
        }
      },
      {
        message: 'Live LEADER agents run once on the harness leader only',
      },
    )
    .toMatchObject({
      leaderId: stand.leader,
      agents: agentIds.map((agentId) => ({ agentId, onLeaderOnly: true })),
    })
}

/**
 * Prove the live reader, writer and per-node journals from this fresh stand.
 * Inspect supplies only the writer's POLICY placement; logs supply every live copy.
 *
 * @param expect The spec's expect.
 * @param stand The running stand's roles and readable node journals.
 */
export async function expectClusterAnalyticsAgents(
  expect: Expect,
  stand: ClusterBrowserStand,
): Promise<void> {
  const nodes = Object.keys(stand.nodeLogs).sort()
  const inspect = clusterCommandChannel(stand, stand.leader)
  // The reader starts on demand. Its existing read accepts any positive user id,
  // including one with no session yet; this preparation neither creates nor seeds it.
  await readAnalyticsBrowserSession(inspect, 1)
  await expect
    .poll(
      async () => {
        const inspection = (await inspect(
          'test:cluster:inspect',
          {},
        )) as unknown as ClusterInspection
        const writerPlacements = inspection.placements.filter(
          (placement) => placement.agentId === ANALYTICS_WRITER,
        )
        const active = clusterAgentCopies(stand, nodes, ANALYTICS_AGENTS)
        if (!Array.isArray(active)) return active
        const hosts = (agentId: string) =>
          active
            .filter((entry) => entry.agentId === agentId)
            .map((entry) => entry.node)
        const writerNodes = hosts(ANALYTICS_WRITER)
        return {
          leaderId: inspection.leaderId,
          readerNodes: hosts(ANALYTICS_READER),
          journalNodes: hosts(ANALYTICS_JOURNAL),
          writerMatchesPlacement:
            writerPlacements.length === 1 &&
            writerPlacements[0].state === 'started' &&
            writerNodes.length === 1 &&
            writerNodes[0] === writerPlacements[0].nodeId,
          writerPlacements,
          writerNodes,
        }
      },
      {
        timeout: ANALYTICS_WRITER_TIMEOUT_MS,
        message:
          'Live Analytics agents agree with the harness roles and POLICY writer placement',
      },
    )
    .toMatchObject({
      leaderId: stand.leader,
      readerNodes: [stand.leader],
      journalNodes: nodes,
      writerMatchesPlacement: true,
    })
}

/**
 * Observe actual /ws handshake replies, including every reconnect, from before navigation.
 * Listener failures are retained for assert() so they fail the spec, never the event loop.
 *
 * @param expect The spec's expect.
 * @param page The page before its first navigation.
 * @param stand The running stand's addresses.
 * @param node The master selected by this context's cookie.
 */
export async function watchClusterMasterUpgrades(
  expect: Expect,
  page: Page,
  stand: ClusterBrowserStand,
  node: string,
): Promise<{ assert(): Promise<void>; stop(): Promise<void> }> {
  if (!stand.masters.includes(node) || !stand.nodeIps[node]) {
    throw new Error(`Not a cluster master with an IP: ${node}`)
  }
  const session = await page.context().newCDPSession(page)
  const sockets = new Set<string>()
  const replies: { status: number; master: string | undefined }[] = []
  const errors: unknown[] = []
  session.on('Network.webSocketCreated', (event) => {
    try {
      if (new URL(event.url).pathname === '/ws') sockets.add(event.requestId)
    } catch (error) {
      errors.push(error)
    }
  })
  session.on('Network.webSocketHandshakeResponseReceived', (event) => {
    try {
      if (!sockets.has(event.requestId)) return
      const header = Object.entries(event.response.headers).find(
        ([name]) => name.toLowerCase() === 'x-hilos-stand-master',
      )
      replies.push({ status: event.response.status, master: header?.[1] })
    } catch (error) {
      errors.push(error)
    }
  })
  try {
    await session.send('Network.enable')
  } catch (error) {
    await session.detach()
    throw error
  }
  return {
    async assert() {
      await expect
        .poll(() => replies.length + errors.length, {
          message: `A /ws handshake on ${node}`,
        })
        .toBeGreaterThan(0)
      expect(errors, `CDP listener failures on ${node}`).toEqual([])
      for (const reply of replies) {
        expect(reply, `Every /ws upgrade stays on ${node}`).toEqual({
          status: 101,
          master: `${stand.nodeIps[node]}:8092`,
        })
      }
    },
    async stop() {
      await session.detach()
    },
  }
}

/** Identity and byte offset of one readable node log file before an interval. */
export interface ClusterNodeLogMark {
  node: string
  path: string
  dev: number
  ino: number
  size: number
}

/**
 * Mark opened node log files. An empty interval requires a readable file.
 *
 * @param stand The running stand with paths to the node log files.
 * @param nodes The nodes whose log files the scenario will check.
 */
export function markClusterNodeLogs(
  stand: ClusterBrowserStand,
  nodes: readonly string[],
): readonly ClusterNodeLogMark[] {
  return nodes.map((node) => {
    const path = stand.nodeLogs[node]
    if (!path) throw new Error(`No cluster log path for ${node}`)
    const descriptor = openSync(path, 'r')
    try {
      const stat = fstatSync(descriptor)
      if (!stat.isFile()) throw new Error(`Not a node log file: ${path}`)
      return { node, path, dev: stat.dev, ino: stat.ino, size: stat.size }
    } finally {
      closeSync(descriptor)
    }
  })
}

/**
 * Read the marked interval, refusing a replaced or truncated journal.
 *
 * @param expect The spec's expect.
 * @param mark Journal identity and byte offset taken before the action.
 */
export function readClusterNodeLogSince(
  expect: Expect,
  mark: ClusterNodeLogMark,
): string {
  const descriptor = openSync(mark.path, 'r')
  try {
    const stat = fstatSync(descriptor)
    expect([stat.dev, stat.ino], `Journal identity on ${mark.node}`).toEqual([
      mark.dev,
      mark.ino,
    ])
    expect(
      stat.size,
      `Journal not truncated on ${mark.node}`,
    ).toBeGreaterThanOrEqual(mark.size)
    const tail = Buffer.alloc(stat.size - mark.size)
    let offset = 0
    while (offset < tail.length) {
      const read = readSync(
        descriptor,
        tail,
        offset,
        tail.length - offset,
        mark.size + offset,
      )
      if (read === 0)
        throw new Error(`Journal truncated while reading ${mark.path}`)
      offset += read
    }
    const current = statSync(mark.path, { throwIfNoEntry: false })
    if (
      !current ||
      current.dev !== stat.dev ||
      current.ino !== stat.ino ||
      current.size < stat.size
    ) {
      throw new Error(
        `Journal replaced or truncated while reading ${mark.path}`,
      )
    }
    return tail.toString('utf8')
  } finally {
    closeSync(descriptor)
  }
}

/**
 * Check only the marked interval. The freeze completion line is specific.
 *
 * @param expect The spec's expect.
 * @param marks Journal identities and byte offsets taken before enabling maintenance.
 */
export function expectNoProtectedModeAgentStops(
  expect: Expect,
  marks: readonly ClusterNodeLogMark[],
): void {
  for (const mark of marks) {
    expect(
      readClusterNodeLogSince(expect, mark),
      `No protected-mode stop walk on ${mark.node}`,
    ).not.toContain('Protected mode: froze this node for ')
  }
}

/**
 * Mutable identity and byte-offset bookmark for one node's agent log over a
 * scenario interval. Before the file exists, `dev` and `ino` are `null`; once
 * observed, disappearance, replacement, or truncation fails subsequent reads.
 */
export interface ClusterAgentLogMark {
  readonly node: string
  readonly agentId: string
  readonly path: string
  readonly startSize: number
  dev: number | null
  ino: number | null
  observedSize: number
}

/** One matched HTTP take/answer pair observed in an agent's journal. */
export interface ClusterAgentHttpExchange {
  readonly method: string
  readonly path: string
  readonly correlationId: string
  readonly status: number
}

/** Parsed HTTP hand-offs and replies from an agent log interval. */
export interface ClusterAgentHttpLog {
  readonly exchanges: readonly ClusterAgentHttpExchange[]
  readonly pendingTook: readonly {
    readonly method: string
    readonly path: string
    readonly correlationId: string
  }[]
  readonly unmatchedAnswered: readonly {
    readonly correlationId: string
    readonly status: number
  }[]
}

const AGENT_HTTP_TOOK_LINE =
  /^\[[^\]\r\n]+\] (?:\[INFO\] )?HTTP: took ([A-Z]+) (\S+) #(\S+)$/
const AGENT_HTTP_ANSWERED_LINE =
  /^\[[^\]\r\n]+\] (?:\[INFO\] )?HTTP: answered #(\S+) (\d{3})$/
const AGENT_HTTP_EVENT_MARKER = /\] (?:\[INFO\] )?HTTP: (?:took|answered)\b/

/**
 * Sanitize an agent id the same byte-by-byte way `AgentLogStream::streamId()` does.
 *
 * @param agentId The agent identifier.
 */
function agentLogStreamId(agentId: string): string {
  if (agentId === '') {
    throw new Error('Agent id must be nonempty')
  }
  return Array.from(Buffer.from(agentId, 'utf8'), (byte) => {
    const ch = String.fromCharCode(byte)
    return /[a-zA-Z0-9_-]/.test(ch) ? ch : '_'
  }).join('')
}

/**
 * Verify that the parent log directory exists and is accessible.
 *
 * @param node The cluster node name for diagnostics.
 * @param directory The node's log directory path.
 */
function requireClusterLogDirectory(node: string, directory: string): void {
  let stat
  try {
    stat = statSync(directory)
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code === 'ENOENT') {
      throw new Error(
        `Missing cluster log directory for ${node}: ${directory}`,
        { cause: error },
      )
    }
    throw error
  }
  if (!stat.isDirectory()) {
    throw new Error(`Not a cluster log directory for ${node}: ${directory}`)
  }
}

/**
 * Mark `agent-<agentId>.log` beside `daemon.log` across nodes before a scenario
 * interval. An absent file is allowed at mark time because the daemon creates
 * it on the agent's first log event; a missing log directory still fails.
 *
 * @param stand The running stand's addresses and node log paths.
 * @param agentId The agent identifier whose stream file is observed.
 * @param nodes Optional node list; defaults to every node in `stand.nodeLogs`.
 */
export function markClusterAgentLogs(
  stand: Pick<ClusterBrowserStand, 'nodeLogs'>,
  agentId: string,
  nodes: readonly string[] = Object.keys(stand.nodeLogs).sort(),
): readonly ClusterAgentLogMark[] {
  const streamId = agentLogStreamId(agentId)
  return nodes.map((node) => {
    const daemonLogPath = stand.nodeLogs[node]
    if (!daemonLogPath) throw new Error(`No cluster log path for ${node}`)
    const directory = dirname(daemonLogPath)
    requireClusterLogDirectory(node, directory)
    const path = join(directory, `agent-${streamId}.log`)
    let descriptor: number
    try {
      descriptor = openSync(path, 'r')
    } catch (error) {
      if ((error as NodeJS.ErrnoException).code === 'ENOENT') {
        return {
          node,
          agentId,
          path,
          startSize: 0,
          dev: null,
          ino: null,
          observedSize: 0,
        }
      }
      throw error
    }
    try {
      const stat = fstatSync(descriptor)
      if (!stat.isFile()) throw new Error(`Not an agent log file: ${path}`)
      return {
        node,
        agentId,
        path,
        startSize: stat.size,
        dev: stat.dev,
        ino: stat.ino,
        observedSize: stat.size,
      }
    } finally {
      closeSync(descriptor)
    }
  })
}

/**
 * Read every complete line written since `mark` was taken. Once the file exists
 * (at mark time or on first appearance), disappearance, inode replacement,
 * truncation, or an unfinished trailing record throws an error.
 *
 * @param mark One node's mutable agent log bookmark.
 */
export function readClusterAgentLogLines(
  mark: ClusterAgentLogMark,
): readonly string[] {
  let descriptor: number
  try {
    descriptor = openSync(mark.path, 'r')
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code === 'ENOENT') {
      if (mark.dev !== null || mark.ino !== null) {
        throw new Error(`Agent log disappeared on ${mark.node}: ${mark.path}`, {
          cause: error,
        })
      }
      requireClusterLogDirectory(mark.node, dirname(mark.path))
      return []
    }
    throw error
  }
  try {
    const stat = fstatSync(descriptor)
    if (!stat.isFile()) throw new Error(`Not an agent log file: ${mark.path}`)
    if (
      mark.dev !== null &&
      mark.ino !== null &&
      (stat.dev !== mark.dev || stat.ino !== mark.ino)
    ) {
      throw new Error(`Agent log replaced on ${mark.node}: ${mark.path}`)
    }
    if (stat.size < mark.startSize || stat.size < mark.observedSize) {
      throw new Error(`Agent log truncated on ${mark.node}: ${mark.path}`)
    }
    const tail = Buffer.alloc(stat.size - mark.startSize)
    let offset = 0
    while (offset < tail.length) {
      const read = readSync(
        descriptor,
        tail,
        offset,
        tail.length - offset,
        mark.startSize + offset,
      )
      if (read === 0) {
        throw new Error(`Agent log truncated while reading ${mark.path}`)
      }
      offset += read
    }
    const after = fstatSync(descriptor)
    if (after.size < stat.size) {
      throw new Error(`Agent log truncated on ${mark.node}: ${mark.path}`)
    }
    let onDisk
    try {
      onDisk = statSync(mark.path)
    } catch (error) {
      if ((error as NodeJS.ErrnoException).code === 'ENOENT') {
        throw new Error(`Agent log disappeared on ${mark.node}: ${mark.path}`, {
          cause: error,
        })
      }
      throw error
    }
    if (onDisk.dev !== stat.dev || onDisk.ino !== stat.ino) {
      throw new Error(`Agent log replaced on ${mark.node}: ${mark.path}`)
    }
    if (tail.length === 0) {
      mark.dev = stat.dev
      mark.ino = stat.ino
      mark.observedSize = Math.max(mark.observedSize, stat.size)
      return []
    }
    const lines = tail.toString('utf8').split('\n')
    if (lines.pop() !== '') {
      throw new Error(
        `Incomplete agent log record on ${mark.node}: ${mark.path}`,
      )
    }
    mark.dev = stat.dev
    mark.ino = stat.ino
    mark.observedSize = Math.max(mark.observedSize, stat.size)
    return lines
  } finally {
    closeSync(descriptor)
  }
}

/**
 * Parse matched `HTTP: took` / `HTTP: answered` pairs by server correlation id.
 *
 * @param lines Complete log lines read from one node's agent journal interval.
 */
export function parseClusterAgentHttpLog(
  lines: readonly string[],
): ClusterAgentHttpLog {
  const exchanges: ClusterAgentHttpExchange[] = []
  const pending = new Map<
    string,
    { method: string; path: string; correlationId: string }
  >()
  const seenCorrelationIds = new Set<string>()
  const unmatchedAnswered: { correlationId: string; status: number }[] = []

  for (const line of lines) {
    const took = line.match(AGENT_HTTP_TOOK_LINE)
    if (took) {
      const [, method, path, correlationId] = took
      if (seenCorrelationIds.has(correlationId)) {
        throw new Error(
          `Duplicate HTTP correlation id in agent log: #${correlationId}`,
        )
      }
      seenCorrelationIds.add(correlationId)
      pending.set(correlationId, { method, path, correlationId })
      continue
    }
    const answered = line.match(AGENT_HTTP_ANSWERED_LINE)
    if (answered) {
      const [, correlationId, statusText] = answered
      const status = Number(statusText)
      const entry = pending.get(correlationId)
      if (entry) {
        pending.delete(correlationId)
        exchanges.push({ ...entry, status })
      } else {
        unmatchedAnswered.push({ correlationId, status })
      }
      continue
    }
    if (AGENT_HTTP_EVENT_MARKER.test(line)) {
      throw new Error(`Malformed agent HTTP log line: ${line}`)
    }
  }

  return {
    exchanges,
    pendingTook: [...pending.values()],
    unmatchedAnswered,
  }
}

/**
 * Read and parse fresh HTTP take/answer pairs from every marked node's agent log.
 *
 * @param marks Agent log marks taken before the scenario interval.
 */
export function readClusterAgentHttpLogs(
  marks: readonly ClusterAgentLogMark[],
): Readonly<Record<string, ClusterAgentHttpLog>> {
  const result: Record<string, ClusterAgentHttpLog> = {}
  for (const mark of marks) {
    result[mark.node] = parseClusterAgentHttpLog(readClusterAgentLogLines(mark))
  }
  return result
}
