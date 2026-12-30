import { randomUUID } from 'node:crypto'
import {
  appendFileSync,
  mkdirSync,
  mkdtempSync,
  openSync,
  readdirSync,
  readFileSync,
  renameSync,
  rmSync,
  truncateSync,
  unlinkSync,
  writeFileSync,
} from 'node:fs'
import net from 'node:net'
import { tmpdir } from 'node:os'
import { join } from 'node:path'

import type { Expect } from '@playwright/test'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import {
  activeClusterAgents,
  confirmClusterAgentLoss,
  expectClusterLeaderAgents,
  expectClusterLeaderUnchanged,
  markClusterAgentLogs,
  parseClusterAgentHttpLog,
  readClusterAgentHttpLogs,
  readClusterAgentLogLines,
  readClusterBrowserStand,
  readClusterNodeNames,
  readClusterNodeJournal,
  requestClusterAgentLoss,
  type ClusterBrowserStand,
  type ClusterInspection,
} from '../cluster.js'

vi.mock('node:fs', async (original) => {
  const fs = await original<typeof import('node:fs')>()
  return { ...fs, openSync: vi.fn(fs.openSync) }
})

const nodeNames = {
  m1: 'Главный, узел=🌍',
  m2: 'Second master',
  s1: 'Data node',
}

afterEach(() => {
  vi.unstubAllEnvs()
})

function mockInspectSocket() {
  const socket = new net.Socket()
  const write = vi.spyOn(socket, 'write').mockReturnValue(true)
  const connect = vi.spyOn(net, 'connect').mockReturnValue(socket)
  return {
    connect,
    respond(payload: unknown) {
      socket.emit('connect')
      expect(write).toHaveBeenCalledTimes(1)
      const request: unknown = JSON.parse(String(write.mock.calls[0]?.[0]))
      expect(request).toMatchObject({
        command: 'test:cluster:inspect',
        payload: {},
      })
      socket.emit(
        'data',
        Buffer.from(JSON.stringify({ status: 'ok', payload }) + '\n'),
      )
    },
  }
}

describe('cluster node names', () => {
  beforeEach(() => {
    for (const key of [
      'BASE_URL',
      'CLUSTER_LEADER',
      'CLUSTER_FOLLOWER',
      'CLUSTER_MASTERS',
      'CLUSTER_SLAVES',
      'CLUSTER_NODE_HOSTS',
      'CLUSTER_NODE_IPS',
      'CLUSTER_NODE_LOGS',
    ]) {
      vi.stubEnv(key, undefined)
    }
  })

  it('preserves free-text names without other stand variables', () => {
    vi.stubEnv('CLUSTER_NODE_NAMES', JSON.stringify(nodeNames))
    expect(readClusterNodeNames()).toEqual(nodeNames)
  })

  it.each([undefined, '', '   ', '{', 'null', '[]', '{}', '42', '"name"'])(
    'refuses a missing, malformed or empty name map: %s',
    (value) => {
      vi.stubEnv('CLUSTER_NODE_NAMES', value)
      expect(() => readClusterNodeNames()).toThrow()
    },
  )

  it.each([null, 42, '', '   '])('refuses an invalid node name: %s', (name) => {
    vi.stubEnv('CLUSTER_NODE_NAMES', JSON.stringify({ ...nodeNames, m2: name }))
    expect(() => readClusterNodeNames()).toThrow(
      'Invalid cluster node name for m2',
    )
  })
})

