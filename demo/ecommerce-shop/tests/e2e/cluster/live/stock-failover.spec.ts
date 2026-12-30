import {
  createClusterMcpGate,
  createClusterMcpTransport,
} from '../../../../../../framework/frontend/scripts/clusterMcp.mjs'
import {
  buildShopMcpDirectRequest,
  createShopMcpClient,
} from '../../helpers/shopMcp.js'
import { expect, test as base } from '../../test.js'
import {
  cleanupFixtures,
  clusterCommandChannel,
  expectClusterLeaderAgents,
  gotoPage,
  inspectClusterNode,
  markClusterAgentLogs,
  newClusterMasterPage,
  parseClusterAgentHttpLog,
  readClusterAgentLogLines,
  readClusterBrowserStand,
  readClusterNodeJournal,
  requestClusterNodeStop,
  STAND_MASTER_COOKIE,
  type TestCleanupScope,
} from '../../../../../../framework/frontend/e2e/index.js'
import {
  deferStockFailoverRestore,
  expectWarehouseTotals,
  inspectCatalogLibraryWorkers,
  markCatalogWindow,
  openCatalogAdmin,
  prepareCatalogLibraryWorkers,
  productStockRow,
  stockFailoverFixture,
  watchCatalogPage,
} from '../catalog.js'

// spec-owner: demo — the shop's stock library and seeded warehouse totals.

const test = base.extend<{ cleanup: TestCleanupScope }>({
  cleanup: cleanupFixtures,
})
const stand = readClusterBrowserStand()
const stockPath = '/product/cactus-soil-3-l'
const otherPath = '/product/clay-pot-12-cm'
const availabilityOperation = 'shop_check_availability'
const siteAgentId = 'hilos_site_mcp'
const mcpPath = '/mcp'
const probes = ['A', 'B', 'C', 'D', 'E'] as const
type Probe = (typeof probes)[number]

/** Use both answered and pending requests when checking acceptance before release. */
function acceptedMcpCalls(lines: readonly string[]) {
  const { exchanges, pendingTook } = parseClusterAgentHttpLog(lines)
  return [...exchanges, ...pendingTook]
    .filter(({ method, path }) => method === 'POST' && path === mcpPath)
    .map(({ correlationId }) => correlationId)
}

/** Observe exactly one more HTTP acceptance in the Site worker's stream. */
async function nextMcpCall(
  readSite: () => readonly string[],
  known: readonly string[],
) {
  let calls: string[] = []
  await expect
    .poll(() => {
      calls = acceptedMcpCalls(readSite()).filter((id) => !known.includes(id))
      return calls
    })
    .toEqual([expect.any(String)])
  return calls[0]
}

/** Check the shared request builder with both RPC id types and supplied metadata. */
function expectDirectRequestMetadata() {
  const clientInfo = { name: 'stand-stock-builder', version: '1' }
  const supplied = { 'hilos.test/trace': 'stock', progressToken: 0 }
  const oldRevision = '2025-11-25'
  const revision = '2026-07-28'
  const versionKey = 'io.modelcontextprotocol/protocolVersion'
  for (const id of ['stock-builder', 0]) {
    const { data, headers } = buildShopMcpDirectRequest({
      id,
      method: 'tools/list',
      params: { _meta: { ...supplied, [versionKey]: oldRevision } },
      headers: {
        'mcp-protocol-version': oldRevision,
        Accept: 'application/json',
      },
      clientInfo,
    })
    expect(data.id).toBe(id)
    expect(headers).toEqual({
      'MCP-Protocol-Version': revision,
      'Mcp-Method': 'tools/list',
      Accept: 'application/json',
    })
    expect(data.params._meta).toMatchObject({
      ...supplied,
      'io.modelcontextprotocol/clientInfo': clientInfo,
      [versionKey]: revision,
      'io.modelcontextprotocol/clientCapabilities': {},
    })
  }
}

