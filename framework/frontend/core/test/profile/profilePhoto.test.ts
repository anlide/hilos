import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  ActionError,
  type ActionHandle,
  type ActionLifecycle,
  type ActionResult,
} from '../../src/connection/actionLifecycle.js'
import {
  type ConnectionState,
  type HilosConnection,
} from '../../src/connection/HilosConnection.js'
import {
  PROFILE_PHOTO_KIND,
  SIGNAL_MODERATION_CHECK,
} from '../../src/moderation/moderationProtocol.js'
import {
  createHilosProfilePhotoFlow,
  HILOS_PROFILE_PHOTO_COPY,
  HILOS_PROFILE_PHOTO_UPLOAD_TARGET,
  PROFILE_PHOTO_REMOVE_ACTION,
  PROFILE_PHOTO_SET_ACTION,
  type HilosProfilePhotoFlow,
} from '../../src/profile/profilePhoto.js'
import {
  openHilosPhoto,
  renderHilosPhotoSquare,
} from '../../src/profile/photoPick.js'
import {
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_PAGE_RESPONSE,
} from '../../src/protocol/constants.js'
import { type ProjectSignal } from '../../src/protocol/parseSignal.js'
import { createSignal, type WritableSignal } from '../../src/state/signal.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { hilosToasts } from '../../src/state/toasts.js'
import {
  bindUploads,
  discardUploads,
  hilosUploads,
  uploadFile,
  type HilosUpload,
} from '../../src/uploads/hilosUploads.js'
import {
  SIGNAL_UPLOAD_STATE,
  UPLOAD_ACTION_CANCEL,
  UPLOAD_ACTION_INIT,
  UPLOAD_PHASE_UPLOADING,
} from '../../src/uploads/uploadProtocol.js'
import {
  sessionActionProof,
  type SessionActionSender,
} from '../wireContract/sessionActionProof.js'
import { readWireContract } from '../wireContract/wireContract.js'
import { openWireSocket } from '../wireContract/wireSocket.js'

const uploadMockState = vi.hoisted(() => ({ useReal: false }))

vi.mock('../../src/uploads/hilosUploads.js', async (importOriginal) => {
  const actual =
    await importOriginal<typeof import('../../src/uploads/hilosUploads.js')>()
  const { createSignal } = await import('../../src/state/signal.js')
  const mockedUploads = createSignal<readonly HilosUpload[]>([])
  return {
    ...actual,
    hilosUploads: {
      get: () =>
        uploadMockState.useReal
          ? actual.hilosUploads.get()
          : mockedUploads.get(),
      set: (next: readonly HilosUpload[]) => mockedUploads.set(next),
    },
    uploadFile: vi.fn((target: string, file: File) =>
      uploadMockState.useReal ? actual.uploadFile(target, file) : 'upload-1',
    ),
    discardUploads: vi.fn((clientUploadIds: Iterable<string>) => {
      if (uploadMockState.useReal) actual.discardUploads(clientUploadIds)
    }),
  }
})

vi.mock('../../src/profile/photoPick.js', () => ({
  openHilosPhoto: vi.fn(),
  renderHilosPhotoSquare: vi.fn(),
}))

const uploads = hilosUploads as WritableSignal<readonly HilosUpload[]>

// A set left on its way by a flow a case disposed still ends, and its refusal
// is told as a toast: the next case starts without it.
afterEach(() => hilosToasts.clear())

beforeEach(() => {
  uploadMockState.useReal = false
  uploads.set([])
  vi.mocked(uploadFile).mockClear()
  vi.mocked(discardUploads).mockClear()
  vi.mocked(openHilosPhoto).mockReset()
  vi.mocked(renderHilosPhotoSquare).mockReset()
  vi.mocked(openHilosPhoto).mockResolvedValue({
    width: 800,
    height: 600,
    close: vi.fn(),
  } as unknown as ImageBitmap)
  vi.mocked(renderHilosPhotoSquare).mockResolvedValue(
    new Blob(['jpeg'], { type: 'image/jpeg' }),
  )
})

