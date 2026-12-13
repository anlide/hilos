import { it, vi } from 'vitest'

import {
  PRODUCT_CREATE,
  PRODUCT_PICTURE_PUBLISH,
  sendProductCreate,
  sendProductPicturePublish,
} from '../../../src/views/AdminProducts/adminProductsActions.js'
import {
  assertShopRejectsIncompletePictureReply,
  proveShopAdminAction,
} from '../../wireContract/shopWireContract.js'

vi.mock(
  import('../../../src/bootstrap/connection.js'),
  async (importOriginal) => {
    const { shopWireConnectionExports } =
      await import('../../wireContract/shopWireContract.js')
    return shopWireConnectionExports(await importOriginal())
  },
)

it('sends and settles product creation by its wire contract', () =>
  proveShopAdminAction({
    path: 'action/product_create.json',
    action: PRODUCT_CREATE,
    send: () =>
      sendProductCreate({
        name: 'Blue vase',
        categoryId: 21,
        kind: 'stock',
        price: '2 100,50',
        description: 'Hand-thrown stoneware',
        pictureFileId: 2,
      }),
    message: 'Product “Blue vase” added.',
    reason: 'Write at most two digits after the point',
  }))

it('sends picture publication and reads the preview reply by its wire contract', () =>
  proveShopAdminAction({
    path: 'action/product_picture_publish.json',
    action: PRODUCT_PICTURE_PUBLISH,
    send: () => sendProductPicturePublish('upload-vase'),
    reply: {
      fileId: 21002,
      picture: '/_hilos/file?id=21002&variant=catalog_sm&v=c8068463',
    },
    reason: 'This file has not finished uploading',
  }))

it('rejects a product publication reply without a picture', () =>
  assertShopRejectsIncompletePictureReply(PRODUCT_PICTURE_PUBLISH, () =>
    sendProductPicturePublish('upload-vase'),
  ))