test('stock library owns a stock edit before its worker is stopped', async ({
  browser,
  cleanup,
}, info) => {
  const {
    agentId,
    productId,
    warehouseId,
    seededUnits,
    unitsBeforeLoss,
    seededTotals,
    totalsBeforeLoss,
  } = stockFailoverFixture

  const leader = await inspectClusterNode(stand, stand.leader)
  const placement =
    await test.step('Products and Stock are owned on separate workers', () =>
      prepareCatalogLibraryWorkers(stand, leader, cleanup, info))
  const { productsNode, stockNode } = placement
  const evidence: Record<string, unknown> = {
    ...placement,
    leader: stand.leader,
    follower: stand.follower,
    term: leader.term,
  }
  cleanup.defer(() =>
    info.attach('stock-mcp.json', {
      body: JSON.stringify(evidence),
      contentType: 'application/json',
    }),
  )

  const admin = await openCatalogAdmin(browser, stand, stand.leader, cleanup)
  const guestPage = await newClusterMasterPage(browser, stand, stand.follower)
  cleanup.defer(() => guestPage.context().close())
  const guest = await watchCatalogPage(
    guestPage,
    stand,
    stand.follower,
    cleanup,
  )
  await gotoPage(expect, guestPage, stockPath)
  const availability = guestPage.getByTestId('shop-product-availability')
  await expect(availability).toHaveText('In stock: 32')
  const guestUnchanged = await markCatalogWindow(guest)

  const siteJournals = markClusterAgentLogs(stand, siteAgentId)
  const leaderJournal = siteJournals.find(({ node }) => node === stand.leader)
  if (!leaderJournal) throw new Error('Missing leader Site journal mark')
  const readSite = () => readClusterAgentLogLines(leaderJournal)
  const command = clusterCommandChannel(stand, productsNode)
  const endRequests = new AbortController()
  const replies: Promise<unknown>[] = []
  const stock = deferStockFailoverRestore(admin, cleanup)
  cleanup.defer(async () => {
    endRequests.abort()
    await Promise.allSettled(replies)
  })

  const mcp = (master: string) =>
    createShopMcpClient(
      expect,
      createClusterMcpTransport(
        { baseURL: stand.baseURL, ignoreHTTPSErrors: true },
        { master, masterCookie: STAND_MASTER_COOKIE },
        (upstream) => {
          expect(upstream, 'nginx routed MCP to the selected master').toBe(
            `${stand.nodeIps[master]}:8090`,
          )
        },
      ),
    )
  const readStock = (
    probe: Probe,
    master: string,
    path: string,
    signal = endRequests.signal,
  ) => {
    // Both JSON-RPC ID types travel independently through the same Site agent.
    const reply = mcp(master).runRead(
      availabilityOperation,
      { url: new URL(path, stand.baseURL).href },
      {
        id: probe === 'C' ? 3 : probe,
        clientInfo: { name: `stand-stock-${probe}`, version: '1' },
        signal,
      },
    )
    replies.push(reply)
    void reply.catch(() => {})
    return reply
  }
  const expectStock = async (
    probe: Probe,
    reply: ReturnType<typeof readStock>,
    units: number,
  ) => {
    expect(await reply, `MCP read ${probe}`).toEqual({
      isError: false,
      structuredContent: { value: { kind: 'stock', units } },
    })
    evidence[probe] = { outcome: 'complete', units }
  }

  const armHold = async () => {
    const gate = createClusterMcpGate(command, availabilityOperation)
    cleanup.defer(async () => {
      // An unsuccessful arm may have left no slot. Only cancel our own token.
      try {
        await gate.cancel()
      } catch (error) {
        if (
          !(error instanceof Error) ||
          !error.message.endsWith('No probe MCP gate slot for this token')
        )
          throw error
      }
    })
    expect(await cleanup.run(gate.arm)).toEqual({
      phase: 'armed',
      token: gate.token,
    })
    return gate
  }
  const waitHeld = async (gate: Awaited<ReturnType<typeof armHold>>) => {
    let callId = ''
    await expect
      .poll(async () => {
        const status = await gate.status()
        if (typeof status.callId === 'string') callId = status.callId
        return status
      })
      .toEqual({
        phase: 'held',
        token: gate.token,
        nodeId: stand.leader,
        callId: expect.stringMatching(/^\S+$/),
      })
    return callId
  }
  const release = async (
    gate: Awaited<ReturnType<typeof armHold>>,
    callId: string,
  ) => {
    expect(await cleanup.run(gate.release)).toEqual({
      phase: 'released',
      token: gate.token,
      nodeId: stand.leader,
      callId,
    })
  }

  const expectPlacement = async () => {
    await expectClusterLeaderAgents(expect, stand, [siteAgentId])
    expect(await inspectCatalogLibraryWorkers(stand, leader)).toEqual(placement)
  }

  await test.step('read the seeded stock and warehouse total', async () => {
    expectDirectRequestMetadata()
    await gotoPage(expect, admin.page, '/hilos/warehouses')
    await expectWarehouseTotals(admin.page, warehouseId, seededTotals)
    await gotoPage(expect, admin.page, `/hilos/product/${productId}/stock`)
    const row = productStockRow(admin.page, warehouseId)
    await expect(
      row.getByRole('cell', { name: String(seededUnits), exact: true }),
    ).toBeVisible()
    await expectStock('A', readStock('A', stand.follower, stockPath), 32)
    await expectPlacement()
  })
  await test.step('confirm the stock edit and changed warehouse total', async () => {
    await stock.setUnits(unitsBeforeLoss)
    await gotoPage(expect, admin.page, '/hilos/warehouses')
    await expectWarehouseTotals(admin.page, warehouseId, totalsBeforeLoss)
    await expect(availability).toHaveText('In stock: 33')
    await guestUnchanged()
  })

  await test.step('the leader takes another read while the fresh stock reply is held', async () => {
    const gate = await armHold()
    const b = readStock('B', stand.follower, stockPath)
    const bCall = await waitHeld(gate)
    const beforeC = acceptedMcpCalls(readSite())
    expect(beforeC).toHaveLength(2)
    expect(beforeC).toContain(bCall)
    evidence.parallel = { heldCall: bCall }

    const c = readStock('C', stand.leader, otherPath)
    const cCall = await nextMcpCall(readSite, beforeC)
    evidence.parallel = { heldCall: bCall, concurrentCall: cCall }
    await release(gate, bCall)
    await Promise.all([expectStock('B', b, 33), expectStock('C', c, 3)])
  })

  await test.step('a parked guest leaves before its held reply goes back to the follower', async () => {
    const followerLog = stand.nodeLogs[stand.follower]
    const earlier = readClusterNodeJournal(followerLog)
    const gate = await armHold()
    const disconnect = new AbortController()
    const d = readStock(
      'D',
      stand.follower,
      stockPath,
      AbortSignal.any([endRequests.signal, disconnect.signal]),
    )
    const callId = await waitHeld(gate)
    expect(acceptedMcpCalls(readSite())).toContain(callId)
    evidence.D = { callId, outcome: 'held' }
    disconnect.abort()
    await expect(d).rejects.toMatchObject({
      name: 'AbortError',
      code: 'ABORT_ERR',
    })
    const left = `HTTP: the browser left while POST ${mcpPath} #${callId} was parked`
    const late = `HTTP: reply to #${callId} arrived with nobody holding it`
    const events = () => {
      const journal = readClusterNodeJournal(followerLog)
      expect(journal.subarray(0, earlier.length).equals(earlier)).toBe(true)
      return journal
        .subarray(earlier.length)
        .toString('utf8')
        .split('\n')
        .flatMap((line) => [left, late].filter((event) => line.endsWith(event)))
    }
    await expect.poll(events).toEqual([left])
    evidence.D = { callId, outcomes: ['parked client left'] }

    await release(gate, callId)
    await expect.poll(events).toEqual([left, late])
    evidence.D = {
      callId,
      outcomes: ['parked client left', 'late reply reached the follower'],
    }
  })

  await test.step('save the seeded stock again before requesting worker loss', async () => {
    await gotoPage(expect, admin.page, `/hilos/product/${productId}/stock`)
    await stock.restore()
    await gotoPage(expect, admin.page, '/hilos/warehouses')
    await expectWarehouseTotals(admin.page, warehouseId, seededTotals)
    await expect(availability).toHaveText('In stock: 32')
    await guestUnchanged()
    await expectStock('E', readStock('E', stand.follower, stockPath), 32)
  })

  await test.step('the Site agent records one guest outcome for each stock read', async () => {
    const beforeList = acceptedMcpCalls(readSite())
    expect(beforeList).toHaveLength(probes.length)
    const list = mcp(stand.leader).listTools({
      id: 'stock-tools-list',
      signal: endRequests.signal,
    })
    replies.push(list)
    expect(await list).toMatchObject({
      resultType: 'complete',
      tools: expect.arrayContaining([
        expect.objectContaining({ name: 'run_read' }),
      ]),
    })
    const listCall = await nextMcpCall(readSite, beforeList)
    const outcomes = siteJournals.map((mark) => {
      const lines = readClusterAgentLogLines(mark)
      const { exchanges, pendingTook, unmatchedAnswered } =
        parseClusterAgentHttpLog(lines)
      const markers = lines.flatMap((line) => {
        const match = line.match(
          /\] (?:\[INFO\] )?MCP probe ([A-E] (?:ok|mismatch))$/,
        )
        return match ? [match[1]] : []
      })
      return {
        node: mark.node,
        markers,
        exchanges,
        pendingTook,
        unmatchedAnswered,
      }
    })
    evidence.site = { listCall, outcomes }
    for (const {
      node,
      markers,
      exchanges,
      pendingTook,
      unmatchedAnswered,
    } of outcomes) {
      expect([...markers].sort(), `Probe markers on ${node}`).toEqual(
        node === stand.leader ? probes.map((probe) => `${probe} ok`) : [],
      )
      expect(pendingTook, `Pending Site requests on ${node}`).toEqual([])
      expect(unmatchedAnswered, `Unmatched Site replies on ${node}`).toEqual([])
      if (node === stand.leader) {
        expect(exchanges).toHaveLength(probes.length + 1)
        expect(
          exchanges.map(({ correlationId }) => correlationId).sort(),
        ).toEqual([...beforeList, listCall].sort())
        for (const exchange of exchanges) {
          expect(exchange).toMatchObject({
            method: 'POST',
            path: mcpPath,
            status: 200,
          })
        }
      } else {
        expect(exchanges).toEqual([])
      }
    }
    const site = readSite()
    const end = site.findIndex((line) =>
      line.endsWith(`HTTP: took POST ${mcpPath} #${listCall}`),
    )
    const e = site.findIndex((line) => line.endsWith('MCP probe E ok'))
    expect(e).toBeGreaterThanOrEqual(0)
    expect(end, 'Site took tools/list after recording E').toBeGreaterThan(e)
  })

  await expectPlacement()
  requestClusterNodeStop(
    stand,
    stockNode,
    'Move the active stock library to the remaining worker',
    { previousStockHost: stockNode },
    agentId,
  )
})
