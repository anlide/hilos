import { ActionError } from '@hilos/core/base'
import { expect, it, vi } from 'vitest'

import {
  sendCartApplyVoucher,
  sendCartRemoveLine,
  sendCartRemoveVoucher,
  sendCartSetQuantity,
  sendCartStepQuantity,
} from '../../../src/views/Cart/cartActions.js'
import {
  assertShopActionRequest,
  readShopWireContract,
  settleShopAction,
} from '../../wireContract/shopWireContract.js'

vi.mock(
  import('../../../src/bootstrap/connection.js'),
  async (importOriginal) => {
    const { shopWireConnectionExports } =
      await import('../../wireContract/shopWireContract.js')
    return shopWireConnectionExports(await importOriginal())
  },
)

const cases = [
  {
    path: 'action/cart_remove_line.json',
    action: 'cart_remove_line',
    send: () => sendCartRemoveLine(12, 'guest'),
    reason: 'This cart item is no longer available.',
  },
  {
    path: 'action/cart_step_quantity.json',
    action: 'cart_step_quantity',
    send: () => sendCartStepQuantity(12, 'guest', -1),
    reason: 'A cart line keeps one unit at least: Remove takes it out',
  },
  {
    path: 'action/cart_set_quantity.json',
    action: 'cart_set_quantity',
    send: () => sendCartSetQuantity(12, 'guest', ' 4 ', 2),
    reason: 'The cart quantity changed. Review it and try again.',
  },
  {
    path: 'action/cart_apply_voucher.json',
    action: 'cart_apply_voucher',
    send: () => sendCartApplyVoucher('  CartWire25  ', 'guest'),
    reason: 'Voucher code was not found',
  },
  {
    path: 'action/cart_remove_voucher.json',
    action: 'cart_remove_voucher',
    send: () =>
      sendCartRemoveVoucher(
        23,
        'guest',
        '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef',
      ),
    reason: 'This voucher is no longer applied to your cart.',
  },
]

it.each(cases)(
  'sends and settles $action by its wire contract',
  async ({ path, action, send, reason }) => {
    await readShopWireContract(path).prove({
      request: (contractCase) => assertShopActionRequest(contractCase, send),
      success: async (contractCase) => {
        expect(await settleShopAction(contractCase, send)).toStrictEqual({
          result: { message: undefined, reply: undefined },
        })
      },
      refused: async (contractCase) => {
        const settled = await settleShopAction(contractCase, send)
        expect(settled).toHaveProperty('error', expect.any(ActionError))
        expect(settled).toHaveProperty('error.message', reason)
        expect(settled).toMatchObject({
          error: {
            action,
            outcome: 'fail',
            errorType: undefined,
            errorDetail: undefined,
            errorCode: undefined,
          },
        })
      },
    })
  },
)
