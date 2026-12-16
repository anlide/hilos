import { expect, it, vi } from 'vitest'
import {
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_PAGE_RESPONSE,
} from '../../src/protocol/constants.js'
import { PAGE_SIGNAL_SCHEMAS } from '../../src/subscription/bindPageScope.js'
import { createSignal } from '../../src/state/signal.js'
import {
  bindUploads,
  cancelUpload,
  uploadFile,
} from '../../src/uploads/hilosUploads.js'
import {
  SIGNAL_UPLOAD_STATE,
  UPLOAD_ACTION_INIT,
  UPLOAD_ID_BYTES,
  UPLOAD_PHASE_READY,
  UPLOAD_SIGNAL_SCHEMAS,
} from '../../src/uploads/uploadProtocol.js'
import {
  sessionActionProof,
  type SessionActionSender,
} from '../wireContract/sessionActionProof.js'
import { readWireContract } from '../wireContract/wireContract.js'

const schemas = { ...PAGE_SIGNAL_SCHEMAS, ...UPLOAD_SIGNAL_SCHEMAS }

function selectFile(target: string): string {
  const randomValues = vi
    .spyOn(crypto, 'getRandomValues')
    .mockReturnValue(new Uint8Array(UPLOAD_ID_BYTES).fill(0x2a))
  try {
    return uploadFile(
      target,
      new File([new Uint8Array(10)], 'a.txt', { type: 'text/plain' }),
    )
  } finally {
    randomValues.mockRestore()
  }
}

function sendUploadAction(
  target: string,
  action: 'init' | 'cancel',
): SessionActionSender {
  return async ({ connection, actions, socket, handshake, onClose }) => {
    const dispatch = vi.spyOn(actions, 'dispatch')
    onClose(() => dispatch.mockRestore())
    onClose(bindUploads(connection, actions, createSignal<number | null>(null)))
    handshake(null)
    socket.push(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'upload' })

    const clientUploadId = selectFile(target)
    expect(dispatch).toHaveBeenCalledOnce()
    const init = dispatch.mock.results[0]
    if (init?.type !== 'return') {
      throw new Error('Selecting a file did not return an init action handle')
    }
    if (action === 'init') return init.value

    socket.push(SIGNAL_UPLOAD_STATE, {
      clientUploadId,
      phase: UPLOAD_PHASE_READY,
      receivedBytes: 0,
    })
    socket.emit('message', {
      data: JSON.stringify({
        type: SIGNAL_TYPE_ACTION_SUCCESS,
        data: { action: UPLOAD_ACTION_INIT, requestId: init.value.requestId },
        outcome: 'success',
        requestId: init.value.requestId,
      }),
    })
    await init.value.done
    socket.send.mockClear()

    cancelUpload(clientUploadId)
    expect(dispatch).toHaveBeenCalledTimes(2)
    const cancel = dispatch.mock.results[1]
    if (cancel?.type !== 'return') {
      throw new Error('Canceling a file did not return a cancel action handle')
    }
    return cancel.value
  }
}

it('sends and settles the upload init action on the wire', async () => {
  const init = sendUploadAction('open', 'init')
  await readWireContract('action/hilos_upload_init.json').prove({
    request: sessionActionProof(init, undefined, schemas),
    reply: sessionActionProof(init, 'accepted', schemas),
    refused: sessionActionProof(
      sendUploadAction('nope', 'init'),
      {
        action: 'hilos_upload_init',
        reason: 'This upload is not accepted here',
        errorCode: undefined,
      },
      schemas,
    ),
  })
})

it('sends and settles the upload cancel action on the wire', async () => {
  const cancel = sendUploadAction('open', 'cancel')
  await readWireContract('action/hilos_upload_cancel.json').prove({
    request: sessionActionProof(cancel, undefined, schemas),
    reply: sessionActionProof(cancel, 'accepted', schemas),
    refused: sessionActionProof(
      sendUploadAction('admin', 'cancel'),
      {
        action: 'hilos_upload_cancel',
        reason: 'View mode: you can look around, but not change anything.',
        errorCode: 'view_mode',
      },
      schemas,
    ),
  })
})
