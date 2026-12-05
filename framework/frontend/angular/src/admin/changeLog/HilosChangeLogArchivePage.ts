import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  input,
} from '@angular/core'
import {
  CHANGE_LOG_ARCHIVE_NOTE,
  CHANGE_LOG_BATCH_DATABASE_BYTES_FIELD,
  CHANGE_LOG_BATCH_ENTRIES_FIELD,
  CHANGE_LOG_BATCH_FILE_BYTES_FIELD,
  CHANGE_LOG_BATCH_MONTH_FIELD,
  CHANGE_LOG_BATCH_SENT_BACK,
  CHANGE_LOG_BATCH_STATE_FIELD,
  CHANGE_LOG_BATCH_WAIT,
  HILOS_CHANGE_LOG_BATCH_RETURN_COPY,
  HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY,
  changeLogBatchState,
  createHilosChangeLogBatchReturn,
  createHilosChangeLogBatchSendBack,
  createHilosChangeLogBatchesTable,
  formatChangeLogBatchEntries,
  formatChangeLogBatchFileSize,
  formatChangeLogBatchMonth,
  formatChangeLogBatchWeight,
  isChangeLogBatchSentBack,
  type HilosChangeLogBatchesRow,
  type HilosChangeLogReceiptContext,
} from '@hilos/core/admin/change-log'
import {
  HILOS_TABLE_ACTIONS_KEY,
  HilosPages,
  hilosReaderDisplay,
} from '@hilos/core/base'
import {
  HilosAdminPage,
  HilosTableCell,
  HilosViewportTable,
  LoadingButton,
  hilosSignal,
} from '@hilos/angular/base'

import { HilosChangeLogBatchReturnModal } from './HilosChangeLogBatchReturnModal.js'
import { HilosChangeLogBatchSendBackModal } from './HilosChangeLogBatchSendBackModal.js'

/** The live archive of monthly Change Log batches. */
@Component({
  selector: 'hilos-change-log-archive-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosAdminPage,
    HilosChangeLogBatchReturnModal,
    HilosChangeLogBatchSendBackModal,
    HilosTableCell,
    HilosViewportTable,
    LoadingButton,
  ],
  template: `
    <hilos-admin-page
      [page]="page"
      headKind="section"
      tabsLabel="Change Log pages"
    >
      <hilos-viewport-table [controller]="archive().batches.controller">
        <ng-template [hilosTableCell]="keys.month" let-row>
          {{ month(row) }}
        </ng-template>
        <ng-template [hilosTableCell]="keys.entries" let-row>
          {{ entries(row) }}
        </ng-template>
        <ng-template [hilosTableCell]="keys.databaseBytes" let-row>
          {{ weight(row) }}
        </ng-template>
        <ng-template [hilosTableCell]="keys.fileBytes" let-row>
          {{ fileSize(row) }}
        </ng-template>
        <ng-template [hilosTableCell]="keys.state" let-row>
          @let status = batchState(row.state);
          <span
            class="badge border"
            [class]="
              'bg-' +
              status.tone +
              '-subtle text-' +
              status.tone +
              '-emphasis border-' +
              status.tone +
              '-subtle'
            "
          >
            <i class="bi me-1" [class]="status.icon" aria-hidden="true"></i>
            {{ status.label }}
          </span>
          @if (row.returnRefusal !== null) {
            <span
              class="d-block small text-danger-emphasis text-wrap text-break"
              [attr.data-id]="'hilos-change-log-batch-refusal-' + row.month"
            >
              {{ row.returnRefusal }}
            </span>
          } @else if (isSentBack(row)) {
            <span
              class="d-block small text-body-secondary text-wrap text-break"
              [attr.data-id]="'hilos-change-log-batch-sent-back-' + row.month"
            >
              {{ text.sentBack }}
            </span>
          }
        </ng-template>
        <ng-template [hilosTableCell]="keys.actions" let-row>
          @if (row.state === 'archived' && row.canReturn) {
            <button
              hilosLoadingButton
              class="btn-sm btn-outline-primary text-wrap"
              aria-haspopup="dialog"
              [opensWindow]="true"
              [attr.data-id]="'hilos-change-log-batch-return-' + row.month"
              data-hilos-focus-return="change-log-batch-return"
              (click)="archive().returnBatch.open(row.month)"
            >
              {{ text.returnOpen }}
            </button>
          } @else if (row.state === 'returned' && row.canSendBack) {
            <button
              hilosLoadingButton
              class="btn-sm btn-outline-secondary text-wrap"
              aria-haspopup="dialog"
              [opensWindow]="true"
              [attr.data-id]="'hilos-change-log-batch-send-back-' + row.month"
              data-hilos-focus-return="change-log-batch-send-back"
              (click)="archive().sendBack.open(row.month)"
            >
              {{ text.sendBackOpen }}
            </button>
          } @else if (
            row.state === 'transferring' || row.state === 'returning'
          ) {
            <span class="small text-body-secondary">{{ text.wait }}</span>
          }
        </ng-template>
      </hilos-viewport-table>
      <p class="small text-body-secondary mt-2 mb-0">{{ text.note }}</p>
      <hilos-change-log-batch-return-modal
        [confirmation]="archive().returnBatch"
      />
      <hilos-change-log-batch-send-back-modal
        [confirmation]="archive().sendBack"
      />
    </hilos-admin-page>
  `,
})
export class HilosChangeLogArchivePage {
  /** The project's connection, page scope, and tracked actions. */
  readonly context = input.required<HilosChangeLogReceiptContext>()

