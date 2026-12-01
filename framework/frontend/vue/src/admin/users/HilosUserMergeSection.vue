<!-- A steady one-line place for the current merge stage and its read action. -->
<script setup lang="ts">
import {
  HILOS_ACCOUNT_MERGE_WINDOW_COPY,
  HILOS_USER_MERGE_COPY,
} from '@hilos/core/admin/users'

defineProps<{
  /** The current merge status, or null when no operation can be read. */
  status: string | null
}>()

const emit = defineEmits<{ view: [] }>()
const viewLabel = HILOS_ACCOUNT_MERGE_WINDOW_COPY.view
const rowClass = 'alert alert-secondary mb-0 d-flex align-items-center gap-2'
const actionClass = 'btn btn-sm btn-secondary flex-shrink-0 text-nowrap'

/** Give the dialog a focus origin for both pointer and keyboard activation. */
function viewMerge(event: MouseEvent): void {
  if (event.currentTarget instanceof HTMLButtonElement) {
    event.currentTarget.focus()
  }
  emit('view')
}
</script>

<template>
  <div
    class="hilos-stack"
    :class="{ 'bg-body-tertiary rounded': status === null }"
    data-id="hilos-user-merge"
  >
    <div :class="[rowClass, 'invisible']" aria-hidden="true" inert>
      <span class="flex-grow-1 text-truncate">{{
        HILOS_USER_MERGE_COPY.releasing
      }}</span>
      <span :class="actionClass">{{ viewLabel }}</span>
    </div>
    <div v-if="status !== null" :class="rowClass">
      <span
        class="flex-grow-1 text-truncate"
        data-id="hilos-user-merge-status"
        >{{ status }}</span
      >
      <button
        type="button"
        :class="actionClass"
        data-id="hilos-user-merge-view"
        @click="viewMerge"
      >
        {{ viewLabel }}
      </button>
    </div>
  </div>
</template>
