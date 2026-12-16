// One contact of an admin /hilos/contacts block: its decorative type icon, the
// link labelled by the contact's label or value, the value as secondary text
// when a label stands in for it, the type label, and a Hidden badge when guests
// do not see the contact. Styling is Bootstrap classes only (styling-rules.md).
import {
  HILOS_CONTACT_DELETE_COPY,
  type HilosAdminContactItem,
} from '@hilos/core/admin/contacts'
import { createSignal } from '@hilos/core/base'
import type { RefObject } from 'react'

import { HilosActionError } from '../../HilosActionError.js'
import { HilosSwitch } from '../../HilosSwitch.js'
import { useSignal } from '../../useSignal.js'
import type { ContactVisibility } from './HilosContactVisibility.js'
import type { ContactOrder, ContactsFocus } from './HilosContactsOrder.js'
import { HilosContactsOrderButtons } from './HilosContactsOrderButtons.js'

const noVisibilityAction = createSignal(null)
const visibilityLabel = 'Show on public page'

/** Props for {@link HilosContactRow}. */
export interface HilosContactRowProps {
  /** The contact the row draws, visible or hidden. */
  contact: HilosAdminContactItem
  /** The page-owned visibility action for this contact. */
  visibility?: ContactVisibility
  /** The live position of the contact inside its block. */
  index: number
  siblingCount: number
  /** The live position of the containing block. */
  blockIndex: number
  /** The page-owned move action for this contact. */
  order: ContactOrder
  lastFocused: RefObject<ContactsFocus | null>
  /** Recheck a focus return deferred by a pointer gesture. */
  focusRetry: number
  /** Open the contact editor. */
  onEdit(id: number): void
  /** Open the deletion confirmation. */
  onDelete(id: number): void
}

/**
 * Draw one contact row of a block card.
 *
 * @param props The contact, its action controls and live position, and the dialog openers.
 */
export function HilosContactRow({
  contact,
  visibility,
  index,
  siblingCount,
  blockIndex,
  order,
  lastFocused,
  focusRetry,
  onEdit,
  onDelete,
}: HilosContactRowProps) {
  const action = useSignal(visibility?.action ?? noVisibilityAction)

  return (
    <li
      className="list-group-item"
      data-id={`contacts-admin-contact-${contact.id}`}
    >
      <HilosContactsOrderButtons
        kind="contact"
        id={contact.id}
        name={contact.displayText}
        index={index}
        siblingCount={siblingCount}
        blockIndex={blockIndex}
        order={order}
        lastFocused={lastFocused}
        focusRetry={focusRetry}
      >
        {(arrows) => (
          <div className="d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div className="d-flex flex-wrap align-items-center gap-2 min-w-0">
              <i
                className={`bi ${contact.icon} flex-shrink-0 text-body-secondary`}
                aria-hidden="true"
              />
              <a href={contact.href} className="fw-medium text-break">
                {contact.displayText}
              </a>
              {contact.label !== null && contact.label !== '' && (
                <span className="small text-body-secondary text-break">
                  {contact.value}
                </span>
              )}
              <span className="small text-body-secondary">
                {contact.typeLabel}
              </span>
            </div>
            <div className="d-flex flex-wrap align-items-center gap-2">
              {!contact.visible && (
                <span
                  className="badge rounded-pill text-bg-secondary"
                  data-id="contacts-admin-contact-hidden"
                >
                  <i className="bi bi-eye-slash me-1" aria-hidden="true" />
                  Hidden
                </span>
              )}
              <HilosSwitch
                className="mb-0"
                checked={contact.visible}
                busy={action?.busy}
                disabled={action === null}
                label={visibilityLabel}
                aria-label={`${visibilityLabel} for ${contact.displayText}`}
                dataId={`contacts-admin-contact-visibility-${contact.id}`}
                onToggle={(visible) => visibility?.toggle?.(visible)}
              />
              {arrows}
              <button
                type="button"
                className="btn btn-sm btn-outline-secondary"
                aria-label={`Edit contact ${contact.displayText}`}
                data-id={`contacts-admin-contact-edit-${contact.id}`}
                onClick={() => onEdit(contact.id)}
              >
                Edit
              </button>
              <button
                type="button"
                className="btn btn-sm btn-outline-danger"
                title={HILOS_CONTACT_DELETE_COPY.open}
                aria-label={HILOS_CONTACT_DELETE_COPY.openFor(
                  contact.displayText,
                )}
                data-id={`contacts-admin-contact-delete-${contact.id}`}
                onClick={() => onDelete(contact.id)}
              >
                <i className="bi bi-trash" aria-hidden="true" />
                <span className="d-md-none ms-1">
                  {HILOS_CONTACT_DELETE_COPY.confirm}
                </span>
              </button>
            </div>
          </div>
        )}
      </HilosContactsOrderButtons>
      {action && (
        <HilosActionError
          action={action}
          detailsTitle="Couldn't change the contact's public visibility"
        />
      )}
    </li>
  )
}
