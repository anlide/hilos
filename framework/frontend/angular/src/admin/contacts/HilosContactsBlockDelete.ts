import {
  ChangeDetectionStrategy,
  Component,
  effect,
  input,
  signal,
} from '@angular/core'
import {
  HILOS_CONTACTS_BLOCK_DELETE_COPY,
  type HilosContactsBlockDelete as BlockDelete,
} from '@hilos/core/admin/contacts'
import {
  HilosActionError,
  HilosEditNotice,
  HilosModal,
  LoadingButton,
  injectLookOnly,
  mirrorHilosSignal,
} from '@hilos/angular/base'

import { createContactsDialogAction } from './contactsDialogAction.js'

/** Confirm deletion of the captured block and all of its contacts. */
@Component({
  selector: 'hilos-contacts-block-delete',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosActionError, HilosEditNotice, HilosModal, LoadingButton],
  template: `
    <hilos-modal
      [open]="opened()"
      (openChange)="$event || remove().close()"
      [title]="copy.title"
      [busy]="saving()"
      initialFocus="dialog"
    >
      @if (target(); as held) {
        <div data-id="contacts-block-delete">
          <div data-id="contacts-block-delete-error">
            <hilos-action-error
              [action]="action()"
              [detailsTitle]="copy.refusalTitle"
            />
          </div>
          <p class="mb-0 text-break" data-id="contacts-block-delete-summary">
            {{ copy.body(held.expectedTitle, held.expectedContactCount) }}
          </p>
          <hilos-edit-notice
            [kind]="notice()?.kind ?? null"
            [text]="notice()?.text ?? ''"
            dataId="contacts-block-delete-notice"
          />
        </div>
      }
      <ng-template #modalActions let-requestClose="requestClose">
        <button
          type="button"
          class="btn btn-secondary"
          [disabled]="saving()"
          data-id="contacts-block-delete-cancel"
          (click)="requestClose()"
        >
          {{ copy.cancel }}
        </button>
        <button
          hilosLoadingButton
          class="btn-danger"
          type="button"
          [loading]="saving()"
          [disabled]="!submitAvailable()"
          data-id="contacts-block-delete-confirm"
          (click)="submit()"
        >
          {{ copy.confirm }}
        </button>
      </ng-template>
    </hilos-modal>
  `,
})
export class HilosContactsBlockDelete {
  readonly remove = input.required<BlockDelete>()

  protected readonly copy = HILOS_CONTACTS_BLOCK_DELETE_COPY
  protected readonly opened = signal(false)
  protected readonly target =
    signal<ReturnType<BlockDelete['target']['get']>>(null)
  protected readonly saving = signal(false)
  protected readonly submitAvailable = signal(false)
  protected readonly notice =
    signal<ReturnType<BlockDelete['notice']['get']>>(null)

  private readonly lookOnly = injectLookOnly()
  private readonly attempt = createContactsDialogAction()
  protected readonly action = this.attempt.action

  constructor() {
    effect((onCleanup) => {
      const remove = this.remove()
      const stop = [
        mirrorHilosSignal(remove.openState, this.opened),
        mirrorHilosSignal(remove.target, this.target),
        mirrorHilosSignal(remove.saving, this.saving),
        mirrorHilosSignal(remove.submitAvailable, this.submitAvailable),
        mirrorHilosSignal(remove.notice, this.notice),
        this.attempt.bind(remove.openState),
      ]
      onCleanup(() => stop.forEach((release) => release()))
    })
  }

  protected submit(): void {
    if (!this.lookOnly.locked()) void this.remove().submit(this.attempt.run)
  }
}