function setup(initialPhoto: string | null = null) {
  const listeners = new Map<string, Set<(value: unknown) => void>>()
  const connection = {
    on(event: string, listener: (value: unknown) => void): () => void {
      const set = listeners.get(event) ?? new Set()
      set.add(listener)
      listeners.set(event, set)
      return () => set.delete(listener)
    },
  }
  const emit = (event: string, value: unknown): void => {
    for (const listener of listeners.get(event) ?? []) listener(value)
  }
  const dispatch = vi.fn((_action: string, _payload: unknown) => {
    void _action
    void _payload
    return { done: Promise.resolve({}) }
  })
  const photo = createSignal<string | null>(initialPhoto)
  const flow = createHilosProfilePhotoFlow(
    {
      connection: connection as unknown as HilosConnection,
      actions: { dispatch } as unknown as ActionLifecycle,
      scopes: new ScopeManager(),
    },
    photo,
  )
  return { flow, photo, emit, dispatch }
}

function completeUpload(): void {
  uploads.set([
    {
      clientUploadId: 'upload-1',
      target: 'hilos_profile_photo',
      filename: 'photo.jpg',
      declaredSize: 4,
      receivedBytes: 4,
      phase: 'complete',
      errorCode: null,
      errorMessage: null,
      canceling: false,
    },
  ])
}

async function submitPhotoUpload(flow: HilosProfilePhotoFlow): Promise<void> {
  uploads.set([])
  await flow.pick(new File(['a'], 'photo.png', { type: 'image/png' }))
  await flow.save()
  completeUpload()
}

function openPhotoWire() {
  const { connection, actions, scopes, socket } = openWireSocket()
  const flow = createHilosProfilePhotoFlow(
    { connection, actions, scopes },
    createSignal<string | null>(null),
  )
  flow.open()

  return { connection, flow, socket }
}

function photoAction(
  initialPhoto: string | null,
  submit: (flow: HilosProfilePhotoFlow) => Promise<void> | void,
): SessionActionSender {
  return async ({ connection, actions, scopes, onClose }) => {
    const dispatch = vi.spyOn(actions, 'dispatch')
    const flow = createHilosProfilePhotoFlow(
      { connection, actions, scopes },
      createSignal(initialPhoto),
    )
    onClose(flow.dispose)
    flow.open()
    await submit(flow)

    expect(dispatch).toHaveBeenCalledOnce()
    const result = dispatch.mock.results[0]
    if (result?.type !== 'return') {
      throw new Error('Photo submission did not return an action handle')
    }

    return result.value
  }
}

