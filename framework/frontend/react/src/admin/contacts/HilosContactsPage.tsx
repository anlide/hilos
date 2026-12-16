// Admin /hilos/contacts page: the section view rendering the intro line, every
// contact block and contact (including empty blocks and hidden contacts) in
// `(position, id)` order under the shared section head. A viewer of the admin
// view mode sees the same page: the server already opens the intro line, every
// block and every contact to them. Styling is Bootstrap classes only, no CSS of
// its own (styling-rules.md).
import {
  useCallback,
  useEffect,
  useLayoutEffect,
  useMemo,
  useRef,
  useState,
} from 'react'
import {
  createHilosContactAdd,
  createHilosContactDelete,
  createHilosContactEdit,
  createHilosContactsAdmin,
  createHilosContactsBlockAdd,
  createHilosContactsBlockDelete,
  createHilosContactsBlockEdit,
  createHilosContactsIntroLineEdit,
  HILOS_CONTACT_ADD_COPY,
  HILOS_CONTACTS_BLOCK_ADD_COPY,
  HILOS_CONTACTS_BLOCK_DELETE_COPY,
  HILOS_CONTACTS_BLOCK_EDIT_COPY,
  HILOS_CONTACTS_INTRO_LINE_EDIT_COPY,
  type HilosContactsAdminContext,
} from '@hilos/core/admin/contacts'
import {
  computedSignal,
  HilosPages,
  registerFocusReturnFallback,
} from '@hilos/core/base'

import { HilosAdminPage } from '../../HilosAdminPage.js'
import { HilosSkeleton } from '../../HilosSkeleton.js'
import { useSignal } from '../../useSignal.js'
import { HilosContactDelete } from './HilosContactDelete.js'
import { HilosContactModal } from './HilosContactModal.js'
import { HilosContactRow } from './HilosContactRow.js'
import {
  ContactVisibilityOwner,
  useContactVisibility,
} from './HilosContactVisibility.js'
import { HilosContactsBlockAdd } from './HilosContactsBlockAdd.js'
import { HilosContactsBlockDelete } from './HilosContactsBlockDelete.js'
import { HilosContactsBlockEdit } from './HilosContactsBlockEdit.js'
import { HilosContactsIntroLineEdit } from './HilosContactsIntroLineEdit.js'
import {
  ContactsOrderOwner,
  restoreContactsFocus,
  useContactsOrder,
  type ContactsFocus,
} from './HilosContactsOrder.js'
import { HilosContactsOrderButtons } from './HilosContactsOrderButtons.js'

/** Props for {@link HilosContactsPage}. */
export interface HilosContactsPageProps {
  /** The project's current page scopes and action lifecycle. */
  context: HilosContactsAdminContext
}

interface ContactsGeneration {
  context: HilosContactsAdminContext
  source: ReturnType<typeof createHilosContactsAdmin>
  blockAdd: ReturnType<typeof createHilosContactsBlockAdd>
  blockEdit: ReturnType<typeof createHilosContactsBlockEdit>
  blockDelete: ReturnType<typeof createHilosContactsBlockDelete>
  introLineEdit: ReturnType<typeof createHilosContactsIntroLineEdit>
  contactAdd: ReturnType<typeof createHilosContactAdd>
  contactEdit: ReturnType<typeof createHilosContactEdit>
  contactDelete: ReturnType<typeof createHilosContactDelete>
}

/**
 * Draw the Contacts section and own its dialog controllers for this context.
 *
 * @param props The project's page scopes and action lifecycle.
 */
