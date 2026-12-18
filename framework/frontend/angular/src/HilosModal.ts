// HilosModal — the one home for editing (edit-in-modal is a hard Hilos rule;
// docs/agents/frontend/conflict-resolution.md). A slot-first dialog: the parent
// fills `[modalHeader]` (defaults to the title), the body (default content), and
// an `<ng-template #modalActions>` (which receives `requestClose` so a footer
// button closes through the confirm guard). The footer exists exactly when that
// template is declared or a `copyText` is given: a dialog with neither gets no
// footer element — neither buttons nor the bordered strip — and there is no
// default footer to opt out of.
// Busy locks the default body through a permanent fieldset, preserving its
// fields and draft. An optional `<ng-template #modalBody let-busy="busy">`
// replaces that fieldset inside the same body: its owner disables field groups
// with busy and keeps its submitting LoadingButton outside them, so the button
// keeps its look and focus until its spinner. The footer stays outside the
// busy fieldset; its owner disables Cancel and other actions, the modal disables
// Copy.
// After disabled applies, the shared trap parks a disabled body field on the
// dialog, then returns to that exact available field once busy clears. A missing
// field permits the current step's initial focus; another focus choice stays put.
// The shell connection lock is independent of busy: permanent fieldsets cover
// the whole dialog and its confirm layer, including custom content. Core binds
// the real roots without restarting the focus trap or scroll lock.
// The body is what scrolls, always: the dialog is never taller than the window
// (modal-dialog-scrollable), the header and the footer stay put, and a short
// dialog is not changed by it at all. On a narrow screen the dialog becomes a
// sheet at the bottom edge and its buttons a full-width column in markup order,
// the main action last, at the bottom — inside the modal, so no surface that opens
// one is touched.
// The dialog stays narrow by default; `size='wide'` applies Bootstrap's modal-lg
// when the opening surface knows its content is a table or an analysis
// (mockups/components/modal, the Sizes node).
// Copy is the modal's own button: pass `copyText` and it draws one first in the
// footer, because a long technical text almost always has to be carried
// somewhere else, and the rule for showing such a text belongs here rather than
// to every page that has one (rules-and-violations.md, section E). Open
// state is two-way (`[(open)]`). A page change closes an open dialog — the tab
// left the page, another person stands behind the session, or the session was
// replaced — past busy and the confirm step, through the same `open` model and
// `cancel`; `closeOnPageTurn` keeps it for a reason it refuses, and the core
// modal controller decides. It traps Tab focus and returns focus to the
// opener on close, and is keyboard- and ARIA-labelled (a11y ships in v1). With
// confirmOnClose, an Esc/backdrop/close attempt raises a confirm step standing
// as a second layer over the modal — its own backdrop and one step narrower
// (mockups/components/modal, D-106) — learning its depth from the core modal
// stack with its own entry, instead of discarding a dirty draft. The
// confirm-step state machine is the core modal controller and the focus trap /
// scroll lock are core/dom; this view only renders and wires events. PORTAL:
// unlike the Vue (teleport) and React (createPortal) views, this renders in
// place — Bootstrap's `.modal` is position:fixed, so it overlays the viewport
// without a portal; a project needing to escape a transformed-ancestor stacking
// context wraps it in a CDK overlay. Bootstrap classes only; the Sass layer
// carries only the modal layer. On a narrow screen bindNarrowScreen selects the
// Bootstrap classes for a bottom sheet. A modal opened over a modal learns its
// depth from the core modal stack by itself, with nothing passed by the surface
// that opens it, and hands the number to the Sass layer through
// `--hilos-modal-depth`: each layer dims everything under it and stands one step
// narrower (mockups/components/modal, the node for a modal over a modal).
// Rendered in place, a nested layer lifts its z-index inside the stacking
// context of the modal it stands in, which is still over that modal's dialog.
import { DOCUMENT, NgTemplateOutlet } from '@angular/common'
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  Injector,
  afterRenderEffect,
  computed,
  contentChild,
  effect,
  inject,
  input,
  model,
  output,
  signal,
  untracked,
  viewChild,
} from '@angular/core'
import type { TemplateRef } from '@angular/core'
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

import { injectConnectionInteraction } from './hilosConnectionInteraction.js'
import { HILOS_MODAL_TOKEN } from './hilosModalToken.js'
import { hilosSignal } from './hilosSignal.js'

