<script setup lang="ts">
import {
  HILOS_I18N_LOCALE_COPY,
  HILOS_I18N_LOCALE_FIELDS as fields,
  createHilosI18nLocaleAdd,
  createHilosI18nLocaleEdit,
  createHilosI18nLocaleSwitchOn,
  createHilosI18nLocaleSwitchOff,
  hilosI18nLocaleChoiceLabel,
  hilosI18nLocaleCountryLabel,
  hilosI18nLocaleSwitchOff,
  type HilosI18nLanguageCard,
  type HilosI18nLanguageContext,
  type HilosI18nLocaleRow,
  type HilosI18nLocaleTemplates,
  type HilosI18nLocaleWindowMode,
} from '@hilos/core/admin/i18n'
import { focusInitial, type TableViewportController } from '@hilos/core/base'
import {
  computed,
  nextTick,
  onMounted,
  onUnmounted,
  ref,
  shallowRef,
  watch,
} from 'vue'

import ConflictActions from '../../../ConflictActions.vue'
import ConflictHeader from '../../../ConflictHeader.vue'
import HilosActionError from '../../../HilosActionError.vue'
import HilosEditNotice from '../../../HilosEditNotice.vue'
import HilosModal from '../../../HilosModal.vue'
import LoadingButton from '../../../LoadingButton.vue'
import { useSignal } from '../../../useSignal.js'
import { useTrackedAction } from '../../../useTrackedAction.js'
import { useLookOnly } from '../../../hilosAdminViewMode.js'