export function HilosContactsPage({ context }: HilosContactsPageProps) {
  const [generation, setGeneration] = useState<ContactsGeneration | null>(null)

  useEffect(() => {
    const source = createHilosContactsAdmin(context)
    const blockAdd = createHilosContactsBlockAdd(
      context,
      computedSignal(() => source.get().loading),
    )
    const blockEdit = createHilosContactsBlockEdit(context, source)
    const blockDelete = createHilosContactsBlockDelete(context, source)
    const introLineEdit = createHilosContactsIntroLineEdit(context, source)
    const contactAdd = createHilosContactAdd(context, source)
    const contactEdit = createHilosContactEdit(context, source)
    const contactDelete = createHilosContactDelete(context, source)
    const controllers = [
      blockAdd,
      blockEdit,
      blockDelete,
      introLineEdit,
      contactAdd,
      contactEdit,
      contactDelete,
    ]
    for (const controller of controllers) controller.start()
    setGeneration({
      context,
      source,
      blockAdd,
      blockEdit,
      blockDelete,
      introLineEdit,
      contactAdd,
      contactEdit,
      contactDelete,
    })

    return () => {
      for (const controller of controllers) controller.dispose()
    }
  }, [context])

  return (
    <HilosAdminPage page={HilosPages.CONTACTS} headKind="section">
      {generation?.context === context ? (
        <ContactsContent {...generation} />
      ) : (
        <HilosSkeleton />
      )}
    </HilosAdminPage>
  )
}

