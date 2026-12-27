<!-- HilosSettingsPage — the framework Hilos settings page (HilosPages.SETTINGS):
the cataloged settings table inside the admin shell. Every row is a catalog key
merged with its persisted override, so the key set is fixed — there is no free
"add a setting" (data-model.md, "Cataloged tables"). A row's own actions are the
only mutations: set a custom value on an on-default key (add-by-key), edit or
reset an override, or delete an orphan. The ↺ beside the pencil resets through a
confirm dialog built like the orphan delete — never in one click. The table, the row view-model, and the
add/update/delete round-trips are the core headless's (createHilosSettingsTable /
createHilosSettingsActions), and so is what the table declares about its frame —
columns, search, empty state; this view owns only the markup, so a project
mounts it by passing its HilosSettingsContext and declares the catalog on its
backend.
The edit dialog is the core row-edit session over the focused row
(createHilosSettingEdit, rowEditSession.ts, conflict-resolution.md): it merges
against the live row and says what happened elsewhere on one line of room held
in advance (HilosEditNotice); this view binds the switch and the text.
Authoritative-backend: a submit dispatches a tracked action and the dialog closes
on its `::success` reply (useTrackedAction, step 7.4); a failure surfaces as a
toast and leaves the dialog open with the entered value (toasts.md). Bootstrap classes only (styling-rules.md). -->
<script setup lang="ts">
import {
  createHilosSettingDelete,
  createHilosSettingEdit,
  createHilosSettingReset,
  createHilosSettingsActions,
  createHilosSettingsTable,
  hasCustomValue,
  isOrphanSetting,
  type HilosSettingRow,
  type HilosSettingsContext,
} from '@hilos/core/admin/settings'
import { type Hideable, HilosPages } from '@hilos/core/base'
import {
  computed,
  effectScope,
  inject,
  onMounted,
  onScopeDispose,
  proxyRefs,
  shallowRef,
  watch,
} from 'vue'

import ConflictActions from '../../ConflictActions.vue'
import ConflictHeader from '../../ConflictHeader.vue'
import HilosActionError from '../../HilosActionError.vue'
import HilosActionReason from '../../HilosActionReason.vue'
import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosModal from '../../HilosModal.vue'
import HilosViewportTable from '../../HilosViewportTable.vue'
import LoadingButton from '../../LoadingButton.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'
import HilosSettingValueCell from './HilosSettingValueCell.vue'

const props = defineProps<{
  /** The project context: scope stores and the action lifecycle. */
  context: HilosSettingsContext
}>()

const router = inject(hilosRouterKey, undefined)

function bindContext(context: HilosSettingsContext) {
  const settings = createHilosSettingsTable(context, router)
  const settingsTable = settings.controller
  const actions = createHilosSettingsActions(context)
  const editor = createHilosSettingEdit(settingsTable, actions)
  const deleter = createHilosSettingDelete(context, settingsTable, actions)
  const resetter = createHilosSettingReset(context, settingsTable, actions)

  onScopeDispose(() => {
    editor.dispose()
    deleter.dispose()
    resetter.dispose()
    settings.dispose()
  })
  return proxyRefs({
    settingsTable,
    editor,
    deleter,
    resetter,
    opened: useSignal(editor.opened),
    editRow: useSignal(editor.row),
    editForm: useSignal(editor.form),
    live: useSignal(editor.state),
    editNoticeText: useSignal(editor.noticeText),
    editSaveLabel: useSignal(editor.saveLabel),
    saveAvailable: useSignal(editor.saveAvailable),
    editSaving: useSignal(editor.saving),
    deleteOpen: useSignal(deleter.openState),
    deleteRow: useSignal(deleter.target),
    deleteSaving: useSignal(deleter.saving),
    deleteAvailable: useSignal(deleter.submitAvailable),
    deleteNotice: useSignal(deleter.notice),
    resetOpen: useSignal(resetter.openState),
    resetRow: useSignal(resetter.target),
    resetShown: useSignal(resetter.shown),
    resetSaving: useSignal(resetter.saving),
    resetAvailable: useSignal(resetter.submitAvailable),
    resetNotice: useSignal(resetter.notice),
    start() {
      settings.start()
      editor.start()
      deleter.start()
      resetter.start()
    },
  })
}

