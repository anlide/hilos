// HilosModal — the one home for editing (edit-in-modal is a hard Hilos rule;
// docs/agents/frontend/conflict-resolution.md). A slot-first dialog: the parent
// fills `header` (defaults to the title), the body (children), and `actions`
// (which receives `requestClose` so a footer button closes through the confirm
// guard). The footer exists exactly when `actions` is given or a `copyText` is:
// a dialog with neither gets no footer element — neither buttons nor the
// bordered strip — and there is no default footer to opt out of.
// Busy disables the default body's permanent fieldset and the modal's own Copy
// button. A body with its own submitting LoadingButton uses `body({ busy })`
// instead, keeping that button outside its disabled field groups. The owner
// disables ordinary actions; submitting buttons keep their own loading. The
// core parks a newly disabled focused body field on the dialog and returns to
// that exact available field when busy clears and focus is still on the dialog.
// A missing captured field or a cycle without one keeps the current step's
// initial-focus fallback from dialog/body; an unavailable surviving field or
// another focus choice forbids that return. The trap, layers and scroll lock
// stay live.
// A page change closes an open dialog — the tab left the page, another person
// stands behind the session, or the session was replaced — past busy and the
// confirm step, through `onClose`; `closeOnPageTurn` keeps it for a reason it
// refuses, and the core modal controller decides.
// The shell connection lock is independent of busy: permanent fieldsets cover
// the whole dialog and its confirm layer, including custom content. Core binds
// the real roots without restarting the focus trap or scroll lock.
// The body is what scrolls, always: the dialog is never taller than the window
// (modal-dialog-scrollable), the header and the footer stay put, and a short
// dialog is not changed by it at all. On a narrow screen the dialog becomes a
// sheet at the bottom edge and its buttons a full-width column in markup order,
// the main action last, at the bottom — inside the modal, so no surface that
// opens one is touched.
// The dialog stays narrow by default; `size='wide'` applies Bootstrap's modal-lg
// when the opening surface knows its content is a table or an analysis
// (mockups/components/modal, the Sizes node).
// Copy is the modal's own button: pass `copyText` and it draws one first in the
// footer, because a long technical text almost always has to be carried
// somewhere else, and the rule for showing such a text belongs here rather than
// to every page that has one (rules-and-violations.md, section E).
// Open state is controlled (`open` +
// `onClose`); the dialog portals to <body>, traps Tab focus and returns focus to
// the opener on close, and is keyboard- and ARIA-labelled (a11y ships in v1).
// With confirmOnClose, an Esc/backdrop/close attempt raises a confirm step
// standing as a second layer over the modal — its own backdrop and one step
// narrower (mockups/components/modal, D-106) — learning its depth from the core
// modal stack with its own entry, instead of discarding a dirty draft. The
// confirm-step state machine is the core modal controller and the focus trap /
// scroll lock are core/dom; this view only renders and wires events. Bootstrap
// classes only, save for the Sass declaration of the modal layer. At narrow
// widths bindNarrowScreen selects the bottom-sheet classes. A modal
// opened over a modal learns its depth from the core modal stack by itself, with
// nothing passed by the surface that opens it, and hands the number to the Sass
// layer through `--hilos-modal-depth`: each layer dims everything under it and
// stands one step narrower (mockups/components/modal, the node for a modal over
// a modal).
import {
  useEffect,
  useId,
  useLayoutEffect,
  useMemo,
  useRef,
  useState,
} from 'react'
import { createPortal } from 'react-dom'
import type { CSSProperties, KeyboardEvent, ReactNode } from 'react'
import {
  CONNECTION_INTERACTION_COPY,
  FocusTrap,
  bindInteractionBlock,
  bindNarrowScreen,
  copyToClipboard,
  createModalController,
  enterModalLayer,
  isClipboardAvailable,
  leaveModalLayer,
  lockBodyScroll,
  type FocusPlacement,
  type HilosPageTurnReason,
  type ModalLayerOwner,
  type ScrollLockOwner,
  unlockBodyScroll,
} from '@hilos/core/base'

import { useConnectionInteraction } from './hilosConnectionInteraction.js'
import { HilosModalContext } from './hilosModalContext.js'
import { useSignal } from './useSignal.js'