describe('cluster browser environment', () => {
  beforeEach(() => {
    for (const [key, value] of Object.entries({
      BASE_URL: 'https://entry.example.test',
      CLUSTER_LEADER: 'm1',
      CLUSTER_FOLLOWER: 'm2',
      CLUSTER_MASTERS: 'm1,m2',
      CLUSTER_SLAVES: 's1',
      CLUSTER_NODE_HOSTS: 'm1=master-one,m2=master-two,s1=slave-one',
      CLUSTER_NODE_IPS: 'm1=192.0.2.1,m2=192.0.2.2,s1=192.0.2.3',
      CLUSTER_NODE_NAMES: JSON.stringify(nodeNames),
      CLUSTER_NODE_LOGS: JSON.stringify({
        m1: '/logs/m1',
        m2: '/logs/m2',
        s1: '/logs/s1',
      }),
    })) {
      vi.stubEnv(key, value)
    }
  })

  it('preserves free-text names alongside every member address', () => {
    expect(readClusterBrowserStand()).toEqual({
      baseURL: 'https://entry.example.test',
      leader: 'm1',
      follower: 'm2',
      masters: ['m1', 'm2'],
      slaves: ['s1'],
      nodeNames,
      nodeHosts: { m1: 'master-one', m2: 'master-two', s1: 'slave-one' },
      nodeIps: { m1: '192.0.2.1', m2: '192.0.2.2', s1: '192.0.2.3' },
      nodeLogs: { m1: '/logs/m1', m2: '/logs/m2', s1: '/logs/s1' },
    })
  })

  it('accepts an empty slave list', () => {
    vi.stubEnv('CLUSTER_SLAVES', '')
    expect(readClusterBrowserStand().slaves).toEqual([])
  })

  it.each([undefined, null, '1', 1.5, -1, Number.MAX_SAFE_INTEGER + 1])(
    'refuses an unknown or invalid election term in either inspect reply (%s)',
    async (term) => {
      const stand = readClusterBrowserStand()
      const checks = expect as unknown as Expect
      const valid = { leaderId: stand.leader, term: 1, placements: [] }
      const invalid = {
        leaderId: valid.leaderId,
        placements: valid.placements,
        ...(term === undefined ? {} : { term }),
      }
      const { connect, respond } = mockInspectSocket()
      try {
        await expect(
          expectClusterLeaderUnchanged(
            checks,
            stand,
            invalid as ClusterInspection,
          ),
        ).rejects.toThrow('A known initial election term')
        expect(connect).not.toHaveBeenCalled()

        const check = expectClusterLeaderUnchanged(checks, stand, valid)
        respond(invalid)
        await expect(check).rejects.toThrow('A known current election term')
        expect(connect).toHaveBeenCalledTimes(1)
      } finally {
        connect.mockRestore()
      }
    },
  )

  it('accepts election term zero in both inspections', async () => {
    const stand = readClusterBrowserStand()
    const view = { leaderId: stand.leader, term: 0, placements: [] }
    const { connect, respond } = mockInspectSocket()
    try {
      const check = expectClusterLeaderUnchanged(
        expect as unknown as Expect,
        stand,
        view,
      )
      respond(view)
      await check
    } finally {
      connect.mockRestore()
    }
  })

  it('refuses a slave that is also a master', () => {
    vi.stubEnv('CLUSTER_SLAVES', 'm1')
    expect(() => readClusterBrowserStand()).toThrow(
      'Invalid cluster slave roles',
    )
  })

  it('refuses a duplicate slave', () => {
    vi.stubEnv('CLUSTER_SLAVES', 's1,s1')
    expect(() => readClusterBrowserStand()).toThrow(
      'Invalid cluster slave roles',
    )
  })

  it('refuses a slave absent from every address map', () => {
    vi.stubEnv('CLUSTER_SLAVES', 's1,s2')
    expect(() => readClusterBrowserStand()).toThrow(
      'Incomplete cluster address maps for s2',
    )
  })

  it.each(['', '{', 'null', '[]', '42', '"name"'])(
    'refuses a missing or malformed name map: %s',
    (value) => {
      vi.stubEnv('CLUSTER_NODE_NAMES', value)
      expect(() => readClusterBrowserStand()).toThrow()
    },
  )

  it.each([null, 42, '', '   '])('refuses an invalid node name: %s', (name) => {
    vi.stubEnv('CLUSTER_NODE_NAMES', JSON.stringify({ ...nodeNames, m2: name }))
    expect(() => readClusterBrowserStand()).toThrow(
      'Invalid cluster node name for m2',
    )
  })

  it.each([
    [
      'CLUSTER_NODE_NAMES',
      JSON.stringify({ m1: nodeNames.m1, m2: nodeNames.m2 }),
    ],
    ['CLUSTER_NODE_HOSTS', 'm1=master-one,m2=master-two'],
    ['CLUSTER_NODE_IPS', 'm1=192.0.2.1,m2=192.0.2.2'],
    ['CLUSTER_NODE_LOGS', JSON.stringify({ m1: '/logs/m1', m2: '/logs/m2' })],
  ])('refuses an incomplete member map: %s', (key, value) => {
    vi.stubEnv(key, value)
    expect(() => readClusterBrowserStand()).toThrow(
      'Incomplete cluster address maps for s1',
    )
  })

  it('refuses a name for a node with no corresponding addresses', () => {
    vi.stubEnv(
      'CLUSTER_NODE_NAMES',
      JSON.stringify({ ...nodeNames, x1: 'Foreign' }),
    )
    expect(() => readClusterBrowserStand()).toThrow(
      'Incomplete cluster address maps for x1',
    )
  })

  it.each([
    ['CLUSTER_NODE_HOSTS', 'm1=master-one,m1=master-two', 'Duplicate node'],
    [
      'CLUSTER_NODE_IPS',
      'm1=bad,m2=192.0.2.2,s1=192.0.2.3',
      'Invalid cluster IP',
    ],
    [
      'CLUSTER_NODE_LOGS',
      JSON.stringify({ m1: 'relative' }),
      'Invalid cluster log path',
    ],
  ])('keeps refusing malformed existing maps: %s', (key, value, reason) => {
    vi.stubEnv(key, value)
    expect(() => readClusterBrowserStand()).toThrow(reason)
  })
})

