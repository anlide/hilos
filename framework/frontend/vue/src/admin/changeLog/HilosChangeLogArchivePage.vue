<script setup lang="ts">
import {
  CHANGE_LOG_ARCHIVE_NOTE,
  CHANGE_LOG_BATCH_DATABASE_BYTES_FIELD,
  CHANGE_LOG_BATCH_ENTRIES_FIELD,
  CHANGE_LOG_BATCH_FILE_BYTES_FIELD,
  CHANGE_LOG_BATCH_MONTH_FIELD,
  CHANGE_LOG_BATCH_STATE_FIELD,
  changeLogBatchState,
  createHilosChangeLogBatchesTable,
  formatChangeLogBatchEntries,
  formatChangeLogBatchFileSize,
  formatChangeLogBatchMonth,
  formatChangeLogBatchWeight,
  type HilosChangeLogContext,
} from '@hilos/core/admin/change-log'
import { HilosPages } from '@hilos/core/base'
import { onMounted, onUnmounted } from 'vue'

import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosViewportTable from '../../HilosViewportTable.vue'

const props = defineProps<{
  /** The project's connection and page scope. */
  context: HilosChangeLogContext
}>()

const batches = createHilosChangeLogBatchesTable(props.context)
onMounted(() => batches.start())
onUnmounted(() => batches.dispose())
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
      </template>
    </HilosViewportTable>
    <p class="small text-body-secondary mt-2 mb-0">
      {{ CHANGE_LOG_ARCHIVE_NOTE }}
    </p>
  </HilosAdminPage>
</template>
