<!-- The Contacts page uses this form to add a contact or to edit a live one. -->
<script setup lang="ts">
import {
  HILOS_CONTACT_ADD_COPY,
  type HilosAdminContactBlock,
  type HilosContactAdd,
  type HilosContactEdit,
  type HilosContactTypeOption,
} from '@hilos/core/admin/contacts'
import { hilosToasts, type ActionHandle } from '@hilos/core/base'
import { computed, onUnmounted, ref, shallowRef, useId, watch } from 'vue'

import ConflictActions from '../../ConflictActions.vue'
import HilosActionError from '../../HilosActionError.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosModal from '../../HilosModal.vue'
import LoadingButton from '../../LoadingButton.vue'
import { useLookOnly } from '../../hilosAdminViewMode.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction, type TrackedAction } from '../../useTrackedAction.js'

const props = defineProps<{
  /** Add-contact modal controller owned by the Contacts admin page. */
  add: HilosContactAdd
  /** Session editing one live contact. */
  edit: HilosContactEdit
  /** Live contact blocks ordered by `(position, id)`. */
  blocks: readonly HilosAdminContactBlock[]
  /** Closed contact-type catalog delivered by the server. */
  contactTypes: readonly HilosContactTypeOption[]
}>()

const copy = HILOS_CONTACT_ADD_COPY
const editRefusalTitle = "Couldn't save the contact"
const addOpened = useSignal(props.add.openState)
const addDraft = useSignal(props.add.draft)
const addType = useSignal(props.add.selectedType)
const addDirty = useSignal(props.add.dirty)
const addSaving = useSignal(props.add.saving)
const addAvailable = useSignal(props.add.submitAvailable)
const addCanSubmit = useSignal(props.add.canSubmit)
const editOpened = useSignal(props.edit.opened)
const editDraft = useSignal(props.edit.form)
const editState = useSignal(props.edit.state)
const editSaving = useSignal(props.edit.saving)
const editAvailable = useSignal(props.edit.saveAvailable)
const editCanSave = useSignal(props.edit.canSave)
const editSaveLabel = useSignal(props.edit.saveLabel)
const editNotice = useSignal(props.edit.noticeText)
const editing = ref(false)
const draft = computed(() => (editing.value ? editDraft.value : addDraft.value))
const selectedType = computed(() =>
  editing.value
    ? props.contactTypes.find((option) => option.key === draft.value.type)
    : addType.value,
)
const dirty = computed(() =>
  editing.value ? editState.value.dirty : addDirty.value,
)
const saving = computed(() =>
  editing.value ? editSaving.value : addSaving.value,
)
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
  get: () => (editing.value ? editOpened.value : addOpened.value),
  set: (next: boolean) => {
    if (next) return
    if (editing.value) props.edit.close()
    else props.add.close()
  },
})

const selectedBlockValue = computed(() =>
  draft.value.blockId === null ? '' : String(draft.value.blockId),
)

const blockDeleted = computed(
  () =>
    draft.value.blockId !== null &&
    !props.blocks.some((block) => block.id === draft.value.blockId),
)

const noticeKind = computed(() => {
  const kind = editing.value ? (editState.value.notice?.kind ?? null) : null
  // The normalized label can arrive in the live row before the Save reply.
  const visibleKind = kind === 'conflict' && editSaving.value ? null : kind
  return blockDeleted.value && visibleKind !== 'conflict'
    ? 'deleted'
    : visibleKind
})
const noticeText = computed(() => {
  if (!editing.value) return copy.deletedBlockNotice
  const kind = noticeKind.value
  if (kind === null) return ''
  const text = editNotice.value
  if (!blockDeleted.value || editState.value.gone) return text
  const deletedBlock =
    'The selected block was deleted. Choose another block to save this contact.'
  return kind === 'conflict' ? `${deletedBlock} ${text}` : deletedBlock
})

function createAction(): TrackedAction {
  // Server validation refusals belong beside the draft, without a duplicate toast;
  // a closed opening's refusal is toasted instead.
  const runner: TrackedAction = useTrackedAction({
    toast: false,
    isCurrent: () =>
      action.value === runner &&
      (props.add.openState.get() || props.edit.opened.get()),
  })
  return runner
}

