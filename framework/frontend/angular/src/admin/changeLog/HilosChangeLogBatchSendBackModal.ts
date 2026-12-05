import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  input,
  viewChild,
} from '@angular/core'
import {
  HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY,
  type HilosChangeLogBatchSendBack,
} from '@hilos/core/admin/change-log'
import {
  HilosActionError,
  HilosEditNotice,
  HilosModal,
  LoadingButton,
} from '@hilos/angular/base'

import { batchConfirmationView } from './HilosChangeLogBatchReturnModal.js'

/** Confirm sending a returned batch back to the archive. */
@Component({
  selector: 'hilos-change-log-batch-send-back-modal',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosActionError, HilosEditNotice, HilosModal, LoadingButton],
  template: `
    <hilos-modal
      [open]="view.open()"
      [title]="title()"
      [busy]="view.saving()"
      initialFocus="dialog"
      (openChange)="confirmation().close()"
    >
      @if (view.target()) {
        <div data-id="hilos-change-log-batch-send-back">
          <div data-id="hilos-change-log-batch-send-back-error">
            <hilos-action-error
              [action]="view.action()"
              [detailsTitle]="copy.refusalTitle"
            />
          </div>
          <p class="mb-2">{{ copy.body }}</p>
          <p class="small text-body-secondary mb-0">{{ copy.note }}</p>
          <hilos-edit-notice
            [kind]="view.notice()?.kind ?? null"
            [text]="view.notice()?.text ?? ''"
            dataId="hilos-change-log-batch-send-back-notice"
          />
        </div>
      }
      <ng-template #modalActions let-requestClose="requestClose">
        <button
          #cancelButton
          type="button"
          class="btn btn-outline-secondary"
          [disabled]="view.saving()"
          data-id="hilos-change-log-batch-send-back-cancel"
          (click)="requestClose()"
        >
          {{ copy.cancel }}
        </button>
        <button
          #confirmButton
          hilosLoadingButton
          class="btn-primary"
          [loading]="view.saving()"
          [disabled]="!view.submitAvailable()"
          data-id="hilos-change-log-batch-send-back-confirm"
          (click)="view.submit()"
        >
          {{ copy.confirm }}
        </button>
      </ng-template>
    </hilos-modal>
  `,
})
export class HilosChangeLogBatchSendBackModal {
  /** The page-owned confirmation for this batch action. */
  readonly confirmation = input.required<HilosChangeLogBatchSendBack>()

  protected readonly copy = HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY
  private readonly confirmButton = viewChild('confirmButton', {
    read: ElementRef<HTMLButtonElement>,
  })
  private readonly cancelButton = viewChild('cancelButton', {
    read: ElementRef<HTMLButtonElement>,
  })
  protected readonly view = batchConfirmationView(
    this.confirmation,
    this.confirmButton,
    this.cancelButton,
    ({ failure, error }) => {
      switch (failure()?.outcome) {
        case 'disconnected':
          return 'The connection dropped before a reply arrived. The result is unknown.'
        case 'timeout':
          return 'The action timed out.'
        default:
          return error()
      }
    },
  )

  protected title(): string {
    const target = this.view.target()
    return target ? this.copy.title(target.label) : ''
  }
}
