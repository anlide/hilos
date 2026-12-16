import { resolveHilosPath } from '../../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../../framework/frontend/core/src/routing/hilosPages.js'
import { expect, test as base } from '../../test.js'
import {
  cleanupFixtures,
  clusterCommandChannel,
  clusterPlacementNode,
  expectClusterLeaderUnchanged,
  expectClusterSingleAgents,
  gotoPage,
  inspectClusterNode,
  readClusterBrowserStand,
  typeInto,
  type TestCleanup,
} from '../../../../../../framework/frontend/e2e/index.js'
import {
  expectWarehouseTotals,
  markCatalogWindow,
  openCatalogAdmin,
  productStockRow,
  saveCatalogEdit,
  setStockUnits,
  warehouseRow,
  watchCatalogPage,
} from '../catalog.js'

// spec-owner: demo — the shop's catalog libraries, edit forms and warehouse totals.

const test = base.extend<{ cleanup: TestCleanup }>({ cleanup: cleanupFixtures })
const stand = readClusterBrowserStand()
const productsAgent = 'products_library'
const stockAgent = 'stock_library'
const libraries = [
  'warehouses_library',
  'categories_library',
  productsAgent,
  stockAgent,
]
const productId = 17
const warehouseId = 3
const stockPath = `/hilos/product/${productId}/stock`

// The first positive stock for product 17 at warehouse 3 adds one product and seven units.
const expectedWarehouseTotals = { productCount: 12, unitCount: 181 }