const props = defineProps<{
  context: HilosI18nLanguageContext
  controller: TableViewportController<HilosI18nLocaleRow>
  card: HilosI18nLanguageCard | null
  templates: HilosI18nLocaleTemplates | null
  opened: { rowKey: string; mode: HilosI18nLocaleWindowMode } | null
}>()
const emit = defineEmits<{ close: [] }>()
const copy = HILOS_I18N_LOCALE_COPY
const editor = createHilosI18nLocaleEdit(props.controller, props.context)
const creator = createHilosI18nLocaleAdd(props.controller, props.context)
const switcher = createHilosI18nLocaleSwitchOn(props.context)
const offSwitcher = createHilosI18nLocaleSwitchOff(props.context)
const editOpened = useSignal(editor.opened)
const editRow = useSignal(editor.row)
const editForm = useSignal(editor.form)
const editState = useSignal(editor.state)
const editNotice = useSignal(editor.noticeText)
const editSaveAvailable = useSignal(editor.saveAvailable)
const editSaveLabel = useSignal(editor.saveLabel)
const addRow = useSignal(creator.row)
const addForm = useSignal(creator.form)
const addAvailable = useSignal(creator.addAvailable)
const addState = useSignal(creator.state)
const addNoticeKind = useSignal(creator.noticeKind)
const addNoticeText = useSignal(creator.noticeText)
const addSaveLabel = useSignal(creator.saveLabel)
const addLockedOn = useSignal(creator.lockedOn)
const addSaving = useSignal(creator.saving)
const { locked } = useLookOnly()
const addGone = useSignal(creator.gone)
const focusedRow = useSignal(props.controller.focusedRow)
// Each opening has runners of its own: a page change closes the window with
// its action in flight, and that reply must not mark the next opening.
const openingRunners = () => ({
  add: useTrackedAction(),
  edit: useTrackedAction(),
  switchOn: useTrackedAction(),
  switchOff: useTrackedAction(),
})
const runners = shallowRef(openingRunners())
const addAction = computed(() => runners.value.add)
const editAction = computed(() => runners.value.edit)
const switchAction = computed(() => runners.value.switchOn)
const offAction = computed(() => runners.value.switchOff)
const body = ref<HTMLElement>()
const step = ref<'form' | 'switchOn' | 'switchOff'>('form')
const ownSwitching = ref(false)
const unsavedAtStep = ref(false)
const openedName = ref('')
const viewSnapshot = ref<HilosI18nLocaleRow | null>(null)
const mode = computed(() => props.opened?.mode ?? null)
const row = computed(() =>
  mode.value === 'add'
    ? addRow.value
    : mode.value === 'edit'
      ? editRow.value
      : viewSnapshot.value,
)
const liveRow = computed(() =>
  focusedRow.value?.rowKey === row.value?.rowKey &&
  (mode.value === 'add' || focusedRow.value?.localeId === row.value?.localeId)
    ? focusedRow.value
    : undefined,
)
const shownRow = computed(() =>
  mode.value === 'view' ? (liveRow.value ?? viewSnapshot.value) : row.value,
)
const country = computed(() =>
  row.value ? hilosI18nLocaleCountryLabel(row.value) : null,
)
const formTitle = computed(() =>
  copy.title(mode.value ?? 'view', openedName.value, country.value),
)
const switchOnTitle = computed(() =>
  copy.switchOn.title(openedName.value, country.value),
)
const switchOffTitle = computed(() =>
  copy.switchOff.title(openedName.value, country.value),
)
const title = computed(() =>
  step.value === 'switchOn'
    ? switchOnTitle.value
    : step.value === 'switchOff'
      ? switchOffTitle.value
      : formTitle.value,
)
const form = computed(() =>
  mode.value === 'add'
    ? addForm.value
    : mode.value === 'edit'
      ? editForm.value
      : (shownRow.value?.formats ??
        viewSnapshot.value?.formats ??
        addForm.value),
)
const busy = computed(
  () =>
    addSaving.value ||
    addAction.value.busy.value ||
    editAction.value.busy.value ||
    switchAction.value.busy.value ||
    offAction.value.busy.value,
)
const viewGone = computed(
  () =>
    props.card === null ||
    !liveRow.value ||
    liveRow.value.localeCode === null ||
    liveRow.value.formats === null,
)
const offVerdict = computed(() =>
  hilosI18nLocaleSwitchOff(props.card, liveRow.value),
)
const lockedOn = computed(() =>
  mode.value === 'add'
    ? addLockedOn.value
    : mode.value === 'edit' &&
      !busy.value &&
      !ownSwitching.value &&
      liveRow.value?.enabled === true,
)
const switchedOff = computed(
  () =>
    mode.value === 'view' &&
    !busy.value &&
    !ownSwitching.value &&
    liveRow.value?.enabled === false,
)
const noticeKind = computed(() => {
  if (mode.value === 'add') return addNoticeKind.value
  if (mode.value === 'edit')
    return editState.value.gone
      ? 'deleted'
      : lockedOn.value
        ? 'updated'
        : (editState.value.notice?.kind ?? null)
  return viewGone.value ? 'deleted' : switchedOff.value ? 'updated' : null
})
const noticeText = computed(() => {
  if (mode.value === 'add') return addNoticeText.value
  if (mode.value === 'edit')
    return editState.value.gone
      ? editNotice.value
      : lockedOn.value
        ? copy.elsewhere.switchedOn
        : editNotice.value
  return viewGone.value
    ? copy.elsewhere.deleted
    : switchedOff.value
      ? copy.elsewhere.switchedOff
      : ''
})
const plate = computed(() => {
  if (lockedOn.value) return copy.plate.view
  if (mode.value === 'add')
    return row.value?.catalogFormats ? copy.plate.addKnown : copy.plate.addOwn
  if (mode.value === 'view' || lockedOn.value) return copy.plate.view
  return row.value?.catalogFormats ? copy.plate.editKnown : copy.plate.editOwn
})
const activeAction = computed(() =>
  step.value === 'switchOn'
    ? switchAction.value
    : step.value === 'switchOff'
      ? offAction.value
      : mode.value === 'add'
        ? addAction.value
        : editAction.value,
)
const modalOpen = computed({
  get: () => props.opened !== null,
  set: (next: boolean) => {
    if (!next) closeWindow()
  },
})

onMounted(() => {
  creator.start()
  editor.start()
})
onUnmounted(() => {
  editor.dispose()
  creator.dispose()
  props.controller.releaseFocus()
  ownSwitching.value = false
})
watch(
  () => props.opened,
  (opening) => {
    step.value = 'form'
    unsavedAtStep.value = false
    if (opening === null) {
      editor.close()
      creator.close()
      props.controller.releaseFocus()
      ownSwitching.value = false
      return
    }
    openedName.value = props.card?.nativeName ?? ''
    runners.value = openingRunners()
    if (opening.mode === 'add' && !creator.open(opening.rowKey)) emit('close')
    if (opening.mode === 'edit' && !editor.open(opening.rowKey)) emit('close')
    if (opening.mode === 'view') {
      viewSnapshot.value = props.controller.focusRow(opening.rowKey)
      if (viewSnapshot.value === null) emit('close')
    }
    ownSwitching.value = false
  },
  { immediate: true },
)