function ContactsContent({
  context,
  source,
  blockAdd,
  blockEdit,
  blockDelete,
  introLineEdit,
  contactAdd,
  contactEdit,
  contactDelete,
}: ContactsGeneration) {
  const state = useSignal(source)
  const visibility = useContactVisibility(context, state)
  const scope = useSignal(
    useMemo(() => computedSignal(() => context.scopes.page()), [context]),
  )
  const [rowScope, setRowScope] = useState({ scope, context, generation: 0 })
  if (rowScope.scope !== scope || rowScope.context !== context) {
    setRowScope({ scope, context, generation: rowScope.generation + 1 })
  }
  const ordering = useContactsOrder(state, rowScope.generation)
  const [hasContent, setHasContent] = useState(!state.loading)
  const contentRoot = useRef<HTMLDivElement>(null)
  const lastFocused = useRef<ContactsFocus | null>(null)
  const [focusRetry, setFocusRetry] = useState(0)
  const bindContentRoot = useCallback((root: HTMLDivElement | null) => {
    if (!root) return
    contentRoot.current = root
    const releaseFallback = registerFocusReturnFallback(root, () => root)
    const document = root.ownerDocument
    const rememberFocus = (event: FocusEvent) => {
      const target = event.target
      // React can restore the same node during a move before React events resume.
      if (target === document.body || target === lastFocused.current?.element)
        return
      lastFocused.current =
        target instanceof HTMLElement && root.contains(target)
          ? { element: target }
          : null
    }
    const beginPointer = (event: PointerEvent) => {
      const held = lastFocused.current
      if (
        !held ||
        held.pointer ||
        event.composedPath().includes(held.element)
      ) {
        return
      }
      const active = document.activeElement
      if (
        active === held.element ||
        active === document.body ||
        active === null
      ) {
        held.pointer = { id: event.pointerId, deferred: false }
      }
    }
    const finishPointer = (
      event: PointerEvent,
      outcome: 'completed' | 'canceled',
    ) => {
      const held = lastFocused.current
      if (!held) return
      const pointer = held.pointer
      if (!pointer || pointer.id !== event.pointerId) return
      delete held.pointer
      if (
        outcome === 'completed' &&
        document.activeElement === document.body &&
        !event.composedPath().includes(held.element)
      ) {
        lastFocused.current = null
      } else if (pointer.deferred) {
        // Let the arrows and then the fallback read the latest committed DOM.
        setFocusRetry((retry) => retry + 1)
      }
    }
    const endPointer = (event: PointerEvent) =>
      finishPointer(event, 'completed')
    const cancelPointer = (event: PointerEvent) =>
      finishPointer(event, 'canceled')
    // Let the arrow's React onFocus attach the move owner after this capture.
    document.addEventListener('focusin', rememberFocus, true)
    document.addEventListener('pointerdown', beginPointer, true)
    document.addEventListener('pointerup', endPointer, true)
    document.addEventListener('pointercancel', cancelPointer, true)
    return () => {
      document.removeEventListener('focusin', rememberFocus, true)
      document.removeEventListener('pointerdown', beginPointer, true)
      document.removeEventListener('pointerup', endPointer, true)
      document.removeEventListener('pointercancel', cancelPointer, true)
      releaseFallback()
      contentRoot.current = null
      lastFocused.current = null
    }
  }, [])

  useLayoutEffect(() => {
    if (!state.loading) setHasContent(true)
  }, [state.loading])

  // An acknowledgement can return focus to the opener before a subsequent
  // list delta removes it. Move focus only if the user has lost that control.
  useLayoutEffect(() => {
    const root = contentRoot.current
    const held = lastFocused.current
    if (!root || !held || held.element === root) return
    // The row still owns its arrow while the live list is temporarily absent.
    if (state.loading && held.arrow) {
      for (const { order } of ordering.values()) {
        if (held.arrow.order === order) return
      }
    }
    const active = root.ownerDocument.activeElement
    if (
      (!root.contains(held.element) || held.element.closest('[hidden]')) &&
      (active === root.ownerDocument.body ||
        active === held.element ||
        active === null)
    ) {
      restoreContactsFocus(held, root, { preventScroll: true })
    }
  }, [state, ordering, focusRetry])

  return (
    <>
      {state.loading && <HilosSkeleton />}
      {(!state.loading || hasContent) && (
        <div
          ref={bindContentRoot}
          tabIndex={-1}
          data-id="contacts-admin-content"
        >
          {/* Keep the fallback and the intro opener mounted during a snapshot wait. */}
          <div hidden={state.loading}>
            <section
              className="border rounded-3 p-3 mb-4"
              data-id="contacts-admin-intro"
            >
              <div className="d-flex align-items-center justify-content-between gap-2 mb-1">
                <h2 className="h6 text-uppercase text-body-secondary mb-0">
                  Intro line
                </h2>
                <button
                  type="button"
                  className="btn btn-sm btn-outline-secondary"
                  aria-label={HILOS_CONTACTS_INTRO_LINE_EDIT_COPY.title}
                  data-id="contacts-intro-line-edit-open"
                  onClick={() => introLineEdit.open()}
                >
                  {HILOS_CONTACTS_INTRO_LINE_EDIT_COPY.open}
                </button>
              </div>
              {state.introLine !== '' ? (
                <p
                  className="mb-0 text-break"
                  data-id="contacts-admin-intro-line"
                >
                  {state.introLine}
                </p>
              ) : (
                <p
                  className="mb-0 text-body-secondary"
                  data-id="contacts-admin-intro-empty"
                >
                  No intro line set.
                </p>
              )}
            </section>

            <div className="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
              <h2 className="h6 text-uppercase text-body-secondary mb-0">
                Blocks
              </h2>
              <button
                type="button"
                className="btn btn-primary btn-sm"
                data-id="contacts-admin-block-add-open"
                onClick={blockAdd.open}
              >
                <i className="bi bi-plus-lg me-1" aria-hidden="true" />
                {HILOS_CONTACTS_BLOCK_ADD_COPY.open}
              </button>
            </div>

            {state.blocks.length === 0 ? (
              <div
                className="border rounded-3 p-4 text-center text-body-secondary"
                data-id="contacts-admin-empty"
              >
                No contact blocks yet.
              </div>
            ) : (
              state.blocks.map((block, blockIndex) => (
                <section
                  key={`${rowScope.generation}:${block.id}`}
                  className="card mb-3"
                  data-id={`contacts-admin-block-${block.id}`}
                >
                  <div className="card-header">
                    <HilosContactsOrderButtons
                      kind="block"
                      id={block.id}
                      name={block.title}
                      index={blockIndex}
                      siblingCount={state.blocks.length}
                      order={ordering.get(`block:${block.id}`)!.order}
                      lastFocused={lastFocused}
                      focusRetry={focusRetry}
                    >
                      {(arrows) => (
                        <div className="d-flex flex-wrap align-items-start justify-content-between gap-2">
                          <div className="min-w-0">
                            <h3 className="h5 mb-0 text-break">
                              {block.title}
                            </h3>
                            {block.description ? (
                              <p className="small text-body-secondary mb-0 mt-1 text-break">
                                {block.description}
                              </p>
                            ) : null}
                          </div>
                          <div className="d-flex flex-wrap align-items-center gap-2 flex-shrink-0">
                            <button
                              type="button"
                              className="btn btn-sm btn-outline-primary"
                              data-id={`contacts-admin-add-contact-${block.id}`}
                              onClick={() => contactAdd.open(block.id)}
                            >
                              <i
                                className="bi bi-plus-lg me-1"
                                aria-hidden="true"
                              />
                              {HILOS_CONTACT_ADD_COPY.openLabel}
                            </button>
                            {arrows}
                            <button
                              type="button"
                              className="btn btn-sm btn-outline-secondary"
                              aria-label={HILOS_CONTACTS_BLOCK_EDIT_COPY.openForBlock(
                                block.title,
                              )}
                              data-id={`contacts-block-edit-open-${block.id}`}
                              onClick={() => blockEdit.open(block.id)}
                            >
                              {HILOS_CONTACTS_BLOCK_EDIT_COPY.open}
                            </button>
                            <button
                              type="button"
                              className="btn btn-sm btn-outline-danger"
                              title={HILOS_CONTACTS_BLOCK_DELETE_COPY.open}
                              aria-label={HILOS_CONTACTS_BLOCK_DELETE_COPY.openForBlock(
                                block.title,
                              )}
                              data-id={`contacts-block-delete-open-${block.id}`}
                              onClick={() => blockDelete.open(block.id)}
                            >
                              <i className="bi bi-trash" aria-hidden="true" />
                              <span className="d-md-none ms-1">
                                {HILOS_CONTACTS_BLOCK_DELETE_COPY.confirm}
                              </span>
                            </button>
                          </div>
                        </div>
                      )}
                    </HilosContactsOrderButtons>
                  </div>
                  {block.contacts.length === 0 ? (
                    <div className="card-body">
                      <p
                        className="small text-body-secondary mb-0"
                        data-id="contacts-admin-block-empty"
                      >
                        No contacts in this block yet.
                      </p>
                    </div>
                  ) : (
                    <ul className="list-group list-group-flush">
                      {block.contacts.map((contact, index) => (
                        <HilosContactRow
                          key={contact.id}
                          contact={contact}
                          visibility={visibility.get(contact.id)}
                          index={index}
                          siblingCount={block.contacts.length}
                          blockIndex={blockIndex}
                          order={ordering.get(`contact:${contact.id}`)!.order}
                          lastFocused={lastFocused}
                          focusRetry={focusRetry}
                          onEdit={contactEdit.open}
                          onDelete={contactDelete.open}
                        />
                      ))}
                    </ul>
                  )}
                </section>
              ))
            )}
          </div>
        </div>
      )}
      <HilosContactsIntroLineEdit edit={introLineEdit} />
      <HilosContactsBlockAdd add={blockAdd} />
      <HilosContactsBlockEdit edit={blockEdit} />
      <HilosContactsBlockDelete remove={blockDelete} />
      <HilosContactModal
        add={contactAdd}
        edit={contactEdit}
        blocks={state.blocks}
        contactTypes={state.contactTypes}
      />
      <HilosContactDelete remove={contactDelete} />
      {[...ordering].map(([key, row]) => (
        <ContactsOrderOwner
          key={`${rowScope.generation}:${key}`}
          row={row}
          context={context}
        />
      ))}
      {[...visibility].map(([id, owner]) => (
        <ContactVisibilityOwner
          key={owner.key}
          id={id}
          owner={owner}
          actions={context.actions}
        />
      ))}
    </>
  )
}
