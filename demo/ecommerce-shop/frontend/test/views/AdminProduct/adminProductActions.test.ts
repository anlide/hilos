import { it, vi } from 'vitest'

import {
  PRODUCT_UPDATE,
  PRODUCT_WAREHOUSE_PLACE,
  sendProductUpdate,
  sendProductWarehousePlace,
} from '../../../src/views/AdminProduct/adminProductActions.js'
import { proveShopAdminAction } from '../../wireContract/shopWireContract.js'

vi.mock(
  import('../../../src/bootstrap/connection.js'),
  async (importOriginal) => {
    const { shopWireConnectionExports } =
      await import('../../wireContract/shopWireContract.js')
    return shopWireConnectionExports(await importOriginal())
  },
)

it('sends and settles a product edit by its wire contract', () =>
  proveShopAdminAction({
    path: 'action/product_update.json',
    action: PRODUCT_UPDATE,
    send: () =>
      sendProductUpdate({
        productId: 32,
        expectedVersion:
          '7825b811564902dafb2f04013686423dcd802d9415d2a058632ae4039d628c62',
        name: '  Glazed vase  ',
        categoryId: 21,
        price: '2 100,50',
        description: 'Hand-thrown stoneware',
        pictureFileId: null,
      }),
    message: 'Product “Glazed vase” saved.',
    reason:
      'The product changed elsewhere. Review the current values and save again.',
  }))

it('sends and settles warehouse placement by its wire contract', () =>
  proveShopAdminAction({
    path: 'action/product_warehouse_place.json',
    action: PRODUCT_WAREHOUSE_PLACE,
    send: () =>
      sendProductWarehousePlace({
        productId: 33,
        warehouseId: 41,
        expectedWarehouseId: null,
      }),
    reason:
      'The piece changed warehouses elsewhere. Review the current warehouse and try again.',
  }))
