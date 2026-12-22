<!-- The Maintenance Circle tab: the existing live verifier table and its Add/Remove
modals. The core owns rows, actions and copy; this view binds its window and focus
to Circle and shares Maintenance's section head. -->
<script setup lang="ts">
import { HilosPages, isHiddenValue } from '@hilos/core/base'
import {
  createHilosMaintenanceActions,
  createHilosMaintenanceCircleRemove,
  createHilosMaintenanceCircleTable,
  HILOS_MAINTENANCE_CIRCLE_COPY,
  type HilosMaintenanceCircleRow,
  type HilosMaintenanceContext,
} from '@hilos/core/admin/maintenance'
import { computed, onMounted, onUnmounted, ref, shallowRef, watch } from 'vue'

import HilosActionError from '../../HilosActionError.vue'
import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosHiddenMark from '../../HilosHiddenMark.vue'
import HilosHideable from '../../HilosHideable.vue'
import HilosModal from '../../HilosModal.vue'
import HilosViewportTable from '../../HilosViewportTable.vue'
import LoadingButton from '../../LoadingButton.vue'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'

const props = defineProps<{
  /** The project context: scope stores, the connection, and the action lifecycle. */
  context: HilosMaintenanceContext
}>()

const circle = createHilosMaintenanceCircleTable(
  props.context,
  { openAdd: openCircleAdd },
  HilosPages.MAINTENANCE_CIRCLE,
)
const circleTable = circle.controller
const actions = createHilosMaintenanceActions(props.context)
const remove = createHilosMaintenanceCircleRemove(
  props.context,
  circle,
  actions,
)

onMounted(() => {
  circle.start()
  remove.start()
})
onUnmounted(() => {
  remove.dispose()
  circle.dispose()
})

// The add dialog. It closes on the server's word only: a refusal keeps it open with
// what was typed, and the named row arrives over the live table, not from here.
const circleAddOpen = ref(false)
const circleAddIdentifier = ref('')
const circleAddAction = useTrackedAction()
const {
  busy: circleAddBusy,
  run: runCircleAddAction,
  clearError: clearCircleAddError,
} = circleAddAction

function openCircleAdd(): void {
  clearCircleAddError()
  circleAddIdentifier.value = ''
  circleAddOpen.value = true
}

function closeCircleAdd(): void {
  circleAddOpen.value = false
}

async function submitCircleAdd(): Promise<void> {
  if (circleAddBusy.value || circleAddIdentifier.value.trim() === '') {
    return
  }
  if (
    await runCircleAddAction(
      actions.sendMaintenanceCircleAdd(circleAddIdentifier.value),
    )
  ) {
    closeCircleAdd()
  }
}

const openState = useSignal(remove.openState)
const removeTarget = useSignal(remove.target)
const removeSaving = useSignal(remove.saving)
const removeAvailable = useSignal(remove.submitAvailable)
const removeNotice = useSignal(remove.notice)
const removeOpen = computed({
  get: () => openState.value,
  set: (open: boolean) => {
    if (!open) remove.close()
  },
})
const circleRemoveAction = shallowRef(useTrackedAction())
watch(
  removeTarget,
  (target) => {
    circleRemoveAction.value = useTrackedAction({
      isCurrent: () => target !== null && remove.target.get() === target,
    })
  },
  { flush: 'sync' },
)

/**
 * What tells a circle row apart in its data-ids: the address, or the membership
 * id while the address is hidden — every hidden row would share one otherwise.
 *
 * @param row The circle row.
 */
function circleKey(row: HilosMaintenanceCircleRow): string {
  return isHiddenValue(row.identifier)
    ? `member-${row.memberId}`
    : row.identifier
}
</script>