// FIXME(F-164, 2026-12-15): Products can stay loading after opening the catalog on both masters · foreign · attempt 1 · HIL-2508
test(
  'catalog edits reach an administrator on the other master',
  { tag: '@quarantine:F-164' },
  async ({ browser, cleanup }, info) => {
    await test.step('each catalog library runs once on a worker', async () => {
      await expectClusterSingleAgents(expect, stand, libraries)
      for (const id of libraries) {
        expect(['s1', 's2'], id).toContain(
          await clusterPlacementNode(expect, stand, id),
        )
      }
    })

    const leader = await inspectClusterNode(stand, stand.leader)
    const { productsNode, stockNode } =
      await test.step('Products and Stock are owned on separate workers', async () => {
        const initialProductsNode = await clusterPlacementNode(
          expect,
          stand,
          productsAgent,
        )
        const stockNode = await clusterPlacementNode(expect, stand, stockAgent)
        if (initialProductsNode === stockNode) {
          const command = clusterCommandChannel(stand, stand.leader)
          const slotLead = async () => {
            const view = await inspectClusterNode(stand, stand.leader)
            await expectClusterLeaderUnchanged(expect, stand, leader)
            return view.placements
              .filter(({ state }) => state === 'started' || state === 'placing')
              .reduce(
                (lead, { nodeId }) => lead + (nodeId === stockNode ? 1 : -1),
                0,
              )
          }
          const placeProbe = async (agentType: string, index: number) => {
            const agentIndex = `catalog-admin-${index}`
            await command('test:cluster:agent:place', { agentType, agentIndex })
            await expect
              .poll(async () => {
                const view = await inspectClusterNode(stand, stand.leader)
                return view.placements.filter(
                  ({ agentId }) => agentId === `${agentType}:${agentIndex}`,
                )
              })
              .toMatchObject([{ state: 'started' }])
          }

          // Restart ranks the slaves with the Products slot removed. A tie favors s1.
          // Ballast uses RAM to break the slot balance. Slot-only probes catch up the
          // stock host when a ballast lands on the other slave.
          const requiredLead = stockNode === 's1' ? 2 : 1
          let fleetIndex = 0
          let lead = await slotLead()
          for (
            let ballastIndex = 0;
            lead < requiredLead && ballastIndex < 3;
            ballastIndex++
          ) {
            for (let missingSlots = -lead; missingSlots > 0; missingSlots--) {
              await placeProbe('hilos_probe_fleet', fleetIndex++)
            }
            await placeProbe('hilos_probe_ballast', ballastIndex)
            lead = await slotLead()
          }
          expect(
            lead,
            'The stock host has enough load to move Products',
          ).toBeGreaterThanOrEqual(requiredLead)

          const restart = await command('agent:restart', {
            agentType: productsAgent,
            agentIndex: null,
            nodeId: initialProductsNode,
          })
          await info.attach('products-library-restart.json', {
            body: JSON.stringify({
              productsNode: initialProductsNode,
              stockNode,
              restart,
            }),
            contentType: 'application/json',
          })
          await expectClusterSingleAgents(expect, stand, [
            productsAgent,
            stockAgent,
          ])
        }
        const productsNode = await clusterPlacementNode(
          expect,
          stand,
          productsAgent,
        )
        expect(await clusterPlacementNode(expect, stand, stockAgent)).toBe(
          stockNode,
        )
        expect(stand.slaves).toContain(productsNode)
        expect(stand.slaves).toContain(stockNode)
        expect(
          productsNode,
          `${productsAgent} on ${productsNode}, ${stockAgent} on ${stockNode}`,
        ).not.toBe(stockNode)
        await expectClusterLeaderUnchanged(expect, stand, leader)
        return { productsNode, stockNode }
      })

    const author = await openCatalogAdmin(browser, stand, stand.leader, cleanup)
    const observer = await openCatalogAdmin(
      browser,
      stand,
      stand.follower,
      cleanup,
    )
    expect(author.userId).not.toBe(observer.userId)

    await test.step('warehouse 3 receives its new address on both masters', async () => {
      const address = 'Odesa, 7 Chornomorska Dorohy St'
      await gotoPage(expect, observer.page, '/hilos/warehouses')
      const observedRow = warehouseRow(observer.page, warehouseId)
      await expect(
        observedRow.getByText('Odesa, 4 Chornomorska Dorohy St', {
          exact: true,
        }),
      ).toBeVisible()
      await gotoPage(expect, author.page, '/hilos/warehouses')
      const row = warehouseRow(author.page, warehouseId)
      await row.getByTestId('admin-warehouses-edit-open').click()
      const edit = author.page.getByTestId('admin-warehouses-edit')
      await typeInto(edit.getByTestId('admin-warehouses-edit-address'), address)
      const unchanged = await markCatalogWindow(observer)
      await saveCatalogEdit(
        author,
        author.page.getByTestId('admin-warehouses-edit-submit'),
        'warehouse_update',
      )
      await expect(edit).toBeHidden()
      await expect(row.getByText(address, { exact: true })).toBeVisible()
      await expect(
        observedRow.getByText(address, { exact: true }),
      ).toBeVisible()
      await unchanged()
    })

    // Leave Warehouses subscribed while the other tab follows the category and stock rows.
    const tab = await observer.page.context().newPage()
    const detail = await watchCatalogPage(tab, stand, stand.follower, cleanup)

    await test.step('category 1 changes name in the open catalog window', async () => {
      const name = 'Seasonal bouquets'
      await gotoPage(expect, tab, '/hilos/categories')
      const observedRow = tab
        .getByTestId('admin-categories-table')
        .getByTestId('hilos-table-row-1')
      await expect(
        observedRow.getByText('Bouquets', { exact: true }),
      ).toBeVisible()
      await gotoPage(expect, author.page, '/hilos/categories')
      const row = author.page
        .getByTestId('admin-categories-table')
        .getByTestId('hilos-table-row-1')
      await row.getByTestId('admin-categories-edit-open').click()
      const edit = author.page.getByTestId('admin-categories-edit')
      await typeInto(edit.getByTestId('admin-categories-edit-name'), name)
      const unchanged = await markCatalogWindow(detail)
      await saveCatalogEdit(
        author,
        author.page.getByTestId('admin-categories-edit-submit'),
        'category_update',
      )
      await expect(edit).toBeHidden()
      await expect(row.getByText(name, { exact: true })).toBeVisible()
      await expect(observedRow.getByText(name, { exact: true })).toBeVisible()
      await unchanged()
    })

    await test.step('setting seven units updates the open Products, Stock and Warehouses windows', async () => {
      const productsWindows = await Promise.all(
        [
          { admin: author, master: stand.leader },
          { admin: observer, master: stand.follower },
        ].map(async ({ admin, master }) => {
          const page = await admin.page.context().newPage()
          const window = await watchCatalogPage(page, stand, master, cleanup)
          await gotoPage(expect, page, '/hilos/products')
          const table = page.getByTestId('admin-products-table')
          await typeInto(
            table.getByTestId('hilos-table-search'),
            'Universal soil mix 10 L',
          )
          await expect(table.getByTestId('hilos-table-count')).toHaveText(
            '1 – 1 of 1',
          )
          const row = table.getByTestId(`hilos-table-row-${productId}`)
          await expect(
            row.getByRole('cell', { name: '130', exact: true }),
          ).toBeVisible()
          return { row, unchanged: await markCatalogWindow(window) }
        }),
      )

      await gotoPage(expect, tab, stockPath)
      const row = productStockRow(tab, warehouseId)
      await expect(
        row.getByRole('cell', { name: '0', exact: true }),
      ).toBeVisible()
      await expectWarehouseTotals(observer.page, warehouseId, {
        productCount: 11,
        unitCount: 174,
      })
      await gotoPage(expect, author.page, stockPath)
      const stockUnchanged = await markCatalogWindow(detail)
      const warehousesUnchanged = await markCatalogWindow(observer)
      await setStockUnits(author, warehouseId, 7)
      await expect(
        row.getByRole('cell', { name: '7', exact: true }),
      ).toBeVisible()
      await expectWarehouseTotals(
        observer.page,
        warehouseId,
        expectedWarehouseTotals,
      )
      await stockUnchanged()
      await warehousesUnchanged()
      for (const { row, unchanged } of productsWindows) {
        await expect(
          row.getByRole('cell', { name: '137', exact: true }),
        ).toBeVisible()
        await unchanged()
      }
      expect(await clusterPlacementNode(expect, stand, productsAgent)).toBe(
        productsNode,
      )
      expect(await clusterPlacementNode(expect, stand, stockAgent)).toBe(
        stockNode,
      )
      await expectClusterLeaderUnchanged(expect, stand, leader)
    })

    await test.step('the stock change and its receipt retain the stock library writer', async () => {
      const history = await author.page.context().newPage()
      await gotoPage(
        expect,
        history,
        resolveHilosPath(HilosPages.CHANGE_LOG_TABLE_HISTORY, {
          tableId: 'product',
          record: String(productId),
        }),
      )
      const trigger = 'shop_product_stock_units_after_insert'
      const historyRow = history
        .getByTestId(/^hilos-table-row-/)
        .filter({
          has: history
            .getByTestId(
              /^hilos-change-log-history-custom-trigger-.+-stock_units$/,
            )
            .filter({ hasText: trigger }),
        })
        .filter({ has: history.getByText('130', { exact: true }) })
        .filter({ has: history.getByText('137', { exact: true }) })
      const receiptButton = historyRow.getByTestId(
        /^hilos-change-log-history-receipt-/,
      )
      await expect(receiptButton).toHaveAccessibleName(/^Receipt #\d+$/)
      const receiptName = await receiptButton.getAttribute('aria-label')
      const modal = history.getByTestId('modal')
      const receipt = history.getByTestId('hilos-change-log-detail')
      const header = receipt.locator(':scope > dl').first()
      const writer = header.getByText('Agent', { exact: true }).locator('+ dd')
      await expect
        .poll(async () => {
          if (await modal.isVisible()) {
            await modal.getByTestId('modal-close').click()
            await expect(modal).toBeHidden()
          }
          await receiptButton.click()
          await expect(modal).toHaveAccessibleName(receiptName ?? '')
          const error = modal.getByTestId('hilos-change-log-detail-error')
          await expect(header.or(error)).toBeVisible()
          await expect(error).toHaveCount(0)
          return await writer.textContent()
        })
        .toBe(stockAgent)
      await expect(
        header.getByText('Action', { exact: true }).locator('+ dd'),
      ).toHaveText('product_stock_set_units')
      const entry = receipt.getByTestId(/^hilos-change-log-entry-\d+$/).filter({
        has: history.getByText(`product #${productId}`, { exact: true }),
      })
      await expect(
        entry.getByTestId(/^hilos-change-log-custom-trigger-\d+-stock_units$/),
      ).toContainText(trigger)
      await expect(
        entry.getByTestId(/^hilos-change-log-value-\d+-stock_units-old$/),
      ).toHaveText('130')
      await expect(
        entry.getByTestId(/^hilos-change-log-value-\d+-stock_units-new$/),
      ).toHaveText('137')
      await info.attach('stock-change.json', {
        body: JSON.stringify({
          leader: leader.leaderId,
          term: leader.term,
          productsNode,
          stockNode,
          receipt: receiptName,
        }),
        contentType: 'application/json',
      })
    })
  },
)
