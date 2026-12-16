// HilosContactsPage — the admin /hilos/contacts section: the intro
// line, every contact block and contact (empty blocks and hidden contacts
// included) in `(position, id)` order under the shared section head, with
// dialogs, ordering and contact visibility scoped to the current page context.
// Bootstrap classes only, no CSS of its own (styling-rules.md).
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  Injector,
  afterNextRender,
  computed,
  effect,
  inject,
  input,
  signal,
  untracked,
  viewChild,
} from '@angular/core'
import {
  createHilosContactAdd,
  createHilosContactDelete,
  createHilosContactEdit,
  createHilosContactsAdmin,
  createHilosContactsBlockAdd,
  createHilosContactsBlockDelete,
  createHilosContactsBlockEdit,
  createHilosContactsIntroLineEdit,
  dispatchHilosContactVisibility,
  dispatchHilosContactsMove,
  hilosContactsMoveFocusTarget,
  HILOS_CONTACT_ADD_COPY,
  HILOS_CONTACTS_BLOCK_ADD_COPY,
  HILOS_CONTACTS_BLOCK_DELETE_COPY,
  HILOS_CONTACTS_BLOCK_EDIT_COPY,
  HILOS_CONTACTS_INTRO_LINE_EDIT_COPY,
  type HilosAdminContactsState,
  type HilosContactsAdminContext,
  type HilosContactsMoveDirection,
} from '@hilos/core/admin/contacts'
import {
  computedSignal,
  hilosToasts,
  HilosPages,
  registerFocusReturnFallback,
} from '@hilos/core/base'
import {
  createHilosTrackedAction,
  HilosAdminPage,
  HilosSkeleton,
  mirrorHilosSignal,
  type HilosTrackedAction,
} from '@hilos/angular/base'

import { HilosContactDelete } from './HilosContactDelete.js'
import { HilosContactModal } from './HilosContactModal.js'
import { HilosContactRow } from './HilosContactRow.js'
import { HilosContactsBlockAdd } from './HilosContactsBlockAdd.js'
import { HilosContactsBlockDelete } from './HilosContactsBlockDelete.js'
import { HilosContactsBlockEdit } from './HilosContactsBlockEdit.js'
import { HilosContactsIntroLineEdit } from './HilosContactsIntroLineEdit.js'
import {
  contactsMoveDataId,
  HilosContactsOrderButtons,
  type ContactsOrderKind,
} from './HilosContactsOrderButtons.js'

interface ContactsOrderPosition {
  blockId: number | null
  index: number
  count: number
}

interface ContactsOrderFocus {
  kind: ContactsOrderKind
  id: number
  direction: HilosContactsMoveDirection
  from: ContactsOrderPosition
  arrow: Element
}

/** Locate a row among the siblings the server would move it past. */
function orderPosition(
  content: HilosAdminContactsState,
  kind: ContactsOrderKind,
  id: number,
): ContactsOrderPosition | null {
  if (kind === 'block') {
    const index = content.blocks.findIndex((block) => block.id === id)
    return index < 0
      ? null
      : { blockId: null, index, count: content.blocks.length }
  }
  for (const block of content.blocks) {
    const index = block.contacts.findIndex((contact) => contact.id === id)
    if (index >= 0)
      return { blockId: block.id, index, count: block.contacts.length }
  }
  return null
}