const action = shallowRef(createAction())
// Keep the last mode through dismissal. Each opening owns its action runner.
watch(
  [addOpened, editOpened],
  ([adding, editIsOpen]) => {
    if (adding || editIsOpen) editing.value = editIsOpen
    action.value = createAction()
  },
  { flush: 'sync' },
)
onUnmounted(() => (action.value = createAction()))

// Keep the native <select> pinned to the draft block when live blocks change
// (for example when the selected block disappears and the disabled placeholder
// option replaces it without changing the value string).
watch(
  [open, selectedBlockValue, blockDeleted, () => props.blocks],
  () => {
    if (open.value && blockSelect.value !== null) {
      blockSelect.value.value = selectedBlockValue.value
    }
  },
  { flush: 'post' },
)

function changeType(event: Event): void {
  if (event.target instanceof HTMLSelectElement) {
    if (editing.value) props.edit.patchForm({ type: event.target.value })
    else props.add.setType(event.target.value)
  }
}

function changeValue(event: Event): void {
  if (event.target instanceof HTMLInputElement) {
    if (editing.value) props.edit.patchForm({ value: event.target.value })
    else props.add.setValue(event.target.value)
  }
}

function changeLabel(event: Event): void {
  if (event.target instanceof HTMLInputElement) {
    if (editing.value) props.edit.patchForm({ label: event.target.value })
    else props.add.setLabel(event.target.value)
  }
}

function changeBlock(event: Event): void {
  if (event.target instanceof HTMLSelectElement) {
    if (event.target.value === '') return
    const next = Number(event.target.value)
    if (Number.isInteger(next)) {
      if (editing.value) props.edit.patchForm({ blockId: next })
      else props.add.setBlockId(next)
    }
  }
}

async function submit(): Promise<void> {
  if (locked.value || !(editing.value ? editCanSave.value : addCanSubmit.value))
    return
  const attempt = action.value
  const run = async (handle: ActionHandle) => {
    const success = await attempt.run(handle)
    if (success) {
      const { message } = await handle.done
      if (action.value === attempt && message !== undefined) {
        hilosToasts.push(message, { severity: 'success' })
      }
    }
    return success
  }
  if (editing.value) await props.edit.save(run)
  else await props.add.submit(run)
}
</script>

<template>
  <HilosModal
    v-model="open"
    :title="editing ? 'Edit contact' : copy.title"
    :confirm-on-close="dirty"
    :busy="saving"
  >
    <div data-id="hilos-contact-modal">
      <div data-id="hilos-contact-modal-error">
        <HilosActionError
          :action="action"
          :details-title="editing ? editRefusalTitle : copy.detailsTitle"
        />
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
              v-if="editing && !selectedType"
              :value="draft.type"
              disabled
              selected
            >
              {{ draft.type }}
            </option>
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
        :kind="noticeKind"
        :text="noticeText"
        data-id="hilos-contact-modal-block-notice"
      />
    </div>
    <template #actions="{ requestClose }">
      <ConflictActions
        v-if="editing"
        :conflict="editState.conflict && !saving"
        :disable-save="!editAvailable"
        :save-label="editSaveLabel"
        @accept-mine="edit.keepMine"
        @accept-theirs="edit.takeTheirs"
      >
        <template #cancel-button>
          <button
            type="button"
            class="btn btn-secondary"
            :disabled="saving"
            data-id="hilos-contact-modal-cancel"
            @click="requestClose"
          >
            {{ copy.cancelLabel }}
          </button>
        </template>
        <template #save-button="{ disabled }">
          <LoadingButton
            class="btn-primary"
            type="submit"
            :form="formId"
            :loading="action.busy.value"
            :disabled="disabled"
            data-id="hilos-contact-modal-submit"
          >
            {{ editSaveLabel }}
          </LoadingButton>
        </template>
      </ConflictActions>
      <template v-else>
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
          :disabled="!addAvailable"
          data-id="hilos-contact-modal-submit"
        >
          {{ copy.submitLabel }}
        </LoadingButton>
      </template>
    </template>
  </HilosModal>
</template>
