import { expect, it, vi } from 'vitest'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import { type HilosConnection } from '../../src/connection/HilosConnection.js'
import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_PAGE_RESPONSE,
} from '../../src/protocol/constants.js'
import { createSignal } from '../../src/state/signal.js'
import {
  bindUploads,
  hilosUploads,
  uploadFile,
} from '../../src/uploads/hilosUploads.js'
import {
  SIGNAL_UPLOAD_CREDIT,
  SIGNAL_UPLOAD_STATE,
  UPLOAD_ACTION_INIT,
  UPLOAD_COPY,
  UPLOAD_ERROR_INTERRUPTED,
  UPLOAD_ID_BYTES,
  UPLOAD_PHASE_FAILED,
  UPLOAD_PHASE_READY,
} from '../../src/uploads/uploadProtocol.js'
import { Socket } from '../status/fixtures.js'
import { readWireContract } from '../wireContract/wireContract.js'

interface DeclaredUpload {
  connection: HilosConnection
  socket: Socket
  clientUploadId: string
}

/**
 * @param prove Check the wire exchange after the real action accepts a nonempty file.
 */
async function withDeclaredUpload(
  prove: (upload: DeclaredUpload) => void | Promise<void>,
): Promise<void> {
  const socket = new Socket()
  const { connection, actions } = createHilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const release = bindUploads(
    connection,
    actions,
    createSignal<number | null>(null),
  )
  const dispatch = vi.spyOn(actions, 'dispatch')
  const randomValues = vi
    .spyOn(crypto, 'getRandomValues')
    .mockReturnValue(new Uint8Array(UPLOAD_ID_BYTES).fill(0x2a))

  try {
    connection.connect()
    socket.emit('open')
    socket.push(SIGNAL_HANDSHAKE_RESPONSE, {
      entities: { currentUser: null },
      data: { accessLossReason: null },
    })
    socket.push(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'upload' })
    socket.send.mockClear()

    const clientUploadId = uploadFile(
      'open',
      new File(['abcdefghij'], 'a.txt', { type: 'text/plain' }),
    )
    expect(dispatch).toHaveBeenCalledOnce()
    const init = dispatch.mock.results[0]
    if (init?.type !== 'return') {
      throw new Error('Selecting a file did not return an init action handle')
    }
    expect(init.value.sent).toBe(true)
    expect(socket.send).toHaveBeenCalledOnce()
    socket.send.mockClear()

    socket.emit('message', {
      data: JSON.stringify({
        type: SIGNAL_TYPE_ACTION_SUCCESS,
        data: { action: UPLOAD_ACTION_INIT, requestId: init.value.requestId },
        outcome: 'success',
        requestId: init.value.requestId,
      }),
    })
    await init.value.done
    await prove({ connection, socket, clientUploadId })
  } finally {
    randomValues.mockRestore()
    dispatch.mockRestore()
    release()
    connection.close()
  }
}

/**
 * @param socket Socket holding the one chunk sent for this grant.
 * @param clientUploadId Upload whose prefix precedes the file bytes.
 */
function sentFileText(socket: Socket, clientUploadId: string): string {
  expect(socket.send).toHaveBeenCalledOnce()
  const frame: unknown = socket.send.mock.lastCall?.[0]
  if (!(frame instanceof ArrayBuffer)) {
    throw new Error('The socket did not send a binary file chunk')
  }

  return new TextDecoder().decode(frame.slice(1 + clientUploadId.length))
}

it('requests upload credit after a nonempty declaration succeeds', async () => {
  await readWireContract('frame/hilos_upload_credit_request.json').prove({
    'declared-file': (sample) =>
      withDeclaredUpload(({ socket }) => {
        expect(socket.send).toHaveBeenCalledOnce()
        sample.expectSent(String(socket.send.mock.lastCall?.[0]))
      }),
  })
})

it('extends the upload to the cumulative credit boundary from the wire', async () => {
  await readWireContract('frame/hilos_upload_credit.json').prove({
    'extended-window': (sample) =>
      withDeclaredUpload(async ({ socket, clientUploadId }) => {
        const reads = vi.spyOn(Blob.prototype, 'arrayBuffer')
        try {
          socket.send.mockClear()
          socket.push(SIGNAL_UPLOAD_CREDIT, {
            clientUploadId,
            sendUpToBytes: 2,
          })
          await Promise.resolve()
          expect(reads).toHaveBeenCalledOnce()
          await reads.mock.results[0]?.value
          expect(sentFileText(socket, clientUploadId)).toBe('ab')

          socket.send.mockClear()
          socket.emit('message', { data: sample.text })
          await Promise.resolve()
          expect(reads).toHaveBeenCalledTimes(2)
          await reads.mock.results[1]?.value
          expect(sentFileText(socket, clientUploadId)).toBe('cde')
        } finally {
          reads.mockRestore()
        }
      }),
  })
})

it('receives an upload snapshot and interrupts the upload when it is gone', async () => {
  await readWireContract('frame/hilos_upload_state.json').prove({
    uploading: (sample) =>
      withDeclaredUpload(({ connection, socket, clientUploadId }) => {
        const received = vi.fn()
        connection.on('projectSignal', received)
        const expected = {
          clientUploadId,
          phase: 'uploading',
          receivedBytes: 3,
          declaredSize: 10,
          errorCode: null,
          errorMessage: null,
        }

        socket.emit('message', { data: sample.text })
        expect(received).toHaveBeenCalledExactlyOnceWith(
          expect.objectContaining({
            type: SIGNAL_UPLOAD_STATE,
            data: expected,
          }),
        )
        expect(hilosUploads.get()).toEqual([expect.objectContaining(expected)])
      }),
    gone: (sample) =>
      withDeclaredUpload(({ connection, socket, clientUploadId }) => {
        socket.push(SIGNAL_UPLOAD_STATE, {
          clientUploadId,
          phase: UPLOAD_PHASE_READY,
          receivedBytes: 0,
          declaredSize: 10,
          errorCode: null,
          errorMessage: null,
        })
        expect(hilosUploads.get()[0]?.phase).toBe(UPLOAD_PHASE_READY)

        const received = vi.fn()
        connection.on('projectSignal', received)
        socket.emit('message', { data: sample.text })
        expect(received).toHaveBeenCalledExactlyOnceWith(
          expect.objectContaining({
            type: SIGNAL_UPLOAD_STATE,
            data: {
              clientUploadId,
              phase: null,
              receivedBytes: null,
              declaredSize: null,
              errorCode: null,
              errorMessage: null,
            },
          }),
        )
        expect(hilosUploads.get()).toEqual([
          expect.objectContaining({
            clientUploadId,
            phase: UPLOAD_PHASE_FAILED,
            errorCode: UPLOAD_ERROR_INTERRUPTED,
            errorMessage: UPLOAD_COPY.interrupted,
          }),
        ])
      }),
  })
})