/** The admin Contacts section: intro line, blocks and their contacts. */
@Component({
  selector: 'hilos-contacts-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosAdminPage,
    HilosSkeleton,
    HilosContactDelete,
    HilosContactModal,
    HilosContactRow,
    HilosContactsBlockAdd,
    HilosContactsBlockDelete,
    HilosContactsBlockEdit,
    HilosContactsIntroLineEdit,
    HilosContactsOrderButtons,
  ],
  template: `
    <hilos-admin-page [page]="page" headKind="section">
      @let dialogs = session().dialogs;
      <div #focusRoot tabindex="-1">
        @if (state().loading) {
          <hilos-skeleton />
        }
        @if (state().content; as content) {
          <div
            #contentRoot
            tabindex="-1"
            [hidden]="state().loading"
            data-id="contacts-admin-content"
          >
            <section
              class="border rounded-3 p-3 mb-4"
              data-id="contacts-admin-intro"
            >
              <div
                class="d-flex align-items-center justify-content-between gap-2 mb-1"
              >
                <h2 class="h6 text-uppercase text-body-secondary mb-0">
                  Intro line
                </h2>
                <button
                  type="button"
                  class="btn btn-sm btn-outline-secondary"
                  [attr.aria-label]="introCopy.title"
                  data-id="contacts-intro-line-edit-open"
                  (click)="dialogs.introLineEdit.open()"
                >
                  {{ introCopy.open }}
                </button>
              </div>
              @if (content.introLine !== '') {
                <p class="mb-0 text-break" data-id="contacts-admin-intro-line">
                  {{ content.introLine }}
                </p>
              } @else {
                <p
                  class="mb-0 text-body-secondary"
                  data-id="contacts-admin-intro-empty"
                >
                  No intro line set.
                </p>
              }
            </section>

            <div
              class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3"
            >
              <h2 class="h6 text-uppercase text-body-secondary mb-0">Blocks</h2>
              <button
                type="button"
                class="btn btn-primary btn-sm"
                data-id="contacts-admin-block-add-open"
                (click)="dialogs.blockAdd.open()"
              >
                <i class="bi bi-plus-lg me-1" aria-hidden="true"></i
                >{{ addCopy.open }}
              </button>
            </div>

            @if (content.blocks.length === 0) {
              <div
                class="border rounded-3 p-4 text-center text-body-secondary"
                data-id="contacts-admin-empty"
              >
                No contact blocks yet.
              </div>
            } @else {
              @for (
                block of content.blocks;
                track block.id;
                let first = $first, last = $last
              ) {
                <section
                  class="card mb-3"
                  [attr.data-id]="'contacts-admin-block-' + block.id"
                >
                  <div
                    class="card-header d-flex flex-wrap align-items-start justify-content-between gap-2"
                  >
                    <div class="min-w-0">
                      <h3 class="h5 mb-0 text-break">{{ block.title }}</h3>
                      @if (block.description) {
                        <p
                          class="small text-body-secondary mb-0 mt-1 text-break"
                        >
                          {{ block.description }}
                        </p>
                      }
                    </div>
                    <div
                      class="d-flex flex-wrap align-items-center gap-2 flex-shrink-0"
                    >
                      <button
                        type="button"
                        class="btn btn-sm btn-outline-primary"
                        [attr.aria-label]="
                          contactAddCopy.openLabel + ' to ' + block.title
                        "
                        [attr.data-id]="
                          'contacts-admin-add-contact-' + block.id
                        "
                        (click)="dialogs.contactAdd.open(block.id)"
                      >
                        <i class="bi bi-plus-lg me-1" aria-hidden="true"></i
                        >{{ contactAddCopy.openLabel }}
                      </button>
                      <hilos-contacts-order-buttons
                        kind="block"
                        [id]="block.id"
                        [name]="block.title"
                        [isFirst]="first"
                        [isLast]="last"
                        [busy]="moveBusy('block', block.id)"
                        (move)="moveRow('block', block.id, $event)"
                      />
                      <button
                        type="button"
                        class="btn btn-sm btn-outline-secondary"
                        [attr.aria-label]="editCopy.openForBlock(block.title)"
                        [attr.data-id]="'contacts-block-edit-open-' + block.id"
                        (click)="dialogs.blockEdit.open(block.id)"
                      >
                        {{ editCopy.open }}
                      </button>
                      <button
                        type="button"
                        class="btn btn-sm btn-outline-danger"
                        [title]="deleteCopy.open"
                        [attr.aria-label]="deleteCopy.openForBlock(block.title)"
                        [attr.data-id]="
                          'contacts-block-delete-open-' + block.id
                        "
                        (click)="dialogs.blockDelete.open(block.id)"
                      >
                        <i class="bi bi-trash" aria-hidden="true"></i>
                        <span class="d-md-none ms-1">{{
                          deleteCopy.confirm
                        }}</span>
                      </button>
                    </div>
                  </div>
                  @if (block.contacts.length === 0) {
                    <div class="card-body">
                      <p
                        class="small text-body-secondary mb-0"
                        data-id="contacts-admin-block-empty"
                      >
                        No contacts in this block yet.
                      </p>
                    </div>
                  } @else {
                    <ul class="list-group list-group-flush">
                      @for (
                        contact of block.contacts;
                        track contact.id;
                        let first = $first, last = $last
                      ) {
                        <li
                          hilosContactRow
                          [contact]="contact"
                          [visibility]="visibilityFor(contact.id)"
                          [isFirst]="first"
                          [isLast]="last"
                          [moving]="moveBusy('contact', contact.id)"
                          (setVisibility)="
                            setContactVisibility(contact.id, $event)
                          "
                          (move)="moveRow('contact', contact.id, $event)"
                          (edit)="dialogs.contactEdit.open(contact.id)"
                          (remove)="dialogs.contactDelete.open(contact.id)"
                          [attr.data-id]="
                            'contacts-admin-contact-' + contact.id
                          "
                        ></li>
                      }
                    </ul>
                  }
                </section>
              }
            }
          </div>
        }
      </div>
      <hilos-contacts-intro-line-edit [edit]="dialogs.introLineEdit" />
      <hilos-contacts-block-add [add]="dialogs.blockAdd" />
      <hilos-contacts-block-edit [edit]="dialogs.blockEdit" />
      <hilos-contacts-block-delete [remove]="dialogs.blockDelete" />
      <hilos-contact-modal
        [add]="dialogs.contactAdd"
        [edit]="dialogs.contactEdit"
        [content]="state().content"
      />
      <hilos-contact-delete [remove]="dialogs.contactDelete" />
    </hilos-admin-page>
  `,
})
export class HilosContactsPage {
  /** The project's current page scopes and action lifecycle. */
  readonly context = input.required<HilosContactsAdminContext>()