// Distinct targets for concurrent dialogs and their confirm layers.
let modalConnectionSeq = 0

/**
 * The trap placement the prop maps onto: `'dialog'` when there is nothing to
 * fill, `'marked'` for a mark in this file or in the body another component
 * draws.
 *
 * @param initialFocus The modal's `initialFocus` input.
 * @returns The placement handed to {@link FocusTrap.activate}.
 */
function trapPlacement(initialFocus: '' | 'dialog' | 'inner'): FocusPlacement {
  return initialFocus === 'dialog' ? 'dialog' : 'marked'
}

/** The context a custom `#modalActions` template receives. */
export interface ModalActionsContext {
  /** Close the dialog through the confirm guard. */
  requestClose: () => void
}

/** The context a custom `#modalBody` template receives. */
export interface ModalBodyContext {
  /** Disable field groups while keeping their submitting LoadingButton outside. */
  readonly busy: boolean
}

/** The edit-in-modal dialog with built-in discard-confirmation. */
@Component({
  selector: 'hilos-modal',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [NgTemplateOutlet],
  providers: [{ provide: HILOS_MODAL_TOKEN, useValue: true }],
  template: `
    @if (open()) {
      <div
        class="modal-backdrop fade show hilos-modal-layer"
        [style.--hilos-modal-depth]="layerDepth()"
      ></div>
      <div
        #dialog
        class="modal fade show d-block hilos-modal-layer"
        [style.--hilos-modal-depth]="layerDepth()"
        tabindex="-1"
        role="dialog"
        aria-modal="true"
        [attr.aria-label]="title() || ariaLabel() || null"
        [attr.aria-labelledby]="
          !title() && ariaLabelledby() ? ariaLabelledby() : null
        "
        data-id="modal"
        (keydown)="onKeydown($event, dialog)"
        (click)="onClick($event, dialog)"
      >
        <div
          class="modal-dialog modal-dialog-centered modal-dialog-scrollable"
          [class.modal-lg]="size() === 'wide'"
          [class.m-0]="narrow()"
          [class.mw-100]="narrow()"
          [class.h-100]="narrow()"
          [class.align-items-end]="narrow()"
        >
          <fieldset
            #interactionScope
            class="modal-content m-0 p-0"
            [class.rounded-bottom-0]="narrow()"
            data-id="modal-interaction-scope"
          >
            <span
              [id]="connectionDescriptionId"
              class="visually-hidden"
              data-id="modal-connection-description"
              [hidden]="!interactionBlocked()"
              >{{ connectionUnavailableCopy }}</span
            >
            <div class="modal-header">
              <ng-content select="[modalHeader]">
                <!-- No title, no heading: an empty one is a heading in the
                accessibility tree that names nothing, and a dialog whose
                heading lives in its body (the auth surface) has a title here
                only by accident. -->
                @if (title(); as heading) {
                  <h5 class="modal-title mb-0">{{ heading }}</h5>
                }
              </ng-content>
              <button
                type="button"
                class="btn-close"
                aria-label="Close"
                data-id="modal-close"
                [disabled]="busy()"
                (click)="modal.requestClose()"
              ></button>
            </div>
            <div #bodyRoot class="modal-body">
              @if (body(); as tpl) {
                <ng-container
                  [ngTemplateOutlet]="tpl"
                  [ngTemplateOutletContext]="{ busy: busy() }"
                  [ngTemplateOutletInjector]="modalOutletInjector"
                />
              } @else {
                <fieldset class="m-0 p-0 border-0" [disabled]="busy()">
                  <ng-content />
                </fieldset>
              }
            </div>
            @if (actions() || showCopy()) {
              <div
                class="modal-footer flex-column flex-md-row align-items-stretch align-items-md-center"
              >
                <!-- Copy comes first in the markup; the main action stays last
                in it — at the bottom of the column below md, and on the right
                from md. -->
                @if (showCopy()) {
                  <button
                    type="button"
                    class="btn btn-outline-secondary"
                    data-id="modal-copy"
                    [disabled]="busy()"
                    (click)="copy()"
                  >
                    <i class="bi bi-clipboard me-1" aria-hidden="true"></i>
                    {{ copied() ? 'Copied' : 'Copy' }}
                  </button>
                }
                @if (actions(); as tpl) {
                  <ng-container
                    [ngTemplateOutlet]="tpl"
                    [ngTemplateOutletContext]="{ requestClose: requestClose }"
                    [ngTemplateOutletInjector]="modalOutletInjector"
                  />
                }
              </div>
            }
          </fieldset>
        </div>
      </div>
      @if (confirmVisible()) {
        <div
          class="modal-backdrop fade show hilos-modal-layer"
          [style.--hilos-modal-depth]="confirmDepth()"
        ></div>
        <div
          #confirmDialog
          class="modal fade show d-block hilos-modal-layer"
          [style.--hilos-modal-depth]="confirmDepth()"
          tabindex="-1"
          role="alertdialog"
          aria-modal="true"
          [attr.aria-label]="confirmTitle()"
          data-id="modal-confirm"
          (keydown)="onKeydown($event, confirmDialog)"
        >
          <div
            class="modal-dialog modal-dialog-centered modal-dialog-scrollable"
            [class.m-0]="narrow()"
            [class.mw-100]="narrow()"
            [class.h-100]="narrow()"
            [class.align-items-end]="narrow()"
          >
            <fieldset
              #confirmInteractionScope
              class="modal-content m-0 p-0"
              [class.rounded-bottom-0]="narrow()"
              data-id="modal-confirm-interaction-scope"
            >
              <span
                [id]="confirmConnectionDescriptionId"
                class="visually-hidden"
                data-id="modal-connection-description"
                [hidden]="!interactionBlocked()"
                >{{ connectionUnavailableCopy }}</span
              >
              <div class="modal-header">
                <h5 class="modal-title mb-0">{{ confirmTitle() }}</h5>
              </div>
              <div class="modal-body">
                <p class="mb-0">{{ confirmMessage() }}</p>
              </div>
              <div
                class="modal-footer flex-column flex-md-row align-items-stretch align-items-md-center"
              >
                <button
                  type="button"
                  class="btn btn-secondary"
                  data-id="modal-confirm-cancel"
                  (click)="modal.keepEditing()"
                >
                  {{ confirmCancelText() }}
                </button>
                <button
                  type="button"
                  class="btn btn-danger"
                  data-id="modal-confirm-discard"
                  (click)="modal.discard()"
                >
                  {{ confirmOkText() }}
                </button>
              </div>
            </fieldset>
          </div>
        </div>
      }
    }
  `,
})
export class HilosModal {
  /** Whether the dialog is open (two-way `[(open)]`). */
  readonly open = model(false)
  /** The default header title (overridable via `[modalHeader]`). */
  readonly title = input('')
  /**
   * The dialog's accessible name when it shows no title of its own — a surface
   * whose heading changes with the step owns that heading in the body, and the
   * name of the dialog still has to say what it is for. Ignored when `title` is
   * set: a visible title names the dialog already.
   */
  readonly ariaLabel = input('', { alias: 'aria-label' })
  /**
   * The id of the node that carries the dialog's name, when that name is
   * written somewhere else — the heading a surface draws in the body. The
   * accessible name is then the very text a sighted person reads, and it
   * follows that text when it changes. Ignored when `title` is set, for the
   * same reason `aria-label` is. Given together with `aria-label`, this wins
   * while the node exists, and `aria-label` stays as the fallback name for a
   * surface that carries no such heading.
   */
  readonly ariaLabelledby = input('', { alias: 'aria-labelledby' })
  /**
   * Where focus lands when the dialog opens. Empty (the default) means a
   * `[data-autofocus]` mark lives in this file; `'dialog'` lands on the
   * dialog itself when there is nothing to fill; `'inner'` means the body
   * is drawn by another component and the mark lives there.
   */
  readonly initialFocus = input<'' | 'dialog' | 'inner'>('')
  /**
   * The width the content asks for. Empty keeps the narrow default; `'wide'`
   * applies the mockup's wide size for a table or an analysis. The opening
   * surface owns this choice because it knows what the dialog contains.
   */
  readonly size = input<'' | 'wide'>('')
  /** Close on the Escape key (through the confirm guard). */
  readonly closeOnEsc = input(true)
  /** Close on a backdrop click (through the confirm guard). */
  readonly closeOnBackdrop = input(true)
  /**
   * Whether a page change of this reason closes the open dialog — the tab left
   * the page, another person stands behind the session, or the session was
   * replaced. Not given, every page change closes it. The close goes past
   * `busy` and the confirm step, and the parent hears it as any other: `open`
   * turns false, then `cancel`.
   */
  readonly closeOnPageTurn = input<
    ((reason: HilosPageTurnReason) => boolean) | undefined
  >(undefined)
  /**
   * The dialog's request is in flight: the header close button turns natively
   * disabled, and neither Escape, a backdrop click, nor the `requestClose` the
   * `modalActions` template receives closes the dialog or raises the confirm
   * step. Outranks `closeOnEsc` and `closeOnBackdrop`; a gesture refused while
   * busy is not replayed once it clears. The parent setting `open` to false
   * still closes the dialog. A permanent fieldset disables the default body;
   * a custom `#modalBody` receives busy to disable its own groups, leaving its
   * submitting LoadingButton outside them. Copy is disabled; the owner guards
   * other footer actions. After disabled applies, focus parks on the dialog and
   * returns to the exact available field on idle. If that field is gone, the
   * current step's initial focus is used from dialog/body; another focus choice
   * stays put. No return runs with a confirm showing. Defaults to false.
   */
  readonly busy = input(false)
  /** Raise a confirm step before closing — set it when the draft is dirty. */
  readonly confirmOnClose = input(false)
  /** Confirm-step heading. */
  readonly confirmTitle = input('Discard changes?')
  /** Confirm-step body. */
  readonly confirmMessage = input('You have unsaved changes. Discard them?')
  /** Confirm-step discard label. */
  readonly confirmOkText = input('Discard')
  /** Confirm-step keep-editing label. */
  readonly confirmCancelText = input('Keep editing')
  /**
   * The text the footer's Copy button writes to the clipboard. Empty means no
   * such button — and so does a document with no clipboard at all (plain http),
   * because a button that silently does nothing is worse than none.
   */
  readonly copyText = input('')
  /** The dialog was dismissed. */
  readonly cancel = output<void>()

