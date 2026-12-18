<script setup lang="ts">
import {
  HILOS_CONTACTS_BLOCK_DELETE_COPY,
  type HilosContactsBlockDelete,
} from '@hilos/core/admin/contacts'
import { hilosToasts, type ActionHandle } from '@hilos/core/base'
import { computed, shallowRef, watch } from 'vue'

import HilosActionError from '../../HilosActionError.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosModal from '../../HilosModal.vue'
import LoadingButton from '../../LoadingButton.vue'
import { useLookOnly } from '../../hilosAdminViewMode.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction, type TrackedAction } from '../../useTrackedAction.js'

const props = defineProps<{ remove: HilosContactsBlockDelete }>()
const copy = HILOS_CONTACTS_BLOCK_DELETE_COPY
const target = useSignal(props.remove.target)
const saving = useSignal(props.remove.saving)
const submitAvailable = useSignal(props.remove.submitAvailable)
const notice = useSignal(props.remove.notice)
const openState = useSignal(props.remove.openState)
const { locked } = useLookOnly()
const open = computed({
  get: () => openState.value,
  set: (next: boolean) => {
    if (!next) props.remove.close()
  },
})

function createAction(): TrackedAction {
  // Refusals belong beside the confirmation; a closed opening's refusal
  // is toasted instead.
  const runner: TrackedAction = useTrackedAction({
    toast: false,
    isCurrent: () => action.value === runner && props.remove.openState.get(),
  })
  return runner
}

const action = shallowRef(createAction())
// A replacement confirmation must not inherit an old runner or its late refusal.
watch(target, () => (action.value = createAction()), { flush: 'sync' })

async function submit(): Promise<void> {
  if (locked.value || !props.remove.canSubmit.get()) return
  const attempt = action.value
  await props.remove.submit(async (handle: ActionHandle) => {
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
    :title="copy.title"
    :busy="saving"
    initial-focus="dialog"
  >
    <div v-if="target" data-id="contacts-block-delete">
      <div data-id="contacts-block-delete-error">
        <HilosActionError :action="action" :details-title="copy.refusalTitle" />
      </div>
      <p class="mb-0 text-break" data-id="contacts-block-delete-summary">
        {{ copy.body(target.expectedTitle, target.expectedContactCount) }}
      </p>
      <HilosEditNotice
        :kind="notice?.kind ?? null"
        :text="notice?.text ?? ''"
        data-id="contacts-block-delete-notice"
      />
    </div>
    <template #actions="{ requestClose }">
      <button
        type="button"
        class="btn btn-secondary"
        :disabled="saving"
        data-id="contacts-block-delete-cancel"
        @click="requestClose"
      >
        {{ copy.cancel }}
      </button>
      <LoadingButton
        class="btn-danger"
        type="button"
        :loading="action.busy.value"
        :disabled="!submitAvailable"
        data-id="contacts-block-delete-confirm"
        @click="submit"
      >
        {{ copy.confirm }}
      </LoadingButton>
    </template>
  </HilosModal>
</template>
