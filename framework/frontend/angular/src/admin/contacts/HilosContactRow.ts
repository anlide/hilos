// HilosContactRow — one contact of a block on the admin /hilos/contacts page:
// the decorative type icon, the link (label, or value when the label is empty),
// the value as secondary text when a label is set, the type label, and the
// Hidden badge of a contact guests do not see. The row is the list item itself
// (an attribute selector on `li`), so the block's list keeps `ul > li`. The
// trailing group is where the row's controls stand. Internal to the section, not
// exported. Bootstrap classes only (styling-rules.md).
import { ChangeDetectionStrategy, Component, input } from '@angular/core'
import type { HilosAdminContactItem } from '@hilos/core/admin/contacts'

/** One admin contact row: link, secondary value, type and visibility badge. */
@Component({
  selector: 'li[hilosContactRow]',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { class: 'list-group-item' },
  template: `
    <div
      class="d-flex flex-wrap align-items-center justify-content-between gap-2"
    >
      <div class="d-flex flex-wrap align-items-center gap-2 min-w-0">
        <i
          [class]="
            'bi ' + contact().icon + ' flex-shrink-0 text-body-secondary'
          "
          aria-hidden="true"
        ></i>
        <a [href]="contact().href" class="fw-medium text-break">{{
          contact().displayText
        }}</a>
        @if (contact().label !== null && contact().label !== '') {
          <span class="small text-body-secondary text-break">{{
            contact().value
          }}</span>
        }
        <span class="small text-body-secondary">{{ contact().typeLabel }}</span>
      </div>
      <div class="d-flex flex-wrap align-items-center gap-2">
        @if (!contact().visible) {
          <span
            class="badge rounded-pill text-bg-secondary"
            data-id="contacts-admin-contact-hidden"
            ><i class="bi bi-eye-slash me-1" aria-hidden="true"></i>Hidden</span
          >
        }
      </div>
    </div>
  `,
})
export class HilosContactRow {
  /** The contact this row draws, visible or hidden. */
  readonly contact = input.required<HilosAdminContactItem>()
}
