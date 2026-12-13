import { createSignal, type PageRouteMatch } from '@hilos/core/base'
import { expect, it, vi } from 'vitest'

import { scopes } from '../../../src/bootstrap/session.js'
import { createAdminProductCardSignals } from '../../../src/catalog/adminProductCard.js'
import {
  PAGE_ADMIN_PRODUCT,
  PAGE_ADMIN_PRODUCT_STOCK,
} from '../../../src/pages/keys.js'
import { createProductStockTable } from '../../../src/views/AdminProductStock/adminProductStockPage.js'
import {
  openShopWirePage,
  readShopWireContract,
} from '../../wireContract/shopWireContract.js'

vi.mock(
  import('../../../src/bootstrap/connection.js'),
  async (importOriginal) => {
    const { shopWireConnectionExports } =
      await import('../../wireContract/shopWireContract.js')
    return shopWireConnectionExports(await importOriginal())
  },
)

it('reads the product card and ordered Stock window from the wire', async () => {
  await readShopWireContract('page/admin_product_stock.json').prove({
    admin: (contractCase) => {
      const { pages, socket, close } = openShopWirePage(scopes)
      const params = { productId: '31' }
      const route = createSignal<PageRouteMatch>({
        page: PAGE_ADMIN_PRODUCT_STOCK,
        params,
        admin: true,
      })
      const card = createAdminProductCardSignals(
        scopes,
        route,
        PAGE_ADMIN_PRODUCT_STOCK,
      )
      const table = createProductStockTable(31)
      try {
        pages.subscribe(PAGE_ADMIN_PRODUCT_STOCK, params)
        table.start()
        socket.emit('message', { data: contractCase.text })

        expect(pages.pageLoading.get()).toBe(false)
        expect(pages.pageIdentity.get()?.pageHeadOwner?.page).toBe(
          PAGE_ADMIN_PRODUCT,
        )
        expect(card.name.get()).toBe('Tulip bulbs')
        expect(card.product.get()).toMatchObject({
          pictureFileId: 21002,
          pictureUrl: '/_hilos/file?id=21002&variant=catalog_lg&v=c6137ebc',
          editVersion:
            '268d2ee54ffb9149f6901192fc0cc0e88268f1ec4c1051bd92cf24d68614be27',
        })
        expect(card.product.get()?.stock).toEqual({
          units: 30,
          warehouses: 1,
          warehouseId: null,
        })
        expect(table.controller.loaded.get()).toBe(true)
        expect(table.controller.rows.get().map(({ row }) => row)).toEqual([
          { warehouseId: 41, warehouseName: 'Kyiv', units: 30 },
          { warehouseId: 42, warehouseName: 'Lviv', units: 0 },
        ])
      } finally {
        table.dispose()
        close()
      }
    },
  })
})
