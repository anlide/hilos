import { it, vi } from 'vitest'

import {
  WAREHOUSE_CREATE,
  WAREHOUSE_DELETE,
  WAREHOUSE_UPDATE,
  sendWarehouseCreate,
  sendWarehouseDelete,
  sendWarehouseUpdate,
} from '../../../src/views/AdminWarehouses/adminWarehousesActions.js'
import { proveShopAdminAction } from '../../wireContract/shopWireContract.js'

vi.mock(
  import('../../../src/bootstrap/connection.js'),
  async (importOriginal) => {
    const { shopWireConnectionExports } =
      await import('../../wireContract/shopWireContract.js')
    return shopWireConnectionExports(await importOriginal())
  },
)

it.each([
  {
    path: 'action/warehouse_create.json',
    action: WAREHOUSE_CREATE,
    send: () =>
      sendWarehouseCreate({ name: '  Lviv ', address: '\tRynok Sq, 14 \n' }),
    message: 'Warehouse “Lviv” added.',
    reason: 'A warehouse with this name already exists',
  },
  {
    path: 'action/warehouse_delete.json',
    action: WAREHOUSE_DELETE,
    send: () => sendWarehouseDelete(21),
    message: 'Warehouse “Kyiv” deleted.',
    reason: 'This warehouse no longer exists',
  },
  {
    path: 'action/warehouse_update.json',
    action: WAREHOUSE_UPDATE,
    send: () =>
      sendWarehouseUpdate(
        21,
        { name: '  Kyiv Podil ', address: '\tKhreshchatyk St, 22 \n' },
        { name: 'Kyiv', address: 'Volodymyrska St, 1' },
      ),
    message: 'Warehouse “Kyiv Podil” saved.',
    reason:
      'The warehouse changed elsewhere. Review the current values and save again.',
  },
])('sends and settles $action by its wire contract', proveShopAdminAction)