  private readonly doc = inject(DOCUMENT)
  private readonly trap = new FocusTrap()
  private readonly scrollLockOwner: ScrollLockOwner = {}
  private readonly modalLayerOwner: ModalLayerOwner = {}
  private readonly confirmLayerOwner: ModalLayerOwner = {}
  private readonly dialog = viewChild<ElementRef<HTMLElement>>('dialog')
  private readonly bodyRoot = viewChild<ElementRef<HTMLElement>>('bodyRoot')
  private readonly confirmDialog =
    viewChild<ElementRef<HTMLElement>>('confirmDialog')
  private readonly interactionScope =
    viewChild<ElementRef<HTMLFieldSetElement>>('interactionScope')
  private readonly confirmInteractionScope = viewChild<
    ElementRef<HTMLFieldSetElement>
  >('confirmInteractionScope')
  private readonly interaction = injectConnectionInteraction()
  protected readonly interactionBlocked = hilosSignal(this.interaction.blocked)
  protected readonly connectionDescriptionId = `hilos-modal-connection-${modalConnectionSeq++}`
  protected readonly confirmConnectionDescriptionId = `${this.connectionDescriptionId}-confirm`
  protected readonly connectionUnavailableCopy =
    CONNECTION_INTERACTION_COPY.unavailable

