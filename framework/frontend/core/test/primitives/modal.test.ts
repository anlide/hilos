import { afterEach, describe, expect, it } from 'vitest'

import {
  createModalController,
  type ModalController,
} from '../../src/primitives/modal.js'
import { type HilosPageTurnReason } from '../../src/routing/pageTurn.js'
import { turnThePage } from '../routing/turnThePage.js'

/** Close-guard flags; the getters read them live, so a test may flip them. */
interface Flags {
  confirmOnClose?: boolean
  closeOnEsc?: boolean
  closeOnBackdrop?: boolean
  busy?: boolean
  interactionBlocked?: boolean
  closeOnPageTurn?: (reason: HilosPageTurnReason) => boolean
}

const opened: ModalController[] = []

afterEach(() => {
  for (const modal of opened.splice(0)) modal.release()
})

function setup(flags: Flags = {}) {
  let closed = 0
  const modal = createModalController({
    confirmOnClose: () => flags.confirmOnClose ?? false,
    closeOnEsc: () => flags.closeOnEsc ?? true,
    closeOnBackdrop: () => flags.closeOnBackdrop ?? true,
    busy: () => flags.busy ?? false,
    interactionBlocked: () => flags.interactionBlocked ?? false,
    ...(flags.closeOnPageTurn === undefined
      ? {}
      : { closeOnPageTurn: flags.closeOnPageTurn }),
    onClose: () => {
      closed += 1
    },
  })
  opened.push(modal)

  return { modal, closed: () => closed }
}

/** Every user close gesture either independent guard suppresses. */
const closeGestures: ReadonlyArray<
  readonly [string, (modal: ModalController) => void]
> = [
  ['requestClose', (modal) => modal.requestClose()],
  ['onEsc', (modal) => modal.onEsc()],
  ['onBackdrop', (modal) => modal.onBackdrop()],
  ['discard', (modal) => modal.discard()],
]

/** The gestures that raise the confirm step over a dirty draft. */
const confirmGestures = closeGestures.filter(([name]) => name !== 'discard')

const userGestures: typeof closeGestures = [
  ...closeGestures,
  ['keepEditing', (modal) => modal.keepEditing()],
]

const blockingReasons: ReadonlyArray<readonly [string, Flags]> = [
  ['busy', { busy: true }],
  ['interactionBlocked', { interactionBlocked: true }],
  ['both', { busy: true, interactionBlocked: true }],
]

