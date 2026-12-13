import { it, vi } from 'vitest'

import { actions } from '../../../src/bootstrap/connection.js'
import {
  PRODUCT_STOCK_SET_UNITS,
  sendProductStockSetUnits,
} from '../../../src/views/AdminProductStock/adminProductStockActions.js'
import { proveShopAdminAction } from '../../wireContract/shopWireContract.js'

vi.mock(
  import('../../../src/bootstrap/connection.js'),
  async (importOriginal) => {
    const { shopWireConnectionExports } =
      await import('../../wireContract/shopWireContract.js')
    return shopWireConnectionExports(await importOriginal())
  },
)

it('sends and settles a stock edit by its wire contract', () =>
  proveShopAdminAction({
    path: 'action/product_stock_set_units.json',
    action: PRODUCT_STOCK_SET_UNITS,
    send: () => sendProductStockSetUnits(actions, 31, 41, '  00012  ', 0),
    reason: 'Stock changed elsewhere. Review the current units and try again.',
  }))
