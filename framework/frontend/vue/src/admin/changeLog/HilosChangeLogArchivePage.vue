<script setup lang="ts">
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
  type HilosChangeLogReceiptContext,
} from '@hilos/core/admin/change-log'
import { HilosPages } from '@hilos/core/base'
import { onMounted, onUnmounted } from 'vue'

import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosViewportTable from '../../HilosViewportTable.vue'
import LoadingButton from '../../LoadingButton.vue'
import HilosChangeLogBatchReturnModal from './HilosChangeLogBatchReturnModal.vue'
import HilosChangeLogBatchSendBackModal from './HilosChangeLogBatchSendBackModal.vue'

const props = defineProps<{
  /** The project's connection, page scope, and tracked actions. */
  context: HilosChangeLogReceiptContext
}>()

const batches = createHilosChangeLogBatchesTable(props.context)
const confirmation = createHilosChangeLogBatchReturn(props.context, batches)
const sendBack = createHilosChangeLogBatchSendBack(props.context, batches)

onMounted(() => {
  batches.start()
  confirmation.start()
  sendBack.start()
})
onUnmounted(() => {
  confirmation.dispose()
  sendBack.dispose()
  batches.dispose()
})
</script>

<template>
  <HilosAdminPage
    :page="HilosPages.CHANGE_LOG_ARCHIVE"
    head-kind="section"
    tabs-label="Change Log pages"
  >
    <HilosViewportTable :controller="batches.controller">
      <template #[`cell-${CHANGE_LOG_BATCH_MONTH_FIELD}`]="{ row }">
        {{ formatChangeLogBatchMonth(row) }}
      </template>
      <template #[`cell-${CHANGE_LOG_BATCH_ENTRIES_FIELD}`]="{ row }">
        {{ formatChangeLogBatchEntries(row) }}
      </template>
      <template #[`cell-${CHANGE_LOG_BATCH_DATABASE_BYTES_FIELD}`]="{ row }">
        {{ formatChangeLogBatchWeight(row) }}
      </template>
      <template #[`cell-${CHANGE_LOG_BATCH_FILE_BYTES_FIELD}`]="{ row }">
        {{ formatChangeLogBatchFileSize(row) }}
      </template>
      <template #[`cell-${CHANGE_LOG_BATCH_STATE_FIELD}`]="{ row }">
        <span
          class="badge border"
          :class="`bg-${changeLogBatchState(row.state).tone}-subtle text-${changeLogBatchState(row.state).tone}-emphasis border-${changeLogBatchState(row.state).tone}-subtle`"
        >
          <i
            class="bi me-1"
            :class="changeLogBatchState(row.state).icon"
            aria-hidden="true"
          ></i>
          {{ changeLogBatchState(row.state).label }}
        </span>
        <span
          v-if="row.returnRefusal !== null"
          class="d-block small text-danger-emphasis text-wrap text-break"
          :data-id="`hilos-change-log-batch-refusal-${row.month}`"
        >
          {{ row.returnRefusal }}
        </span>
        <span
          v-else-if="isChangeLogBatchSentBack(row)"
          class="d-block small text-body-secondary text-wrap text-break"
          :data-id="`hilos-change-log-batch-sent-back-${row.month}`"
        >
          {{ CHANGE_LOG_BATCH_SENT_BACK }}
        </span>
      </template>
      <template #cell-actions="{ row }">
        <LoadingButton
          v-if="row.state === 'archived' && row.canReturn"
          class="btn-sm btn-outline-primary text-wrap"
          aria-haspopup="dialog"
          opens-window
          :data-id="`hilos-change-log-batch-return-${row.month}`"
          data-hilos-focus-return="change-log-open"
          @click="confirmation.open(row.month)"
        >
          {{ HILOS_CHANGE_LOG_BATCH_RETURN_COPY.open }}
        </LoadingButton>
        <LoadingButton
          v-else-if="row.state === 'returned' && row.canSendBack"
          class="btn-sm btn-outline-secondary text-wrap"
          aria-haspopup="dialog"
          opens-window
          :data-id="`hilos-change-log-batch-send-back-${row.month}`"
          data-hilos-focus-return="change-log-open"
          @click="sendBack.open(row.month)"
        >
          {{ HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY.open }}
        </LoadingButton>
        <span
          v-else-if="row.state === 'transferring' || row.state === 'returning'"
          class="small text-body-secondary"
        >
          {{ CHANGE_LOG_BATCH_WAIT }}
        </span>
      </template>
    </HilosViewportTable>
    <p class="small text-body-secondary mt-2 mb-0">
      {{ CHANGE_LOG_ARCHIVE_NOTE }}
    </p>
    <HilosChangeLogBatchReturnModal :confirmation="confirmation" />
    <HilosChangeLogBatchSendBackModal :confirmation="sendBack" />
  </HilosAdminPage>
</template>