  protected readonly modal = createModalController({
    confirmOnClose: () => this.confirmOnClose(),
    closeOnEsc: () => this.closeOnEsc(),
    closeOnBackdrop: () => this.closeOnBackdrop(),
    busy: () => this.busy(),
    interactionBlocked: () => this.interaction.blocked.get(),
    closeOnPageTurn: (reason) => this.closeOnPageTurn()?.(reason) ?? true,
    onClose: () => {
      this.open.set(false)
      this.cancel.emit()
    },
  })
  protected readonly confirmVisible = hilosSignal(this.modal.confirmVisible)
  protected readonly copied = signal(false)
  /** The layer this modal stands on: 0 over the page, 1 over another modal. */
  protected readonly layerDepth = signal(0)
  protected readonly confirmDepth = signal(0)
  protected readonly narrow = signal(false)
  protected readonly showCopy = computed(
    () => this.copyText() !== '' && isClipboardAvailable(),
  )
  /** Replaces the default busy fieldset; the template owns its field groups. */
  protected readonly body =
    contentChild<TemplateRef<ModalBodyContext>>('modalBody')
  protected readonly actions =
    contentChild<TemplateRef<ModalActionsContext>>('modalActions')
  protected readonly modalOutletInjector = Injector.create({
    providers: [{ provide: HILOS_MODAL_TOKEN, useValue: true }],
    parent: inject(Injector),
  })
  protected readonly requestClose = (): void => {
    this.modal.requestClose()
  }