  protected readonly page = HilosPages.CHANGE_LOG_ARCHIVE
  protected readonly keys = {
    month: CHANGE_LOG_BATCH_MONTH_FIELD,
    entries: CHANGE_LOG_BATCH_ENTRIES_FIELD,
    databaseBytes: CHANGE_LOG_BATCH_DATABASE_BYTES_FIELD,
    fileBytes: CHANGE_LOG_BATCH_FILE_BYTES_FIELD,
    state: CHANGE_LOG_BATCH_STATE_FIELD,
    actions: HILOS_TABLE_ACTIONS_KEY,
  } as const
  protected readonly text = {
    note: CHANGE_LOG_ARCHIVE_NOTE,
    sentBack: CHANGE_LOG_BATCH_SENT_BACK,
    wait: CHANGE_LOG_BATCH_WAIT,
    returnOpen: HILOS_CHANGE_LOG_BATCH_RETURN_COPY.open,
    sendBackOpen: HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY.open,
  } as const
  protected readonly batchState = changeLogBatchState
  protected readonly isSentBack = isChangeLogBatchSentBack
  private readonly readerDisplay = hilosSignal(hilosReaderDisplay)
  protected readonly month = (row: HilosChangeLogBatchesRow): string => {
    this.readerDisplay()
    return formatChangeLogBatchMonth(row)
  }
  protected readonly entries = (row: HilosChangeLogBatchesRow): string => {
    this.readerDisplay()
    return formatChangeLogBatchEntries(row)
  }
  protected readonly weight = (row: HilosChangeLogBatchesRow): string => {
    this.readerDisplay()
    return formatChangeLogBatchWeight(row)
  }
  protected readonly fileSize = (row: HilosChangeLogBatchesRow): string => {
    this.readerDisplay()
    return formatChangeLogBatchFileSize(row)
  }

  protected readonly archive = computed(() => {
    const context = this.context()
    const batches = createHilosChangeLogBatchesTable(context)
    return {
      batches,
      returnBatch: createHilosChangeLogBatchReturn(context, batches),
      sendBack: createHilosChangeLogBatchSendBack(context, batches),
    }
  })

  constructor() {
    effect((onCleanup) => {
      const { batches, returnBatch, sendBack } = this.archive()
      batches.start()
      returnBatch.start()
      sendBack.start()
      onCleanup(() => {
        returnBatch.dispose()
        sendBack.dispose()
        batches.dispose()
      })
    })
  }
}
