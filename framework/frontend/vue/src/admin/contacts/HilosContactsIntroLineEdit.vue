<script setup lang="ts">
import {
  HILOS_CONTACTS_INTRO_LINE_EDIT_COPY,
  type HilosContactsIntroLineEdit,
} from '@hilos/core/admin/contacts'
import { hilosToasts } from '@hilos/core/base'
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
  /** The page-owned intro line edit session. */
  edit: HilosContactsIntroLineEdit
}>()

const copy = HILOS_CONTACTS_INTRO_LINE_EDIT_COPY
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

function createAction(): TrackedAction {
  // Refusals belong beside the draft; a closed opening's refusal is toasted
  // instead.
  const runner: TrackedAction = useTrackedAction({
    toast: false,
    isCurrent: () => action.value === runner && props.edit.opened.get(),
  })
  return runner
}

const action = shallowRef(createAction())
// A refusal or success belongs to the opening that sent the action.
watch(opened, () => (action.value = createAction()), { flush: 'sync' })

function changeIntroLine(event: Event): void {
  if (event.target instanceof HTMLInputElement && !locked.value) {
    props.edit.patchForm({ introLine: event.target.value })
  }
}

async function submit(): Promise<void> {
  if (locked.value || !canSave.value) return
  const attempt = action.value
  await props.edit.save(async (handle) => {
    const success = await attempt.run(handle)
    if (success) {
      const { message } = await handle.done
      if (
        action.value === attempt &&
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
    :confirm-on-close="state.dirty"
    :busy="saving"
  >
    <div data-id="contacts-intro-line-edit">
      <div data-id="contacts-intro-line-edit-error">
        <HilosActionError :action="action" :details-title="copy.refusalTitle" />
      </div>
      <form id="contacts-intro-line-edit-form" @submit.prevent="submit">
        <label class="form-label" for="contacts-intro-line-edit-input">
          {{ copy.label }}
        </label>
        <input
          id="contacts-intro-line-edit-input"
          type="text"
          class="form-control"
          :value="form.introLine"
          :readonly="locked"
          data-id="contacts-intro-line-edit-input"
          data-autofocus
          @input="changeIntroLine"
        />
        <HilosEditNotice
          :kind="state.notice?.kind ?? null"
          :text="noticeText"
          data-id="contacts-intro-line-edit-notice"
        />
      </form>
    </div>

    <template #actions="{ requestClose }">
      <ConflictActions
        :conflict="state.conflict && !saving"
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
            data-id="contacts-intro-line-edit-cancel"
            @click="requestClose"
          >
            {{ copy.cancel }}
          </button>
        </template>
        <template #save-button="{ disabled }">
          <LoadingButton
            class="btn-primary"
            type="submit"
            form="contacts-intro-line-edit-form"
            :loading="action.busy.value"
            :disabled="disabled"
            data-id="contacts-intro-line-edit-submit"
          >
            {{ saveLabel }}
          </LoadingButton>
        </template>
      </ConflictActions>
    </template>
  </HilosModal>
</template>
