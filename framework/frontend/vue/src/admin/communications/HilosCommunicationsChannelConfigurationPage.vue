<!-- The channel Configuration tab keeps the fields table and its focused edit
and reset dialogs. The summary from the same page answer supplies the shared
channel head; values still change only on the backend echo. -->
<script setup lang="ts">
import {
  computedSignal,
  HILOS_INTEGRATIONS_SECRET_POINTER_COPY,
  type Hideable,
  HilosPages,
  hilosRoutedPages,
  resolveMountedHilosPath,
} from '@hilos/core/base'
import {
  createHilosChannelFieldEdit,
  createHilosChannelFieldReset,
  createHilosChannelFields,
  createHilosChannelSummary,
  createHilosCommunicationsActions,
  hilosChannelDisplayValue,
  type HilosChannelFieldRow,
  type HilosCommunicationsContext,
} from '@hilos/core/admin/communications'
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
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosHiddenMark from '../../HilosHiddenMark.vue'
import HilosHideable from '../../HilosHideable.vue'
import HilosLink from '../../HilosLink.vue'
import HilosModal from '../../HilosModal.vue'
import HilosViewportTable from '../../HilosViewportTable.vue'
import LoadingButton from '../../LoadingButton.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'
import HilosCommunicationsChannelHead from './HilosCommunicationsChannelHead.vue'

const props = defineProps<{
  /** The project context: connection, scope stores, and the action lifecycle. */
  context: HilosCommunicationsContext
}>()

const router = inject(hilosRouterKey)
if (!router) {
  throw new Error(
    'HilosCommunicationsChannelConfigurationPage requires a provided router: app.provide(hilosRouterKey, router).',
  )
}
const mountedPages = useSignal(hilosRoutedPages)
const integrationsSecretsPath = computed(() =>
  resolveMountedHilosPath(
    router.resolvePath,
    mountedPages.value,
    HilosPages.INTEGRATIONS_SECRETS,
  ),
)

