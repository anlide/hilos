// HilosContactRow — one contact of a block on the admin /hilos/contacts page:
// the decorative type icon, the link (label, or value when the label is empty),
// the value as secondary text when a label is set, the type label, and the
// Hidden badge of a contact guests do not see. The row is the list item itself
// (an attribute selector on `li`), so the block's list keeps `ul > li`. The
// trailing group holds the row's controls. Bootstrap classes only.
import {
  ChangeDetectionStrategy,
  Component,
  input,
  output,
} from '@angular/core'
import {
  HILOS_CONTACT_DELETE_COPY,
  type HilosAdminContactItem,
  type HilosContactsMoveDirection,
} from '@hilos/core/admin/contacts'
import {
  HilosActionError,
  HilosSwitch,
  injectLookOnly,
  type HilosTrackedAction,
} from '@hilos/angular/base'

import { HilosContactsOrderButtons } from './HilosContactsOrderButtons.js'

/** One admin contact row: link, secondary value, type and visibility badge. */
@Component({
  selector: 'li[hilosContactRow]',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosActionError, HilosContactsOrderButtons, HilosSwitch],
  host: { class: 'list-group-item' },
  template: `
    @let row = contact();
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
        @if (!row.visible) {
          <span
            class="badge rounded-pill text-bg-secondary"
            data-id="contacts-admin-contact-hidden"
            ><i class="bi bi-eye-slash me-1" aria-hidden="true"></i>Hidden</span
          >
        }
        <hilos-switch
          class="mb-0"
          [checked]="row.visible"
          [busy]="visibility().busy()"
          [label]="visibilityLabel"
          [aria-label]="visibilityLabel + ' for ' + row.displayText"
          [dataId]="'contacts-admin-contact-visibility-' + row.id"
          (toggle)="toggleVisibility($event)"
        />
        <hilos-contacts-order-buttons
          kind="contact"
          [id]="row.id"
          [name]="row.displayText"
          [isFirst]="isFirst()"
          [isLast]="isLast()"
          [busy]="moving()"
          (move)="move.emit($event)"
        />
        <button
          type="button"
          class="btn btn-sm btn-outline-secondary"
          [attr.aria-label]="'Edit contact ' + row.displayText"
          [attr.data-id]="'contacts-admin-contact-edit-' + row.id"
          (click)="edit.emit()"
        >
          Edit
        </button>
        <button
          type="button"
          class="btn btn-sm btn-outline-danger"
          [title]="deleteCopy.open"
          [attr.aria-label]="deleteCopy.openFor(row.displayText)"
          [attr.data-id]="'contacts-admin-contact-delete-' + row.id"
          (click)="remove.emit()"
        >
          <i class="bi bi-trash" aria-hidden="true"></i>
          <span class="d-md-none ms-1">{{ deleteCopy.confirm }}</span>
        </button>
      </div>
    </div>
    <hilos-action-error
      [action]="visibility()"
      [detailsTitle]="visibilityRefusalTitle"
    />
  `,
})
export class HilosContactRow {
  /** The contact this row draws, visible or hidden. */
  readonly contact = input.required<HilosAdminContactItem>()
  readonly visibility = input.required<HilosTrackedAction>()
  readonly isFirst = input.required<boolean>()
  readonly isLast = input.required<boolean>()
  readonly moving = input.required<boolean>()
  readonly setVisibility = output<boolean>()
  readonly move = output<HilosContactsMoveDirection>()
  readonly edit = output<void>()
  readonly remove = output<void>()

  protected readonly visibilityLabel = 'Show on public page'
  protected readonly visibilityRefusalTitle =
    "Couldn't change the contact's public visibility"
  protected readonly deleteCopy = HILOS_CONTACT_DELETE_COPY
  private readonly lookOnly = injectLookOnly()

  protected toggleVisibility(visible: boolean): void {
    if (!this.lookOnly.locked()) this.setVisibility.emit(visible)
  }
}
