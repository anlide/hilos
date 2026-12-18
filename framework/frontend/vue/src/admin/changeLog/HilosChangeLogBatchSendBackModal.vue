<script setup lang="ts">
import {
  HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY,
  type HilosChangeLogBatchSendBack,
} from '@hilos/core/admin/change-log'
import { hilosToasts } from '@hilos/core/base'
import { computed, ref, shallowRef, watch } from 'vue'

import HilosActionError from '../../HilosActionError.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosModal from '../../HilosModal.vue'
import LoadingButton from '../../LoadingButton.vue'
import { useLookOnly } from '../../hilosAdminViewMode.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction, type TrackedAction } from '../../useTrackedAction.js'

const props = defineProps<{ confirmation: HilosChangeLogBatchSendBack }>()
const copy = HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY
const target = useSignal(props.confirmation.target)
const saving = useSignal(props.confirmation.saving)
const submitAvailable = useSignal(props.confirmation.submitAvailable)
const notice = useSignal(props.confirmation.notice)
const openState = useSignal(props.confirmation.openState)
const { locked } = useLookOnly()
const confirmAvailable = computed(() => submitAvailable.value && !locked.value)
const open = computed({
  get: () => openState.value,
  set: (next: boolean) => {
    if (!next) props.confirmation.close()
  },
})
const cancelButton = ref<HTMLButtonElement | null>(null)
const confirmButton = ref<InstanceType<typeof LoadingButton> | null>(null)

// Move focus before native disabled can drop it outside the dialog.
watch(
  [confirmAvailable, target],
  ([available, currentTarget], [wasAvailable, previousTarget]) => {
    if (
      available ||
      !wasAvailable ||
      !openState.value ||
      currentTarget !== previousTarget
    ) {
      return
    }

    const confirm = confirmButton.value?.$el
    if (
      !(confirm instanceof HTMLButtonElement) ||
      confirm.ownerDocument.activeElement !== confirm
    ) {
      return
    }

    const cancel = cancelButton.value
    if (!saving.value && cancel && !cancel.matches(':disabled')) {
      cancel.focus({ preventScroll: true })
      return
    }

    confirm
      .closest<HTMLElement>('[role="dialog"]')
      ?.focus({ preventScroll: true })
  },
  { flush: 'pre' },
)

function createAction(): TrackedAction {
  // Refusals belong beside the confirmation; a closed opening's refusal
  // is toasted instead.
  const tracked: TrackedAction = useTrackedAction({
    toast: false,
    isCurrent: () =>
      action.value === attempt && props.confirmation.openState.get(),
  })
  const error = computed(() => {
    switch (tracked.failure.value?.outcome) {
      case 'disconnected':
        return 'The connection dropped before a reply arrived. The result is unknown.'
      case 'timeout':
        return 'The action timed out.'
      default:
        return tracked.error.value
    }
  })
  const attempt = { ...tracked, error }
  return attempt
}

const action = shallowRef(createAction())
// Each confirmation owns its runner and any refusal that arrives after closing.
watch(target, () => (action.value = createAction()), { flush: 'sync' })

async function submit(): Promise<void> {
  if (locked.value || !props.confirmation.canSubmit.get()) return
  const attempt = action.value
  await props.confirmation.submit(async (handle) => {
    const success = await attempt.run(handle)
    if (success) {
      const { message } = await handle.done
      if (message !== undefined) {
        hilosToasts.push(message, { severity: 'success' })
      }
    }
    return success
  })
}
</script>

<template>
  <HilosModal
    v-model="open"
    :title="target ? copy.title(target.label) : ''"
    :busy="saving"
    initial-focus="dialog"
  >
    <div v-if="target" data-id="hilos-change-log-batch-send-back">
      <div data-id="hilos-change-log-batch-send-back-error">
        <HilosActionError :action="action" :details-title="copy.refusalTitle" />
      </div>
      <p class="mb-2">{{ copy.body }}</p>
      <p class="small text-body-secondary mb-0">{{ copy.note }}</p>
      <HilosEditNotice
        :kind="notice?.kind ?? null"
        :text="notice?.text ?? ''"
        data-id="hilos-change-log-batch-send-back-notice"
      />
    </div>
    <template #actions="{ requestClose }">
      <button
        ref="cancelButton"
        type="button"
        class="btn btn-outline-secondary"
        :disabled="saving"
        data-id="hilos-change-log-batch-send-back-cancel"
        @click="requestClose"
      >
        {{ copy.cancel }}
      </button>
      <LoadingButton
        ref="confirmButton"
        class="btn-primary"
        type="button"
        :loading="saving"
        :disabled="!submitAvailable"
        data-id="hilos-change-log-batch-send-back-confirm"
        @click="submit"
      >
        {{ copy.confirm }}
      </LoadingButton>
    </template>
  </HilosModal>
</template>
