<!-- Add contact block modal: creates a new contact block with a required
single-line title and an optional single-line description without a row-edit
merge (server-assigned id). Styling is Bootstrap classes only, no CSS of its
own (styling-rules.md). -->
<script setup lang="ts">
import {
  HILOS_CONTACTS_BLOCK_ADD_COPY,
  type HilosContactsBlockAdd,
} from '@hilos/core/admin/contacts'
import { hilosToasts, type ActionHandle } from '@hilos/core/base'
import { computed, shallowRef, watch } from 'vue'

import HilosActionError from '../../HilosActionError.vue'
import HilosModal from '../../HilosModal.vue'
import LoadingButton from '../../LoadingButton.vue'
import { useLookOnly } from '../../hilosAdminViewMode.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction, type TrackedAction } from '../../useTrackedAction.js'

const props = defineProps<{
  /** The page-owned contact block creation controller. */
  add: HilosContactsBlockAdd
}>()

const copy = HILOS_CONTACTS_BLOCK_ADD_COPY
const title = useSignal(props.add.title)
const description = useSignal(props.add.description)
const dirty = useSignal(props.add.dirty)
const saving = useSignal(props.add.saving)
const submitAvailable = useSignal(props.add.submitAvailable)
const openState = useSignal(props.add.openState)
const { locked } = useLookOnly()
const open = computed({
  get: () => openState.value,
  set: (next: boolean) => {
    if (!next) props.add.close()
  },
})

function createAction(): TrackedAction {
  // Refusals belong beside the form fields, without a separate error toast;
  // a closed opening's refusal is toasted instead.
  const runner: TrackedAction = useTrackedAction({
    toast: false,
    isCurrent: () => action.value === runner && props.add.openState.get(),
  })
  return runner
}

const action = shallowRef(createAction())
// A replacement window must not inherit a pending runner or its late refusal.
watch(
  openState,
  (next, previous) => {
    if (next && !previous) action.value = createAction()
  },
  { flush: 'sync' },
)

function changeTitle(event: Event): void {
  if (event.target instanceof HTMLInputElement) {
    props.add.setTitle(event.target.value)
  }
}

function changeDescription(event: Event): void {
  if (event.target instanceof HTMLInputElement) {
    props.add.setDescription(event.target.value)
  }
}

async function submit(): Promise<void> {
  if (locked.value) return
  const attempt = action.value
  await props.add.submit(async (handle: ActionHandle) => {
    const success = await attempt.run(handle)
    if (success) {
      const { message } = await handle.done
      if (message !== undefined && message !== '') {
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
    :confirm-on-close="dirty"
    :busy="saving"
  >
    <div data-id="contacts-admin-block-add">
      <div data-id="contacts-admin-block-add-error">
        <HilosActionError :action="action" :details-title="copy.refusalTitle" />
      </div>
      <form id="contacts-admin-block-add-form" @submit.prevent="submit">
        <div class="mb-3">
          <label class="form-label" for="contacts-admin-block-add-title">
            {{ copy.titleLabel }}
          </label>
          <input
            id="contacts-admin-block-add-title"
            type="text"
            class="form-control"
            :value="title"
            :disabled="saving"
            data-id="contacts-admin-block-add-title"
            data-autofocus
            @input="changeTitle"
          />
        </div>
        <div>
          <label class="form-label" for="contacts-admin-block-add-description">
            {{ copy.descriptionLabel }}
          </label>
          <input
            id="contacts-admin-block-add-description"
            type="text"
            class="form-control"
            :value="description"
            :disabled="saving"
            aria-describedby="contacts-admin-block-add-description-hint"
            data-id="contacts-admin-block-add-description"
            @input="changeDescription"
          />
          <div id="contacts-admin-block-add-description-hint" class="form-text">
            {{ copy.descriptionHint }}
          </div>
        </div>
      </form>
    </div>
    <template #actions="{ requestClose }">
      <button
        type="button"
        class="btn btn-secondary"
        :disabled="saving"
        data-id="contacts-admin-block-add-cancel"
        @click="requestClose"
      >
        {{ copy.cancel }}
      </button>
      <LoadingButton
        class="btn-primary"
        type="submit"
        form="contacts-admin-block-add-form"
        :loading="action.busy.value"
        :disabled="!submitAvailable"
        data-id="contacts-admin-block-add-submit"
      >
        {{ copy.save }}
      </LoadingButton>
    </template>
  </HilosModal>
</template>