<template>
  <HilosAdminPage
    :page="HilosPages.MAINTENANCE_CIRCLE"
    head-kind="section"
    tabs-label="Maintenance pages"
  >
    <HilosViewportTable
      data-id="hilos-maintenance-circle-table"
      :controller="circleTable"
    >
      <template #cell-identifier="{ row }">
        <span :data-id="`hilos-maintenance-circle-row-${circleKey(row)}`">
          <HilosHideable :value="row.identifier" />
        </span>
      </template>
      <template #cell-online="{ row }">
        <span
          :class="row.online ? 'text-success' : 'text-body-secondary'"
          :data-id="`hilos-maintenance-circle-online-${circleKey(row)}`"
          >{{
            row.online
              ? HILOS_MAINTENANCE_CIRCLE_COPY.online
              : HILOS_MAINTENANCE_CIRCLE_COPY.offline
          }}</span
        >
      </template>
      <template #cell-actions="{ row }">
        <button
          type="button"
          class="btn btn-sm btn-outline-danger"
          :title="HILOS_MAINTENANCE_CIRCLE_COPY.removeTitle"
          :aria-label="HILOS_MAINTENANCE_CIRCLE_COPY.removeTitle"
          :data-id="`hilos-maintenance-circle-remove-${circleKey(row)}`"
          @click="remove.open(row.memberId)"
        >
          <i class="bi bi-trash" aria-hidden="true"></i>
        </button>
      </template>
    </HilosViewportTable>

    <HilosModal
      v-model="circleAddOpen"
      :title="HILOS_MAINTENANCE_CIRCLE_COPY.addTitle"
      :busy="circleAddBusy"
      @cancel="closeCircleAdd"
    >
      <HilosActionError
        :action="circleAddAction"
        :details-title="HILOS_MAINTENANCE_CIRCLE_COPY.addRefusalTitle"
      />
      <p class="mb-2 text-body-secondary">
        {{ HILOS_MAINTENANCE_CIRCLE_COPY.addLead }}
      </p>
      <form
        id="hilos-maintenance-circle-add-form"
        @submit.prevent="submitCircleAdd"
      >
        <label class="form-label" for="hilos-maintenance-circle-add-field">
          {{ HILOS_MAINTENANCE_CIRCLE_COPY.addField }}
        </label>
        <input
          id="hilos-maintenance-circle-add-field"
          v-model="circleAddIdentifier"
          type="text"
          class="form-control"
          autocomplete="off"
          :placeholder="HILOS_MAINTENANCE_CIRCLE_COPY.addPlaceholder"
          :disabled="circleAddBusy"
          data-id="hilos-maintenance-circle-add-field"
          data-autofocus
        />
      </form>
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="circleAddBusy"
          data-id="hilos-maintenance-circle-add-cancel"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-primary"
          type="submit"
          form="hilos-maintenance-circle-add-form"
          :loading="circleAddBusy"
          :disabled="circleAddIdentifier.trim() === ''"
          data-id="hilos-maintenance-circle-add-confirm"
        >
          {{ HILOS_MAINTENANCE_CIRCLE_COPY.addConfirm }}
        </LoadingButton>
      </template>
    </HilosModal>

    <HilosModal
      v-model="removeOpen"
      :title="HILOS_MAINTENANCE_CIRCLE_COPY.removeTitle"
      :busy="removeSaving"
      initial-focus="dialog"
    >
      <HilosActionError
        :action="circleRemoveAction"
        :details-title="HILOS_MAINTENANCE_CIRCLE_COPY.removeRefusalTitle"
      />
      <p v-if="removeTarget" class="mb-0">
        {{ HILOS_MAINTENANCE_CIRCLE_COPY.removeAskBefore }}
        <HilosHiddenMark v-if="isHiddenValue(removeTarget.identifier)" />
        <code v-else>{{ removeTarget.identifier }}</code>
        {{ HILOS_MAINTENANCE_CIRCLE_COPY.removeAskAfter }}
      </p>
      <p class="mb-0 mt-2 text-body-secondary">
        {{ HILOS_MAINTENANCE_CIRCLE_COPY.removeNote }}
      </p>
      <HilosEditNotice
        :kind="removeNotice?.kind ?? null"
        :text="removeNotice?.text ?? ''"
        data-id="hilos-maintenance-circle-remove-notice"
      />
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="removeSaving"
          data-id="hilos-maintenance-circle-remove-cancel"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-danger"
          :loading="removeSaving"
          :disabled="!removeAvailable"
          data-id="hilos-maintenance-circle-remove-confirm"
          @click="remove.submit(circleRemoveAction.run)"
        >
          {{ HILOS_MAINTENANCE_CIRCLE_COPY.removeConfirm }}
        </LoadingButton>
      </template>
    </HilosModal>
  </HilosAdminPage>
</template>