watch(step, () => {
  void nextTick(() => {
    const dialog = body.value?.closest<HTMLElement>('[role="dialog"]')
    if (props.opened !== null && dialog) focusInitial(dialog, 'dialog')
  })
})

// An action in flight does not hold the window: a page change closes it, and
// the reply stays with the runners of this opening.
function closeWindow(): void {
  step.value = 'form'
  unsavedAtStep.value = false
  editor.close()
  creator.close()
  props.controller.releaseFocus()
  emit('close')
}

function openSwitchOn(): void {
  if (busy.value || lockedOn.value || editState.value.gone || !row.value) return
  unsavedAtStep.value = editState.value.dirty || editState.value.conflict
  switchAction.value.clearError()
  step.value = 'switchOn'
}

function openSwitchOff(): void {
  if (
    busy.value ||
    mode.value !== 'view' ||
    viewGone.value ||
    liveRow.value?.enabled !== true
  )
    return
  offAction.value.clearError()
  step.value = 'switchOff'
}

function back(): void {
  if (!busy.value) step.value = 'form'
}

async function confirmSwitchOff(): Promise<void> {
  if (
    busy.value ||
    ownSwitching.value ||
    offVerdict.value.disabled ||
    !props.card ||
    !liveRow.value
  )
    return
  const opening = props.opened
  try {
    ownSwitching.value = true
    if (
      (await offAction.value.run(
        offSwitcher.switchOff(
          row.value!.languageId,
          row.value!.countryId,
          row.value!.localeId!,
        ),
      )) &&
      props.opened === opening &&
      ownSwitching.value
    ) {
      closeWindow()
    }
  } finally {
    if (props.opened === opening) ownSwitching.value = false
  }
}

async function confirm(): Promise<void> {
  if (
    busy.value ||
    ownSwitching.value ||
    unsavedAtStep.value ||
    lockedOn.value ||
    editState.value.gone ||
    !row.value
  )
    return
  const opening = props.opened
  try {
    ownSwitching.value = true
    if (
      (await switchAction.value.run(
        switcher.switchOn(
          row.value.languageId,
          row.value.countryId,
          row.value.localeId!,
        ),
      )) &&
      props.opened === opening &&
      ownSwitching.value
    ) {
      closeWindow()
    }
  } finally {
    if (props.opened === opening) ownSwitching.value = false
  }
}

function changeField(field: (typeof fields)[number], event: Event): void {
  const target = event.target
  if (!(target instanceof HTMLSelectElement)) return
  if (mode.value === 'add') creator.setField(field, target.value)
  if (mode.value === 'edit') editor.setField(field, target.value)
}

async function submit(): Promise<void> {
  if (locked.value || busy.value || step.value !== 'form') return
  const opening = props.opened
  if (mode.value === 'add') {
    await creator.add(addAction.value.run)
    if (props.opened === opening && !creator.opened.get()) emit('close')
  } else if (mode.value === 'edit') {
    await editor.save(editAction.value.run)
    if (props.opened === opening && !editOpened.value) emit('close')
  }
}
</script>