describe('cluster i18n owner loss exchange', () => {
  const checks = expect as unknown as Expect
  const stand = { slaves: ['s1', 's2'] }
  let root: string

  beforeEach(() => {
    root = mkdtempSync(join(tmpdir(), 'hilos-cluster-i18n-loss-'))
  })

  afterEach(() => rmSync(root, { recursive: true, force: true }))

  function prepareRun() {
    const runId = randomUUID()
    const directory = join(root, runId)
    mkdirSync(directory)
    vi.stubEnv('CLUSTER_I18N_LOSS_RUN_ID', runId)
    vi.stubEnv('CLUSTER_I18N_LOSS_CONTROL_DIR', directory)
    vi.stubEnv('CLUSTER_FAILOVER_TIMEOUT_MS', '1000')
    return {
      directory,
      result: {
        runId,
        ok: true,
        agentId: 'hilos_i18n_library',
        stopped: 's1',
        startedOn: 's2',
      },
    }
  }

  function publishResult(directory: string, value: unknown): void {
    const temporary = join(directory, 'result.json.tmp')
    writeFileSync(temporary, JSON.stringify(value))
    renameSync(temporary, join(directory, 'result.json'))
  }

  it('publishes once and writes exact confirmation for the current result on demand', async () => {
    const { directory, result } = prepareRun()
    const pending = requestClusterAgentLoss(checks, stand, 's1')
    await expect(requestClusterAgentLoss(checks, stand, 's1')).rejects.toThrow(
      'i18n-loss already published request.json',
    )
    expect(readdirSync(directory)).toEqual(['request.json'])
    expect(
      JSON.parse(readFileSync(join(directory, 'request.json'), 'utf8')),
    ).toEqual({
      runId: result.runId,
      action: 'kill-agent-owner',
      agentId: 'hilos_i18n_library',
      nodeId: 's1',
    })

    publishResult(directory, result)
    const accepted = await pending
    expect(accepted).toEqual(result)
    await expect(requestClusterAgentLoss(checks, stand, 's1')).rejects.toThrow(
      'i18n-loss already published result.json',
    )
    expect(readdirSync(directory).sort()).toEqual([
      'request.json',
      'result.json',
    ])

    expect(() =>
      confirmClusterAgentLoss({ ...accepted, startedOn: accepted.stopped }),
    ).toThrow('Cannot confirm a different i18n-loss result')
    expect(readdirSync(directory).sort()).toEqual([
      'request.json',
      'result.json',
    ])

    confirmClusterAgentLoss({ ...accepted })
    expect(
      JSON.parse(readFileSync(join(directory, 'verified.json'), 'utf8')),
    ).toEqual({ runId: result.runId, verified: true })
    expect(() => confirmClusterAgentLoss(accepted)).toThrow(
      'i18n-loss already published verified.json',
    )
    expect(readdirSync(directory).sort()).toEqual([
      'request.json',
      'result.json',
      'verified.json',
    ])

    const next = prepareRun()
    expect(() => confirmClusterAgentLoss(accepted)).toThrow(
      'Cannot confirm an i18n-loss result from another run',
    )
    expect(readdirSync(next.directory)).toEqual([])
  })

  it('refuses a stale result and inconsistent nodes or results', async () => {
    const previous = prepareRun()
    const current = prepareRun()
    publishResult(current.directory, previous.result)
    await expect(requestClusterAgentLoss(checks, stand, 's1')).rejects.toThrow(
      'i18n-loss result does not belong to this run',
    )
    expect(readdirSync(current.directory)).toEqual(['result.json'])

    const unused = prepareRun()
    await expect(requestClusterAgentLoss(checks, stand, 'm1')).rejects.toThrow(
      'A cluster browser spec may stop a slave only: m1',
    )
    vi.stubEnv('CLUSTER_I18N_LOSS_CONTROL_DIR', previous.directory)
    await expect(requestClusterAgentLoss(checks, stand, 's1')).rejects.toThrow(
      'i18n-loss control directory must belong to this run',
    )
    vi.stubEnv('CLUSTER_I18N_LOSS_CONTROL_DIR', unused.directory)
    vi.stubEnv('CLUSTER_FAILOVER_TIMEOUT_MS', '0')
    await expect(requestClusterAgentLoss(checks, stand, 's1')).rejects.toThrow(
      'Invalid CLUSTER_FAILOVER_TIMEOUT_MS',
    )
    expect(readdirSync(unused.directory)).toEqual([])

    for (const change of [
      { ok: undefined },
      { agentId: 'stock' },
      { stopped: 's2' },
      { startedOn: undefined },
      { startedOn: 's1' },
      { startedOn: 'm1' },
      { error: 'I18n owner had not transferred yet' },
      { ok: false, error: 'I18n owner did not transfer' },
    ]) {
      const { directory, result } = prepareRun()
      const pending = requestClusterAgentLoss(checks, stand, 's1')
      publishResult(directory, { ...result, ...change })
      await expect(pending).rejects.toThrow('Invalid i18n-loss host result')
      expect(readdirSync(directory).sort()).toEqual([
        'request.json',
        'result.json',
      ])
    }
  })

  it('reports the host error and bounds the wait for an unpublished result', async () => {
    const { directory, result } = prepareRun()
    const pending = requestClusterAgentLoss(checks, stand, 's1')
    publishResult(directory, {
      runId: result.runId,
      ok: false,
      error: 'I18n owner did not transfer to a surviving slave',
    })
    await expect(pending).rejects.toThrow(
      'i18n-loss host failed: I18n owner did not transfer to a surviving slave',
    )
    expect(readdirSync(directory).sort()).toEqual([
      'request.json',
      'result.json',
    ])

    const unanswered = prepareRun()
    vi.stubEnv('CLUSTER_FAILOVER_TIMEOUT_MS', '25')
    await expect(requestClusterAgentLoss(checks, stand, 's1')).rejects.toThrow(
      'Waiting for the i18n-loss host result',
    )
    expect(readdirSync(unanswered.directory)).toEqual(['request.json'])
  })
})

