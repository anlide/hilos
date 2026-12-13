import { ActionError } from '@hilos/core/base'
import { expect, it, vi } from 'vitest'

import {
  CATEGORY_CREATE,
  CATEGORY_DELETE,
  CATEGORY_MOVE_UP,
  CATEGORY_PICTURE_PUBLISH,
  CATEGORY_UPDATE,
  sendCategoryCreate,
  sendCategoryDelete,
  sendCategoryMoveUp,
  sendCategoryPicturePublish,
  sendCategoryUpdate,
} from '../../../src/views/AdminCategories/adminCategoriesActions.js'
import {
  assertShopActionRequest,
  assertShopRejectsIncompletePictureReply,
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

it('rejects a category publication reply without a picture', () =>
  assertShopRejectsIncompletePictureReply(CATEGORY_PICTURE_PUBLISH, () =>
    sendCategoryPicturePublish('upload-roses'),
  ))

const preview = '/_hilos/file?id=21002&variant=catalog_sm&v=c8068463'

const cases = [
  {
    path: 'action/category_create.json',
    action: CATEGORY_CREATE,
    send: () =>
      sendCategoryCreate({
        name: '  Lilies ',
        description: ' White lilies ',
        picture: { fileId: 2, url: '/pictures/lilies.webp' },
      }),
    message: 'Category “Lilies” added.',
    reason: 'A category with this name already exists',
  },
  {
    path: 'action/category_delete.json',
    action: CATEGORY_DELETE,
    send: () => sendCategoryDelete(11),
    message: 'Category “Roses” deleted.',
    reason: 'This category has products and cannot be deleted',
  },
  {
    path: 'action/category_move_up.json',
    action: CATEGORY_MOVE_UP,
    send: () => sendCategoryMoveUp(12),
    message: 'Category “Lilies” moved up.',
    reason: 'This category is already first',
  },
  {
    path: 'action/category_picture_publish.json',
    action: CATEGORY_PICTURE_PUBLISH,
    send: () => sendCategoryPicturePublish('upload-roses'),
    reply: { fileId: 21002, picture: preview },
    reason: 'This file has not finished uploading',
  },
  {
    path: 'action/category_update.json',
    action: CATEGORY_UPDATE,
    send: () =>
      sendCategoryUpdate({
        id: 11,
        name: '  Garden roses ',
        description: ' Fresh cut roses ',
        pictureFileId: null,
        expectedName: 'Roses',
        expectedDescription: 'Flowers of the case',
        expectedPictureFileId: 1,
      }),
    message: 'Category “Garden roses” saved.',
    reason:
      'The category changed elsewhere. Review the current values and save again.',
  },
]

it.each(cases)(
  'sends and settles $action by its wire contract',
  async ({ path, action, send, message, reply, reason }) => {
    await readShopWireContract(path).prove({
      request: (contractCase) => assertShopActionRequest(contractCase, send),
      success: async (contractCase) => {
        expect(await settleShopAction(contractCase, send)).toStrictEqual({
          result: { message, reply },
        })
      },
      refused: async (contractCase) => {
        const settled = await settleShopAction(contractCase, send)
        expect(settled).toHaveProperty('error', expect.any(ActionError))
        expect(settled).toMatchObject({
          error: {
            action,
            outcome: 'fail',
            message: reason,
            errorType: undefined,
            errorDetail: undefined,
            errorCode: undefined,
          },
        })
      },
    })
  },
)