  /** The admin page key the shared section head renders. */
  protected readonly page = HilosPages.CONTACTS
  protected readonly introCopy = HILOS_CONTACTS_INTRO_LINE_EDIT_COPY
  protected readonly addCopy = HILOS_CONTACTS_BLOCK_ADD_COPY
  protected readonly contactAddCopy = HILOS_CONTACT_ADD_COPY
  protected readonly editCopy = HILOS_CONTACTS_BLOCK_EDIT_COPY
  protected readonly deleteCopy = HILOS_CONTACTS_BLOCK_DELETE_COPY
  /** The last rendered content keeps its opener nodes through a reload. */
  protected readonly state = signal<{
    loading: boolean
    content: HilosAdminContactsState | null
  }>({
    loading: true,
    content: null,
  })

  protected readonly session = computed(() => {
    const context = this.context()
    const state = createHilosContactsAdmin(context)
    return {
      context,
      state,
      visibility: signal(new Map<number, HilosTrackedAction>()),
      moving: signal(new Set<string>()),
      moveFocus: null as ContactsOrderFocus | null,
      dialogs: {
        introLineEdit: createHilosContactsIntroLineEdit(context, state),
        blockAdd: createHilosContactsBlockAdd(
          context,
          computedSignal(() => state.get().loading),
        ),
        blockEdit: createHilosContactsBlockEdit(context, state),
        blockDelete: createHilosContactsBlockDelete(context, state),
        contactAdd: createHilosContactAdd(context, state),
        contactEdit: createHilosContactEdit(context, state),
        contactDelete: createHilosContactDelete(context, state),
      },
    }
  })

  private readonly idleVisibility = createHilosTrackedAction({ toast: false })
  private readonly destroyRef = inject(DestroyRef)
  private readonly injector = inject(Injector)
  private readonly focusRoot = viewChild<ElementRef<HTMLElement>>('focusRoot')
  private readonly contentRoot =
    viewChild<ElementRef<HTMLElement>>('contentRoot')

  constructor() {
    effect((onCleanup) => {
      const session = this.session()
      const dialogs = Object.values(session.dialogs)
      let content: HilosAdminContactsState | null = null
      const stop = mirrorHilosSignal(session.state, {
        set: (state) => {
          untracked(() => this.restoreFocusAfterRedraw())
          if (!state.loading) content = state
          this.state.set({ loading: state.loading, content })
        },
      })
      for (const dialog of dialogs) dialog.start()
      onCleanup(() => {
        stop()
        for (const dialog of dialogs) dialog.dispose()
      })
    })

    effect(() => {
      const { loading, content } = this.state()
      if (!loading && content) untracked(() => this.pruneVisibility(content))
    })

    effect((onCleanup) => {
      const session = this.session()
      const root = this.focusRoot()?.nativeElement
      if (root) {
        onCleanup(
          registerFocusReturnFallback(root, () =>
            this.session() === session ? this.focusTarget(root) : null,
          ),
        )
      }
    })
  }

  protected visibilityFor(id: number): HilosTrackedAction {
    return this.session().visibility().get(id) ?? this.idleVisibility
  }

  protected moveBusy(kind: ContactsOrderKind, id: number): boolean {
    return this.session().moving().has(`${kind}-${id}`)
  }

