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
import { turnThePage } from '../routing/turnThePage.js'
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

vi.mock('../../src/profile/photoPick.js', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../../src/profile/photoPick.js')>()),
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

/**
 * Hold the reply of the next removal until the test gives it.
 *
 * @param dispatch The fixture's recorded dispatch.
 */
function holdRemoval(dispatch: ReturnType<typeof setup>['dispatch']) {
  let accept!: (value: object) => void
  let refuse!: (error: ActionError) => void
  dispatch.mockImplementationOnce(() => ({
    done: new Promise<object>((resolve, reject) => {
      accept = resolve
      refuse = reject
    }),
  }))
  return {
    async accept(): Promise<void> {
      accept({})
      await repliesHeard()
    },
    async refuse(error: ActionError): Promise<void> {
      refuse(error)
      await repliesHeard()
    },
  }
}

/** Let the flow hear a reply already given. */
function repliesHeard(): Promise<void> {
  return new Promise((settle) => setTimeout(settle, 0))
}

/** The toasts on screen, by what the person reads. */
function toasted() {
  return hilosToasts.toasts.get().map(({ message, severity, repeats }) => ({
    message,
    severity,
    repeats,
  }))
}

const REMOVAL_REFUSED = new ActionError(
  PROFILE_PHOTO_REMOVE_ACTION,
  'fail',
  'Photos cannot be checked right now.',
)
const REMOVAL_CUT_OFF = new ActionError(
  PROFILE_PHOTO_REMOVE_ACTION,
  'disconnected',
  'Socket closed',
)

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
      flow.askRemove()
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

  it('asks before removing and sends nothing until the question is confirmed', async () => {
    const { flow, dispatch } = setup('/_hilos/file?id=1')
    flow.open()
    await flow.remove()
    expect(flow.step.get()).toBe('current')
    expect(flow.removeAvailable.get()).toBe(false)

    flow.askRemove()

    expect(flow.step.get()).toBe('remove')
    expect(flow.busy.get()).toBe(false)
    expect(flow.removeAvailable.get()).toBe(true)
    expect(flow.removeNotice.get()).toBeNull()
    expect(dispatch).not.toHaveBeenCalled()
    flow.dispose()
  })

  it('asks nothing while there is no photo, while the photo is checked and while a picture is opened', () => {
    const { flow, photo, emit } = setup()
    const check = (checking: boolean): void =>
      emit('projectSignal', {
        type: SIGNAL_MODERATION_CHECK,
        data: { kind: PROFILE_PHOTO_KIND, checking },
      })
    flow.open()
    flow.askRemove()
    expect(flow.step.get()).toBe('pick')
    flow.close()

    photo.set('/_hilos/file?id=1')
    flow.open()
    check(true)
    flow.askRemove()
    expect(flow.step.get()).toBe('current')
    check(false)
    vi.mocked(openHilosPhoto).mockReturnValueOnce(new Promise(() => {}))
    void flow.pick(new File(['a'], 'photo.png', { type: 'image/png' }))
    expect(flow.busy.get()).toBe(true)
    flow.askRemove()
    expect(flow.step.get()).toBe('current')
    flow.dispose()
  })

  it('drops the refusal of an earlier pick when it asks', async () => {
    const { flow } = setup('/_hilos/file?id=1')
    vi.mocked(openHilosPhoto).mockRejectedValueOnce(new Error('unreadable'))
    flow.open()
    await flow.pick(new File(['a'], 'notes.txt'))
    expect(flow.refusal.get()).toBe(HILOS_PROFILE_PHOTO_COPY.unreadable)

    flow.askRemove()

    expect(flow.step.get()).toBe('remove')
    expect(flow.refusal.get()).toBeNull()
    flow.dispose()
  })

  it('closes on the success of its removal and does not wait for the session echo', async () => {
    const { flow, dispatch } = setup('/_hilos/file?id=1')
    const reply = holdRemoval(dispatch)
    flow.open()
    flow.askRemove()
    void flow.remove()
    expect(dispatch).toHaveBeenCalledExactlyOnceWith(
      PROFILE_PHOTO_REMOVE_ACTION,
      {},
    )
    expect(flow.busy.get()).toBe(true)
    expect(flow.voice.get()).toBe('')

    await reply.accept()

    expect(flow.photo.get()).toBe('/_hilos/file?id=1')
    expect(flow.step.get()).toBe('closed')
    expect(flow.busy.get()).toBe(false)
    expect(flow.voice.get()).toBe(HILOS_PROFILE_PHOTO_COPY.removed)
    flow.dispose()
  })

  it('says nothing of the echo of its own removal that comes before the success', async () => {
    const { flow, photo, dispatch } = setup('/_hilos/file?id=1')
    const reply = holdRemoval(dispatch)
    flow.open()
    flow.askRemove()
    void flow.remove()

    photo.set(null)

    expect(flow.step.get()).toBe('remove')
    expect(flow.busy.get()).toBe(true)
    expect(flow.removeNotice.get()).toBeNull()
    expect(flow.removeAvailable.get()).toBe(true)
    expect(flow.voice.get()).toBe('')

    await reply.accept()
    expect(flow.step.get()).toBe('closed')
    expect(flow.voice.get()).toBe(HILOS_PROFILE_PHOTO_COPY.removed)
    flow.dispose()
  })

  it('leaves the question for the photo without sending anything, and the refusal goes with it', async () => {
    const { flow, dispatch } = setup('/_hilos/file?id=1')
    const reply = holdRemoval(dispatch)
    flow.open()
    flow.askRemove()
    void flow.remove()
    flow.cancelRemove()
    expect(flow.step.get()).toBe('remove')
    await reply.refuse(REMOVAL_REFUSED)
    expect(flow.refusal.get()).toBe(REMOVAL_REFUSED.message)

    flow.cancelRemove()

    expect(flow.step.get()).toBe('current')
    expect(flow.refusal.get()).toBeNull()
    expect(flow.removeAvailable.get()).toBe(false)
    expect(dispatch).toHaveBeenCalledOnce()
    flow.dispose()
  })

  it('leaves the question for the picker once the photo is gone', () => {
    const { flow, photo, dispatch } = setup('/_hilos/file?id=1')
    flow.open()
    flow.askRemove()
    photo.set(null)
    expect(flow.step.get()).toBe('remove')

    flow.cancelRemove()

    expect(flow.step.get()).toBe('pick')
    expect(flow.removeNotice.get()).toBeNull()
    expect(dispatch).not.toHaveBeenCalled()
    flow.dispose()
  })

  it('turns the confirmation off when the photo goes away under the question', async () => {
    const { flow, photo, dispatch } = setup('/_hilos/file?id=1')
    flow.open()
    flow.askRemove()
    photo.set(null)

    expect(flow.removeAvailable.get()).toBe(false)
    expect(flow.removeNotice.get()).toEqual({
      kind: 'deleted',
      text: 'Your photo has already been removed.',
    })
    await flow.remove()
    expect(dispatch).not.toHaveBeenCalled()
    expect(flow.busy.get()).toBe(false)
    flow.dispose()
  })

  it('watches the question in a window opened on a photo that landed while it was closed', async () => {
    const { flow, photo, dispatch } = setup('/_hilos/file?id=1')
    flow.open()
    await submitPhotoUpload(flow)
    await vi.waitFor(() =>
      expect(dispatch).toHaveBeenCalledWith(PROFILE_PHOTO_SET_ACTION, {
        clientUploadId: 'upload-1',
      }),
    )
    flow.close()
    photo.set('/_hilos/file?id=2')
    flow.open()
    expect(flow.step.get()).toBe('current')

    flow.askRemove()
    photo.set(null)

    expect(flow.removeAvailable.get()).toBe(false)
    expect(flow.removeNotice.get()).toEqual({
      kind: 'deleted',
      text: 'Your photo has already been removed.',
    })
    expect(flow.step.get()).toBe('remove')
    flow.dispose()
  })

  it('keeps the confirmation off once the photo changed under the question, and says gone over changed', async () => {
    const { flow, photo, dispatch } = setup('/_hilos/file?id=1')
    const changed = {
      kind: 'conflict',
      text: 'Your photo changed. Cancel and confirm again.',
    }
    flow.open()
    flow.askRemove()
    photo.set('/_hilos/file?id=2')
    expect(flow.removeAvailable.get()).toBe(false)
    expect(flow.removeNotice.get()).toEqual(changed)
    await flow.remove()
    expect(dispatch).not.toHaveBeenCalled()

    photo.set('/_hilos/file?id=1')
    expect(flow.removeAvailable.get()).toBe(false)
    expect(flow.removeNotice.get()).toEqual(changed)

    photo.set(null)
    expect(flow.removeNotice.get()?.kind).toBe('deleted')
    photo.set('/_hilos/file?id=2')
    expect(flow.removeNotice.get()?.kind).toBe('deleted')

    flow.cancelRemove()
    flow.askRemove()
    expect(flow.removeAvailable.get()).toBe(true)
    expect(flow.removeNotice.get()).toBeNull()
    flow.dispose()
  })

  it('closes the question when the page turns, and opens again on the photo', () => {
    const { flow, dispatch } = setup('/_hilos/file?id=1')
    flow.open()
    flow.askRemove()

    turnThePage()

    expect(flow.step.get()).toBe('closed')
    expect(flow.voice.get()).toBe('')
    expect(dispatch).not.toHaveBeenCalled()
    flow.cancelRemove()
    expect(flow.step.get()).toBe('closed')
    flow.open()
    expect(flow.step.get()).toBe('current')
    flow.askRemove()
    expect(flow.step.get()).toBe('remove')
    turnThePage()
    expect(flow.step.get()).toBe('closed')
    flow.dispose()
  })

  it('closes a removal in flight when the page turns, and its success says nothing', async () => {
    const { flow, dispatch } = setup('/_hilos/file?id=1')
    const reply = holdRemoval(dispatch)
    flow.open()
    flow.askRemove()
    void flow.remove()

    turnThePage()

    expect(flow.step.get()).toBe('closed')
    expect(flow.busy.get()).toBe(false)
    await reply.accept()
    expect(flow.step.get()).toBe('closed')
    expect(flow.voice.get()).toBe('')
    expect(hilosToasts.toasts.get()).toEqual([])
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

  it.each([
    ['refused', REMOVAL_REFUSED, 'Photos cannot be checked right now.'],
    ['cut off', REMOVAL_CUT_OFF, 'Could not reach the server.'],
  ] as const)(
    'shows a removal %s while its window is open on the question, not in a toast',
    async (_case, error, words) => {
      const { flow, dispatch } = setup('/_hilos/file?id=1')
      const reply = holdRemoval(dispatch)
      flow.open()
      flow.askRemove()
      void flow.remove()
      await reply.refuse(error)

      expect(flow.step.get()).toBe('remove')
      expect(flow.refusal.get()).toBe(words)
      expect(flow.busy.get()).toBe(false)
      expect(flow.removeAvailable.get()).toBe(true)
      expect(hilosToasts.toasts.get()).toEqual([])

      const again = holdRemoval(dispatch)
      void flow.remove()
      expect(dispatch).toHaveBeenCalledTimes(2)
      expect(flow.refusal.get()).toBeNull()
      await again.accept()
      expect(flow.step.get()).toBe('closed')
      flow.dispose()
    },
  )

  it('watches the photo again after a refusal', async () => {
    const { flow, photo, dispatch } = setup('/_hilos/file?id=1')
    const reply = holdRemoval(dispatch)
    flow.open()
    flow.askRemove()
    void flow.remove()
    photo.set('/_hilos/file?id=2')
    expect(flow.removeNotice.get()).toBeNull()

    await reply.refuse(REMOVAL_REFUSED)

    expect(flow.removeAvailable.get()).toBe(false)
    expect(flow.removeNotice.get()?.kind).toBe('conflict')
    expect(flow.refusal.get()).toBe(REMOVAL_REFUSED.message)
    flow.dispose()
  })

  it.each([
    ['refused before it reopens', REMOVAL_REFUSED, 'after'],
    ['refused after it reopens', REMOVAL_REFUSED, 'before'],
    ['cut off', REMOVAL_CUT_OFF, 'after'],
  ] as const)(
    'toasts the removal of a closed window, %s, with the words of its plate, and leaves the reopened window alone (HIL-2657)',
    async (_case, error, reopen) => {
      const words =
        error.outcome === 'fail'
          ? error.message
          : HILOS_PROFILE_PHOTO_COPY.unreached
      const { flow, dispatch } = setup('/_hilos/file?id=1')
      const reply = holdRemoval(dispatch)
      flow.open()
      flow.askRemove()
      void flow.remove()
      expect(dispatch).toHaveBeenCalledWith(PROFILE_PHOTO_REMOVE_ACTION, {})
      flow.close()
      if (reopen === 'before') {
        flow.open()
        expect(flow.busy.get()).toBe(false)
        flow.askRemove()
      }

      await reply.refuse(error)
      expect(toasted()).toEqual([
        { message: words, severity: 'error', repeats: 1 },
      ])
      if (reopen === 'after') {
        flow.open()
        flow.askRemove()
      }

      expect(flow.step.get()).toBe('remove')
      expect(flow.refusal.get()).toBeNull()
      expect(flow.busy.get()).toBe(false)
      expect(flow.removeAvailable.get()).toBe(true)
      expect(hilosToasts.toasts.get()).toHaveLength(1)
      flow.dispose()
    },
  )

  it('keeps a window opened since its removal was sent when the late success comes', async () => {
    const { flow, dispatch } = setup('/_hilos/file?id=1')
    const reply = holdRemoval(dispatch)
    flow.open()
    flow.askRemove()
    void flow.remove()
    flow.close()
    flow.open()
    flow.askRemove()

    await reply.accept()

    expect(flow.step.get()).toBe('remove')
    expect(flow.busy.get()).toBe(false)
    expect(flow.voice.get()).toBe('')
    expect(hilosToasts.toasts.get()).toEqual([])
    flow.dispose()
  })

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