let contextScope = effectScope()
const page = shallowRef(contextScope.run(() => bindContext(props.context))!)
onMounted(() => {
  page.value.start()
  watch(
    () => props.context,
    (context) => {
      contextScope.stop()
      contextScope = effectScope()
      page.value = contextScope.run(() => bindContext(context))!
      page.value.start()
    },
    { flush: 'sync' },
  )
})
onScopeDispose(() => contextScope.stop())

/** Map a setting type to the value input it edits with. */
function inputType(type: string | undefined): 'text' | 'number' | 'checkbox' {
  if (type === 'boolean') {
    return 'checkbox'
  }
  if (type === 'integer' || type === 'float') {
    return 'number'
  }

  return 'text'
}

function inputStep(type: string | undefined): 'any' | undefined {
  return type === 'float' ? 'any' : undefined
}

const editor = computed(() => page.value.editor)
const deleter = computed(() => page.value.deleter)
const resetter = computed(() => page.value.resetter)
const editOpen = computed({
  get: () => page.value.opened,
  set: (next: boolean) => {
    if (!next) editor.value.close()
  },
})
const editAction = shallowRef(useTrackedAction())
const editBusy = computed(() => editAction.value.busy.value)
const editInputType = computed(() => inputType(page.value.editRow?.type))
const editStep = computed(() => inputStep(page.value.editRow?.type))
const editHidden = computed(() => page.value.editForm.hidden)
const editUseCustom = computed({
  get: () => page.value.editForm.useCustom,
  set: (on: boolean) => editor.value.patchForm({ useCustom: on }),
})
// A number input hands back a number, while the form and the wire hold text.
const editValue = computed({
  get: () => page.value.editForm.text,
  set: (typed: string | number) =>
    editor.value.patchForm({ text: String(typed) }),
})
const editValueOptions = computed(() => page.value.editRow?.valueOptions ?? [])
const editValueOutsideOptions = computed(
  () =>
    !editValueOptions.value.some((option) => option.value === editValue.value),
)
const editValueBool = computed({
  get: () => page.value.editForm.text === '1',
  set: (on: boolean) => editor.value.patchForm({ text: on ? '1' : '0' }),
})
const editValueInvalid = computed(
  () =>
    !editHidden.value &&
    editUseCustom.value &&
    editAction.value.failure.value?.outcome === 'fail',
)
watch([editHidden, editUseCustom, () => page.value.editForm.text], () =>
  editAction.value.clearError(),
)
const editDirty = computed(() => page.value.live.dirty)
const editTitle = computed(() =>
  page.value.editRow ? `Edit · ${page.value.editRow.key}` : 'Edit setting',
)
const editNotice = computed(() => page.value.live.notice?.kind ?? null)

const deleteAction = shallowRef(useTrackedAction())

const resetAction = shallowRef(useTrackedAction())

function windowSaving(): boolean {
  return (
    editor.value.saving.get() ||
    deleter.value.saving.get() ||
    resetter.value.saving.get()
  )
}

function openEdit(row: HilosSettingRow): void {
  if (windowSaving()) return
  deleter.value.close()
  resetter.value.close()
  // The window takes the row into focus, so the dialog edits the latest
  // committed row and follows it from here; a row removed by someone else (now
  // a placeholder) declines to open.
  const window = editor.value
  if (window.open(row.key)) {
    const action = useTrackedAction({
      isCurrent: () => editAction.value === action && window.opened.get(),
    })
    editAction.value = action
  }
}

function closeEdit(): void {
  editor.value.close()
}

function acceptMine(): void {
  editor.value.keepMine()
}

function acceptTheirs(): void {
  editor.value.takeTheirs()
}