  protected async moveRow(
    kind: ContactsOrderKind,
    id: number,
    direction: HilosContactsMoveDirection,
  ): Promise<void> {
    const session = this.session()
    const key = `${kind}-${id}`
    const content = session.state.get()
    if (content.loading || session.moving().has(key)) return
    const from = orderPosition(content, kind, id)
    if (
      !from ||
      (direction === 'up' ? from.index === 0 : from.index === from.count - 1)
    )
      return

    const arrow = this.focusRoot()?.nativeElement.ownerDocument.activeElement
    const focus =
      arrow?.getAttribute('data-id') === contactsMoveDataId(kind, id, direction)
        ? { kind, id, direction, from, arrow }
        : null
    session.moveFocus = focus
    session.moving.update((current) => new Set(current).add(key))
    const action = createHilosTrackedAction({ toast: false })
    try {
      const success = await dispatchHilosContactsMove(
        session.context,
        kind,
        id,
        direction,
        action.run,
      )
      if (!success) {
        if (session.moveFocus === focus) session.moveFocus = null
        const message = action.error()
        if (
          message !== null &&
          !this.destroyRef.destroyed &&
          this.session() === session
        ) {
          hilosToasts.push(message, { severity: 'error' })
        }
      }
    } finally {
      session.moving.update((current) => {
        const remaining = new Set(current)
        remaining.delete(key)
        return remaining
      })
    }
  }

  protected setContactVisibility(id: number, visible: boolean): void {
    const { context, visibility } = this.session()
    const current = visibility()
    let action = current.get(id)
    if (action?.busy() || this.state().loading) return
    if (!action) {
      action = createHilosTrackedAction({ toast: false })
      visibility.set(new Map(current).set(id, action))
    }
    void action.run(
      dispatchHilosContactVisibility(context.actions, id, visible),
    )
  }

  /** Reconcile after the list snapshot has cleared and refilled. */
  private pruneVisibility(state: HilosAdminContactsState): void {
    const { visibility } = this.session()
    const current = visibility()
    if (current.size === 0) return
    const live = new Set(
      state.blocks.flatMap((block) =>
        block.contacts.map((contact) => contact.id),
      ),
    )
    const retained = new Map([...current].filter(([id]) => live.has(id)))
    if (retained.size !== current.size) visibility.set(retained)
  }

  /** After an acknowledgment, a later delta can move or remove the focused opener. */
  private restoreFocusAfterRedraw(): void {
    const root = this.focusRoot()?.nativeElement
    if (!root) return
    const session = this.session()
    const doc = root.ownerDocument
    const held = doc.activeElement
    const focus = session.moveFocus
    const heldInside = held && held !== root && root.contains(held)
    if (!focus && !heldInside) return

    afterNextRender(
      () => {
        if (!root.isConnected || this.session() !== session) return
        if (
          focus &&
          session.moveFocus === focus &&
          this.restoreMovedArrow(root, held, focus)
        ) {
          session.moveFocus = null
        }
        if (heldInside && !held.isConnected && doc.activeElement === doc.body) {
          this.focusTarget(root).focus({ preventScroll: true })
        }
      },
      { injector: this.injector },
    )
  }

  /** Return true once the move no longer needs a focus restoration. */
  private restoreMovedArrow(
    root: HTMLElement,
    held: Element | null,
    focus: ContactsOrderFocus,
  ): boolean {
    const doc = root.ownerDocument
    const fallback = this.focusTarget(root)
    const stillOnPath = (active: Element | null) =>
      active === null ||
      active === doc.body ||
      active === root ||
      active === fallback ||
      active === focus.arrow
    if (!stillOnPath(held) || !stillOnPath(doc.activeElement)) return true

    const { loading, content } = this.state()
    if (loading || !content) return false
    const position = orderPosition(content, focus.kind, focus.id)
    if (!position) return true
    const { blockId, index, count } = position
    const direction = hilosContactsMoveFocusTarget(
      focus.direction,
      index === 0,
      index === count - 1,
    )
    if (
      blockId === focus.from.blockId &&
      index === focus.from.index &&
      direction === focus.direction
    )
      return false

    const arrow =
      direction &&
      root.querySelector<HTMLButtonElement>(
        `[data-id="${contactsMoveDataId(focus.kind, focus.id, direction)}"]`,
      )
    if (arrow && !arrow.disabled) arrow.focus({ preventScroll: true })
    else fallback.focus({ preventScroll: true })
    return true
  }

  private focusTarget(root: HTMLElement): HTMLElement {
    return this.state().loading
      ? root
      : (this.contentRoot()?.nativeElement ?? root)
  }
}
