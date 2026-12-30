import https from 'node:https'
import { afterEach, describe, expect, it, vi } from 'vitest'

const { waitUntilReady, probeStatic, probeWebSocketUpgrade } = vi.hoisted(
  () => ({
    waitUntilReady:
      vi.fn<
        (
          what: string,
          deadline: number,
          probe: () => Promise<boolean>,
        ) => Promise<void>
      >(),
    probeStatic:
      vi.fn<(baseURL: string, agent: https.Agent) => Promise<boolean>>(),
    probeWebSocketUpgrade:
      vi.fn<(baseURL: string, agent: https.Agent) => Promise<boolean>>(),
  }),
)

vi.mock('./standReady.mjs', async (original) => ({
  ...(await original<typeof import('./standReady.mjs')>()),
  waitUntilReady,
  probeStatic,
  probeWebSocketUpgrade,
}))

import { waitForStandAddresses } from './standAddressReadiness.mjs'
import { READY_TIMEOUT_MS } from './standReady.mjs'

function declareStand(primary: string, additional?: string): void {
  vi.stubEnv('BASE_URL', primary)
  vi.stubEnv('STAND_ADDITIONAL_ORIGINS', additional)
}

afterEach(() => {
  vi.unstubAllEnvs()
  vi.restoreAllMocks()
  vi.clearAllMocks()
})

describe('waitForStandAddresses', () => {
  it('waits for static and WebSocket readiness across primary and additional addresses with one agent and shared deadline', async () => {
    declareStand(
      'https://primary.example.test',
      'https://first.example.test,https://second.example.test:8443',
    )

    const initialNow = 1_700_000_000_000
    let now = initialNow
    vi.spyOn(Date, 'now').mockImplementation(() => now)

    const order: string[] = []
    const agents: https.Agent[] = []
    probeStatic.mockImplementation(async (address, agent) => {
      order.push(`static:${address}`)
      agents.push(agent)
      return true
    })
    probeWebSocketUpgrade.mockImplementation(async (address, agent) => {
      order.push(`ws:${address}`)
      agents.push(agent)
      return true
    })
    waitUntilReady.mockImplementation(async (what, _deadline, probe) => {
      order.push(`wait:${what}`)
      now += 5_000
      await probe()
    })

    await waitForStandAddresses()

    const expectedDeadline = initialNow + READY_TIMEOUT_MS
    expect(
      waitUntilReady.mock.calls.map(([what, deadline]) => [what, deadline]),
    ).toEqual([
      ['App at https://primary.example.test', expectedDeadline],
      ['WebSocket at https://primary.example.test/ws', expectedDeadline],
      ['App at https://first.example.test', expectedDeadline],
      ['WebSocket at https://first.example.test/ws', expectedDeadline],
      ['App at https://second.example.test:8443', expectedDeadline],
      ['WebSocket at https://second.example.test:8443/ws', expectedDeadline],
    ])
    expect(order).toEqual([
      'wait:App at https://primary.example.test',
      'static:https://primary.example.test',
      'wait:WebSocket at https://primary.example.test/ws',
      'ws:https://primary.example.test',
      'wait:App at https://first.example.test',
      'static:https://first.example.test',
      'wait:WebSocket at https://first.example.test/ws',
      'ws:https://first.example.test',
      'wait:App at https://second.example.test:8443',
      'static:https://second.example.test:8443',
      'wait:WebSocket at https://second.example.test:8443/ws',
      'ws:https://second.example.test:8443',
    ])

    expect(agents).toHaveLength(6)
    const [sharedAgent] = agents
    expect(sharedAgent).toBeInstanceOf(https.Agent)
    expect(sharedAgent.options.rejectUnauthorized).toBe(false)
    for (const agent of agents) {
      expect(agent).toBe(sharedAgent)
    }
  })

  it('propagates a readiness failure on an additional address without probing remaining surfaces or addresses', async () => {
    declareStand(
      'https://primary.example.test',
      'https://first.example.test,https://second.example.test',
    )

    const failure = new Error(
      `App at https://first.example.test did not become ready within ${READY_TIMEOUT_MS}ms`,
    )
    probeStatic.mockResolvedValue(true)
    probeWebSocketUpgrade.mockResolvedValue(true)
    waitUntilReady.mockImplementation(async (what, _deadline, probe) => {
      if (what === 'App at https://first.example.test') {
        throw failure
      }
      await probe()
    })

    await expect(waitForStandAddresses()).rejects.toBe(failure)

    expect(waitUntilReady.mock.calls.map(([what]) => what)).toEqual([
      'App at https://primary.example.test',
      'WebSocket at https://primary.example.test/ws',
      'App at https://first.example.test',
    ])
    expect(probeStatic.mock.calls.map(([address]) => address)).toEqual([
      'https://primary.example.test',
    ])
    expect(
      probeWebSocketUpgrade.mock.calls.map(([address]) => address),
    ).toEqual(['https://primary.example.test'])
  })
})