// Save and Enter go through the window's one door: it refuses, closes an
// unchanged draft, or dispatches the tracked action and closes on its
// `::success` reply; a failure toasts and stays open so the entered value
// survives.
function submitEdit(): void {
  void editor.value.save(editAction.value.run)
}

function openDelete(row: HilosSettingRow): void {
  if (windowSaving()) return
  editor.value.close()
  resetter.value.close()
  // Each opening owns its refusal and its in-flight action.
  const window = deleter.value
  if (window.open(row.key)) {
    const action = useTrackedAction({
      isCurrent: () => deleteAction.value === action && window.openState.get(),
    })
    deleteAction.value = action
  }
}

function closeDelete(): void {
  deleter.value.close()
}

function submitDelete(): void {
  void deleter.value.submit(deleteAction.value.run)
}

/**
 * Why the row's reset is off, in the server's words, or null while it applies:
 * read only while the button is off, so the ? and the disabled reset follow
 * one current state of the row.
 */
function resetReason(row: HilosSettingRow): Hideable<string | null> {
  return hasCustomValue(row) ? null : row.resetDisabledReason
}

function openReset(row: HilosSettingRow): void {
  if (windowSaving()) return
  editor.value.close()
  deleter.value.close()
  const window = resetter.value
  if (window.open(row.key)) {
    const action = useTrackedAction({
      isCurrent: () => resetAction.value === action && window.openState.get(),
    })
    resetAction.value = action
  }
}

function closeReset(): void {
  resetter.value.close()
}

function submitReset(): void {
  void resetter.value.submit(resetAction.value.run)
}
</script>