<template>
  <HilosModal
    v-model="modalOpen"
    :title="title"
    :confirm-on-close="
      mode === 'add' ? addState.dirty : mode === 'edit' && editState.dirty
    "
    :busy="busy"
    initial-focus="dialog"
    @cancel="closeWindow"
  >
    <template #header>
      <!-- Each part holds its tallest ordinary step: a body twin alone cannot
      keep a wrapped heading or the footer's conflict row from moving Save. -->
      <div class="hilos-stack flex-grow-1">
        <div class="hilos-stack invisible" aria-hidden="true" inert>
          <h5 class="modal-title d-inline-flex align-items-center gap-2 mb-0">
            <span>{{ formTitle }}</span>
            <span v-if="mode !== 'view'" class="badge text-bg-danger"
              >conflict</span
            >
          </h5>
          <h5 v-if="mode === 'edit'" class="modal-title mb-0">
            {{ switchOnTitle }}
          </h5>
          <h5 v-else-if="mode === 'view'" class="modal-title mb-0">
            {{ switchOffTitle }}
          </h5>
        </div>
        <div data-id="i18n-locale-title">
          <ConflictHeader
            v-if="mode !== 'view' && step === 'form'"
            :title="title"
            :conflict="mode === 'add' ? addState.conflict : editState.conflict"
          />
          <h5 v-else class="modal-title mb-0">{{ title }}</h5>
        </div>
      </div>
    </template>
    <div ref="body" data-id="i18n-locale-window">
      <div class="d-flex flex-wrap gap-3 mb-2 small">
        <div>
          <span class="text-body-secondary">{{ copy.countryLabel }}</span>
          <span class="fw-semibold">{{ country ?? copy.noCountry }}</span>
        </div>
        <div>
          <span class="text-body-secondary">{{ copy.codeLabel }}</span>
          <code data-id="i18n-locale-code">{{
            row?.localeCode ??
            props.card?.code +
              (row?.countryCode ? '-' + row.countryCode.toUpperCase() : '')
          }}</code>
        </div>
      </div>
      <div :class="mode !== 'add' ? 'hilos-stack' : undefined">
        <div
          v-if="mode !== 'add'"
          class="hilos-stack invisible"
          aria-hidden="true"
          inert
        >
          <p class="small text-body-secondary">{{ copy.lead }}</p>
          <p class="small text-body-secondary">
            {{ mode === 'edit' ? copy.switchOn.body : copy.switchOff.body }}
          </p>
        </div>
        <p
          v-if="step === 'switchOn'"
          class="small text-body-secondary"
          data-id="i18n-locale-switch-on-body"
        >
          {{ copy.switchOn.body }}
        </p>
        <p
          v-else-if="step === 'switchOff'"
          class="small text-body-secondary"
          data-id="i18n-locale-switch-off-body"
        >
          {{ copy.switchOff.body }}
        </p>
        <p v-else class="small text-body-secondary">{{ copy.lead }}</p>
      </div>
      <div data-id="i18n-locale-error">
        <div
          :data-id="
            step === 'switchOff' ? 'i18n-locale-switch-off-error' : undefined
          "
        >
          <HilosActionError
            :action="activeAction"
            :details-title="
              step === 'switchOn'
                ? copy.switchOn.refusalTitle
                : step === 'switchOff'
                  ? copy.switchOff.refusalTitle
                  : mode === 'add'
                    ? copy.refusalTitle.add
                    : copy.refusalTitle.edit
            "
          />
        </div>
      </div>
      <HilosEditNotice
        :kind="noticeKind"
        :text="noticeText"
        data-id="i18n-locale-notice"
      />
      <div :class="mode !== 'add' ? 'hilos-stack' : undefined">
        <div
          v-if="mode !== 'add'"
          class="hilos-stack invisible"
          aria-hidden="true"
          inert
        >
          <div>
            <div class="row g-2">
              <div
                v-for="field in fields"
                :key="field"
                :class="field === 'address' ? 'col-12' : 'col-6'"
              >
                <label class="form-label small fw-semibold">{{
                  copy.labels[field]
                }}</label>
                <div class="form-control form-control-sm">&nbsp;</div>
              </div>
            </div>
            <div
              :class="[
                'alert small py-2 mt-3 mb-0',
                lockedOn ? 'alert-warning' : 'alert-info',
              ]"
            >
              <i
                :class="lockedOn ? 'bi bi-lock me-1' : 'bi bi-pencil me-1'"
                aria-hidden="true"
              ></i>
              {{ plate }}
            </div>
          </div>
          <div v-if="mode === 'edit'">
            <div
              v-if="row?.catalogFormats !== null"
              class="alert alert-secondary small py-2 mb-0"
            >
              {{ copy.switchOn.catalogNote }}
            </div>
            <div class="alert alert-warning small py-2 mb-0">
              {{ copy.switchOn.unsaved }}
            </div>
          </div>
          <div v-else>
            <div
              v-if="row?.catalogFormats !== null"
              class="alert alert-secondary small py-2 mb-0"
            >
              {{ copy.switchOff.catalogNote }}
            </div>
            <div class="hilos-stack">
              <div class="alert alert-danger small py-2 mb-0">
                {{ copy.switchOff.defaultReason }}
              </div>
              <div class="alert alert-warning small py-2 mb-0">
                {{ copy.switchOff.languageWarning }}
              </div>
              <div class="alert alert-warning small py-2 mb-0">
                {{ copy.switchOff.countryWarning }}
              </div>
            </div>
          </div>
        </div>
        <div v-if="step === 'switchOn'">
          <div
            v-if="row?.catalogFormats !== null"
            class="alert alert-secondary small py-2 mb-0"
            data-id="i18n-locale-switch-on-note"
          >
            {{ copy.switchOn.catalogNote }}
          </div>
          <div
            v-if="unsavedAtStep"
            class="alert alert-warning small py-2 mb-0"
            data-id="i18n-locale-switch-on-unsaved"
          >
            {{ copy.switchOn.unsaved }}
          </div>
        </div>
        <div v-else-if="step === 'switchOff'">
          <div
            v-if="row?.catalogFormats !== null"
            class="alert alert-secondary small py-2 mb-0"
            data-id="i18n-locale-switch-off-note"
          >
            {{ copy.switchOff.catalogNote }}
          </div>
          <div
            v-if="offVerdict.reason"
            class="alert alert-danger small py-2 mb-0"
            data-id="i18n-locale-switch-off-reason"
          >
            {{ offVerdict.reason }}
          </div>
          <div
            v-if="offVerdict.warning"
            class="alert alert-warning small py-2 mb-0"
            data-id="i18n-locale-switch-off-warning"
          >
            {{ offVerdict.warning }}
          </div>
        </div>
        <div v-else>
          <form @submit.prevent="submit">
            <div class="row g-2">
              <div
                v-for="field in fields"
                :key="field"
                :class="field === 'address' ? 'col-12' : 'col-6'"
              >
                <label
                  class="form-label small fw-semibold"
                  :for="`i18n-locale-${field}`"
                  >{{ copy.labels[field] }}</label
                >
                <select
                  :id="`i18n-locale-${field}`"
                  class="form-select form-select-sm"
                  :value="form[field]"
                  :disabled="
                    mode === 'view' ||
                    lockedOn ||
                    (editState.gone && mode === 'edit') ||
                    (addGone && mode === 'add') ||
                    busy
                  "
                  :data-id="`i18n-locale-field-${field}`"
                  @change="changeField(field, $event)"
                >
                  <option v-if="form[field] === ''" value="" disabled>
                    {{ copy.choose }}
                  </option>
                  <option
                    v-for="value in templates?.[field] ?? []"
                    :key="value"
                    :value="value"
                  >
                    {{ hilosI18nLocaleChoiceLabel(field, value) }}
                  </option>
                </select>
              </div>
            </div>
          </form>
          <div
            :class="[
              'alert small py-2 mt-3 mb-0',
              mode === 'view' || lockedOn
                ? 'alert-warning'
                : mode === 'edit'
                  ? 'alert-info'
                  : 'alert-secondary',
            ]"
            data-id="i18n-locale-plate"
          >
            <i
              v-if="mode === 'view' || lockedOn"
              class="bi bi-lock me-1"
              aria-hidden="true"
            ></i>
            <i
              v-else-if="mode === 'edit'"
              class="bi bi-pencil me-1"
              aria-hidden="true"
            ></i>
            {{ plate }}
          </div>
        </div>
      </div>
    </div>
    <template #actions="{ requestClose }">
      <div v-if="mode === 'edit'" class="hilos-stack w-100 m-0">
        <div class="hilos-stack invisible" aria-hidden="true" inert>
          <div
            class="modal-footer flex-column flex-md-row align-items-stretch align-items-md-center p-0 m-0 border-0 align-self-end"
          >
            <div
              class="d-flex flex-column flex-md-row align-items-stretch align-items-md-center gap-2 flex-wrap"
            >
              <div class="d-flex gap-2">
                <span class="btn btn-outline-secondary flex-fill"
                  >Keep mine</span
                >
                <span class="btn btn-outline-secondary flex-fill"
                  >Take theirs</span
                >
              </div>
              <span class="btn btn-secondary">{{ copy.cancel }}</span>
              <span class="btn btn-outline-primary">{{
                copy.switchOn.open
              }}</span>
              <span class="btn btn-primary">{{ editSaveLabel }}</span>
            </div>
          </div>
          <div
            class="modal-footer flex-column flex-md-row align-items-stretch align-items-md-center p-0 m-0 border-0 align-self-end"
          >
            <span class="btn btn-secondary">{{ copy.switchOn.back }}</span>
            <span class="btn btn-primary">{{
              editState.gone ? 'Deleted' : copy.switchOn.confirm
            }}</span>
          </div>
        </div>
        <div
          class="modal-footer flex-column flex-md-row align-items-stretch align-items-md-center p-0 m-0 border-0 align-self-end"
        >
          <template v-if="step === 'switchOn'">
            <button
              type="button"
              class="btn btn-secondary"
              :disabled="busy"
              data-id="i18n-locale-switch-on-back"
              @click="back"
            >
              {{ copy.switchOn.back }}
            </button>
            <LoadingButton
              class="btn-primary"
              :loading="switchAction.busy.value"
              :disabled="
                (busy && !switchAction.busy.value) ||
                unsavedAtStep ||
                lockedOn ||
                editState.gone
              "
              data-id="i18n-locale-switch-on-confirm"
              @click="confirm"
              >{{
                editState.gone ? 'Deleted' : copy.switchOn.confirm
              }}</LoadingButton
            >
          </template>
          <ConflictActions
            v-else
            :conflict="editState.conflict"
            :disable-save="!editSaveAvailable"
            :save-label="editSaveLabel"
            @save="submit"
            @accept-mine="editor.keepMine"
            @accept-theirs="editor.takeTheirs"
          >
            <template #cancel-button>
              <button
                type="button"
                class="btn btn-secondary"
                :disabled="busy"
                data-id="i18n-locale-cancel"
                @click="requestClose"
              >
                {{ copy.cancel }}
              </button>
              <button
                type="button"
                class="btn btn-outline-primary"
                :disabled="busy || editState.gone || lockedOn"
                data-id="i18n-locale-switch-on"
                @click="openSwitchOn"
              >
                {{ copy.switchOn.open }}
              </button>
            </template>
            <template #save-button="{ disabled, onSave }">
              <LoadingButton
                class="btn-primary"
                :loading="editAction.busy.value"
                :disabled="disabled"
                data-id="i18n-locale-submit"
                @click="onSave"
                >{{ editSaveLabel }}</LoadingButton
              >
            </template>
          </ConflictActions>
        </div>
      </div>
      <ConflictActions
        v-else-if="mode === 'add'"
        :conflict="addState.conflict"
        :disable-save="!addAvailable"
        :save-label="addSaveLabel"
        @save="submit"
        @accept-mine="creator.keepMine"
        @accept-theirs="creator.takeTheirs"
      >
        <template #cancel-button>
          <button
            type="button"
            class="btn btn-secondary"
            :disabled="busy"
            data-id="i18n-locale-cancel"
            @click="requestClose"
          >
            {{ copy.cancel }}
          </button>
        </template>
        <template #save-button="{ disabled, onSave }">
          <LoadingButton
            class="btn-primary"
            :loading="addAction.busy.value"
            :disabled="disabled"
            data-id="i18n-locale-submit"
            @click="onSave"
            >{{ addSaveLabel }}</LoadingButton
          >
        </template>
      </ConflictActions>

      <div v-else class="hilos-stack w-100 m-0">
        <div class="hilos-stack invisible" aria-hidden="true" inert>
          <div
            class="modal-footer flex-column flex-md-row align-items-stretch align-items-md-center p-0 m-0 border-0 align-self-end"
          >
            <span class="btn btn-secondary">{{ copy.close }}</span>
            <span class="btn btn-outline-danger">{{
              copy.switchOff.open
            }}</span>
          </div>
          <div
            class="modal-footer flex-column flex-md-row align-items-stretch align-items-md-center p-0 m-0 border-0 align-self-end"
          >
            <span class="btn btn-secondary">{{ copy.switchOff.back }}</span>
            <span class="btn btn-danger">{{ copy.switchOff.confirm }}</span>
          </div>
        </div>
        <div
          class="modal-footer flex-column flex-md-row align-items-stretch align-items-md-center p-0 m-0 border-0 align-self-end"
        >
          <template v-if="step === 'switchOff'">
            <button
              type="button"
              class="btn btn-secondary"
              :disabled="busy"
              data-id="i18n-locale-switch-off-back"
              @click="back"
            >
              {{ copy.switchOff.back }}
            </button>
            <LoadingButton
              class="btn-danger"
              :loading="offAction.busy.value"
              :disabled="(busy && !offAction.busy.value) || offVerdict.disabled"
              data-id="i18n-locale-switch-off-confirm"
              @click="confirmSwitchOff"
              >{{ copy.switchOff.confirm }}</LoadingButton
            >
          </template>
          <template v-else>
            <button
              type="button"
              class="btn btn-secondary"
              :disabled="busy"
              data-id="i18n-locale-close"
              @click="requestClose"
            >
              {{ copy.close }}
            </button>
            <button
              type="button"
              class="btn btn-outline-danger"
              :disabled="busy || viewGone || liveRow?.enabled !== true"
              data-id="i18n-locale-switch-off"
              @click="openSwitchOff"
            >
              {{ copy.switchOff.open }}
            </button>
          </template>
        </div>
      </div>
    </template>
  </HilosModal>
</template>
