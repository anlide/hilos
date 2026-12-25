import {
  createHilosRowDelete,
  type HilosRowDeleteNotice,
} from '../conflict/rowDelete.js'
import { hilosSignalRowEditSource } from '../conflict/rowEditSession.js'
import { ActionErrorStore } from '../connection/ActionErrorStore.js'
import { ActionError } from '../connection/actionLifecycle.js'
import { formatInitials } from '../format/initials.js'
import {
  moderationCheckSchema,
  PROFILE_PHOTO_KIND,
  SIGNAL_MODERATION_CHECK,
} from '../moderation/moderationProtocol.js'
import { sessionUserName } from '../session/sessionScope.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
  type Unsubscribe,
} from '../state/signal.js'
import { hilosToasts } from '../state/toasts.js'
import {
  discardUploads,
  hilosUploads,
  uploadFile,
} from '../uploads/hilosUploads.js'
import {
  UPLOAD_PHASE_COMPLETE,
  UPLOAD_PHASE_FAILED,
} from '../uploads/uploadProtocol.js'
import {
  clampHilosPhotoCrop,
  hilosPhotoSourceSquare,
  moveHilosPhotoCrop,
  type HilosPhotoCrop,
  type HilosPhotoSourceSquare,
} from './photoCrop.js'
import {
  HilosPhotoPickError,
  openHilosPhoto,
  renderHilosPhotoSquare,
} from './photoPick.js'
import { type HilosProfilePageContext } from './profileRoot.js'

/** Framework upload target for a person's cropped JPEG. */
export const HILOS_PROFILE_PHOTO_UPLOAD_TARGET = 'hilos_profile_photo'
/** Tracked action to set the acting person's photo. */
export const PROFILE_PHOTO_SET_ACTION = 'hilos_profile_photo_set'
/** Tracked action to remove the acting person's photo. */
export const PROFILE_PHOTO_REMOVE_ACTION = 'hilos_profile_photo_remove'
/**
 * Framework signal schemas understood by the profile photo flow: the shared moderation check
 * frame, of which the flow reads the photo kind alone.
 */
export const PROFILE_PHOTO_SIGNAL_SCHEMAS = {
  [SIGNAL_MODERATION_CHECK]: moderationCheckSchema,
}

/**
 * The window's visible tiles. Checking stays over the crop tile; `remove` is
 * the question asked before the photo is removed.
 */
export type HilosProfilePhotoStep =
  'closed' | 'pick' | 'crop' | 'current' | 'remove'

/** A bitmap and the square that both preview and export draw. */
export interface HilosProfilePhotoPreview {
  readonly bitmap: ImageBitmap
  readonly square: HilosPhotoSourceSquare
}

/** One profile photo window over the current person's live photo. */
export interface HilosProfilePhotoFlow {
  readonly step: ReadonlySignal<HilosProfilePhotoStep>
  readonly photo: ReadonlySignal<string | null>
  readonly name: ReadonlySignal<string>
  readonly initials: ReadonlySignal<string>
  readonly preview: ReadonlySignal<HilosProfilePhotoPreview | null>
  readonly crop: ReadonlySignal<HilosPhotoCrop>
  readonly zoom: ReadonlySignal<number>
  readonly busy: ReadonlySignal<boolean>
  readonly checking: ReadonlySignal<boolean>
  readonly refusal: ReadonlySignal<string | null>
  readonly voice: ReadonlySignal<string>
  /**
   * Whether the photo the question was asked about can still be removed: the
   * confirm button's look. It stays true while the removal is in flight.
   */
  readonly removeAvailable: ReadonlySignal<boolean>
  /** Why the confirm button is off, or null while there is nothing to say. */
  readonly removeNotice: ReadonlySignal<HilosRowDeleteNotice | null>
  open(): void
  /** @param file First selected or dropped picture. */
  pick(file: File): Promise<void>
  /** @param zoom Slider magnification. */
  setZoom(zoom: number): void
  /**
   * @param dxPx Picture movement right in preview pixels.
   * @param dyPx Picture movement down in preview pixels.
   * @param viewSidePx Preview diameter in pixels.
   */
  move(dxPx: number, dyPx: number, viewSidePx: number): void
  save(): Promise<void>
  /** Ask before removing the photo shown now; sends nothing. */
  askRemove(): void
  /** Leave the question for the step of the photo as it is now; sends nothing. */
  cancelRemove(): void
  /** Confirm the question: send the removal. */
  remove(): Promise<void>
  close(): void
  dispose(): void
}