<template>
  <HilosAdminPage :page="HilosPages.SETTINGS" head-kind="section">
    <HilosViewportTable :controller="page.settingsTable">
      <template #cell-key="{ row }">
        <code class="text-break">{{ row.key }}</code>
      </template>
      <template #cell-value="{ row }">
        <HilosSettingValueCell
          :value="row.value"
          :type="row.type"
          :value-source="row.valueSource"
          :default-reference-key="row.defaultReferenceKey"
          :wrap="true"
        />
      </template>
      <template #cell-actions="{ row }">
        <button
          type="button"
          class="btn btn-sm btn-outline-primary"
          :title="
            hasCustomValue(row) || isOrphanSetting(row)
              ? 'Edit'
              : 'Set custom value'
          "
          :aria-label="
            hasCustomValue(row) || isOrphanSetting(row)
              ? 'Edit'
              : 'Set custom value'
          "
          :data-id="`hilos-settings-edit-${row.key}`"
          @click="openEdit(row)"
        >
          <i
            :class="
              hasCustomValue(row) || isOrphanSetting(row)
                ? 'bi bi-pencil'
                : 'bi bi-plus-lg'
            "
            aria-hidden="true"
          ></i>
        </button>
        <HilosActionReason
          v-if="!isOrphanSetting(row)"
          :reason="resetReason(row)"
        />
        <button
          v-if="!isOrphanSetting(row)"
          type="button"
          class="btn btn-sm btn-outline-secondary"
          title="Reset to default"
          aria-label="Reset to default"
          :disabled="!hasCustomValue(row)"
          :data-id="`hilos-settings-reset-${row.key}`"
          @click="openReset(row)"
        >
          <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
        </button>
        <button
          v-if="isOrphanSetting(row)"
          type="button"
          class="btn btn-sm btn-outline-danger"
          title="Delete orphan setting"
          aria-label="Delete orphan setting"
          :data-id="`hilos-settings-delete-${row.key}`"
          @click="openDelete(row)"
        >
          <i class="bi bi-trash" aria-hidden="true"></i>
        </button>
      </template>
    </HilosViewportTable>

    <HilosModal
      v-model="editOpen"
      :confirm-on-close="editDirty"
      :busy="page.editSaving"
      @cancel="closeEdit"
    >
      <template #header>
        <div class="d-flex align-items-center gap-2 flex-grow-1">
          <ConflictHeader
            class="text-break"
            :title="editTitle"
            :conflict="page.live.conflict"
          />
          <span
            v-if="page.editRow?.type"
            class="font-monospace small px-1 border rounded bg-body-tertiary text-body-secondary flex-shrink-0 ms-auto"
            data-id="hilos-settings-edit-type"
            >{{ page.editRow.type }}</span
          >
        </div>
      </template>
      <div id="hilos-settings-edit-error">
        <HilosActionError :action="editAction" details-title="Couldn't save" />
      </div>
      <form v-if="page.editRow" @submit.prevent="submitEdit">
        <span
          v-if="isOrphanSetting(page.editRow)"
          class="badge rounded-pill bg-warning-subtle text-warning-emphasis border border-warning-subtle flex-shrink-0 mb-3"
          title="This key is not in the project catalog"
          data-id="hilos-settings-edit-orphan"
          >not in catalog</span
        >
        <div v-if="editHidden" class="mb-3">
          <span class="form-label d-block">{{ page.editRow.key }}</span>
          <HilosSettingValueCell
            :value="page.editRow.value"
            :type="page.editRow.type"
            :value-source="page.editRow.valueSource"
            :default-reference-key="page.editRow.defaultReferenceKey"
          />
        </div>
        <template v-else>
          <div v-if="!isOrphanSetting(page.editRow)" class="mb-3">
            <span class="form-label d-block">Catalog default</span>
            <HilosSettingValueCell
              :value="page.editRow.defaultValue"
              :type="page.editRow.type"
              :value-source="page.editRow.valueSource"
              :default-reference-key="page.editRow.defaultReferenceKey"
            />
          </div>
          <div
            v-if="!isOrphanSetting(page.editRow)"
            class="form-check form-switch mb-3"
          >
            <input
              id="hilos-settings-edit-custom"
              v-model="editUseCustom"
              type="checkbox"
              class="form-check-input"
              data-id="hilos-settings-edit-custom"
            />
            <label class="form-check-label" for="hilos-settings-edit-custom">
              Custom value
            </label>
          </div>
          <div class="mb-0" :class="{ 'opacity-50': !editUseCustom }">
            <div v-if="editInputType === 'checkbox'" class="form-check">
              <input
                id="hilos-settings-edit-value"
                v-model="editValueBool"
                type="checkbox"
                class="form-check-input"
                :class="{ 'is-invalid': editValueInvalid }"
                :disabled="!editUseCustom"
                :aria-invalid="editValueInvalid ? true : undefined"
                :aria-describedby="
                  editValueInvalid ? 'hilos-settings-edit-error' : undefined
                "
                data-id="hilos-settings-edit-value"
                data-autofocus
              />
              <label class="form-check-label" for="hilos-settings-edit-value">
                Enabled
              </label>
            </div>
            <template v-else>
              <label class="form-label" for="hilos-settings-edit-value">
                {{ page.editRow.key }}
              </label>
              <select
                v-if="editValueOptions.length > 0"
                id="hilos-settings-edit-value"
                v-model="editValue"
                class="form-select"
                :class="{ 'is-invalid': editValueInvalid }"
                :disabled="!editUseCustom"
                :aria-invalid="editValueInvalid ? true : undefined"
                :aria-describedby="
                  editValueInvalid ? 'hilos-settings-edit-error' : undefined
                "
                data-id="hilos-settings-edit-value"
                data-autofocus
              >
                <option
                  v-if="editValueOutsideOptions"
                  :value="editValue"
                  disabled
                >
                  {{ editValue }}
                </option>
                <option
                  v-for="option in editValueOptions"
                  :key="option.value"
                  :value="option.value"
                >
                  {{ option.label }}
                </option>
              </select>
              <input
                v-else
                id="hilos-settings-edit-value"
                v-model="editValue"
                :type="editInputType"
                :step="editStep"
                class="form-control"
                :class="{ 'is-invalid': editValueInvalid }"
                :disabled="!editUseCustom"
                :aria-invalid="editValueInvalid ? true : undefined"
                :aria-describedby="
                  editValueInvalid ? 'hilos-settings-edit-error' : undefined
                "
                data-id="hilos-settings-edit-value"
                data-autofocus
              />
            </template>
          </div>
        </template>
        <HilosEditNotice
          :kind="editNotice"
          :text="page.editNoticeText"
          data-id="hilos-settings-edit-notice"
        />
      </form>
      <template #actions="{ requestClose }">
        <ConflictActions
          :conflict="page.live.conflict"
          :disable-save="!page.saveAvailable"
          :save-label="page.editSaveLabel"
          @save="submitEdit"
          @accept-mine="acceptMine"
          @accept-theirs="acceptTheirs"
        >
          <template #cancel-button>
            <button
              type="button"
              class="btn btn-secondary"
              data-id="hilos-settings-edit-cancel"
              :disabled="page.editSaving"
              @click="requestClose"
            >
              Cancel
            </button>
          </template>
          <template #save-button="{ disabled, onSave }">
            <LoadingButton
              class="btn-primary"
              :loading="editBusy"
              :disabled="disabled"
              data-id="hilos-settings-edit-save"
              @click="onSave"
            >
              {{ page.editSaveLabel }}
            </LoadingButton>
          </template>
        </ConflictActions>
      </template>
    </HilosModal>

    <HilosModal
      :model-value="page.deleteOpen"
      :title="
        page.deleteRow ? `Delete · ${page.deleteRow.key}` : 'Delete setting'
      "
      :busy="page.deleteSaving"
      initial-focus="dialog"
      @update:model-value="closeDelete"
    >
      <HilosActionError
        :action="deleteAction"
        details-title="Couldn't delete the setting"
      />
      <p class="mb-0 text-body-secondary">
        This removes the orphan row from the database. Orphan keys are not in
        the catalog.
      </p>
      <p v-if="page.deleteRow" class="mb-0 mt-2">
        <code class="text-break">{{ page.deleteRow.key }}</code>
      </p>
      <HilosEditNotice
        :kind="page.deleteNotice?.kind ?? null"
        :text="page.deleteNotice?.text ?? ''"
        data-id="hilos-settings-delete-gone"
      />
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="page.deleteSaving"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-danger"
          :loading="page.deleteSaving"
          :disabled="!page.deleteAvailable"
          data-id="hilos-settings-delete-confirm"
          @click="submitDelete"
        >
          Delete
        </LoadingButton>
      </template>
    </HilosModal>

    <HilosModal
      :model-value="page.resetOpen"
      :title="page.resetRow ? `Reset · ${page.resetRow.key}` : 'Reset setting'"
      :busy="page.resetSaving"
      initial-focus="dialog"
      @update:model-value="closeReset"
    >
      <HilosActionError
        :action="resetAction"
        details-title="Couldn't reset the setting"
      />
      <dl v-if="page.resetShown" class="row mb-0">
        <dt class="col-4">Now</dt>
        <dd class="col-8" data-id="hilos-settings-reset-now">
          <HilosSettingValueCell
            :value="page.resetShown.value"
            :type="page.resetShown.type"
            :value-source="page.resetShown.valueSource"
            :default-reference-key="page.resetShown.defaultReferenceKey"
          />
        </dd>
        <dt class="col-4">Back to</dt>
        <dd class="col-8" data-id="hilos-settings-reset-default">
          <HilosSettingValueCell
            :value="page.resetShown.defaultValue"
            :type="page.resetShown.type"
            :value-source="
              page.resetShown.defaultReferenceKey !== null
                ? 'reference'
                : 'default'
            "
            :default-reference-key="page.resetShown.defaultReferenceKey"
          />
        </dd>
      </dl>
      <HilosEditNotice
        :kind="page.resetNotice?.kind ?? null"
        :text="page.resetNotice?.text ?? ''"
        data-id="hilos-settings-reset-gone"
      />
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="page.resetSaving"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-danger"
          :loading="page.resetSaving"
          :disabled="!page.resetAvailable"
          data-id="hilos-settings-reset-confirm"
          @click="submitReset"
        >
          Reset
        </LoadingButton>
      </template>
    </HilosModal>
  </HilosAdminPage>
</template>
