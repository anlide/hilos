import { registerDaemonWorkerBusyCase } from '../../test-support/daemonWorkerBusyCase.js'
import { openNodePage } from './helpers/hilosDaemonNode.js'
import {
  DAEMON_NODE_DATA,
  DAEMON_PROCESSES_REPORTED_DATA,
} from '@hilos/core/admin/daemon'
import { HilosPages, ScopeManager } from '@hilos/core/base'
import { describe, expect, it, vi } from 'vitest'

import { HilosDaemonWorkersPage } from '../src/admin/daemon/HilosDaemonWorkersPage.js'
import { daemonHarness } from './helpers/hilosDaemon.js'
import { bindTestTimeZone } from './timeZoneTestHarness.js'

function harness() {
  return daemonHarness(HilosDaemonWorkersPage, HilosPages.DAEMON_WORKERS)
}
const worker = {
  rowKey: 'regular:1',
  slots: {
    worker: {
      index: 1,
      kind: 'regular',
      pid: 1234,
      memoryBytes: 2048,
      busyUntilMs: null,
      busyAgentId: null,
      busyWhat: null,
      agentCount: 2,
      agentIds: ['room:12', 'user:7'],
      logStream: 'worker-regular-1.log',
    },
  },
}

describe('HilosDaemonWorkersPage', () => {
  it('distinguishes waiting, silent without a roster, and an explicitly empty roster', () => {
    const h = harness()
    h.window('hilosDaemonWorkers', [])
    expect(h.el('hilos-daemon-workers-empty-waiting')?.textContent).toContain(
      'not zero workers',
    )
    h.scope.data.set(DAEMON_NODE_DATA, {
      clustered: true,
      name: null,
      role: null,
      state: 'silent',
      silentSince: 1700000000000,
      clock: null,
    })
    h.detect()
    expect(h.el('hilos-daemon-node-state')?.textContent).toContain('Silent')
    expect(h.el('hilos-page-head-action')?.getAttribute('href')).toBe(
      '/hilos/daemon',
    )
    expect(h.el('hilos-daemon-workers-empty-silent')).not.toBeNull()
    h.scope.data.set(DAEMON_PROCESSES_REPORTED_DATA, true)
    h.detect()
    expect(h.el('hilos-daemon-workers-empty-none')).not.toBeNull()
    h.fixture.destroy()
    expect(h.listeners()).toBe(0)
  })

  it('draws the worker log, detail ids and a last-report notice on a silent node', () => {
    const h = harness()
    h.window('hilosDaemonWorkers', [worker])
    h.scope.data.set(DAEMON_NODE_DATA, {
      clustered: true,
      name: null,
      role: null,
      state: 'silent',
      silentSince: 1700000000000,
      clock: null,
    })
    h.detect()
    expect(h.el('hilos-daemon-workers-silent')?.textContent).toContain(
      'last report',
    )
    expect(
      h.el('hilos-daemon-worker-log-regular:1')?.getAttribute('href'),
    ).toContain('worker-regular-1.log')
    h.el('hilos-table-expand-regular:1')!.click()
    h.detect()
    expect(h.el('hilos-daemon-worker-agents-regular:1')?.textContent).toContain(
      'room:12',
    )
    expect(h.el('hilos-daemon-worker-agents-regular:1')?.textContent).toContain(
      'user:7',
    )
    h.fixture.destroy()
    expect(h.listeners()).toBe(0)
    expect(h.unregister).toHaveBeenCalledTimes(1)
  })

  registerDaemonWorkerBusyCase({ it, expect, vi }, (deadline) => {
    const h = harness()
    h.window('hilosDaemonWorkers', [
      {
        ...worker,
        slots: {
          worker: {
            ...worker.slots.worker,
            busyUntilMs: deadline,
            busyAgentId: 'room:12',
            busyWhat: 'Saving history',
          },
        },
      },
      {
        rowKey: 'regular:2',
        slots: { worker: { ...worker.slots.worker, index: 2 } },
      },
    ])
    return {
      root: h.root,
      projectSignal: (signal) => h.emit('projectSignal', signal),
      update(change) {
        change()
        h.detect()
      },
      unmount: () => h.fixture.destroy(),
    }
  })

  it('reformats the silent notice after a reader-zone change', () => {
    const timeZone = bindTestTimeZone('UTC')
    const h = harness()
    try {
      timeZone.receive('UTC')
      h.window('hilosDaemonWorkers', [worker])
      h.scope.data.set(DAEMON_NODE_DATA, {
        clustered: true,
        name: null,
        role: null,
        state: 'silent',
        silentSince: 1_700_000_000_000,
        clock: null,
      })
      h.detect()
      const line = h.el('hilos-daemon-workers-silent')!
      const initialLabel = line.textContent

      timeZone.receive('Pacific/Honolulu')
      h.detect()

      expect(line.textContent).not.toBe(initialLabel)
      expect(h.el('hilos-daemon-workers-silent')).toBe(line)
      expect(h.register).toHaveBeenCalledTimes(1)
      expect(h.unregister).not.toHaveBeenCalled()
    } finally {
      h.fixture.destroy()
      vi.restoreAllMocks()
      timeZone.receive(null)
      timeZone.release()
      expect(timeZone.listenerCount()).toBe(0)
    }
  })

  it('rebinds the table to a changed node address and tears it down on context swap', () => {
    const h = harness()
    h.window('hilosDaemonWorkers', [worker])
    h.route.set({
      page: HilosPages.DAEMON_WORKERS,
      params: { nodeId: 'n2' },
      admin: true,
    })
    h.detect()
    expect(h.unregister).toHaveBeenCalledTimes(1)
    expect(h.el('hilos-page-head-title')?.textContent).toContain('n2')
    h.window('hilosDaemonWorkers', [worker])
    expect(h.register.mock.calls.at(-1)?.[1].descriptor().filter).toEqual({
      node: 'n2',
    })
    const scopes = new ScopeManager()
    openNodePage(scopes, HilosPages.DAEMON_WORKERS)
    h.fixture.componentRef.setInput('context', { ...h.context, scopes })
    h.detect()
    expect(h.unregister).toHaveBeenCalledTimes(2)
    h.fixture.destroy()
    expect(h.unregister).toHaveBeenCalledTimes(3)
    expect(h.listeners()).toBe(0)
  })
})