describe('current cluster agent journal', () => {
  let directory: string

  beforeEach(() => {
    directory = mkdtempSync(join(tmpdir(), 'hilos-cluster-journal-'))
  })

  afterEach(() => rmSync(directory, { recursive: true, force: true }))

  /** Write complete daemon lines to a real, test-owned journal. */
  function journal(...lines: string[]): string {
    const path = join(directory, 'daemon.log')
    writeFileSync(path, lines.map((line) => `[test] ${line}\n`).join(''))
    return path
  }

  it('follows starts across staging and archive and retains the bytes for attachment', () => {
    const path = journal(
      'Daemon started with epoll',
      "Agent 'stock' started on worker #1",
    )
    const batch = '2026-11-07-03-00-04Z'
    const staged = join(directory, 'staging', batch)
    mkdirSync(staged, { recursive: true })
    renameSync(path, join(staged, 'daemon.log'))
    expect(activeClusterAgents(path, ['stock'])).toEqual(['stock'])
    journal("Agent 'stock' started on worker #2")
    const snapshot = readClusterNodeJournal(path)
    const archived = join(directory, 'archive', batch)
    mkdirSync(join(directory, 'archive'))
    renameSync(staged, archived)
    expect(readClusterNodeJournal(path)).toEqual(snapshot)
    expect(activeClusterAgents(path, ['stock'])).toEqual(['stock', 'stock'])
    journal(
      'Daemon stopped',
      'Daemon started with epoll',
      "Agent 'new' started on worker #3",
    )
    expect(activeClusterAgents(path, ['stock', 'new'])).toEqual(['new'])
    rmSync(archived, { recursive: true })
    expect(snapshot.toString()).toContain("Agent 'stock' started on worker #1")
  })

  it('confirms the same segment when the carrier moves it during the read', async () => {
    const path = journal(
      'Daemon started with epoll',
      "Agent 'stock' started on worker #1",
    )
    const batch = '2026-11-07-03-00-04Z'
    const staged = join(directory, 'staging', batch)
    mkdirSync(staged, { recursive: true })
    mkdirSync(join(directory, 'archive'))
    renameSync(path, join(staged, 'daemon.log'))
    const fs = await vi.importActual<typeof import('node:fs')>('node:fs')
    vi.mocked(openSync).mockImplementationOnce((...args) => {
      const descriptor = fs.openSync(...args)
      renameSync(staged, join(directory, 'archive', batch))
      return descriptor
    })
    expect(activeClusterAgents(path, ['stock'])).toEqual(['stock'])
  })

  it('replays a complete new boot after an interrupted batch and attaches both verbatim', () => {
    const path = journal(
      'Daemon started with epoll',
      "Agent 'stock' started on worker #7",
    )
    const staged = join(directory, 'staging', '2026-11-07-03-00-04Z')
    mkdirSync(staged, { recursive: true })
    const interrupted = Buffer.from("[test] Agent 'old' started on worker #2")
    writeFileSync(join(staged, 'daemon.log'), interrupted)
    expect(readClusterNodeJournal(path)).toEqual(
      Buffer.concat([
        interrupted,
        Buffer.from(
          "[test] Daemon started with epoll\n[test] Agent 'stock' started on worker #7\n",
        ),
      ]),
    )
    expect(activeClusterAgents(path, ['old', 'stock'])).toEqual(['stock'])
    journal(
      'previous message [test] Daemon started with epoll',
      "Agent 'stock' started on worker #7",
    )
    expect(() => activeClusterAgents(path, ['stock'])).toThrow(
      'Incomplete daemon journal',
    )
  })

  it('starts a new daemon life without agents from the previous life', () => {
    const path = journal(
      "Agent 'hilos_moderation' started on worker #1",
      'Daemon started with epoll',
      "Agent 'hilos_moderation' started on worker #1",
      'Daemon started with epoll',
      "Agent 'hilos_files' started on worker #2",
    )
    expect(
      activeClusterAgents(path, ['hilos_moderation', 'hilos_files']),
    ).toEqual(['hilos_files'])
  })

  it.each(['Daemon stopped', 'Daemon stopped after a failure'])(
    'refuses a journal whose current daemon ended: %s',
    (stop) => {
      const path = journal(
        'Daemon started with epoll',
        "Agent 'hilos_moderation' started on worker #1",
        stop,
        "Agent 'hilos_moderation' started on worker #2",
      )
      expect(() => activeClusterAgents(path, ['hilos_moderation'])).toThrow(
        'No current daemon start',
      )
    },
  )

  it('ignores agent records while stopped and accepts a fresh empty daemon', () => {
    const path = journal(
      'Daemon started with epoll',
      "Agent 'hilos_moderation' started on worker #1",
      'Daemon stopped',
      "Agent 'hilos_moderation' started on worker #2",
      'Daemon started with epoll',
    )
    expect(activeClusterAgents(path, ['hilos_moderation'])).toEqual([])
  })

  it('drops every agent of a dead worker while keeping other workers', () => {
    const path = journal(
      'Daemon started with epoll',
      "Agent 'hilos_moderation' started on worker #1",
      "Agent 'hilos_files' started on worker #1",
      "Agent 'hilos_files' started on worker #2",
      'Worker #1 died hosting 2 agent(s): hilos_moderation, hilos_files',
    )
    expect(
      activeClusterAgents(path, ['hilos_moderation', 'hilos_files']),
    ).toEqual(['hilos_files'])
  })

  it('does not carry agents into a reused worker number without stop records', () => {
    const path = journal(
      'Daemon started with epoll',
      "Agent 'hilos_moderation' started on worker #1",
      "Agent 'hilos_files' started on worker #2",
      'Worker #1 started [type=agent]',
      "Agent 'hilos_files' started on worker #1",
    )
    expect(
      activeClusterAgents(path, ['hilos_moderation', 'hilos_files']),
    ).toEqual(['hilos_files', 'hilos_files'])
  })

  it('retains duplicate copies and stops only the named agent on its worker', () => {
    const path = journal(
      'Daemon started with epoll',
      "Agent 'hilos_moderation' started on worker #1",
      "Agent 'hilos_files' started on worker #1",
      "Agent 'hilos_moderation' started on worker #2",
      "Agent 'hilos_moderation' stopped on worker #1",
      "Agent 'hilos_files' started on worker #3",
    )
    expect(
      activeClusterAgents(path, ['hilos_moderation', 'hilos_files']),
    ).toEqual(['hilos_files', 'hilos_moderation', 'hilos_files'])
    expect(activeClusterAgents(path, ['hilos_moderation'])).toEqual([
      'hilos_moderation',
    ])
  })

  it('uses exact requested ids instead of Analytics names or a pattern', () => {
    const path = journal(
      'Daemon started with epoll',
      "Agent 'review.v2+name' started on worker #1",
      "Agent 'reviewXv2name' started on worker #2",
      "Agent 'hilos_analytics_writer' started on worker #3",
      "Agent 'hilos_moderation' starting on worker #4",
    )
    expect(activeClusterAgents(path, ['review.v2+name'])).toEqual([
      'review.v2+name',
    ])
    expect(activeClusterAgents(path, ['hilos_analytics_writer'])).toEqual([
      'hilos_analytics_writer',
    ])
  })

  it('refuses an incomplete lifecycle record for a requested agent', () => {
    const path = journal(
      'Daemon started with epoll',
      "Agent 'hilos_moderation' started on worker #1 (partial)",
    )
    expect(() => activeClusterAgents(path, ['hilos_moderation'])).toThrow(
      'Incomplete agent lifecycle record',
    )
  })

  it('refuses an unfinished last line even after a valid agent start', () => {
    const path = join(directory, 'daemon.log')
    writeFileSync(
      path,
      "[test] Daemon started with epoll\n[test] Agent 'hilos_moderation' started on worker #1",
    )
    expect(() => activeClusterAgents(path, ['hilos_moderation'])).toThrow(
      'Incomplete daemon journal',
    )
  })

  it('refuses agent records with no known daemon start', () => {
    const path = journal("Agent 'hilos_moderation' started on worker #1")
    expect(() => activeClusterAgents(path, ['hilos_moderation'])).toThrow(
      'No current daemon start',
    )
  })
})