describe('profile photo flow', () => {
  it('sends the set action and handles acceptance and both kinds of refusal', async () => {
    const submit = photoAction(null, submitPhotoUpload)

    await readWireContract('action/hilos_profile_photo_set.json').prove({
      request: sessionActionProof(submit),
      accepted: sessionActionProof(submit, 'accepted'),
      'upload-missing': sessionActionProof(submit, {
        action: PROFILE_PHOTO_SET_ACTION,
        reason: 'This file is gone; upload it again',
        errorCode: undefined,
      }),
      'check-unavailable': async (sample) => {
        const { connection, flow, socket } = openPhotoWire()
        try {
          await submitPhotoUpload(flow)
          expect(socket.send).toHaveBeenCalledOnce()
          socket.emit('message', {
            data: JSON.stringify({
              type: SIGNAL_TYPE_ACTION_SUCCESS,
              data: { action: PROFILE_PHOTO_SET_ACTION, requestId: '1' },
              outcome: 'success',
              requestId: '1',
            }),
          })
          await Promise.resolve()
          expect(flow.busy.get()).toBe(true)
          expect(flow.refusal.get()).toBeNull()

          socket.emit('message', { data: sample.text })
          expect(flow.refusal.get()).toBe('Photos cannot be checked right now.')
          expect(flow.busy.get()).toBe(false)
          expect(flow.step.get()).toBe('crop')
        } finally {
          flow.dispose()
          connection.close()
        }
      },
    })
  })

  it('sends the remove action and settles its tracked replies', async () => {
    const submit = photoAction('/_hilos/file?id=1', (flow) => {
      void flow.remove()
    })

    await readWireContract('action/hilos_profile_photo_remove.json').prove({
      request: sessionActionProof(submit),
      removed: sessionActionProof(submit, 'accepted'),
      'check-unavailable': sessionActionProof(submit, {
        action: PROFILE_PHOTO_REMOVE_ACTION,
        reason: 'Photos cannot be checked right now.',
        errorCode: undefined,
      }),
    })
  })

  it('applies both moderation check frames to the photo flow', async () => {
    const { connection, flow, socket } = openPhotoWire()
    try {
      await submitPhotoUpload(flow)
      await readWireContract('frame/hilos_moderation_check.json').prove({
        started: (sample) => {
          expect(flow.checking.get()).toBe(false)
          socket.emit('message', { data: sample.text })
          expect(flow.checking.get()).toBe(true)
        },
        finished: (sample) => {
          expect(flow.checking.get()).toBe(true)
          socket.emit('message', { data: sample.text })
          expect(flow.checking.get()).toBe(false)
        },
      })
    } finally {
      flow.dispose()
      connection.close()
    }
  })

  it('moves from pick to crop, then uploads and dispatches the set action', async () => {
    const { flow, photo, emit, dispatch } = setup()
    flow.open()
    expect(flow.step.get()).toBe('pick')
    await flow.pick(new File(['a'], 'portrait.png', { type: 'image/png' }))
    expect(flow.step.get()).toBe('crop')
    flow.setZoom(2)
    flow.move(20, -10, 128)
    expect(flow.zoom.get()).toBe(2)
    expect(flow.preview.get()?.square.side).toBe(300)

    await flow.save()
    expect(uploadFile).toHaveBeenCalledWith(
      'hilos_profile_photo',
      expect.objectContaining({ name: 'photo.jpg' }),
    )
    completeUpload()
    await vi.waitFor(() =>
      expect(dispatch).toHaveBeenCalledWith(PROFILE_PHOTO_SET_ACTION, {
        clientUploadId: 'upload-1',
      }),
    )
    emit('projectSignal', {
      type: SIGNAL_MODERATION_CHECK,
      data: { kind: PROFILE_PHOTO_KIND, checking: true },
    })
    expect(flow.checking.get()).toBe(true)
    expect(flow.busy.get()).toBe(true)
    photo.set('/_hilos/file?id=1&variant=hilos_avatar')
    await vi.waitFor(() => expect(flow.step.get()).toBe('closed'))
    expect(flow.voice.get()).toBe(HILOS_PROFILE_PHOTO_COPY.updated)
    flow.dispose()
  })

  it('keeps the cropped picture and shows an asynchronous checker refusal', async () => {
    const { flow, emit, dispatch } = setup()
    flow.open()
    await flow.pick(new File(['a'], 'photo.png', { type: 'image/png' }))
    await flow.save()
    completeUpload()
    await vi.waitFor(() =>
      expect(dispatch).toHaveBeenCalledWith(PROFILE_PHOTO_SET_ACTION, {
        clientUploadId: 'upload-1',
      }),
    )
    emit('actionError', {
      action: PROFILE_PHOTO_SET_ACTION,
      reason: 'This photo was not accepted.',
    })
    await vi.waitFor(() =>
      expect(flow.refusal.get()).toBe('This photo was not accepted.'),
    )
    expect(flow.step.get()).toBe('crop')
    expect(flow.busy.get()).toBe(false)
    flow.dispose()
  })

  it('removes the live photo and waits for the session echo', async () => {
    const { flow, photo, dispatch } = setup('/_hilos/file?id=1')
    flow.open()
    expect(flow.step.get()).toBe('current')
    void flow.remove()
    expect(dispatch).toHaveBeenCalledWith(PROFILE_PHOTO_REMOVE_ACTION, {})
    photo.set(null)
    await vi.waitFor(() => expect(flow.step.get()).toBe('closed'))
    expect(flow.voice.get()).toBe(HILOS_PROFILE_PHOTO_COPY.removed)
    flow.dispose()
  })

  it('can close during checking, toasts a refusal arriving closed, and reopens on the crop without it', async () => {
    const { flow, emit, dispatch } = setup()
    flow.open()
    await flow.pick(new File(['a'], 'photo.png', { type: 'image/png' }))
    await flow.save()
    completeUpload()
    await vi.waitFor(() =>
      expect(dispatch).toHaveBeenCalledWith(PROFILE_PHOTO_SET_ACTION, {
        clientUploadId: 'upload-1',
      }),
    )
    emit('projectSignal', {
      type: SIGNAL_MODERATION_CHECK,
      data: { kind: PROFILE_PHOTO_KIND, checking: true },
    })
    flow.close()
    emit('actionError', {
      action: PROFILE_PHOTO_SET_ACTION,
      reason: 'Photos cannot be checked right now.',
    })
    expect(
      hilosToasts.toasts.get().map(({ message, severity, repeats }) => ({
        message,
        severity,
        repeats,
      })),
    ).toEqual([
      {
        message: 'Photos cannot be checked right now.',
        severity: 'error',
        repeats: 1,
      },
    ])
    flow.open()
    expect(flow.step.get()).toBe('crop')
    expect(flow.checking.get()).toBe(false)
    expect(flow.busy.get()).toBe(false)
    expect(flow.refusal.get()).toBeNull()
    expect(hilosToasts.toasts.get()).toHaveLength(1)
    flow.dispose()
  })

  it.each([
    [
      'refused, its reply first',
      new ActionError(PROFILE_PHOTO_SET_ACTION, 'fail', 'Upload is not yours.'),
      ['reply', 'frame'],
    ],
    [
      'refused, its frame first',
      new ActionError(PROFILE_PHOTO_SET_ACTION, 'fail', 'Upload is not yours.'),
      ['frame', 'reply'],
    ],
    [
      'cut off',
      new ActionError(
        PROFILE_PHOTO_SET_ACTION,
        'disconnected',
        'Socket closed',
      ),
      ['reply'],
    ],
  ] as const)(
    'toasts a set %s after its window closed once, with the words of its plate (HIL-2657)',
    async (_case, error, order) => {
      const words =
        error.outcome === 'fail'
          ? error.message
          : HILOS_PROFILE_PHOTO_COPY.unreached
      const { flow, emit, dispatch } = setup()
      let refuse!: (error: ActionError) => void
      dispatch.mockImplementationOnce(() => ({
        done: new Promise((_resolve, reject) => {
          refuse = reject
        }),
      }))
      flow.open()
      await submitPhotoUpload(flow)
      await vi.waitFor(() =>
        expect(dispatch).toHaveBeenCalledWith(PROFILE_PHOTO_SET_ACTION, {
          clientUploadId: 'upload-1',
        }),
      )
      flow.close()

      for (const answer of order) {
        if (answer === 'reply') {
          refuse(error)
          await new Promise((settle) => setTimeout(settle, 0))
        } else {
          emit('actionError', {
            action: PROFILE_PHOTO_SET_ACTION,
            reason: words,
          })
        }
      }
      expect(
        hilosToasts.toasts.get().map(({ message, severity, repeats }) => ({
          message,
          severity,
          repeats,
        })),
      ).toEqual([{ message: words, severity: 'error', repeats: 1 }])
      flow.open()

      expect(flow.refusal.get()).toBeNull()
      expect(flow.busy.get()).toBe(false)
      expect(hilosToasts.toasts.get()).toHaveLength(1)
      flow.dispose()
    },
  )

  it('shows a removal refused while its window is open in the plate, not in a toast', async () => {
    const { flow, dispatch } = setup('/_hilos/file?id=1')
    dispatch.mockImplementationOnce(() => ({
      done: Promise.reject(
        new ActionError(
          PROFILE_PHOTO_REMOVE_ACTION,
          'fail',
          'Photos cannot be checked right now.',
        ),
      ),
    }))
    flow.open()
    await flow.remove()

    expect(flow.step.get()).toBe('current')
    expect(flow.refusal.get()).toBe('Photos cannot be checked right now.')
    expect(flow.busy.get()).toBe(false)
    expect(hilosToasts.toasts.get()).toEqual([])
    flow.dispose()
  })

  it.each([
    [
      'refused before it reopens',
      new ActionError(
        PROFILE_PHOTO_REMOVE_ACTION,
        'fail',
        'Photos cannot be checked right now.',
      ),
      'after',
    ],
    [
      'refused after it reopens',
      new ActionError(
        PROFILE_PHOTO_REMOVE_ACTION,
        'fail',
        'Photos cannot be checked right now.',
      ),
      'before',
    ],
    [
      'cut off',
      new ActionError(
        PROFILE_PHOTO_REMOVE_ACTION,
        'disconnected',
        'Socket closed',
      ),
      'after',
    ],
  ] as const)(
    'toasts the removal of a closed window, %s, with the words of its plate, and frees the reopened window (HIL-2657)',
    async (_case, error, reopen) => {
      const words =
        error.outcome === 'fail'
          ? error.message
          : HILOS_PROFILE_PHOTO_COPY.unreached
      const { flow, dispatch } = setup('/_hilos/file?id=1')
      let refuse!: (error: ActionError) => void
      dispatch.mockImplementationOnce(() => ({
        done: new Promise((_resolve, reject) => {
          refuse = reject
        }),
      }))
      flow.open()
      void flow.remove()
      expect(dispatch).toHaveBeenCalledWith(PROFILE_PHOTO_REMOVE_ACTION, {})
      flow.close()
      if (reopen === 'before') {
        flow.open()
        expect(flow.busy.get()).toBe(true)
      }

      refuse(error)
      await new Promise((settle) => setTimeout(settle, 0))
      expect(
        hilosToasts.toasts.get().map(({ message, severity, repeats }) => ({
          message,
          severity,
          repeats,
        })),
      ).toEqual([{ message: words, severity: 'error', repeats: 1 }])
      if (reopen === 'after') flow.open()

      expect(flow.step.get()).toBe('current')
      expect(flow.refusal.get()).toBeNull()
      expect(flow.busy.get()).toBe(false)
      expect(hilosToasts.toasts.get()).toHaveLength(1)
      flow.dispose()
    },
  )

  it('follows the check frame of the photo kind alone, and only a well-formed one', async () => {
    const { flow, emit, dispatch } = setup()
    flow.open()
    await flow.pick(new File(['a'], 'photo.png', { type: 'image/png' }))
    await flow.save()
    completeUpload()
    await vi.waitFor(() =>
      expect(dispatch).toHaveBeenCalledWith(PROFILE_PHOTO_SET_ACTION, {
        clientUploadId: 'upload-1',
      }),
    )

    emit('projectSignal', {
      type: SIGNAL_MODERATION_CHECK,
      data: { kind: 'hilos_profile_name', checking: true },
    })
    expect(flow.checking.get()).toBe(false)
    emit('projectSignal', {
      type: SIGNAL_MODERATION_CHECK,
      data: { checking: true },
    })
    emit('projectSignal', {
      type: SIGNAL_MODERATION_CHECK,
      data: { kind: PROFILE_PHOTO_KIND, checking: 'yes' },
    })
    expect(flow.checking.get()).toBe(false)

    emit('projectSignal', {
      type: SIGNAL_MODERATION_CHECK,
      data: { kind: PROFILE_PHOTO_KIND, checking: true },
    })
    expect(flow.checking.get()).toBe(true)
    emit('projectSignal', {
      type: SIGNAL_MODERATION_CHECK,
      data: { kind: 'hilos_profile_name', checking: false },
    })
    expect(flow.checking.get()).toBe(true)
    emit('projectSignal', {
      type: SIGNAL_MODERATION_CHECK,
      data: { kind: PROFILE_PHOTO_KIND, checking: false },
    })
    expect(flow.checking.get()).toBe(false)
    flow.dispose()
  })

  it('discards an unfinished upload on close so a refused cancel does not replay it on reconnect', async () => {
    uploadMockState.useReal = true
    const pending: Array<{
      readonly action: string
      readonly data: unknown
      readonly resolve: () => void
      readonly reject: (error: unknown) => void
    }> = []
    const actions = {
      dispatch(action: string, data: unknown): ActionHandle {
        let resolve!: () => void
        let reject!: (error: unknown) => void
        const done = new Promise<ActionResult>(
          (resolvePromise, rejectPromise) => {
            resolve = () => resolvePromise({})
            reject = rejectPromise
          },
        )
        pending.push({ action, data, resolve, reject })
        return {
          requestId: String(pending.length),
          loading: createSignal(false),
          done,
        }
      },
    }
    const listeners = new Map<string, Set<(payload: unknown) => void>>()
    const connection = {
      bufferedAmount: 0,
      on(event: string, listener: (payload: unknown) => void): () => void {
        const set = listeners.get(event) ?? new Set()
        set.add(listener)
        listeners.set(event, set)
        return () => {
          set.delete(listener)
        }
      },
      send(): boolean {
        return true
      },
      sendBinary(): boolean {
        return true
      },
      state(state: ConnectionState): void {
        for (const listener of [...(listeners.get('state') ?? [])]) {
          listener(state)
        }
      },
      signal(type: string, data: unknown = {}): void {
        const signal = {
          kind: 'project',
          type,
          data,
          envelope: {},
        } as unknown as ProjectSignal
        for (const listener of [...(listeners.get('projectSignal') ?? [])]) {
          listener(signal)
        }
      },
    }

    const releaseUploads = bindUploads(
      connection as unknown as HilosConnection,
      actions as unknown as ActionLifecycle,
      createSignal<number | null>(1),
    )
    const flow = createHilosProfilePhotoFlow(
      {
        connection: connection as unknown as HilosConnection,
        actions: actions as unknown as ActionLifecycle,
        scopes: new ScopeManager(),
      },
      createSignal<string | null>(null),
    )

    try {
      connection.signal(SIGNAL_TYPE_PAGE_RESPONSE)

      flow.open()
      await flow.pick(new File(['a'], 'first.png', { type: 'image/png' }))
      await flow.save()

      expect(pending).toHaveLength(1)
      expect(pending[0]).toMatchObject({
        action: UPLOAD_ACTION_INIT,
        data: { target: HILOS_PROFILE_PHOTO_UPLOAD_TARGET },
      })
      const firstUploadId = (pending[0]?.data as { clientUploadId: string })
        .clientUploadId

      connection.signal(SIGNAL_UPLOAD_STATE, {
        clientUploadId: firstUploadId,
        phase: UPLOAD_PHASE_UPLOADING,
        receivedBytes: 1,
      })

      flow.close()

      expect(hilosUploads.get()).toEqual([])
      expect(pending).toHaveLength(2)
      expect(pending[1]).toMatchObject({
        action: UPLOAD_ACTION_CANCEL,
        data: { clientUploadId: firstUploadId },
      })

      pending[1]?.reject(
        new ActionError(UPLOAD_ACTION_CANCEL, 'fail', 'Cancel refused.'),
      )
      await Promise.resolve()
      await Promise.resolve()

      connection.state('reconnecting')
      connection.signal(SIGNAL_TYPE_PAGE_RESPONSE)

      expect(pending).toHaveLength(2)
      expect(hilosUploads.get()).toEqual([])

      flow.open()
      await flow.pick(new File(['b'], 'second.png', { type: 'image/png' }))
      await flow.save()

      expect(pending).toHaveLength(3)
      expect(pending[2]).toMatchObject({
        action: UPLOAD_ACTION_INIT,
        data: { target: HILOS_PROFILE_PHOTO_UPLOAD_TARGET },
      })
      const secondUploadId = (pending[2]?.data as { clientUploadId: string })
        .clientUploadId
      expect(secondUploadId).not.toBe(firstUploadId)
      expect(hilosUploads.get()).toMatchObject([
        {
          clientUploadId: secondUploadId,
          target: HILOS_PROFILE_PHOTO_UPLOAD_TARGET,
        },
      ])
    } finally {
      flow.dispose()
      releaseUploads()
      uploadMockState.useReal = false
    }
  })
})
