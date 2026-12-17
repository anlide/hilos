import { writeFileSync } from 'node:fs'

import { expect, test as base } from '../../test.js'
import { PAGE_ADMIN_WAREHOUSES } from '../../../../frontend/src/pages/keys.js'
import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_SUBSCRIBE,
  SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
} from '../../../../../../framework/frontend/core/src/base/index.js'
import {
  cleanupFixtures,
  clusterPlacementNode,
  deliveryObject,
  expectClusterLeaderUnchanged,
  expectClusterSingleAgents,
  gotoPage,
  inspectClusterNode,
  readClusterBrowserStand,
  readClusterCarry,
  readClusterNodeJournal,
  type TestCleanup,
} from '../../../../../../framework/frontend/e2e/index.js'
import {
  deferStockFailoverRestore,
  expectWarehouseTotals,
  markCatalogWindow,
  openCatalogAdmin,
  productStockRow,
  stockFailoverFixture,
} from '../catalog.js'

// spec-owner: demo — the shop's stock library and seeded warehouse totals.

const test = base.extend<{ cleanup: TestCleanup }>({ cleanup: cleanupFixtures })
const stand = readClusterBrowserStand()

function warehouseOpening(
  observer: Awaited<ReturnType<typeof openCatalogAdmin>>,
  startedAt: number,
) {
  const { delivery, userId } = observer
  // Keep frame metadata and compare the reported identity to the grant.
  const sent = delivery.sent.map(({ socket, at, wire }) => {
    const { type, page } = deliveryObject(wire)
    return {
      socket,
      at,
      type: typeof type === 'string' ? type : undefined,
      warehouses: page === PAGE_ADMIN_WAREHOUSES,
    }
  })
  const received = delivery.packets.flatMap(({ at, frames }) =>
    frames.map(({ socket, message, wire, failure }) => {
      const { type, data } = deliveryObject(wire)
      const payload = deliveryObject(data)
      const user = deliveryObject(payload.entities).currentUser
      return {
        socket,
        message,
        at,
        type: typeof type === 'string' ? type : undefined,
        failure: failure?.kind,
        warehouses: payload.page === PAGE_ADMIN_WAREHOUSES,
        httpCode:
          type === SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR &&
          typeof payload.httpCode === 'number'
            ? payload.httpCode
            : undefined,
        grantedIdentity:
          type === SIGNAL_HANDSHAKE_RESPONSE
            ? deliveryObject(user).id === userId
            : undefined,
      }
    }),
  )
  const firstSubscribe = sent.find(
    ({ at, type, warehouses }) =>
      at >= startedAt && type === SIGNAL_TYPE_PAGE_SUBSCRIBE && warehouses,
  )
  // A later subscribe on the same socket starts a different opening.
  const nextSubscribe = sent.find(
    ({ socket, at, type }) =>
      socket === firstSubscribe?.socket &&
      at > firstSubscribe.at &&
      type === SIGNAL_TYPE_PAGE_SUBSCRIBE,
  )
  const firstAnswer = received.find(
    ({ socket, at, type, warehouses }) =>
      socket === firstSubscribe?.socket &&
      at >= firstSubscribe.at &&
      (nextSubscribe === undefined || at < nextSubscribe.at) &&
      warehouses &&
      (type === SIGNAL_TYPE_PAGE_RESPONSE ||
        type === SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR),
  )
  return {
    timeOrigin: performance.timeOrigin,
    startedAt,
    finishedAt: performance.now(),
    connections: delivery.connections,
    firstSubscribe: firstSubscribe ?? null,
    firstAnswer: firstAnswer ?? null,
    sent,
    received,
  }
}

