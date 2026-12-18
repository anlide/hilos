<!-- Edit contact block modal: Title and Description of one live block, with the
standard row-edit session behind it. Styling is Bootstrap classes only, no CSS
of its own (styling-rules.md). -->
<script setup lang="ts">
import {
  HILOS_CONTACTS_BLOCK_EDIT_COPY,
  type HilosContactsBlockEdit,
} from '@hilos/core/admin/contacts'
import { hilosToasts, type ActionHandle } from '@hilos/core/base'
import { computed, shallowRef, watch } from 'vue'

import ConflictActions from '../../ConflictActions.vue'
import HilosActionError from '../../HilosActionError.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosModal from '../../HilosModal.vue'
import LoadingButton from '../../LoadingButton.vue'
import { useLookOnly } from '../../hilosAdminViewMode.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction, type TrackedAction } from '../../useTrackedAction.js'

const props = defineProps<{
  /** The page-owned contact block edit session. */
  edit: HilosContactsBlockEdit
}>()

const copy = HILOS_CONTACTS_BLOCK_EDIT_COPY
const opened = useSignal(props.edit.opened)
const form = useSignal(props.edit.form)
const state = useSignal(props.edit.state)
const noticeText = useSignal(props.edit.noticeText)
const saving = useSignal(props.edit.saving)
const canSave = useSignal(props.edit.canSave)
const saveAvailable = useSignal(props.edit.saveAvailable)
const saveLabel = useSignal(props.edit.saveLabel)
const { locked } = useLookOnly()
const open = computed({
  get: () => opened.value,
  set: (next: boolean) => {
    if (!next) props.edit.close()
  },
})
const dirty = computed(() => state.value.dirty)
const noticeKind = computed(() => state.value.notice?.kind ?? null)

function createAction(): TrackedAction {
  // Refusals belong beside the draft; success uses the server's own sentence;
  // a closed opening's refusal is toasted instead.
  const runner: TrackedAction = useTrackedAction({
    toast: false,
    isCurrent: () => action.value === runner && props.edit.opened.get(),
  })
  return runner
}

const action = shallowRef(createAction())
// Each opening owns its runner, so a late reply from a closed one cannot toast.
watch(opened, () => (action.value = createAction()), { flush: 'sync' })

function changeTitle(event: Event): void {
  if (event.target instanceof HTMLInputElement) {
    props.edit.patchForm({ title: event.target.value })
  }
}

function changeDescription(event: Event): void {
  if (event.target instanceof HTMLInputElement) {
    props.edit.patchForm({ description: event.target.value })
  }
}

async function submit(): Promise<void> {
  if (locked.value || !canSave.value) return
  const attempt = action.value
  const held = props.edit.row.get()
  await props.edit.save(async (handle: ActionHandle) => {
    const success = await attempt.run(handle)
    if (success) {
      const { message } = await handle.done
      if (
        action.value === attempt &&
        props.edit.row.get() === held &&
        props.edit.opened.get() &&
        message !== undefined
      ) {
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
    <div data-id="contacts-block-edit">
      <div data-id="contacts-block-edit-error">
        <HilosActionError :action="action" :details-title="copy.refusalTitle" />
      </div>
      <form id="contacts-block-edit-form" @submit.prevent="submit">
        <div class="mb-3">
          <label class="form-label" for="contacts-block-edit-title">
            {{ copy.titleLabel }}
          </label>
          <input
            id="contacts-block-edit-title"
            type="text"
            class="form-control"
            :value="form.title"
            :disabled="saving"
            data-id="contacts-block-edit-title"
            data-autofocus
            @input="changeTitle"
          />
        </div>
        <div>
          <label class="form-label" for="contacts-block-edit-description">
            {{ copy.descriptionLabel }}
          </label>
          <input
            id="contacts-block-edit-description"
            type="text"
            class="form-control"
            :value="form.description"
            :disabled="saving"
            aria-describedby="contacts-block-edit-description-hint"
            data-id="contacts-block-edit-description"
            @input="changeDescription"
          />
          <div id="contacts-block-edit-description-hint" class="form-text">
            {{ copy.descriptionHint }}
          </div>
        </div>
        <HilosEditNotice
          :kind="noticeKind"
          :text="noticeText"
          data-id="contacts-block-edit-notice"
        />
      </form>
    </div>
    <template #actions="{ requestClose }">
      <ConflictActions
        :conflict="state.conflict"
        :disable-save="!saveAvailable"
        :save-label="saveLabel"
        @accept-mine="edit.keepMine"
        @accept-theirs="edit.takeTheirs"
      >
        <template #cancel-button>
          <button
            type="button"
            class="btn btn-secondary"
            :disabled="saving"
            data-id="contacts-block-edit-cancel"
            @click="requestClose"
          >
            {{ copy.cancel }}
          </button>
        </template>
        <template #save-button="{ disabled }">
          <LoadingButton
            class="btn-primary"
            type="submit"
            form="contacts-block-edit-form"
            :loading="action.busy.value"
            :disabled="disabled"
            data-id="contacts-block-edit-submit"
          >
            {{ saveLabel }}
          </LoadingButton>
        </template>
      </ConflictActions>
    </template>
  </HilosModal>
</template>
