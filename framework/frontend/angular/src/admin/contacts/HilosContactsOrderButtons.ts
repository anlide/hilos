import {
  ChangeDetectionStrategy,
  Component,
  input,
  output,
} from '@angular/core'
import { LoadingButton } from '@hilos/angular/base'
import {
  HILOS_CONTACTS_MOVE_COPY,
  type HilosContactsMoveDirection,
} from '@hilos/core/admin/contacts'

export type ContactsOrderKind = 'block' | 'contact'

export function contactsMoveDataId(
  kind: ContactsOrderKind,
  id: number,
  direction: HilosContactsMoveDirection,
): string {
  return `contacts-admin-${kind}-move-${direction}-${id}`
}

/** One pair of arrows in a block head or contact row. */
@Component({
  selector: 'hilos-contacts-order-buttons',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [LoadingButton],
  host: { class: 'd-inline-flex gap-2' },
  template: `
    @for (direction of directions; track direction) {
      @let name = label(direction);
      <button
        hilosLoadingButton
        class="btn-sm btn-outline-secondary"
        [loading]="busy()"
        [disabled]="direction === 'up' ? isFirst() : isLast()"
        [title]="name"
        [attr.aria-label]="name"
        [attr.data-id]="dataId(direction)"
        (click)="move.emit(direction)"
      >
        <i
          class="bi"
          [class.bi-arrow-up]="direction === 'up'"
          [class.bi-arrow-down]="direction === 'down'"
          aria-hidden="true"
        ></i>
      </button>
    }
  `,
})
export class HilosContactsOrderButtons {
  readonly kind = input.required<ContactsOrderKind>()
  readonly id = input.required<number>()
  readonly name = input.required<string>()
  readonly isFirst = input.required<boolean>()
  readonly isLast = input.required<boolean>()
  readonly busy = input.required<boolean>()
  readonly move = output<HilosContactsMoveDirection>()

  protected readonly directions = ['up', 'down'] as const

  protected label(direction: HilosContactsMoveDirection): string {
    return this.kind() === 'block'
      ? HILOS_CONTACTS_MOVE_COPY.blockFor(this.name(), direction)
      : HILOS_CONTACTS_MOVE_COPY.contactFor(this.name(), direction)
  }

  protected dataId(direction: HilosContactsMoveDirection): string {
    return contactsMoveDataId(this.kind(), this.id(), direction)
  }
}