test('stock survives the worker loss and a second edit reaches the other master', async ({
  browser,
  cleanup,
}, info) => {
  for (const [node, path] of Object.entries(stand.nodeLogs)) {
    cleanup.defer(async () => {
      // Hold the bytes before attachment. The carrier can rename the file at any time.
      let body: Buffer | undefined
      await expect(() => {
        body = readClusterNodeJournal(path)
      }).toPass({ timeout: Number(process.env.CLUSTER_FAILOVER_TIMEOUT_MS) })
      await info.attach(`${node}-daemon.log`, {
        body,
        contentType: 'text/plain',
      })
    })
  }
  const {
    agentId,
    productId,
    warehouseId,
    seededUnits,
    unitsAfterLoss,
    seededTotals,
    totalsAfterLoss,
    unchangedWarehouses,
  } = stockFailoverFixture
  const { previousStockHost } = readClusterCarry()
  expect(previousStockHost).toBe(process.env.CLUSTER_STOPPED)
  expect(['s1', 's2']).toContain(previousStockHost)
  const survivor = previousStockHost === 's1' ? 's2' : 's1'
  const timeout = Number(process.env.CLUSTER_FAILOVER_TIMEOUT_MS)
  expect(timeout).toBeGreaterThan(0)
  test.setTimeout(info.timeout + timeout)

  const leader = await inspectClusterNode(stand, stand.leader)
  const follower = await inspectClusterNode(stand, stand.follower)
  await info.attach('master-inspect.json', {
    body: JSON.stringify({
      [stand.leader]: leader,
      [stand.follower]: follower,
    }),
    contentType: 'application/json',
  })
  await test.step('both masters have quorum and the surviving worker hosts stock', async () => {
    expect([...stand.masters].sort()).toEqual(['m1', 'm2'])
    expect(leader).toMatchObject({
      localNodeId: stand.leader,
      consensusRole: 'leader',
      hasQuorum: true,
    })
    expect(follower).toMatchObject({
      localNodeId: stand.follower,
      consensusRole: 'follower',
      hasQuorum: true,
      term: leader.term,
      leaderId: stand.leader,
    })
    // A killed worker can leave a start without a matching stop in its journal.
    const nodeLogs = Object.fromEntries(
      Object.entries(stand.nodeLogs).filter(
        ([node]) => node !== previousStockHost,
      ),
    )
    await expectClusterSingleAgents(
      expect.configure({ timeout }),
      { ...stand, nodeLogs },
      [agentId],
    )
    expect(await clusterPlacementNode(expect, stand, agentId)).toBe(survivor)
  })

  const observer = await openCatalogAdmin(
    browser,
    stand,
    stand.follower,
    cleanup,
    {
      info,
      name: 'warehouses.png',
    },
  )
  const path = '/hilos/warehouses'
  const startedAt = performance.now()
  try {
    await gotoPage(expect, observer.page, path)
  } finally {
    await info.attach('warehouses-opening.json', {
      body: JSON.stringify({
        master: stand.follower,
        path,
        ...warehouseOpening(observer, startedAt),
      }),
      contentType: 'application/json',
    })
  }
  await expectWarehouseTotals(observer.page, warehouseId, seededTotals)
  for (const { id, totals } of unchangedWarehouses) {
    await expectWarehouseTotals(observer.page, id, totals)
  }
  const author = await openCatalogAdmin(browser, stand, stand.leader, cleanup, {
    info,
    name: 'stock.png',
  })
  expect(author.userId).not.toBe(observer.userId)
  await gotoPage(expect, author.page, `/hilos/product/${productId}/stock`)
  const row = productStockRow(author.page, warehouseId)
  await expect(
    row.getByRole('cell', { name: String(seededUnits), exact: true }),
  ).toBeVisible()
  const stock = deferStockFailoverRestore(author, cleanup)

  await test.step('Set stock updates the original warehouse window on the follower', async () => {
    const unchanged = await markCatalogWindow(observer)
    await stock.setUnits(unitsAfterLoss)
    await expectWarehouseTotals(observer.page, warehouseId, totalsAfterLoss)
    for (const { id, totals } of unchangedWarehouses) {
      await expectWarehouseTotals(observer.page, id, totals)
    }
    await unchanged()
    await expectClusterLeaderUnchanged(expect, stand, leader)
  })
  await test.step('restore the seeded stock and check the warehouse total', async () => {
    await stock.restore()
    await expectWarehouseTotals(observer.page, warehouseId, seededTotals)
  })
  const proof = process.env.CLUSTER_AFTER_LOSS_PROOF_FILE
  if (proof) writeFileSync(proof, JSON.stringify({ verified: true }), 'utf8')
})