describe('createModalController', () => {
  it('closes immediately when not guarding', () => {
    const { modal, closed } = setup()
    modal.requestClose()
    expect(modal.confirmVisible.get()).toBe(false)
    expect(closed()).toBe(1)
  })

  it('raises the confirm step instead of closing when guarding', () => {
    const { modal, closed } = setup({ confirmOnClose: true })
    modal.requestClose()
    expect(modal.confirmVisible.get()).toBe(true)
    expect(closed()).toBe(0)
  })

  it('discards: leaves the confirm step and closes', () => {
    const { modal, closed } = setup({ confirmOnClose: true })
    modal.requestClose()
    modal.discard()
    expect(modal.confirmVisible.get()).toBe(false)
    expect(closed()).toBe(1)
  })

  it('keeps editing: leaves the confirm step without closing', () => {
    const { modal, closed } = setup({ confirmOnClose: true })
    modal.requestClose()
    modal.keepEditing()
    expect(modal.confirmVisible.get()).toBe(false)
    expect(closed()).toBe(0)
  })

  it('Escape backs out of the confirm step before it closes', () => {
    const { modal, closed } = setup({ confirmOnClose: true })
    modal.requestClose()
    modal.onEsc()
    expect(modal.confirmVisible.get()).toBe(false)
    expect(closed()).toBe(0)
  })

  it('Escape closes when allowed and not guarding', () => {
    const { modal, closed } = setup()
    modal.onEsc()
    expect(closed()).toBe(1)
  })

  it('Escape does nothing when closeOnEsc is false', () => {
    const { modal, closed } = setup({ closeOnEsc: false })
    modal.onEsc()
    expect(closed()).toBe(0)
  })

  it('a backdrop click closes when allowed', () => {
    const { modal, closed } = setup()
    modal.onBackdrop()
    expect(closed()).toBe(1)
  })

  it('a backdrop click is ignored when closeOnBackdrop is false', () => {
    const { modal, closed } = setup({ closeOnBackdrop: false })
    modal.onBackdrop()
    expect(closed()).toBe(0)
  })

  it('a backdrop click is ignored while the confirm step is open', () => {
    const { modal, closed } = setup({ confirmOnClose: true })
    modal.requestClose()
    modal.onBackdrop()
    expect(modal.confirmVisible.get()).toBe(true)
    expect(closed()).toBe(0)
  })

  it('reset clears the confirm step', () => {
    const { modal } = setup({ confirmOnClose: true })
    modal.requestClose()
    modal.reset()
    expect(modal.confirmVisible.get()).toBe(false)
  })

  it('release clears the confirm step', () => {
    const { modal } = setup({ confirmOnClose: true })
    modal.reset()
    modal.requestClose()
    modal.release()
    expect(modal.confirmVisible.get()).toBe(false)
  })

  describe('a page turn', () => {
    it('closes the open dialog past busy, the interaction block and the confirm step', () => {
      const flags: Flags = { confirmOnClose: true }
      const { modal, closed } = setup(flags)
      modal.reset()
      modal.requestClose()
      expect(modal.confirmVisible.get()).toBe(true)
      flags.busy = true
      flags.interactionBlocked = true

      turnThePage()

      expect(closed()).toBe(1)
      expect(modal.confirmVisible.get()).toBe(false)
    })

    it('closes nothing before the dialog opens or after it is released', () => {
      const { modal, closed } = setup()
      turnThePage()
      modal.reset()
      modal.release()
      turnThePage()

      expect(closed()).toBe(0)
    })

    it('closes once, and closes again only after the dialog reopens', () => {
      const { modal, closed } = setup()
      modal.reset()
      turnThePage()
      turnThePage()
      expect(closed()).toBe(1)

      modal.reset()
      turnThePage()
      expect(closed()).toBe(2)
    })

    it('keeps the dialog for a reason it refuses and closes on the next it accepts', () => {
      const reasons: HilosPageTurnReason[] = []
      const { modal, closed } = setup({
        closeOnPageTurn: (reason) => {
          reasons.push(reason)

          return reason !== 'leave'
        },
      })
      modal.reset()

      turnThePage('leave')
      expect(closed()).toBe(0)
      turnThePage('session')
      expect(closed()).toBe(1)
      expect(reasons).toEqual(['leave', 'session'])
    })
  })

  it('is idle and interactive when neither optional guard is given', () => {
    let closed = 0
    const modal = createModalController({
      onClose: () => {
        closed += 1
      },
    })
    modal.requestClose()
    expect(closed).toBe(1)
  })

  describe.each(closeGestures)('%s and busy', (_name, gesture) => {
    it('does not close while busy and closes again once idle', () => {
      const flags: Flags = { closeOnEsc: true, closeOnBackdrop: true }
      const { modal, closed } = setup(flags)
      flags.busy = true
      gesture(modal)
      expect(closed()).toBe(0)
      expect(modal.confirmVisible.get()).toBe(false)
      flags.busy = false
      expect(closed()).toBe(0)
      gesture(modal)
      expect(closed()).toBe(1)
    })

    it('keeps an open confirm step while busy', () => {
      const flags: Flags = { confirmOnClose: true }
      const { modal, closed } = setup(flags)
      modal.requestClose()
      flags.busy = true
      gesture(modal)
      expect(modal.confirmVisible.get()).toBe(true)
      expect(closed()).toBe(0)
    })
  })

  describe.each(confirmGestures)('%s, dirty and busy', (_name, gesture) => {
    it('raises no confirm step while busy and raises it once idle', () => {
      const flags: Flags = { confirmOnClose: true, busy: true }
      const { modal, closed } = setup(flags)
      gesture(modal)
      expect(modal.confirmVisible.get()).toBe(false)
      flags.busy = false
      expect(modal.confirmVisible.get()).toBe(false)
      gesture(modal)
      expect(modal.confirmVisible.get()).toBe(true)
      expect(closed()).toBe(0)
    })
  })

  it('discards once idle after a confirm step kept through busy', () => {
    const flags: Flags = { confirmOnClose: true }
    const { modal, closed } = setup(flags)
    modal.requestClose()
    flags.busy = true
    modal.discard()
    flags.busy = false
    modal.discard()
    expect(modal.confirmVisible.get()).toBe(false)
    expect(closed()).toBe(1)
  })

  it('keeps the confirm step while busy but still allows an internal reset', () => {
    const flags: Flags = { confirmOnClose: true }
    const { modal, closed } = setup(flags)
    modal.requestClose()
    flags.busy = true
    modal.keepEditing()
    expect(modal.confirmVisible.get()).toBe(true)
    modal.reset()
    expect(modal.confirmVisible.get()).toBe(false)
    expect(closed()).toBe(0)
  })

  it('keeps closeOnEsc false in force after busy clears', () => {
    const flags: Flags = { closeOnEsc: false, busy: true }
    const { modal, closed } = setup(flags)
    modal.onEsc()
    flags.busy = false
    modal.onEsc()
    expect(closed()).toBe(0)
  })

  it('keeps closeOnBackdrop false in force after busy clears', () => {
    const flags: Flags = { closeOnBackdrop: false, busy: true }
    const { modal, closed } = setup(flags)
    modal.onBackdrop()
    flags.busy = false
    modal.onBackdrop()
    expect(closed()).toBe(0)
  })

  describe.each(blockingReasons)(
    '%s blocks interaction',
    (_reason, blockers) => {
      it.each(closeGestures)(
        '%s closes only after an explicit new gesture',
        (_name, gesture) => {
          const flags: Flags = { ...blockers }
          const { modal, closed } = setup(flags)
          gesture(modal)
          expect(closed()).toBe(0)
          expect(modal.confirmVisible.get()).toBe(false)
          flags.busy = false
          flags.interactionBlocked = false
          expect(closed()).toBe(0)
          expect(modal.confirmVisible.get()).toBe(false)
          gesture(modal)
          expect(closed()).toBe(1)
        },
      )

      it.each(confirmGestures)(
        '%s raises no confirm step and never replays',
        (_name, gesture) => {
          const flags: Flags = { confirmOnClose: true, ...blockers }
          const { modal, closed } = setup(flags)
          gesture(modal)
          expect(modal.confirmVisible.get()).toBe(false)
          flags.busy = false
          flags.interactionBlocked = false
          expect(modal.confirmVisible.get()).toBe(false)
          expect(closed()).toBe(0)
          gesture(modal)
          expect(modal.confirmVisible.get()).toBe(true)
          expect(closed()).toBe(0)
        },
      )

      it.each(userGestures)(
        '%s preserves an already open confirm step',
        (_name, gesture) => {
          const flags: Flags = { confirmOnClose: true }
          const { modal, closed } = setup(flags)
          modal.requestClose()
          Object.assign(flags, blockers)
          gesture(modal)
          expect(modal.confirmVisible.get()).toBe(true)
          expect(closed()).toBe(0)
          flags.busy = false
          flags.interactionBlocked = false
          expect(modal.confirmVisible.get()).toBe(true)
          expect(closed()).toBe(0)
          modal.keepEditing()
          expect(modal.confirmVisible.get()).toBe(false)
          expect(closed()).toBe(0)
        },
      )

      it('allows an owner to close externally and reset before reopening', () => {
        const flags: Flags = {}
        let open = true
        const onClose = () => {
          open = false
        }
        const modal = createModalController({
          confirmOnClose: () => true,
          busy: () => flags.busy ?? false,
          interactionBlocked: () => flags.interactionBlocked ?? false,
          onClose,
        })
        modal.requestClose()
        expect(modal.confirmVisible.get()).toBe(true)
        Object.assign(flags, blockers)
        onClose()
        expect(open).toBe(false)
        modal.reset()
        expect(modal.confirmVisible.get()).toBe(false)
        open = true
        modal.onEsc()
        expect(open).toBe(true)
        expect(modal.confirmVisible.get()).toBe(false)
      })

      it('preserves the Escape and backdrop preferences when interaction returns', () => {
        const flags: Flags = {
          closeOnEsc: false,
          closeOnBackdrop: false,
          ...blockers,
        }
        const { modal, closed } = setup(flags)
        modal.onEsc()
        modal.onBackdrop()
        flags.busy = false
        flags.interactionBlocked = false
        modal.onEsc()
        modal.onBackdrop()
        expect(closed()).toBe(0)
        expect(modal.confirmVisible.get()).toBe(false)
      })
    },
  )

  describe.each(userGestures)(
    '%s and independent reasons',
    (_name, gesture) => {
      it.each(['busy', 'interactionBlocked'] as const)(
        'stays blocked when only %s clears',
        (cleared) => {
          const flags: Flags = { confirmOnClose: true }
          const { modal, closed } = setup(flags)
          modal.requestClose()
          flags.busy = true
          flags.interactionBlocked = true
          gesture(modal)
          flags[cleared] = false
          gesture(modal)
          expect(modal.confirmVisible.get()).toBe(true)
          expect(closed()).toBe(0)
          flags.busy = false
          flags.interactionBlocked = false
          expect(modal.confirmVisible.get()).toBe(true)
          expect(closed()).toBe(0)
        },
      )
    },
  )
})
