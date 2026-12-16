import { expect, test as base } from '../../test.js'
import {
  cleanupFixtures,
  clusterPlacementNode,
  expectClusterLeaderUnchanged,
  expectClusterSingleAgents,
  gotoPage,
  inspectClusterNode,
  readClusterBrowserStand,
  requestClusterNodeStop,
  type TestCleanup,
} from '../../../../../../framework/frontend/e2e/index.js'
import {
  deferStockFailoverRestore,
  expectWarehouseTotals,
  openCatalogAdmin,
  productStockRow,
  stockFailoverFixture,
} from '../catalog.js'

// spec-owner: demo — the shop's stock library and seeded warehouse totals.

const test = base.extend<{ cleanup: TestCleanup }>({ cleanup: cleanupFixtures })
const stand = readClusterBrowserStand()

test('stock library owns a stock edit before its worker is stopped', async ({
  browser,
  cleanup,
}) => {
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
  const stockNode =
    await test.step('one worker hosts the stock library', async () => {
      await expectClusterSingleAgents(expect, stand, [agentId])
      const node = await clusterPlacementNode(expect, stand, agentId)
      expect(stand.slaves).toContain(node)
      return node
    })

  const admin = await openCatalogAdmin(browser, stand, stand.leader, cleanup)
  await test.step('read the seeded stock and warehouse total', async () => {
    await gotoPage(expect, admin.page, '/hilos/warehouses')
    await expectWarehouseTotals(admin.page, warehouseId, seededTotals)
    await gotoPage(expect, admin.page, `/hilos/product/${productId}/stock`)
    const row = productStockRow(admin.page, warehouseId)
    await expect(
      row.getByRole('cell', { name: String(seededUnits), exact: true }),
    ).toBeVisible()
  })
  const stock = deferStockFailoverRestore(admin, cleanup)
  await test.step('confirm the stock edit and changed warehouse total', async () => {
    await stock.setUnits(unitsBeforeLoss)
    await gotoPage(expect, admin.page, '/hilos/warehouses')
    await expectWarehouseTotals(admin.page, warehouseId, totalsBeforeLoss)
  })
  await test.step('save the seeded stock again before requesting worker loss', async () => {
    await gotoPage(expect, admin.page, `/hilos/product/${productId}/stock`)
    await stock.restore()
    await gotoPage(expect, admin.page, '/hilos/warehouses')
    await expectWarehouseTotals(admin.page, warehouseId, seededTotals)
  })

  expect(await clusterPlacementNode(expect, stand, agentId)).toBe(stockNode)
  await expectClusterLeaderUnchanged(expect, stand, leader)
  requestClusterNodeStop(
    stand,
    stockNode,
    'Move the active stock library to the remaining worker',
    { previousStockHost: stockNode },
    agentId,
  )
})
