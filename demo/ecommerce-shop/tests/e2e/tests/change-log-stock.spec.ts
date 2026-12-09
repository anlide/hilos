import { randomBytes } from 'node:crypto'

import { test as base, expect } from '../test.js'
import {
  createStockProduct,
  deferCatalogProductDelete,
  setStock,
  warehouseRow,
} from '../helpers/catalogProducts.js'
import { PAGE_ADMIN_PRODUCT_STOCK } from '../../../frontend/src/pages/keys.js'
import { resolveHilosPath } from '../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'
import {
  CHANGE_LOG_FEED_PATH,
  CHANGE_LOG_TABLES_PATH,
  changeLogFeedRecordRows,
  chooseChangeLogFeedTable,
  cleanupFixtures,
  expectChangeLogValues,
  expectDocumentUnchanged,
  expectPageReady,
  gotoPage,
  grantAdminToSelf,
  markDocument,
  PAGE_READY,
  showAnnouncedRows,
  type TestCleanup,
  typeInto,
} from '../../../../../framework/frontend/e2e/index.js'

// spec-owner: demo — the shop's stock action and warehouse triggers.

const test = base.extend<{ cleanup: TestCleanup }>({ cleanup: cleanupFixtures })

test('an admin traces a warehouse stock change from its trigger to the receipt', async ({
  page,
  cleanup,
}) => {
  const name = `e2e product ${randomBytes(6).toString('hex')}`
  const insertTrigger = 'shop_product_stock_units_after_insert'
  const triggerNames = [
    insertTrigger,
    'shop_product_stock_units_after_update',
    'shop_product_stock_units_after_delete',
  ]
  const tableSearch = page.getByTestId('hilos-table-search')
  const sourceRow = page.getByTestId('hilos-table-row-product_warehouse_stock')
  const productRow = page.getByTestId('hilos-table-row-product')
  const history = await page.context().newPage()
  const feed = await page.context().newPage()
  const historyTrigger = history
    .getByTestId(/^hilos-change-log-history-custom-trigger-.+-stock_units$/)
    .filter({ hasText: insertTrigger })
  const historyRow = history
    .getByTestId(/^hilos-table-row-/)
    .filter({ has: historyTrigger })

  let stockEdit: { path: string; completed: boolean } | undefined
  const clearWrittenStock = async (path: string) => {
    await gotoPage(expect, page, path, PAGE_READY)
    const row = warehouseRow(page)
    await expect(row).toBeVisible()
    await expect(
      row.getByRole('cell', { name: '7', exact: true }),
    ).toBeVisible()
    await setStock(expect, page, '0')
  }

  // An interrupted submit may still commit. Delete can win before the stock
  // insert, or the foreign key can hold the product until we clear the 7 units.
  deferCatalogProductDelete(cleanup, name, async () => {
    if (!stockEdit) return false
    await clearWrittenStock(stockEdit.path)
    return true
  })
  cleanup.defer(async () => {
    if (stockEdit?.completed) await clearWrittenStock(stockEdit.path)
  })
  await grantAdminToSelf(expect, page)

  await test.step('follow the warehouse trigger declarations to the stock field', async () => {
    await gotoPage(expect, page, CHANGE_LOG_TABLES_PATH)
    await typeInto(tableSearch, 'product')
    await expect(
      sourceRow.getByRole('cell', { name: 'on 3', exact: true }),
    ).toBeVisible()
    await sourceRow
      .getByTestId('hilos-change-log-open-table-product_warehouse_stock')
      .click()
    await expectPageReady(expect, page)

    await page
      .getByTestId(`hilos-page-tab-${HilosPages.CHANGE_LOG_TABLE_TRIGGERS}`)
      .click()
    await expectPageReady(expect, page)
    const triggers = page.getByTestId('hilos-change-log-table-triggers')
    for (const trigger of triggerNames) {
      const row = triggers.getByRole('row').filter({
        has: page.getByRole('cell', { name: trigger, exact: true }),
      })
      await expect(
        row.getByRole('cell', { name: 'product.stock_units', exact: true }),
      ).toBeVisible()
    }

    await gotoPage(expect, page, CHANGE_LOG_TABLES_PATH)
    await typeInto(tableSearch, 'product')
    await expect(
      productRow.getByRole('cell', { name: 'into 3', exact: true }),
    ).toBeVisible()
    await productRow.getByTestId('hilos-change-log-open-table-product').click()
    await expectPageReady(expect, page)
    const writers = page.getByTestId('hilos-change-log-table-custom-writer')
    for (const trigger of triggerNames) {
      await expect(
        writers.filter({ has: page.getByText(trigger, { exact: true }) }),
      ).toContainText('product_warehouse_stock writes stock_units')
    }

    await page
      .getByTestId(`hilos-page-tab-${HilosPages.CHANGE_LOG_TABLE_COLUMNS}`)
      .click()
    await expectPageReady(expect, page)
    const stockColumn = page
      .getByTestId('hilos-change-log-table-columns')
      .getByRole('row')
      .filter({
        has: page.getByRole('cell', { name: 'stock_units', exact: true }),
      })
    await expect(
      stockColumn.getByRole('cell', {
        name: 'Written by a custom trigger',
        exact: true,
      }),
    ).toBeVisible()
  })

  const productId =
    await test.step('keep the History of a new stock product and the product Feed open', async () => {
      const { productId } = await createStockProduct(
        expect,
        page,
        name,
        'Pots & planters',
        'A stock product for the change log.',
      )
      await gotoPage(
        expect,
        history,
        resolveHilosPath(HilosPages.CHANGE_LOG_TABLE_HISTORY, {
          tableId: 'product',
          record: String(productId),
        }),
      )
      await gotoPage(expect, feed, CHANGE_LOG_FEED_PATH)
      await chooseChangeLogFeedTable(feed, 'product')
      await expect(
        changeLogFeedRecordRows(feed, 'product', productId),
      ).not.toHaveCount(0)
      for (const reader of [history, feed]) {
        await expect(reader.getByTestId('hilos-table-announce')).toBeHidden()
        await markDocument(reader)
      }
      return productId
    })

  await test.step('set stock from zero to seven on the new product', async () => {
    await page.getByTestId(`hilos-page-tab-${PAGE_ADMIN_PRODUCT_STOCK}`).click()
    await expectPageReady(expect, page)
    await expect(
      warehouseRow(page).getByRole('cell', { name: '0', exact: true }),
    ).toBeVisible()
    stockEdit = { path: new URL(page.url()).pathname, completed: false }
    await setStock(expect, page, '7')
    stockEdit.completed = true
  })

  await test.step('Show brings the stock change into the open History and Feed', async () => {
    // How many rows the bar counts is not pinned: one receipt may hold more
    // than one product write.
    const feedRow = changeLogFeedRecordRows(feed, 'product', productId).filter({
      hasText: 'product_stock_set_units',
    })
    for (const [reader, row] of [
      [history, historyRow],
      [feed, feedRow],
    ] as const) {
      await expect(reader.getByTestId('hilos-table-announce')).toBeVisible()
      await expect(row).toHaveCount(0)
      await showAnnouncedRows(expect, reader)
      await expect(row).toBeVisible()
      await expectDocumentUnchanged(expect, reader)
    }
  })

  await test.step('read the trigger name and the stock values in the saved receipt', async () => {
    const receiptButton = historyRow.getByTestId(
      /^hilos-change-log-history-receipt-/,
    )
    await expect(receiptButton).toHaveAccessibleName(/^Receipt #\d+$/)
    await receiptButton.click()

    const detail = history.getByTestId('hilos-change-log-detail')
    const entry = detail.getByTestId(/^hilos-change-log-entry-\d+$/).filter({
      has: history.getByText(`product #${productId}`, { exact: true }),
    })
    await expect(
      entry.getByTestId(/^hilos-change-log-custom-trigger-\d+-stock_units$/),
    ).toContainText(insertTrigger)
    await expect(
      detail.getByText('product_stock_set_units', { exact: true }),
    ).toBeVisible()
    await expectChangeLogValues(expect, history, 'stock_units', '0', '7')
  })
})
