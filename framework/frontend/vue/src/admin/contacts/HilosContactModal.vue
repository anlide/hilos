<!-- Add-contact modal owned by HilosContactsPage: creates a new contact inside
an existing block without row-edit merging (new contacts get a server-assigned
id and all format validation stays on the server). Styling is Bootstrap classes
only, no CSS of its own (styling-rules.md). -->
<script setup lang="ts">
import {
  HILOS_CONTACT_ADD_COPY,
  type HilosAdminContactBlock,
  type HilosContactAdd,
  type HilosContactTypeOption,
} from '@hilos/core/admin/contacts'
import { hilosToasts, type ActionHandle } from '@hilos/core/base'
import { computed, ref, shallowRef, useId, watch } from 'vue'

import HilosActionError from '../../HilosActionError.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosModal from '../../HilosModal.vue'
import LoadingButton from '../../LoadingButton.vue'
import { useLookOnly } from '../../hilosAdminViewMode.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'

const props = defineProps<{
  /** Add-contact modal controller owned by the Contacts admin page. */
  add: HilosContactAdd
  /** Live contact blocks ordered by `(position, id)`. */
  blocks: readonly HilosAdminContactBlock[]
  /** Closed contact-type catalog delivered by the server. */
  contactTypes: readonly HilosContactTypeOption[]
}>()

const copy = HILOS_CONTACT_ADD_COPY
const openState = useSignal(props.add.openState)
const draft = useSignal(props.add.draft)
const selectedType = useSignal(props.add.selectedType)
const selectedBlockExists = useSignal(props.add.selectedBlockExists)
const dirty = useSignal(props.add.dirty)
const saving = useSignal(props.add.saving)
const submitAvailable = useSignal(props.add.submitAvailable)
const canSubmit = useSignal(props.add.canSubmit)
const { locked } = useLookOnly()

const baseId = useId()
const formId = `${baseId}-form`
const typeId = `${baseId}-type`
const valueId = `${baseId}-value`
const valueHintId = `${baseId}-value-hint`
const labelId = `${baseId}-label`
const labelHintId = `${baseId}-label-hint`
const blockId = `${baseId}-block`

const blockSelect = ref<HTMLSelectElement | null>(null)

const open = computed({
  get: () => openState.value,
  set: (next: boolean) => {
    if (!next) props.add.close()
  },
})

const selectedBlockValue = computed(() =>
  draft.value.blockId === null ? '' : String(draft.value.blockId),
)

const blockDeleted = computed(
  () => draft.value.blockId !== null && !selectedBlockExists.value,
)

function createAction() {
  // Server validation refusals belong beside the draft, without a duplicate toast.
  return useTrackedAction({ toast: false })
}

const action = shallowRef(createAction())
// A replacement window must not inherit a pending runner or its late refusal.
watch(openState, () => (action.value = createAction()), { flush: 'sync' })

// Keep the native <select> pinned to the draft block when live blocks change
// (for example when the selected block disappears and the disabled placeholder
// option replaces it without changing the value string).
watch(
  [openState, selectedBlockValue, blockDeleted, () => props.blocks],
  () => {
    if (openState.value && blockSelect.value !== null) {
      blockSelect.value.value = selectedBlockValue.value
    }
  },
  { flush: 'post' },
)

function changeType(event: Event): void {
  if (event.target instanceof HTMLSelectElement) {
    props.add.setType(event.target.value)
  }
}

function changeValue(event: Event): void {
  if (event.target instanceof HTMLInputElement) {
    props.add.setValue(event.target.value)
  }
}

function changeLabel(event: Event): void {
  if (event.target instanceof HTMLInputElement) {
    props.add.setLabel(event.target.value)
  }
}

function changeBlock(event: Event): void {
  if (event.target instanceof HTMLSelectElement) {
    if (event.target.value === '') return
    const next = Number(event.target.value)
    if (Number.isInteger(next)) {
      props.add.setBlockId(next)
    }
  }
}

