<!-- Internal contact-deletion confirmation modal mounted by HilosContactsPage.
Renders the captured contact snapshot in plain text with permanent error and
live-change notice slots; Bootstrap classes only, no CSS of its own
(styling-rules.md). -->
<script setup lang="ts">
import {
  HILOS_CONTACT_DELETE_COPY,
  type HilosContactDelete,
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

const props = defineProps<{ remove: HilosContactDelete }>()
const copy = HILOS_CONTACT_DELETE_COPY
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
const hasLabel = computed(
  () =>
    target.value !== null &&
    target.value.label !== null &&
    target.value.label !== '',
)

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
    <div v-if="target" data-id="hilos-contacts-contact-delete">
      <div data-id="hilos-contacts-contact-delete-error">
        <HilosActionError :action="action" :details-title="copy.refusalTitle" />
      </div>
      <p class="mb-2">{{ copy.body(target.blockTitle) }}</p>
      <p
        class="mb-1 fw-medium text-break"
        data-id="hilos-contacts-contact-delete-label"
      >
        {{ target.displayText }}
      </p>
      <p
        v-if="hasLabel"
        class="mb-0 small text-body-secondary text-break"
        data-id="hilos-contacts-contact-delete-value"
      >
        {{ target.value }} · {{ target.typeLabel }}
      </p>
      <p
        v-else
        class="mb-0 small text-body-secondary text-break"
        data-id="hilos-contacts-contact-delete-type"
      >
        {{ target.typeLabel }}
      </p>
      <HilosEditNotice
        :kind="notice?.kind ?? null"
        :text="notice?.text ?? ''"
        data-id="hilos-contacts-contact-delete-notice"
      />
    </div>
    <template #actions="{ requestClose }">
      <button
        type="button"
        class="btn btn-secondary"
        :disabled="saving"
        data-id="hilos-contacts-contact-delete-cancel"
        @click="requestClose"
      >
        {{ copy.cancel }}
      </button>
      <LoadingButton
        class="btn-danger"
        type="button"
        :loading="action.busy.value"
        :disabled="!submitAvailable"
        data-id="hilos-contacts-contact-delete-confirm"
        @click="submit"
      >
        {{ copy.confirm }}
      </LoadingButton>
    </template>
  </HilosModal>
</template>
