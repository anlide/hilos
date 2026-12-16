// One contact of an admin /hilos/contacts block: its decorative type icon, the
// link labelled by the contact's label or value, the value as secondary text
// when a label stands in for it, the type label, and a Hidden badge when guests
// do not see the contact. Styling is Bootstrap classes only (styling-rules.md).
import type { HilosAdminContactItem } from '@hilos/core/admin/contacts'

/** Props for {@link HilosContactRow}. */
export interface HilosContactRowProps {
  /** The contact the row draws, visible or hidden. */
  contact: HilosAdminContactItem
}

/**
 * Draw one contact row of a block card.
 *
 * @param props The contact to draw.
 */
export function HilosContactRow({ contact }: HilosContactRowProps) {
  return (
    <li
      className="list-group-item"
      data-id={`contacts-admin-contact-${contact.id}`}
    >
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
          <span className="small text-body-secondary">{contact.typeLabel}</span>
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
        </div>
      </div>
    </li>
  )
}