async function submit(): Promise<void> {
  if (locked.value || !canSubmit.value) return
  const attempt = action.value
  await props.add.submit(async (handle: ActionHandle) => {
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
    :confirm-on-close="dirty"
    :busy="saving"
  >
    <div data-id="hilos-contact-modal">
      <div data-id="hilos-contact-modal-error">
        <HilosActionError :action="action" :details-title="copy.detailsTitle" />
      </div>
      <form :id="formId" @submit.prevent="submit">
        <div class="mb-3">
          <label class="form-label" :for="typeId">{{ copy.typeLabel }}</label>
          <select
            :id="typeId"
            class="form-select"
            :value="draft.type"
            data-id="hilos-contact-modal-type"
            data-autofocus
            @change="changeType"
          >
            <option
              v-for="option in contactTypes"
              :key="option.key"
              :value="option.key"
              :selected="draft.type === option.key"
            >
              {{ option.label }}
            </option>
          </select>
        </div>

        <div class="mb-3">
          <label class="form-label" :for="valueId">{{ copy.valueLabel }}</label>
          <div class="input-group">
            <span v-if="selectedType" class="input-group-text">
              <i
                :class="['bi', selectedType.icon]"
                aria-hidden="true"
                data-id="hilos-contact-modal-value-icon"
              ></i>
            </span>
            <input
              :id="valueId"
              type="text"
              class="form-control"
              :value="draft.value"
              :aria-describedby="selectedType ? valueHintId : undefined"
              data-id="hilos-contact-modal-value"
              @input="changeValue"
            />
          </div>
          <div
            v-if="selectedType"
            :id="valueHintId"
            class="form-text"
            data-id="hilos-contact-modal-value-hint"
          >
            {{ selectedType.hint }}
          </div>
        </div>

        <div class="mb-3">
          <label class="form-label" :for="labelId">{{ copy.labelLabel }}</label>
          <input
            :id="labelId"
            type="text"
            class="form-control"
            :value="draft.label"
            :aria-describedby="labelHintId"
            data-id="hilos-contact-modal-label"
            @input="changeLabel"
          />
          <div
            :id="labelHintId"
            class="form-text"
            data-id="hilos-contact-modal-label-hint"
          >
            {{ copy.labelHint }}
          </div>
        </div>

        <div class="mb-2">
          <label class="form-label" :for="blockId">{{ copy.blockLabel }}</label>
          <select
            :id="blockId"
            ref="blockSelect"
            class="form-select"
            :value="selectedBlockValue"
            data-id="hilos-contact-modal-block"
            @change="changeBlock"
          >
            <option
              v-if="blockDeleted"
              :value="selectedBlockValue"
              disabled
              selected
              data-id="hilos-contact-modal-deleted-block"
            >
              {{ copy.deletedBlockLabel }}
            </option>
            <option
              v-for="block in blocks"
              :key="block.id"
              :value="String(block.id)"
              :selected="draft.blockId === block.id"
            >
              {{ block.title }}
            </option>
          </select>
        </div>
      </form>
      <HilosEditNotice
        :kind="blockDeleted ? 'deleted' : null"
        :text="copy.deletedBlockNotice"
        data-id="hilos-contact-modal-block-notice"
      />
    </div>
    <template #actions="{ requestClose }">
      <button
        type="button"
        class="btn btn-secondary"
        :disabled="saving"
        data-id="hilos-contact-modal-cancel"
        @click="requestClose"
      >
        {{ copy.cancelLabel }}
      </button>
      <LoadingButton
        class="btn-primary"
        type="submit"
        :form="formId"
        :loading="action.busy.value"
        :disabled="!submitAvailable"
        data-id="hilos-contact-modal-submit"
      >
        {{ copy.submitLabel }}
      </LoadingButton>
    </template>
  </HilosModal>
</template>
