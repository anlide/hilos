import { writeFileSync } from 'node:fs'

import { expect, test as base } from '../../test.js'
import {
  cleanupFixtures,
  clusterPlacementNode,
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
  await gotoPage(expect, observer.page, '/hilos/warehouses')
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