/** The approved words of the profile photo window. */
export const HILOS_PROFILE_PHOTO_COPY = {
  title: 'Change your photo',
  open: 'Change your photo',
  initialsNow: 'Initials are shown now',
  dropLead: 'Drag a picture here or',
  choose: 'choose one on your device',
  hint: 'JPEG, PNG or WebP, up to 40 MB',
  tooLarge: 'This picture is larger than 40 MB.',
  unreadable:
    'This file cannot be opened as a picture. Choose a JPEG, PNG or WebP.',
  zoom: 'Zoom',
  cropNote: 'The picture is cut to a circle — this is how it will look.',
  position: 'Photo position. Use the arrow keys to move it.',
  save: 'Save',
  cancel: 'Cancel',
  checking: 'Checking your photo…',
  uploadAnother: 'Upload another',
  remove: 'Remove photo',
  removeNote: 'Removing brings your initials back.',
  removeTitle: 'Remove photo',
  removeBody:
    'Your photo will be removed, and your initials will be shown instead.',
  removeConfirm: 'Remove',
  removeGone: 'Your photo has already been removed.',
  removeChanged: 'Your photo changed. Cancel and confirm again.',
  updated: 'Photo updated',
  removed: 'Photo removed',
  unreached: 'Could not reach the server.',
} as const

/**
 * Create the window over the profile's live session photo.
 *
 * A photo already sent stays on its way when the window closes, and the window
 * keeps its crop for the next opening. Its refusal arriving while the window is
 * closed reaches the person as a toast at once; the next opening shows no plate
 * of it.
 *
 * A removal is asked about first, on a step of the same window, and only the
 * confirmation sends it. While the question stands, the photo it was asked about
 * going away or changing turns the confirmation off and says why; the step stays
 * until the person leaves it. The window closes on the success of its own
 * removal and does not wait for the session echo; a refusal stays on the
 * question. A reply whose window has closed since moves nothing in a window
 * opened later, and its refusal reaches the person as a toast.
 *
 * @param context Page connection, scopes and action lifecycle.
 * @param photo The current user's published variant URL, or null.
 */