// The route channel, as a core signal the fields table follows: navigating to
// another channel sets the table's channel filter again and asks the server for
// that channel's window.
const channelSignal = computedSignal(
  () =>
    (router.currentRoute.get().params.channelId as string | undefined) ?? '',
)
function bindContext(context: HilosCommunicationsContext) {
  const summary = createHilosChannelSummary(context)
  const fields = createHilosChannelFields(
    context,
    channelSignal,
    HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION,
  )
  const actions = createHilosCommunicationsActions(context)
  const editor = createHilosChannelFieldEdit(fields.controller, actions)
  const resetter = createHilosChannelFieldReset(
    context,
    fields.controller,
    actions,
    channelSignal,
  )

  onScopeDispose(() => {
    editor.dispose()
    resetter.dispose()
    fields.dispose()
  })

  return proxyRefs({
    summary,
    fields,
    editor,
    resetter,
    opened: useSignal(editor.opened),
    editRow: useSignal(editor.row),
    editForm: useSignal(editor.form),
    live: useSignal(editor.state),
    editNoticeText: useSignal(editor.noticeText),
    editSaveLabel: useSignal(editor.saveLabel),
    saveAvailable: useSignal(editor.saveAvailable),
    editSaving: useSignal(editor.saving),
    resetOpen: useSignal(resetter.openState),
    resetRow: useSignal(resetter.target),
    resetShown: useSignal(resetter.shown),
    resetSaving: useSignal(resetter.saving),
    resetAvailable: useSignal(resetter.submitAvailable),
    resetNotice: useSignal(resetter.notice),
    start() {
      fields.start()
      editor.start()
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

const editor = computed(() => page.value.editor)
const editOpen = computed({
  get: () => page.value.opened,
  set: (next: boolean) => {
    if (!next) editor.value.close()
  },
})
const resetter = computed(() => page.value.resetter)
const resetOpen = computed({
  get: () => page.value.resetOpen,
  set: (next: boolean) => {
    if (!next) resetter.value.close()
  },
})
const resetAction = shallowRef(useTrackedAction())

/** Map a field type to the value input it edits with. */
function inputType(type: string | undefined): 'text' | 'number' | 'checkbox' {
  if (type === 'boolean') {
    return 'checkbox'
  }
  if (type === 'integer' || type === 'float') {
    return 'number'
  }

  return 'text'
}

/** The source badge label: where the effective value comes from. */
const SOURCE_LABEL: Record<string, string> = {
  settings: 'Override',
  env: 'From env',
  default: 'Default',
}

const editAction = shallowRef(useTrackedAction())
const editBusy = computed(() => editAction.value.busy.value)
const editInputType = computed(() => inputType(page.value.editRow?.type))
const editStep = computed(() =>
  page.value.editRow?.type === 'float' ? 'any' : undefined,
)
const editHidden = computed(() => page.value.editForm.hidden)
// A number input hands back a number, while the form and the wire hold text.
const editValue = computed({
  get: () => page.value.editForm.text,
  set: (typed: string | number) =>
    editor.value.patchForm({ text: String(typed) }),
})
const editValueBool = computed({
  get: () => page.value.editForm.text === '1',
  set: (on: boolean) => editor.value.patchForm({ text: on ? '1' : '0' }),
})
const editTitle = computed(() =>
  page.value.editRow ? `Edit · ${page.value.editRow.label}` : 'Edit field',
)
const editNotice = computed(() => page.value.live.notice?.kind ?? null)
function openEdit(row: HilosChannelFieldRow): void {
  if (resetter.value.saving.get()) return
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
// `::success` reply; a failure stays open with the entered value.
function submitEdit(): void {
  void editor.value.save(editAction.value.run)
}

/** Whether the field holds a value of its own in settings — the only one a reset removes. */
function canReset(row: HilosChannelFieldRow): boolean {
  return row.valueSource === 'settings'
}

/**
 * Why the field's reset is off, in the server's words, or null while it
 * applies: read only while the button is off, so the ? and the disabled reset
 * follow one current state of the row.
 */
function resetReason(row: HilosChannelFieldRow): Hideable<string | null> {
  return canReset(row) ? null : row.resetDisabledReason
}

function openReset(row: HilosChannelFieldRow): void {
  if (editor.value.saving.get()) return
  editor.value.close()
  const window = resetter.value
  if (window.open(row.key)) {
    const action = useTrackedAction({
      isCurrent: () => resetAction.value === action && window.openState.get(),
    })
    resetAction.value = action
  }
}

function submitReset(): void {
  void resetter.value.submit(resetAction.value.run)
}
</script>

<template>
  <HilosCommunicationsChannelHead
    :page="HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION"
    :scopes="context.scopes"
    :summary="page.summary"
  >
    <HilosViewportTable :controller="page.fields.controller">
      <template #cell-field="{ row }">
        <div class="fw-semibold">{{ row.label }}</div>
        <code class="small text-body-secondary">{{ row.field }}</code>
      </template>
      <template #cell-value="{ row }">
        <template v-if="row.secret">
          <span class="text-body-secondary fst-italic">
            {{ row.valueSource === 'env' ? 'Set in env' : 'Not set' }}
          </span>
          {{ ' ' }}
          <span class="small text-body-secondary">{{
            HILOS_INTEGRATIONS_SECRET_POINTER_COPY.field
          }}</span>
        </template>
        <HilosHideable v-else :value="row.value">
          <template #default="{ value }">
            <span>{{ hilosChannelDisplayValue(value) }}</span>
          </template>
        </HilosHideable>
      </template>
      <template #cell-valueSource="{ row }">
        <span class="badge text-bg-secondary-subtle text-secondary-emphasis">
          {{ SOURCE_LABEL[row.valueSource] ?? row.valueSource }}
        </span>
      </template>
      <template #cell-actions="{ row }">
        <template v-if="row.secret">
          <HilosLink
            v-if="integrationsSecretsPath"
            :to="integrationsSecretsPath"
            class="btn btn-sm btn-outline-secondary text-nowrap"
            :data-id="`hilos-channel-field-integrations-${row.field}`"
          >
            <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>
            Integrations
          </HilosLink>
        </template>
        <template v-else-if="row.editable">
          <button
            type="button"
            class="btn btn-sm btn-outline-primary"
            title="Edit"
            aria-label="Edit"
            :data-id="`hilos-channel-field-edit-${row.field}`"
            @click="openEdit(row)"
          >
            <i class="bi bi-pencil" aria-hidden="true"></i>
          </button>
          <HilosActionReason :reason="resetReason(row)" />
          <button
            type="button"
            class="btn btn-sm btn-outline-secondary"
            title="Reset to default"
            aria-label="Reset to default"
            :disabled="!canReset(row)"
            :data-id="`hilos-channel-field-reset-${row.field}`"
            @click="openReset(row)"
          >
            <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
          </button>
        </template>
      </template>
    </HilosViewportTable>

    <HilosModal
      v-model="editOpen"
      :confirm-on-close="page.live.dirty"
      :busy="page.editSaving"
      @cancel="closeEdit"
    >
      <template #header>
        <ConflictHeader :title="editTitle" :conflict="page.live.conflict" />
      </template>
      <HilosActionError :action="editAction" details-title="Couldn't save" />
      <form v-if="page.editRow" @submit.prevent="submitEdit">
        <template v-if="editHidden">
          <div class="form-label">{{ page.editRow.label }}</div>
          <HilosHiddenMark />
        </template>
        <template v-else>
          <div
            v-if="editInputType === 'checkbox'"
            class="form-check form-switch"
          >
            <input
              id="hilos-channel-edit-value"
              v-model="editValueBool"
              type="checkbox"
              class="form-check-input"
              role="switch"
              data-id="hilos-channel-edit-value"
              data-autofocus
            />
            <label class="form-check-label" for="hilos-channel-edit-value">
              {{ page.editRow.label }}
            </label>
          </div>
          <template v-else>
            <label class="form-label" for="hilos-channel-edit-value">
              {{ page.editRow.label }}
            </label>
            <input
              id="hilos-channel-edit-value"
              v-model="editValue"
              :type="editInputType"
              :step="editStep"
              class="form-control"
              data-id="hilos-channel-edit-value"
              data-autofocus
            />
          </template>
        </template>
        <HilosEditNotice
          :kind="editNotice"
          :text="page.editNoticeText"
          data-id="hilos-channel-edit-notice"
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
              data-id="hilos-channel-edit-save"
              @click="onSave"
            >
              {{ page.editSaveLabel }}
            </LoadingButton>
          </template>
        </ConflictActions>
      </template>
    </HilosModal>

    <HilosModal
      v-model="resetOpen"
      :title="page.resetRow ? `Reset · ${page.resetRow.label}` : 'Reset field'"
      :busy="page.resetSaving"
      initial-focus="dialog"
    >
      <HilosActionError
        :action="resetAction"
        details-title="Couldn't reset the field"
      />
      <dl v-if="page.resetShown" class="row mb-0">
        <dt class="col-4">Now</dt>
        <dd class="col-8" data-id="hilos-channel-reset-now">
          <HilosHideable :value="page.resetShown.value">
            <template #default="{ value }">
              {{ hilosChannelDisplayValue(value) }}
            </template>
          </HilosHideable>
        </dd>
        <dt class="col-4">Back to</dt>
        <dd class="col-8 text-break" data-id="hilos-channel-reset-default">
          <HilosHideable :value="page.resetShown.defaultValue">
            <template #default="{ value }">
              {{ hilosChannelDisplayValue(value) }}
            </template>
          </HilosHideable>
          {{ ' ' }}
          <span
            class="badge text-bg-secondary-subtle text-secondary-emphasis ms-2"
          >
            {{ SOURCE_LABEL[page.resetShown.defaultValueSource] }}
          </span>
        </dd>
      </dl>
      <HilosEditNotice
        :kind="page.resetNotice?.kind ?? null"
        :text="page.resetNotice?.text ?? ''"
        data-id="hilos-channel-reset-gone"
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
          data-id="hilos-channel-reset-confirm"
          @click="submitReset"
        >
          Reset
        </LoadingButton>
      </template>
    </HilosModal>
  </HilosCommunicationsChannelHead>
</template>
