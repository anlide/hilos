import { it, vi } from 'vitest'

import {
  VOUCHER_UPDATE,
  sendVoucherCreate,
  sendVoucherToggleActive,
  sendVoucherUpdate,
} from '../../../src/views/AdminVouchers/adminVouchersActions.js'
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
    path: 'action/voucher_create.json',
    action: 'voucher_create',
    send: () => sendVoucherCreate('  hil2595new ', ' 025 ', true),
    message: 'Voucher “HIL2595NEW” added.',
    reason: 'A voucher with this code already exists',
  },
  {
    path: 'action/voucher_toggle_active.json',
    action: 'voucher_toggle_active',
    send: () => sendVoucherToggleActive(11),
    reason: 'This voucher no longer exists',
  },
  {
    path: 'action/voucher_update.json',
    action: VOUCHER_UPDATE,
    send: () =>
      sendVoucherUpdate(
        11,
        { code: '  hil2595bonus ', discountPercent: ' 055 ', active: false },
        { id: 11, code: 'HIL2595SPRING', discountPercent: 15, active: true },
      ),
    message: 'Voucher “HIL2595BONUS” saved.',
    reason:
      'The voucher changed elsewhere. Review the current values and save again.',
  },
])('sends and settles $action by its wire contract', proveShopAdminAction)