export function createHilosProfilePhotoFlow(
  context: HilosProfilePageContext,
  photo: ReadonlySignal<string | null>,
): HilosProfilePhotoFlow {
  const step = createSignal<HilosProfilePhotoStep>('closed')
  const crop = createSignal<HilosPhotoCrop>({ zoom: 1, centerX: 0, centerY: 0 })
  const bitmap = createSignal<ImageBitmap | null>(null)
  const busy = createSignal(false)
  const checking = createSignal(false)
  const refusal = createSignal<string | null>(null)
  const voice = createSignal('')
  const errors = new ActionErrorStore(context.connection)
  const name = sessionUserName(context.scopes)
  const setError = errors.signal(PROFILE_PHOTO_SET_ACTION)
  const preview = computedSignal(() => {
    const image = bitmap.get()
    return image === null
      ? null
      : {
          bitmap: image,
          square: hilosPhotoSourceSquare(image.width, image.height, crop.get()),
        }
  })
  let stops: Unsubscribe[] = []
  let uploadStop: Unsubscribe | null = null
  let uploadId: string | null = null
  let awaiting: 'set' | null = null
  let was: string | null = null
  let round = 0
  let disposed = false
  // The photo the question was asked about: its URL, held and watched by the
  // machine every delete window shares.
  const removal = createHilosRowDelete<string, string>({
    source: hilosSignalRowEditSource(
      computedSignal(() => photo.get() ?? undefined),
    ),
    capture: (url) => url,
    unchanged: (opened, live) => live === opened,
    words: {
      deleted: HILOS_PROFILE_PHOTO_COPY.removeGone,
      changed: HILOS_PROFILE_PHOTO_COPY.removeChanged,
    },
  })

  function forgetUpload(): void {
    uploadStop?.()
    uploadStop = null
    uploadId = null
  }

  function releaseBitmap(): void {
    bitmap.get()?.close()
    bitmap.set(null)
  }

  /**
   * End the photo set on its refusal: in the plate of the open window, or as a
   * toast once the window that sent it has closed.
   *
   * @param reason The words of the refusal.
   */
  function refuseSet(reason: string): void {
    awaiting = null
    busy.set(false)
    checking.set(false)
    if (step.get() === 'closed') {
      hilosToasts.push(reason, { severity: 'error' })
      return
    }
    refusal.set(reason)
    if (bitmap.get() !== null) step.set('crop')
  }

  function finish(message: string): void {
    awaiting = null
    was = null
    voice.set(message)
    close()
  }

  function reconcile(): void {
    if (awaiting === 'set' && photo.get() !== was) {
      finish(HILOS_PROFILE_PHOTO_COPY.updated)
    }
  }

  function listen(): void {
    if (stops.length > 0) return
    removal.start()
    stops = [
      subscribeSignal(photo, () => {
        reconcile()
        if (
          awaiting === null &&
          step.get() === 'current' &&
          photo.get() === null
        ) {
          step.set('pick')
        }
      }),
      context.connection.on('projectSignal', (signal) => {
        if (signal.type !== SIGNAL_MODERATION_CHECK) return
        const parsed = moderationCheckSchema.safeParse(signal.data)
        if (parsed.success && parsed.data.kind === PROFILE_PHOTO_KIND) {
          checking.set(parsed.data.checking)
        }
      }),
      // Every other way out of the question moves the step first, so a machine
      // that closes under it was closed by a page turn.
      subscribeSignal(removal.openState, (asking) => {
        if (!asking && step.get() === 'remove') close()
      }),
    ]
  }

  function close(): void {
    round += 1
    if (uploadId !== null) {
      discardUploads([uploadId])
      forgetUpload()
      awaiting = null
      was = null
    }
    step.set('closed')
    busy.set(false)
    for (const stop of stops) stop()
    stops = []
    removal.dispose()
    if (awaiting === null) releaseBitmap()
  }

  function watchUpload(clientUploadId: string, started: number): void {
    const scan = (): void => {
      if (round !== started || uploadId !== clientUploadId) return
      const upload = hilosUploads
        .get()
        .find((item) => item.clientUploadId === clientUploadId)
      if (!upload) return
      if (upload.phase === UPLOAD_PHASE_FAILED) {
        forgetUpload()
        busy.set(false)
        refusal.set(upload.errorMessage ?? HILOS_PROFILE_PHOTO_COPY.unreached)
        return
      }
      if (upload.phase !== UPLOAD_PHASE_COMPLETE) return
      forgetUpload()
      awaiting = 'set'
      errors.clear(PROFILE_PHOTO_SET_ACTION)
      void context.actions
        .dispatch(PROFILE_PHOTO_SET_ACTION, { clientUploadId })
        .done.catch((error: unknown) => {
          // A window opened again since owns the set it shows as its own.
          if (
            round !== started &&
            (step.get() !== 'closed' || awaiting !== 'set')
          )
            return
          refuseSet(
            error instanceof ActionError && error.outcome === 'fail'
              ? error.message
              : HILOS_PROFILE_PHOTO_COPY.unreached,
          )
        })
    }
    uploadStop = subscribeSignal(hilosUploads, scan)
    scan()
  }

  // Heard for the flow's whole life, not only while the window is open: a photo
  // already sent stays on its way after the window closes.
  const stopSetRefusal = subscribeSignal(setError, (reason) => {
    if (reason !== null && awaiting === 'set') refuseSet(reason)
  })

  return {
    step,
    photo,
    name,
    initials: computedSignal(() => formatInitials(name.get())),
    preview,
    crop,
    zoom: computedSignal(() => crop.get().zoom),
    busy,
    checking,
    refusal,
    voice,
    removeAvailable: removal.submitAvailable,
    removeNotice: removal.notice,
    open() {
      if (disposed || step.get() !== 'closed') return
      voice.set('')
      reconcile()
      listen()
      if (step.get() !== 'closed') return
      refusal.set(null)
      step.set(
        bitmap.get() !== null
          ? 'crop'
          : photo.get() === null
            ? 'pick'
            : 'current',
      )
      busy.set(awaiting !== null)
    },
    async pick(file) {
      if (disposed || step.get() === 'closed' || busy.get() || checking.get())
        return
      const started = round
      busy.set(true)
      refusal.set(null)
      try {
        const image = await openHilosPhoto(file)
        if (round !== started) {
          image.close()
          return
        }
        releaseBitmap()
        bitmap.set(image)
        crop.set({
          zoom: 1,
          centerX: image.width / 2,
          centerY: image.height / 2,
        })
        step.set('crop')
      } catch (error) {
        if (round !== started) return
        refusal.set(
          error instanceof HilosPhotoPickError && error.failure === 'tooLarge'
            ? HILOS_PROFILE_PHOTO_COPY.tooLarge
            : HILOS_PROFILE_PHOTO_COPY.unreadable,
        )
      } finally {
        if (round === started) busy.set(false)
      }
    },
    setZoom(zoom) {
      const image = bitmap.get()
      if (image === null || step.get() !== 'crop') return
      crop.set(
        clampHilosPhotoCrop(image.width, image.height, { ...crop.get(), zoom }),
      )
    },
    move(dxPx, dyPx, viewSidePx) {
      const image = bitmap.get()
      if (image === null || step.get() !== 'crop') return
      crop.set(
        moveHilosPhotoCrop(
          image.width,
          image.height,
          crop.get(),
          dxPx,
          dyPx,
          viewSidePx,
        ),
      )
    },
    async save() {
      const image = bitmap.get()
      const square = preview.get()?.square
      if (
        image === null ||
        square === undefined ||
        step.get() !== 'crop' ||
        busy.get() ||
        checking.get()
      )
        return
      const started = round
      was = photo.get()
      busy.set(true)
      refusal.set(null)
      try {
        const blob = await renderHilosPhotoSquare(image, square)
        if (round !== started) return
        uploadId = uploadFile(
          HILOS_PROFILE_PHOTO_UPLOAD_TARGET,
          new File([blob], 'photo.jpg', { type: 'image/jpeg' }),
        )
        watchUpload(uploadId, started)
      } catch (error) {
        if (round !== started) return
        busy.set(false)
        refusal.set(
          error instanceof HilosPhotoPickError
            ? HILOS_PROFILE_PHOTO_COPY.unreadable
            : HILOS_PROFILE_PHOTO_COPY.unreached,
        )
      }
    },
    askRemove() {
      if (
        step.get() !== 'current' ||
        busy.get() ||
        checking.get() ||
        !removal.open()
      )
        return
      refusal.set(null)
      step.set('remove')
    },
    cancelRemove() {
      if (step.get() !== 'remove' || removal.saving.get()) return
      refusal.set(null)
      step.set(photo.get() === null ? 'pick' : 'current')
      removal.close()
    },
    async remove() {
      if (step.get() !== 'remove' || !removal.canSubmit.get()) return
      const started = round
      busy.set(true)
      refusal.set(null)
      try {
        await removal.submit(
          () => context.actions.dispatch(PROFILE_PHOTO_REMOVE_ACTION, {}),
          async (handle) => {
            await handle.done
            if (round === started) finish(HILOS_PROFILE_PHOTO_COPY.removed)
            return true
          },
        )
      } catch (error) {
        const reason =
          error instanceof ActionError && error.outcome === 'fail'
            ? error.message
            : HILOS_PROFILE_PHOTO_COPY.unreached
        if (round !== started) {
          // The window that sent it has closed: the refusal is told as a toast.
          hilosToasts.push(reason, { severity: 'error' })
          return
        }
        busy.set(false)
        refusal.set(reason)
      }
    },
    close,
    dispose() {
      if (disposed) return
      close()
      releaseBitmap()
      stopSetRefusal()
      errors.dispose()
      disposed = true
    },
  }
}
