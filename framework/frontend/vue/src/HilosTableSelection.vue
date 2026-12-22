<!-- The controller owns the marks and sends the declared bulk operations.
The confirmation outlives the selection strip so the reader can see why its
captured selection became unavailable. HilosTableLive shows the run and its
report. The panel is internal to the SDK's table bar. -->
<script setup lang="ts" generic="R">
import { computed, onMounted, onUnmounted, shallowRef, watch } from 'vue'
import {
  createHilosTableSelectionConfirm,
  type TableViewportController,
} from '@hilos/core/base'

import HilosActionError from './HilosActionError.vue'
import HilosEditNotice from './HilosEditNotice.vue'
import HilosModal from './HilosModal.vue'
import LoadingButton from './LoadingButton.vue'
import { useLookOnly } from './hilosAdminViewMode.js'
import { useSignal } from './useSignal.js'
import { useTrackedAction } from './useTrackedAction.js'

const props = defineProps<{
  /** The headless server-windowed controller the panel reads and drives. */
  controller: TableViewportController<R>
  /**
   * Whether the panel stands in place of the bar's controls. The bar works it out,
   * because the same answer decides which of the two strips it draws.
   */
  shown: boolean
}>()

// The declaration does not change over the life of a table, so its operations are
// read once rather than wrapped in a signal (tableFrame.ts, HilosTableFrameState).
const bulkActions = props.controller.frame.declaration.bulkActions ?? []

const target = useSignal(props.controller.selection.target)
const count = useSignal(props.controller.selection.count)
const bulkProgress = useSignal(props.controller.progress.bulk)
const { locked: lookOnly, describedBy: lookOnlyReason } = useLookOnly()

// The choice by condition says words and not a number: the size of a large set is
// a ceiling rather than a count, so "12 480 marked" would be a lie, while what is
// on this page is the truth about what is on screen (Flow F3).
const byFilter = computed(() => target.value?.kind === 'filter')
const countLabel = computed(() =>
  byFilter.value
    ? 'All rows matching the filter'
    : `${count.value} marked on this page`,
)

// The button the mockup pins to the right, away from the two that only narrow or
// drop the choice: the destructive operation where the page declared one, and the
// first operation otherwise — the shape of the row is the same either way.
const pinnedKey = computed(
  () =>
    (bulkActions.find((action) => action.danger === true) ?? bulkActions[0])
      ?.key,
)

const confirmation = createHilosTableSelectionConfirm(props.controller)
onMounted(confirmation.start)
onUnmounted(confirmation.dispose)
const confirmTarget = useSignal(confirmation.target)
const openState = useSignal(confirmation.openState)
const saving = useSignal(confirmation.saving)
const submitAvailable = useSignal(confirmation.submitAvailable)
const notice = useSignal(confirmation.notice)
const confirmOpen = computed({
  get: () => openState.value,
  set: (open: boolean) => {
    if (!open) confirmation.close()
  },
})
const confirmAction = computed(() => confirmTarget.value?.action)
const bulkTracked = shallowRef(useTrackedAction())
watch(
  confirmTarget,
  (target) => {
    bulkTracked.value = useTrackedAction({
      isCurrent: () => target !== null && confirmation.target.get() === target,
    })
  },
  { flush: 'sync' },
)

const confirmBody = computed(() => {
  const held = confirmTarget.value?.target
  if (held?.kind === 'filter') {
    return 'Every row matching the current filter will be affected, including rows that are not on this page'
  }
  if (held === undefined) return ''
  const marked = held.rowKeys.length
  return `${marked} ${marked === 1 ? 'row' : 'rows'} on this page will be affected`
})

function submitBulk(): void {
  if (!lookOnly.value) void confirmation.submit(bulkTracked.value.run)
}
</script>

<template>
  <div
    class="d-flex flex-column gap-2 p-2 rounded border bg-body-tertiary"
    :class="{ invisible: !shown }"
    :aria-hidden="shown ? undefined : 'true'"
    role="group"
    aria-label="Selection"
    data-id="hilos-table-selection"
  >
    <div class="d-flex align-items-center flex-wrap gap-2">
      <span class="small fw-medium" data-id="hilos-table-selection-count">
        {{ countLabel }}
      </span>

      <!-- Gone in the choice by condition: there it is already pressed, and a
      second press would change nothing (Flow F3). -->
      <button
        v-if="!byFilter"
        type="button"
        class="btn btn-sm btn-outline-secondary"
        data-id="hilos-table-select-all-filtered"
        @click="controller.selectAllByFilter()"
      >
        Select all matching the filter
      </button>

      <!-- While a run is going the server refuses a second one on this table, and
      a button whose only outcome is a refusal is not a button. It is a courtesy
      and not a guarantee: a refusal that arrives anyway is still shown (Flow
      F5). To a viewer of the admin view mode an operation is an action the
      server refuses, so it stands disabled too (HIL-1261), and so it does in
      the page's area of a takeover that only looks (HIL-1170); marking rows,
      "Select all matching the filter" and "Clear" stay live — they are this
      window's own state. -->
      <button
        v-for="action in bulkActions"
        :key="action.key"
        type="button"
        class="btn btn-sm"
        :class="[
          action.danger === true
            ? 'btn-outline-danger'
            : 'btn-outline-secondary',
          { 'ms-auto': action.key === pinnedKey },
        ]"
        :disabled="bulkProgress !== null || lookOnly"
        :aria-describedby="lookOnlyReason"
        :data-id="`hilos-table-bulk-${action.key}`"
        @click="confirmation.open(action)"
      >
        {{ action.label }}
      </button>

      <button
        type="button"
        class="btn btn-sm btn-link text-decoration-none"
        data-id="hilos-table-selection-clear"
        @click="controller.clearSelection()"
      >
        Clear
      </button>
    </div>
  </div>

  <!-- Outside the div above on purpose: the dialog outlives the strip, so that a
  panel going away under the reader cannot take an open dialog — and the page's
  scroll lock — with it. -->
  <HilosModal
    v-model="confirmOpen"
    :title="confirmAction?.label"
    :busy="saving"
    initial-focus="dialog"
  >
    <HilosActionError
      :action="bulkTracked"
      :details-title="confirmAction?.refusalTitle ?? ''"
    />
    <p class="mb-0">{{ confirmBody }}</p>
    <HilosEditNotice
      :kind="notice?.kind ?? null"
      :text="notice?.text ?? ''"
      data-id="hilos-table-bulk-notice"
    />
    <template #actions="{ requestClose }">
      <button
        type="button"
        class="btn btn-secondary"
        :disabled="saving"
        @click="requestClose"
      >
        Cancel
      </button>
      <LoadingButton
        :class="confirmAction?.danger === true ? 'btn-danger' : 'btn-primary'"
        :loading="saving"
        :disabled="!submitAvailable"
        data-id="hilos-table-bulk-confirm"
        @click="submitBulk"
      >
        {{ confirmAction?.label }}
      </LoadingButton>
    </template>
  </HilosModal>
</template>