  constructor() {
    inject(DestroyRef).onDestroy(
      bindNarrowScreen((value) => {
        this.narrow.set(value)
      }),
    )

    afterRenderEffect((onCleanup) => {
      const root = this.dialog()?.nativeElement
      const fieldset = this.interactionScope()?.nativeElement
      if (!root || !fieldset) return
      onCleanup(
        bindInteractionBlock(root, {
          fieldset,
          blocked: this.interaction.blocked,
          descriptionId: this.connectionDescriptionId,
        }),
      )
    })
    afterRenderEffect((onCleanup) => {
      const root = this.confirmDialog()?.nativeElement
      const fieldset = this.confirmInteractionScope()?.nativeElement
      if (!root || !fieldset) return
      onCleanup(
        bindInteractionBlock(root, {
          fieldset,
          blocked: this.interaction.blocked,
          descriptionId: this.confirmConnectionDescriptionId,
        }),
      )
    })
    // Lock scroll, enter the modal layer and trap focus once while open; the
    // cleanup runs on close.
    effect((onCleanup) => {
      const root = this.dialog()?.nativeElement
      if (!this.open() || !root) {
        return
      }
      this.modal.reset()
      // The label is the only thing the button says, so it starts over with the
      // dialog: a reopened modal reporting "Copied" is reporting the last visit.
      this.copied.set(false)
      lockBodyScroll(this.doc, this.scrollLockOwner)
      this.layerDepth.set(enterModalLayer(this.doc, this.modalLayerOwner))
      // Opening configuration must not subscribe this lifetime to busy changes.
      untracked(() => {
        const placement = trapPlacement(this.initialFocus())
        this.trap.activate(root, placement)
        const body = this.bodyRoot()?.nativeElement
        if (body) this.trap.setBusy(root, body, this.busy(), placement)
      })
      onCleanup(() => {
        this.modal.release()
        unlockBodyScroll(this.scrollLockOwner)
        leaveModalLayer(this.modalLayerOwner)
        this.trap.release()
      })
    })
    // Moving in and out of the confirm step keeps focus inside the visible dialog.
    effect(() => {
      if (!this.open()) {
        return
      }
      const root = (
        this.confirmVisible() ? this.confirmDialog() : this.dialog()
      )?.nativeElement
      if (root) {
        this.trap.refocus(
          root,
          this.confirmVisible() ? 'dialog' : trapPlacement(this.initialFocus()),
        )
      }
    })
    // Reconcile only after the current step and disabled fieldsets are rendered.
    // Core owns the capture and preserves it across repeated renders.
    afterRenderEffect(() => {
      if (!this.open() || this.confirmVisible()) return
      const root = this.dialog()?.nativeElement
      const body = this.bodyRoot()?.nativeElement
      if (!root || !body) return
      this.trap.setBusy(
        root,
        body,
        this.busy(),
        trapPlacement(this.initialFocus()),
      )
    })
    // Confirm step enters its own modal layer while visible, and releases it on
    // hide or close.
    effect((onCleanup) => {
      if (!this.open() || !this.confirmVisible()) {
        return
      }
      this.confirmDepth.set(enterModalLayer(this.doc, this.confirmLayerOwner))
      onCleanup(() => {
        leaveModalLayer(this.confirmLayerOwner)
      })
    })
  }

  protected async copy(): Promise<void> {
    if (this.busy()) return
    this.copied.set(await copyToClipboard(this.copyText()))
  }

  protected onKeydown(event: KeyboardEvent, root: HTMLElement): void {
    // A key this layer handles stays in this layer. Rendered in place, a modal
    // opened over a modal sits inside that modal's element, whose handler would
    // close it too, or hand Tab to a trap that holds this layer's elements.
    if (event.key === 'Escape') {
      event.preventDefault()
      event.stopPropagation()
      this.modal.onEsc()
    } else if (event.key === 'Tab') {
      event.stopPropagation()
      this.trap.handleTab(root, event)
    }
  }

  protected onClick(event: MouseEvent, dialog: HTMLElement): void {
    if (event.target === dialog) {
      this.modal.onBackdrop()
    }
  }
}
