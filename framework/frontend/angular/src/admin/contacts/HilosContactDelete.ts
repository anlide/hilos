import {
  ChangeDetectionStrategy,
  Component,
  effect,
  input,
  signal,
} from '@angular/core'
import {
  HILOS_CONTACT_DELETE_COPY,
  type HilosContactDelete as ContactDelete,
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

/** Confirm deletion of the captured contact. */
@Component({
  selector: 'hilos-contact-delete',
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
        <div data-id="hilos-contacts-contact-delete">
          <div data-id="hilos-contacts-contact-delete-error">
            <hilos-action-error
              [action]="action()"
              [detailsTitle]="copy.refusalTitle"
            />
          </div>
          <p class="mb-2 text-break">{{ copy.body(held.blockTitle) }}</p>
          <p
            class="mb-1 fw-medium text-break"
            data-id="hilos-contacts-contact-delete-label"
          >
            {{ held.displayText }}
          </p>
          @if (held.label) {
            <p
              class="mb-0 small text-body-secondary text-break"
              data-id="hilos-contacts-contact-delete-value"
            >
              {{ held.value }} · {{ held.typeLabel }}
            </p>
          } @else {
            <p
              class="mb-0 small text-body-secondary text-break"
              data-id="hilos-contacts-contact-delete-type"
            >
              {{ held.typeLabel }}
            </p>
          }
          <hilos-edit-notice
            [kind]="notice()?.kind ?? null"
            [text]="notice()?.text ?? ''"
            dataId="hilos-contacts-contact-delete-notice"
          />
        </div>
      }

      <ng-template #modalActions let-requestClose="requestClose">
        <button
          type="button"
          class="btn btn-secondary"
          [disabled]="saving()"
          data-id="hilos-contacts-contact-delete-cancel"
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
          data-id="hilos-contacts-contact-delete-confirm"
          (click)="submit()"
        >
          {{ copy.confirm }}
        </button>
      </ng-template>
    </hilos-modal>
  `,
})
export class HilosContactDelete {
  readonly remove = input.required<ContactDelete>()

  protected readonly copy = HILOS_CONTACT_DELETE_COPY
  protected readonly opened = signal(false)
  protected readonly target =
    signal<ReturnType<ContactDelete['target']['get']>>(null)
  protected readonly saving = signal(false)
  protected readonly submitAvailable = signal(false)
  protected readonly notice =
    signal<ReturnType<ContactDelete['notice']['get']>>(null)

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