describe('cluster LEADER agent check', () => {
  let root: string

  beforeEach(() => {
    root = mkdtempSync(join(tmpdir(), 'hilos-cluster-leader-agents-'))
  })

  afterEach(() => {
    vi.restoreAllMocks()
    rmSync(root, { recursive: true, force: true })
  })

  function fastPollExpect(): Expect {
    return Object.assign(
      (...args: Parameters<typeof expect>) => expect(...args),
      {
        poll: (
          fn: () => unknown,
          options?: { message?: string; timeout?: number },
        ) => expect.poll(fn, { ...options, timeout: 60, interval: 10 }),
      },
    ) as unknown as Expect
  }

  function makeStand(
    logsByNode: Record<string, readonly string[]>,
    leader = 'm2',
    follower = 'm1',
  ): ClusterBrowserStand {
    const nodeLogs: Record<string, string> = {}
    for (const [node, lines] of Object.entries(logsByNode)) {
      const dir = join(root, node)
      mkdirSync(dir, { recursive: true })
      const path = join(dir, 'daemon.log')
      writeFileSync(path, lines.map((line) => `[test] ${line}\n`).join(''))
      nodeLogs[node] = path
    }
    return {
      baseURL: 'https://entry.example.test',
      leader,
      follower,
      masters: ['m1', 'm2'],
      slaves: ['s1'],
      nodeHosts: { m1: 'master-one', m2: 'master-two', s1: 'slave-one' },
      nodeNames,
      nodeIps: { m1: '192.0.2.1', m2: '192.0.2.2', s1: '192.0.2.3' },
      nodeLogs,
    }
  }

  function mockInspectReplies(payload: unknown) {
    return vi.spyOn(net, 'connect').mockImplementation(() => {
      const socket = new net.Socket()
      vi.spyOn(socket, 'write').mockImplementation(() => {
        queueMicrotask(() => {
          socket.emit(
            'data',
            Buffer.from(JSON.stringify({ status: 'ok', payload }) + '\n'),
          )
        })
        return true
      })
      queueMicrotask(() => socket.emit('connect'))
      return socket
    })
  }

  it('passes when the inspected leader matches and the LEADER agent runs once on it only', async () => {
    const stand = makeStand({
      m1: ['Daemon started with epoll'],
      m2: [
        'Daemon started with epoll',
        "Agent 'hilos_site_mcp' started on worker #1",
      ],
      s1: ['Daemon started with epoll'],
    })
    const connect = mockInspectReplies({
      leaderId: 'm2',
      term: 3,
      placements: [],
    })

    await expectClusterLeaderAgents(fastPollExpect(), stand, ['hilos_site_mcp'])
    expect(connect).toHaveBeenCalled()
  })

  it('refuses an empty LEADER agent list without inspecting', async () => {
    const stand = makeStand({
      m1: ['Daemon started with epoll'],
      m2: ['Daemon started with epoll'],
      s1: ['Daemon started with epoll'],
    })
    const connect = vi.spyOn(net, 'connect')

    await expect(
      expectClusterLeaderAgents(fastPollExpect(), stand, []),
    ).rejects.toThrow('At least one LEADER agent id is required')
    expect(connect).not.toHaveBeenCalled()
  })

  it.each([
    [
      'missing on leader',
      {
        m1: ['Daemon started with epoll'],
        m2: ['Daemon started with epoll'],
        s1: ['Daemon started with epoll'],
      },
      'm2',
    ],
    [
      'running on follower instead of leader',
      {
        m1: [
          'Daemon started with epoll',
          "Agent 'hilos_site_mcp' started on worker #1",
        ],
        m2: ['Daemon started with epoll'],
        s1: ['Daemon started with epoll'],
      },
      'm2',
    ],
    [
      'running on both leader and slave',
      {
        m1: ['Daemon started with epoll'],
        m2: [
          'Daemon started with epoll',
          "Agent 'hilos_site_mcp' started on worker #1",
        ],
        s1: [
          'Daemon started with epoll',
          "Agent 'hilos_site_mcp' started on worker #2",
        ],
      },
      'm2',
    ],
    [
      'running twice on leader',
      {
        m1: ['Daemon started with epoll'],
        m2: [
          'Daemon started with epoll',
          "Agent 'hilos_site_mcp' started on worker #1",
          "Agent 'hilos_site_mcp' started on worker #2",
        ],
        s1: ['Daemon started with epoll'],
      },
      'm2',
    ],
    [
      'inspected leader disagrees with stand leader',
      {
        m1: ['Daemon started with epoll'],
        m2: [
          'Daemon started with epoll',
          "Agent 'hilos_site_mcp' started on worker #1",
        ],
        s1: ['Daemon started with epoll'],
      },
      'm1',
    ],
  ])('fails when %s', async (_label, logsByNode, inspectedLeader) => {
    const stand = makeStand(logsByNode)
    mockInspectReplies({
      leaderId: inspectedLeader,
      term: 3,
      placements: [],
    })

    await expect(
      expectClusterLeaderAgents(fastPollExpect(), stand, ['hilos_site_mcp']),
    ).rejects.toThrow()
  })
})

