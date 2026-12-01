import {
  ChangeDetectionStrategy,
  Component,
  input,
  output,
} from '@angular/core'
import {
  HILOS_ACCOUNT_MERGE_WINDOW_COPY,
  HILOS_USER_MERGE_COPY,
} from '@hilos/core/admin/users'

@Component({
  selector: 'hilos-user-merge-section',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div
      class="hilos-stack mb-4"
      [class.bg-body-tertiary]="status() === null"
      [class.rounded]="status() === null"
      data-id="hilos-user-merge"
    >
      <div [class]="rowClass + ' invisible'" aria-hidden="true" inert>
        <span class="flex-grow-1 text-truncate">{{ copy.releasing }}</span>
        <span [class]="actionClass">{{ viewLabel }}</span>
      </div>
      @if (status() !== null) {
        <div [class]="rowClass">
          <span
            class="flex-grow-1 text-truncate"
            data-id="hilos-user-merge-status"
            >{{ status() }}</span
          >
          <button
            type="button"
            [class]="actionClass"
            data-id="hilos-user-merge-view"
            (click)="viewMerge($event)"
          >
            {{ viewLabel }}
          </button>
        </div>
      }
    </div>
  `,
})
export class HilosUserMergeSection {
  /** The current merge status, or null while no operation can be read. */
  readonly status = input<string | null>(null)
  readonly view = output<void>()

  protected readonly copy = HILOS_USER_MERGE_COPY
  protected readonly viewLabel = HILOS_ACCOUNT_MERGE_WINDOW_COPY.view
  protected readonly rowClass =
    'alert alert-secondary mb-0 d-flex align-items-center gap-2'
  protected readonly actionClass =
    'btn btn-sm btn-secondary flex-shrink-0 text-nowrap'

  /** Keep the clicked control as the modal's focus return target. */
  protected viewMerge(event: MouseEvent): void {
    if (event.currentTarget instanceof HTMLButtonElement) {
      event.currentTarget.focus()
    }
    this.view.emit()
  }
}