/**
 * The trap placement the prop maps onto: `'dialog'` when there is nothing to
 * fill, `'marked'` for a mark in this file or in the body another component
 * draws.
 *
 * @param initialFocus The modal's `initialFocus` prop.
 * @returns The placement handed to {@link FocusTrap.activate}.
 */
function trapPlacement(initialFocus: '' | 'dialog' | 'inner'): FocusPlacement {
  return initialFocus === 'dialog' ? 'dialog' : 'marked'
}

/** Props for {@link HilosModal}. */
export interface HilosModalProps {
  /** Whether the dialog is open (controlled). */
  open: boolean
  /** The default header title (overridable via `header`). */
  title?: string
  /**
   * The dialog's accessible name when it shows no title of its own — a surface
   * whose heading changes with the step owns that heading in the body, and the
   * name of the dialog still has to say what it is for. Ignored when `title` is
   * set: a visible title names the dialog already.
   */
  'aria-label'?: string
  /**
   * The id of the node that carries the dialog's name, when that name is
   * written somewhere else — the heading a surface draws in the body. The
   * accessible name is then the very text a sighted person reads, and it
   * follows that text when it changes. Ignored when `title` is set, for the
   * same reason `aria-label` is. Given together with `aria-label`, this wins
   * while the node exists, and `aria-label` stays as the fallback name for a
   * surface that carries no such heading.
   */
  'aria-labelledby'?: string
  /**
   * Where focus lands when the dialog opens. Empty (the default) means a
   * `[data-autofocus]` mark lives in this file; `'dialog'` lands on the
   * dialog itself when there is nothing to fill; `'inner'` means the body
   * is drawn by another component and the mark lives there.
   */
  initialFocus?: '' | 'dialog' | 'inner'
  /**
   * The width the content asks for. Empty keeps the narrow default; `'wide'`
   * applies the mockup's wide size for a table or an analysis. The opening
   * surface owns this choice because it knows what the dialog contains.
   */
  size?: '' | 'wide'
  /** Close on the Escape key (through the confirm guard). Defaults to true. */
  closeOnEsc?: boolean
  /** Close on a backdrop click (through the confirm guard). Defaults to true. */
  closeOnBackdrop?: boolean
  /**
   * Whether a page change of this reason closes the open dialog — the tab left
   * the page, another person stands behind the session, or the session was
   * replaced. Not given, every page change closes it. The close goes past
   * `busy` and the confirm step, and the parent hears it as any other: through
   * `onClose`.
   *
   * @param reason Why the page turned.
   */
  closeOnPageTurn?: (reason: HilosPageTurnReason) => boolean
  /**
   * The dialog's request is in flight: the header close button turns natively
   * disabled, as do Copy and the default body's fields through a permanent
   * fieldset. Custom `body` content owns its field groups; ordinary `actions`
   * buttons use this same flag, while submitting buttons keep their own loading.
   * Neither Escape, a backdrop click, nor the `requestClose` the
   * `actions` slot receives closes the dialog or raises the confirm step.
   * Outranks `closeOnEsc` and `closeOnBackdrop`; a gesture refused while busy
   * is not replayed once it clears. The parent setting `open` to false still
   * closes the dialog. The core parks a newly disabled focused body field on
   * the dialog. On true to false, it returns to that exact available field
   * only while focus is still on the dialog. If no captured field survives,
   * current-step initial focus remains the fallback from dialog/body/nowhere.
   * An unavailable surviving field or another focus choice prevents return;
   * the dialog must still be open without a confirm. Defaults to false.
   */
  busy?: boolean
  /** Raise a confirm step before closing — set it when the draft is dirty. */
  confirmOnClose?: boolean
  /** Confirm-step heading. */
  confirmTitle?: string
  /** Confirm-step body. */
  confirmMessage?: string
  /** Confirm-step discard label. */
  confirmOkText?: string
  /** Confirm-step keep-editing label. */
  confirmCancelText?: string
  /**
   * The text the footer's Copy button writes to the clipboard. Empty means no
   * such button — and so does a document with no clipboard at all (plain http),
   * because a button that silently does nothing is worse than none.
   */
  copyText?: string
  /** Dismiss the dialog — the parent sets `open` to false. */
  onClose?: () => void
  /** Replace the header (defaults to the title). */
  header?: ReactNode
  /**
   * Replace the default body inside `modal-body`, taking priority over children.
   * Receives the current busy flag; disable field groups with it and keep a
   * submitting LoadingButton outside those groups so it retains its own focus
   * and loading behavior. The footer is unchanged.
   */
  body?: (args: { busy: boolean }) => ReactNode
  /** The default body, inside a permanent fieldset disabled while busy. */
  children?: ReactNode
  /** Replace the footer; receives `requestClose` to close through the guard. */
  actions?: (args: { requestClose: () => void }) => ReactNode
}