describe('cluster agent log marks and HTTP exchange parsing', () => {
  let root: string

  beforeEach(() => {
    root = mkdtempSync(join(tmpdir(), 'hilos-cluster-agent-log-'))
  })

  afterEach(() => rmSync(root, { recursive: true, force: true }))

  function standWithDirs(
    ...nodes: string[]
  ): Pick<ClusterBrowserStand, 'nodeLogs'> {
    const nodeLogs: Record<string, string> = {}
    for (const node of nodes) {
      const dir = join(root, node)
      mkdirSync(dir, { recursive: true })
      nodeLogs[node] = join(dir, 'daemon.log')
    }
    return { nodeLogs }
  }

  it('tracks creation after mark, reads the full interval, and detects disappearance, replacement, or truncation', () => {
    const stand = standWithDirs('m1', 'm2', 's1')
    const marks = markClusterAgentLogs(stand, 'hilos_site_mcp')
    const leaderMark = marks.find((mark) => mark.node === 'm2')!

    expect(readClusterAgentHttpLogs(marks)).toEqual({
      m1: { exchanges: [], pendingTook: [], unmatchedAnswered: [] },
      m2: { exchanges: [], pendingTook: [], unmatchedAnswered: [] },
      s1: { exchanges: [], pendingTook: [], unmatchedAnswered: [] },
    })

    writeFileSync(
      leaderMark.path,
      '[2026-12-29 20:00:01.000] [INFO] HTTP: took POST /mcp #srv-1\n',
    )
    expect(readClusterAgentHttpLogs(marks).m2).toEqual({
      exchanges: [],
      pendingTook: [{ method: 'POST', path: '/mcp', correlationId: 'srv-1' }],
      unmatchedAnswered: [],
    })

    appendFileSync(
      leaderMark.path,
      '[2026-12-29 20:00:01.010] [INFO] HTTP: answered #srv-1 200\n',
    )
    expect(readClusterAgentHttpLogs(marks).m2).toEqual({
      exchanges: [
        {
          method: 'POST',
          path: '/mcp',
          correlationId: 'srv-1',
          status: 200,
        },
      ],
      pendingTook: [],
      unmatchedAnswered: [],
    })

    appendFileSync(
      leaderMark.path,
      '[2026-12-29 20:00:02.000] [INFO] HTTP: took POST /mcp #srv-2\n' +
        '[2026-12-29 20:00:02.015] [INFO] HTTP: answered #srv-2 200\n',
    )
    expect(readClusterAgentHttpLogs(marks).m2.exchanges).toEqual([
      { method: 'POST', path: '/mcp', correlationId: 'srv-1', status: 200 },
      { method: 'POST', path: '/mcp', correlationId: 'srv-2', status: 200 },
    ])

    // Truncation after appearance fails.
    truncateSync(leaderMark.path, 10)
    expect(() => readClusterAgentLogLines(leaderMark)).toThrow(
      'Agent log truncated on m2',
    )

    // Replacement with another inode fails.
    const replacement = join(root, 'm2', 'replacement.log')
    writeFileSync(
      replacement,
      '[2026-12-29 20:00:01.000] [INFO] HTTP: took POST /mcp #srv-1\n' +
        '[2026-12-29 20:00:01.010] [INFO] HTTP: answered #srv-1 200\n' +
        '[2026-12-29 20:00:02.000] [INFO] HTTP: took POST /mcp #srv-2\n' +
        '[2026-12-29 20:00:02.015] [INFO] HTTP: answered #srv-2 200\n',
    )
    renameSync(replacement, leaderMark.path)
    expect(() => readClusterAgentLogLines(leaderMark)).toThrow(
      'Agent log replaced on m2',
    )

    // Disappearance after appearance fails.
    unlinkSync(leaderMark.path)
    expect(() => readClusterAgentLogLines(leaderMark)).toThrow(
      'Agent log disappeared on m2',
    )
  })

  it('skips lines written before the mark and catches truncation below startSize', () => {
    const stand = standWithDirs('m1')
    const logPath = join(root, 'm1', 'agent-hilos_site_mcp.log')
    writeFileSync(
      logPath,
      '[2026-12-29 19:59:00.000] [INFO] HTTP: took POST /mcp #old-1\n' +
        '[2026-12-29 19:59:00.010] [INFO] HTTP: answered #old-1 200\n',
    )

    const [mark] = markClusterAgentLogs(stand, 'hilos_site_mcp')
    expect(readClusterAgentLogLines(mark)).toEqual([])

    appendFileSync(
      logPath,
      '[2026-12-29 20:00:00.000] [INFO] Agent started\n' +
        '[2026-12-29 20:00:01.000] [INFO] HTTP: took POST /mcp #fresh-1\n' +
        '[2026-12-29 20:00:01.020] [INFO] HTTP: answered #fresh-1 200\n',
    )
    expect(parseClusterAgentHttpLog(readClusterAgentLogLines(mark))).toEqual({
      exchanges: [
        {
          method: 'POST',
          path: '/mcp',
          correlationId: 'fresh-1',
          status: 200,
        },
      ],
      pendingTook: [],
      unmatchedAnswered: [],
    })

    truncateSync(logPath, 5)
    expect(() => readClusterAgentLogLines(mark)).toThrow(
      'Agent log truncated on m1',
    )
  })

  it('refuses an incomplete trailing line, a missing log directory, and sanitizes agent ids', () => {
    const stand = standWithDirs('m1')
    const [mark] = markClusterAgentLogs(stand, 'hilos:user/1')
    expect(mark.path).toBe(join(root, 'm1', 'agent-hilos_user_1.log'))

    writeFileSync(
      mark.path,
      '[2026-12-29 20:00:01.000] [INFO] HTTP: took POST /mcp #cut',
    )
    expect(() => readClusterAgentLogLines(mark)).toThrow(
      'Incomplete agent log record on m1',
    )

    expect(() =>
      markClusterAgentLogs(
        { nodeLogs: { m1: join(root, 'missing-dir', 'daemon.log') } },
        'hilos_site_mcp',
      ),
    ).toThrow('Missing cluster log directory for m1')

    const disappearingStand = standWithDirs('m2')
    const [disappearingMark] = markClusterAgentLogs(
      disappearingStand,
      'hilos_site_mcp',
    )
    rmSync(join(root, 'm2'), { recursive: true, force: true })
    expect(() => readClusterAgentLogLines(disappearingMark)).toThrow(
      'Missing cluster log directory for m2',
    )
  })

  it('reports unmatched answers and refuses duplicate correlation ids or malformed HTTP lines', () => {
    expect(
      parseClusterAgentHttpLog([
        '[2026-12-29 20:00:01.000] [INFO] HTTP: answered #orphan 200',
      ]),
    ).toEqual({
      exchanges: [],
      pendingTook: [],
      unmatchedAnswered: [{ correlationId: 'orphan', status: 200 }],
    })

    expect(() =>
      parseClusterAgentHttpLog([
        '[2026-12-29 20:00:01.000] [INFO] HTTP: took POST /mcp #dup',
        '[2026-12-29 20:00:01.005] [INFO] HTTP: took POST /mcp #dup',
      ]),
    ).toThrow('Duplicate HTTP correlation id in agent log: #dup')

    expect(() =>
      parseClusterAgentHttpLog([
        '[2026-12-29 20:00:01.000] [INFO] HTTP: took POST /mcp',
      ]),
    ).toThrow('Malformed agent HTTP log line')

    expect(() =>
      parseClusterAgentHttpLog([
        '[2026-12-29 20:00:01.000] [INFO] HTTP: answered #id not-a-status',
      ]),
    ).toThrow('Malformed agent HTTP log line')
  })
})