/**
 * The edit-in-modal dialog with built-in discard-confirmation.
 *
 * @param props The open state, labels, the dismiss handler, and the header,
 *   body, and actions slots.
 */
export function HilosModal({
  open,
  title = '',
  'aria-label': ariaLabel = '',
  'aria-labelledby': ariaLabelledby = '',
  initialFocus = '',
  size = '',
  closeOnEsc = true,
  closeOnBackdrop = true,
  closeOnPageTurn,
  busy = false,
  confirmOnClose = false,
  confirmTitle = 'Discard changes?',
  confirmMessage = 'You have unsaved changes. Discard them?',
  confirmOkText = 'Discard',
  confirmCancelText = 'Keep editing',
  copyText = '',
  onClose,
  header,
  body,
  children,
  actions,
}: HilosModalProps) {
  const dialogRef = useRef<HTMLDivElement>(null)
  const bodyRef = useRef<HTMLDivElement>(null)
  const confirmRef = useRef<HTMLDivElement>(null)
  const interactionScope = useRef<HTMLFieldSetElement>(null)
  const confirmInteractionScope = useRef<HTMLFieldSetElement>(null)
  const interaction = useConnectionInteraction()
  const interactionBlocked = useSignal(interaction.blocked)
  const connectionDescriptionId = `hilos-modal-connection-${useId()}`
  const confirmConnectionDescriptionId = `${connectionDescriptionId}-confirm`
  const trap = useRef(new FocusTrap()).current
  const scrollLockOwner = useRef<ScrollLockOwner>({}).current
  const modalLayerOwner = useRef<ModalLayerOwner>({}).current
  // The layer this modal stands on: 0 over the page, 1 over another modal.
  const [layerDepth, setLayerDepth] = useState(0)
  const confirmLayerOwner = useRef<ModalLayerOwner>({}).current
  const [confirmDepth, setConfirmDepth] = useState(0)
  const [copied, setCopied] = useState(false)
  const [narrow, setNarrow] = useState(false)

  useLayoutEffect(() => bindNarrowScreen(setNarrow), [])

  // The controller reads its config live through a ref so it is created once.
  const cfg = useRef({
    confirmOnClose,
    closeOnEsc,
    closeOnBackdrop,
    closeOnPageTurn,
    busy,
    interaction,
    onClose,
  })
  cfg.current = {
    confirmOnClose,
    closeOnEsc,
    closeOnBackdrop,
    closeOnPageTurn,
    busy,
    interaction,
    onClose,
  }

  const modal = useMemo(
    () =>
      createModalController({
        confirmOnClose: () => cfg.current.confirmOnClose,
        closeOnEsc: () => cfg.current.closeOnEsc,
        closeOnBackdrop: () => cfg.current.closeOnBackdrop,
        busy: () => cfg.current.busy,
        interactionBlocked: () => cfg.current.interaction.blocked.get(),
        closeOnPageTurn: (reason) =>
          cfg.current.closeOnPageTurn?.(reason) ?? true,
        onClose: () => cfg.current.onClose?.(),
      }),
    [],
  )
  const confirmVisible = useSignal(modal.confirmVisible)

  useLayoutEffect(() => {
    const root = dialogRef.current
    const fieldset = interactionScope.current
    if (!root || !fieldset) return
    return bindInteractionBlock(root, {
      fieldset,
      blocked: interaction.blocked,
      descriptionId: connectionDescriptionId,
    })
  }, [open, interaction.blocked, connectionDescriptionId])

  useLayoutEffect(() => {
    const root = confirmRef.current
    const fieldset = confirmInteractionScope.current
    if (!root || !fieldset) return
    return bindInteractionBlock(root, {
      fieldset,
      blocked: interaction.blocked,
      descriptionId: confirmConnectionDescriptionId,
    })
  }, [
    open,
    confirmVisible,
    interaction.blocked,
    confirmConnectionDescriptionId,
  ])

  useEffect(() => {
    if (!open) {
      return
    }
    modal.reset()
    // The label is the only thing the button says, so it starts over with the
    // dialog: a reopened modal reporting "Copied" is reporting the last visit.
    setCopied(false)
    lockBodyScroll(document, scrollLockOwner)
    // An effect runs after the first paint and children before parents: a modal
    // opened over an open one draws its first frame on layer 0, and two modals
    // opened in one render would take their layers bottom-up. Every nested
    // panel today opens on a click, over a parent that is already up.
    setLayerDepth(enterModalLayer(document, modalLayerOwner))
    const root = dialogRef.current
    if (root) {
      trap.activate(root, trapPlacement(initialFocus))
      const mountedBody = bodyRef.current
      if (mountedBody) {
        trap.setBusy(root, mountedBody, busy, trapPlacement(initialFocus))
      }
    }

    return () => {
      modal.release()
      unlockBodyScroll(scrollLockOwner)
      leaveModalLayer(modalLayerOwner)
      trap.release()
    }
  }, [open, modal, scrollLockOwner, modalLayerOwner, trap])

  // Moving in and out of the confirm step keeps focus inside the visible dialog.
  useEffect(() => {
    if (!open) {
      return
    }
    const root = confirmVisible ? confirmRef.current : dialogRef.current
    if (root) {
      trap.refocus(
        root,
        confirmVisible ? 'dialog' : trapPlacement(initialFocus),
      )
    }
  }, [confirmVisible, open, trap])

  // An effect runs after paint, so the confirm step paints its first frame at
  // its initial/prior depth before the effect records it in the modal stack.
  useEffect(() => {
    if (!open || !confirmVisible) {
      return
    }
    setConfirmDepth(enterModalLayer(document, confirmLayerOwner))
    return () => leaveModalLayer(confirmLayerOwner)
  }, [open, confirmVisible, confirmLayerOwner])

  // Reconcile only after the body has applied disabled. The core tracks focus
  // before native fixup, owns the busy cycle and guards another focus choice.
  useLayoutEffect(() => {
    if (!open || confirmVisible) return
    const root = dialogRef.current
    const mountedBody = bodyRef.current
    if (root && mountedBody) {
      trap.setBusy(root, mountedBody, busy, trapPlacement(initialFocus))
    }
  }, [busy, open, confirmVisible, initialFocus, trap])

  if (!open) {
    return null
  }

  const showCopy = copyText !== '' && isClipboardAvailable()

  async function onCopy(): Promise<void> {
    setCopied(await copyToClipboard(copyText))
  }

  function onKeyDown(
    event: KeyboardEvent<HTMLDivElement>,
    root: HTMLDivElement | null,
  ): void {
    // A key this layer handles stays in this layer. Through the portal the
    // event still bubbles up the React tree into a modal this one stands over,
    // whose handler would close that modal too, or hand Tab to its trap.
    if (event.key === 'Escape') {
      event.preventDefault()
      event.stopPropagation()
      modal.onEsc()
    } else if (event.key === 'Tab' && root) {
      event.stopPropagation()
      trap.handleTab(root, event.nativeEvent)
    }
  }

  return createPortal(
    <HilosModalContext.Provider value={true}>
      <div
        className="modal-backdrop fade show hilos-modal-layer"
        style={{ '--hilos-modal-depth': layerDepth } as CSSProperties}
      />
      <div
        ref={dialogRef}
        className="modal fade show d-block hilos-modal-layer"
        style={{ '--hilos-modal-depth': layerDepth } as CSSProperties}
        tabIndex={-1}
        role="dialog"
        aria-modal="true"
        aria-label={title || ariaLabel || undefined}
        aria-labelledby={!title && ariaLabelledby ? ariaLabelledby : undefined}
        data-id="modal"
        onKeyDown={(event) => onKeyDown(event, dialogRef.current)}
        onClick={(event) => {
          if (event.target === event.currentTarget) {
            modal.onBackdrop()
          }
        }}
      >
        <div
          className={`modal-dialog modal-dialog-centered modal-dialog-scrollable${narrow ? ' m-0 mw-100 h-100 align-items-end' : ''}${size === 'wide' ? ' modal-lg' : ''}`}
        >
          <fieldset
            ref={interactionScope}
            className={`modal-content m-0 p-0${narrow ? ' rounded-bottom-0' : ''}`}
            data-id="modal-interaction-scope"
          >
            <span
              id={connectionDescriptionId}
              className="visually-hidden"
              data-id="modal-connection-description"
              hidden={!interactionBlocked}
            >
              {CONNECTION_INTERACTION_COPY.unavailable}
            </span>
            <div className="modal-header">
              {header ??
                /* No title, no heading: an empty one is a heading in the
                   accessibility tree that names nothing, and a dialog whose
                   heading lives in its body (the auth surface) has a title here
                   only by accident. */
                (title ? <h5 className="modal-title mb-0">{title}</h5> : null)}
              <button
                type="button"
                className="btn-close"
                aria-label="Close"
                data-id="modal-close"
                disabled={busy}
                onClick={() => modal.requestClose()}
              />
            </div>
            <div ref={bodyRef} className="modal-body">
              {body ? (
                body({ busy })
              ) : (
                <fieldset className="m-0 p-0 border-0" disabled={busy}>
                  {children}
                </fieldset>
              )}
            </div>
            {actions || showCopy ? (
              <div className="modal-footer flex-column flex-md-row align-items-stretch align-items-md-center">
                {/* Copy comes first in the markup; the main action stays last
                    in it — at the bottom of the column below md, and on the
                    right from md. */}
                {showCopy ? (
                  <button
                    type="button"
                    className="btn btn-outline-secondary"
                    data-id="modal-copy"
                    disabled={busy}
                    onClick={() => void onCopy()}
                  >
                    <i className="bi bi-clipboard me-1" aria-hidden="true" />
                    {copied ? 'Copied' : 'Copy'}
                  </button>
                ) : null}
                {actions?.({ requestClose: () => modal.requestClose() })}
              </div>
            ) : null}
          </fieldset>
        </div>
      </div>
      {confirmVisible ? (
        <>
          <div
            className="modal-backdrop fade show hilos-modal-layer"
            style={{ '--hilos-modal-depth': confirmDepth } as CSSProperties}
          />
          <div
            ref={confirmRef}
            className="modal fade show d-block hilos-modal-layer"
            style={{ '--hilos-modal-depth': confirmDepth } as CSSProperties}
            tabIndex={-1}
            role="alertdialog"
            aria-modal="true"
            aria-label={confirmTitle}
            data-id="modal-confirm"
            onKeyDown={(event) => onKeyDown(event, confirmRef.current)}
          >
            <div
              className={`modal-dialog modal-dialog-centered modal-dialog-scrollable${narrow ? ' m-0 mw-100 h-100 align-items-end' : ''}`}
            >
              <fieldset
                ref={confirmInteractionScope}
                className={`modal-content m-0 p-0${narrow ? ' rounded-bottom-0' : ''}`}
                data-id="modal-confirm-interaction-scope"
              >
                <span
                  id={confirmConnectionDescriptionId}
                  className="visually-hidden"
                  data-id="modal-connection-description"
                  hidden={!interactionBlocked}
                >
                  {CONNECTION_INTERACTION_COPY.unavailable}
                </span>
                <div className="modal-header">
                  <h5 className="modal-title mb-0">{confirmTitle}</h5>
                </div>
                <div className="modal-body">
                  <p className="mb-0">{confirmMessage}</p>
                </div>
                <div className="modal-footer flex-column flex-md-row align-items-stretch align-items-md-center">
                  <button
                    type="button"
                    className="btn btn-secondary"
                    data-id="modal-confirm-cancel"
                    onClick={() => modal.keepEditing()}
                  >
                    {confirmCancelText}
                  </button>
                  <button
                    type="button"
                    className="btn btn-danger"
                    data-id="modal-confirm-discard"
                    onClick={() => modal.discard()}
                  >
                    {confirmOkText}
                  </button>
                </div>
              </fieldset>
            </div>
          </div>
        </>
      ) : null}
    </HilosModalContext.Provider>,
    document.body,
  )
}
