<script setup lang="ts">
import {
  createHilosIntegrationsServiceKeyActions,
  createHilosIntegrationsServiceKeysTable,
  HILOS_INTEGRATIONS_SERVICE_KEYS_COPY,
  type HilosIntegrationsServiceKeysContext,
  type HilosServiceKeyRow,
  type ServiceKeyResetInfo,
} from '@hilos/core/admin/integrations'
import { formatNumber, HilosPages, hilosToasts } from '@hilos/core/base'
import {
  computed,
  inject,
  onBeforeUnmount,
  onMounted,
  onUnmounted,
  ref,
  shallowRef,
  useId,
  watch,
} from 'vue'

import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosFormError from '../../HilosFormError.vue'
import HilosLink from '../../HilosLink.vue'
import HilosModal from '../../HilosModal.vue'
import HilosViewportTable from '../../HilosViewportTable.vue'
import LoadingButton from '../../LoadingButton.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import { useConnectionState } from '../../useConnectionState.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'

const props = defineProps<{ context: HilosIntegrationsServiceKeysContext }>()
const router = inject(hilosRouterKey)
if (!router)
  throw new Error(
    'HilosIntegrationsSecretsPage requires a provided Hilos router.',
  )
const { resolvePath } = router

const copy = HILOS_INTEGRATIONS_SERVICE_KEYS_COPY
const table = createHilosIntegrationsServiceKeysTable(props.context)
onMounted(table.start)
onUnmounted(table.dispose)

const { sendSet, sendResetInfo, sendReset } =
  createHilosIntegrationsServiceKeyActions(props.context)
const { busy, error, run, clearError } = useTrackedAction({ toast: false })
const editRow = shallowRef<HilosServiceKeyRow | null>(null)
const draft = ref('')
const formId = useId()
const inputId = useId()
const hintId = useId()
const submitLabel = computed(() =>
  editRow.value ? actionLabel(editRow.value) : '',
)
const editTitle = computed(() =>
  editRow.value ? `${submitLabel.value} · ${editRow.value.label}` : '',
)

interface ResetDialog {
  readonly row: HilosServiceKeyRow
  readonly action: ReturnType<typeof useTrackedAction>
}

const resetDialog = shallowRef<ResetDialog | null>(null)
const resetInfo = shallowRef<ServiceKeyResetInfo | null>(null)
const resetError = ref<string | null>(null)
const resetInfoError = ref<string | null>(null)
const resetReading = ref(false)
const refreshResetInfo = ref(0)
const resetBusy = computed(() => resetDialog.value?.action.busy.value === true)
const focusedRow = useSignal(table.controller.focusedRow)
const resetSource = computed(() =>
  focusedRow.value?.settable ? focusedRow.value.source : undefined,
)
const openedForReset = computed(() => resetDialog.value?.row.source === 'here')
const resetPreview = computed(() =>
  resetInfo.value?.source === 'here' ? resetInfo.value : null,
)
const showResetConfirmation = computed(
  () =>
    openedForReset.value &&
    (resetInfo.value === null || resetPreview.value !== null),
)
const resetUnavailable = computed(() => {
  if (resetSource.value === undefined) return 'This key is no longer available.'
  if (openedForReset.value && resetSource.value !== 'here')
    return 'Already reset elsewhere.'

  return null
})
const connectionState = useConnectionState(() => props.context.connection)
const appliedWindowRevision = useSignal(table.controller.appliedWindowRevision)
const resetReadReady = ref(false)
const canConfirmReset = computed(
  () =>
    resetReadReady.value &&
    showResetConfirmation.value &&
    resetUnavailable.value === null &&
    resetPreview.value !== null,
)
const resetTitle = computed(() => {
  const row = resetDialog.value?.row

  if (!row) return ''
  const title =
    row.source === 'here' ? 'Reset to default' : 'Why reset is unavailable'

  return `${title} · ${row.label}`
})

// On each connection, wait for the table to apply a snapshot and renew its row focus.
watch(
  connectionState,
  (state) => {
    if (state !== 'connected') resetReadReady.value = false
  },
  { flush: 'sync' },
)
watch(
  appliedWindowRevision,
  () => {
    if (connectionState.value === 'connected') resetReadReady.value = true
  },
  { flush: 'sync' },
)

const pageScope = useSignal({ get: () => props.context.scopes.page() })
watch(pageScope, closeReset, { flush: 'sync' })
onBeforeUnmount(() => {
  closeEditor()
  closeReset()
})

watch(
  [resetDialog, resetSource, resetReadReady, refreshResetInfo],
  async function readResetInfo([dialog, , ready], _previous, onCleanup) {
    resetInfo.value = null
    resetInfoError.value = null
    resetReading.value = false
    if (!dialog || !ready || resetUnavailable.value !== null || resetBusy.value)
      return

    let current = true
    onCleanup(() => {
      current = false
    })
    resetReading.value = true
    const action = useTrackedAction({ toast: false })
    const handle = sendResetInfo(dialog.row.code)
    const succeeded = await action.run(handle)
    const info = succeeded ? (await handle.done).reply : undefined
    if (!current) return

    resetInfo.value = info ?? null
    resetInfoError.value = action.error.value
    resetReading.value = false
  },
  { flush: 'sync' },
)

function sectionPath(row: HilosServiceKeyRow): string | undefined {
  return row.sectionPage === null
    ? undefined
    : resolvePath(row.sectionPage, row.sectionParams)
}

function valueCell(row: HilosServiceKeyRow) {
  const { envPresence, source } = row
  const sourceLabel = copy.sources[source]
  if (source === 'here' || envPresence === undefined) {
    return { label: source === 'none' ? copy.notSet : copy.set, sourceLabel }
  }
  if (envPresence.state === 'pending') {
    return { label: 'Checking environment coverage' }
  }

  const { setNodes, totalNodes, unansweredNodes } = envPresence
  const reportedNodes = totalNodes - unansweredNodes
  if (reportedNodes === 0) return { label: 'No nodes have reported' }
  if (unansweredNodes === 0 && (setNodes === 0 || setNodes === totalNodes)) {
    return { label: setNodes === 0 ? copy.notSet : copy.set, sourceLabel }
  }

  const status =
    setNodes === 0
      ? 'Not set on reporting nodes'
      : `Set on ${formatNumber(setNodes)} of ${formatNumber(totalNodes)} nodes`
  const unanswered =
    unansweredNodes === 1
      ? '1 node has not reported'
      : `${formatNumber(unansweredNodes)} nodes have not reported`
  const mismatchPath =
    setNodes > 0 && setNodes < reportedNodes && row.daemonMismatchPage
      ? resolvePath(HilosPages.DAEMON_ENV_MISMATCH, {})
      : undefined

  return {
    label: unansweredNodes === 0 ? status : `${status} · ${unanswered}`,
    sourceLabel: setNodes === 0 ? undefined : sourceLabel,
    mismatchPath,
  }
}

function actionLabel(row: HilosServiceKeyRow): string {
  return row.source === 'none' ? 'Set' : 'Replace'
}

function openEditor(row: HilosServiceKeyRow): void {
  closeReset()
  closeEditor()
  editRow.value = row
}

function closeEditor(): void {
  editRow.value = null
  draft.value = ''
  clearError()
}

async function submit(): Promise<void> {
  const row = editRow.value
  if (row === null || draft.value === '' || busy.value) return

  if ((await run(sendSet(row.code, draft.value))) && editRow.value === row) {
    closeEditor()
    const outcome = row.source === 'none' ? 'set' : 'replaced'
    hilosToasts.push(`${row.label} ${outcome}.`, { severity: 'success' })
  }
}

function openReset(rowKey: string): void {
  closeEditor()
  closeReset()
  const row = table.controller.focusRow(rowKey)
  if (!row?.settable) {
    table.controller.releaseFocus()
    return
  }
  resetDialog.value = {
    row,
    action: useTrackedAction({ toast: false }),
  }
}

function closeReset(): void {
  resetDialog.value = null
  table.controller.releaseFocus()
  resetError.value = null
}

async function submitReset(): Promise<void> {
  const dialog = resetDialog.value
  const info = resetPreview.value
  if (!dialog || !info || !canConfirmReset.value || resetBusy.value) return

  resetError.value = null
  const handle = sendReset(
    dialog.row.code,
    info.afterSource,
    info.warning !== null,
  )
  if (!(await dialog.action.run(handle))) {
    if (resetDialog.value === dialog) {
      resetError.value = dialog.action.error.value
      refreshResetInfo.value += 1
    }

    return
  }
  const { message } = await handle.done
  if (resetDialog.value !== dialog) return

  closeReset()
  if (message !== undefined) hilosToasts.push(message, { severity: 'success' })
}
</script>

<template>
  <HilosAdminPage
    :page="HilosPages.INTEGRATIONS_SECRETS"
    head-kind="section"
    tabs-label="Integrations pages"
  >
    <HilosViewportTable :controller="table.controller">
      <template #cell-label="{ row }">
        {{ row.label }}
        <div
          class="small text-body-secondary text-break"
          data-id="integrations-service-key-code"
        >
          {{ row.code }}
        </div>
      </template>
      <template #cell-service="{ row }">
        {{ row.service }}
        <div
          v-if="row.sectionLabel !== null"
          class="small"
          data-id="integrations-service-key-section"
        >
          <template v-for="path in [sectionPath(row)]" :key="path ?? 'none'">
            <HilosLink v-if="path" :to="path">{{ row.sectionLabel }}</HilosLink>
            <span v-else class="text-body-secondary">
              {{ row.sectionLabel }}
            </span>
          </template>
        </div>
      </template>
      <template #cell-source="{ row }">
        <template v-for="(cell, index) in [valueCell(row)]" :key="index">
          <span
            class="fst-italic small me-2"
            data-id="integrations-service-key-value"
          >
            {{ cell.label }}
          </span>
          <span
            v-if="cell.sourceLabel"
            class="badge text-bg-secondary-subtle text-secondary-emphasis"
            data-id="integrations-service-key-source"
          >
            {{ cell.sourceLabel }}
          </span>
          <div v-if="cell.mismatchPath" class="small">
            <HilosLink :to="cell.mismatchPath"
              >Environment differences</HilosLink
            >
          </div>
        </template>
      </template>
      <template #cell-actions="{ row, rowKey }">
        <div v-if="row.settable" class="d-flex justify-content-end gap-1">
          <LoadingButton
            class="btn-sm btn-outline-primary"
            :aria-label="`${actionLabel(row)} ${row.label}`"
            data-id="integrations-service-key-set"
            @click="openEditor(row)"
          >
            <i class="bi bi-key" aria-hidden="true"></i>
          </LoadingButton>
          <button
            v-if="row.source !== 'here'"
            type="button"
            class="btn btn-sm btn-outline-secondary"
            :aria-label="`Why reset is unavailable for ${row.label}`"
            data-id="integrations-service-key-reset-info"
            @click="openReset(rowKey)"
          >
            <i class="bi bi-question-circle" aria-hidden="true"></i>
          </button>
          <LoadingButton
            class="btn-sm btn-outline-secondary"
            :disabled="row.source !== 'here'"
            :aria-label="`Reset ${row.label} to default`"
            data-id="integrations-service-key-reset"
            @click="openReset(rowKey)"
          >
            <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
          </LoadingButton>
        </div>
      </template>
    </HilosViewportTable>

    <HilosModal
      :model-value="editRow !== null"
      :title="editTitle"
      :busy="busy"
      @cancel="closeEditor"
    >
      <form
        v-if="editRow"
        :id="formId"
        data-id="integrations-service-key-form"
        @submit.prevent="submit"
      >
        <label :for="inputId" class="form-label">{{ editRow.label }}</label>
        <input
          :id="inputId"
          v-model="draft"
          type="password"
          autocomplete="new-password"
          :aria-describedby="hintId"
          class="form-control"
          data-id="integrations-service-key-input"
          data-autofocus
        />
        <p :id="hintId" class="form-text mb-0">
          The value entered here takes precedence over the environment.
        </p>
        <p class="form-text mb-0">Used by {{ editRow.service }}.</p>
        <HilosFormError
          :message="error"
          data-id="integrations-service-key-error"
          announce
        />
      </form>
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="busy"
          data-id="integrations-service-key-cancel"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          :form="formId"
          type="submit"
          class="btn-primary"
          :loading="busy"
          :disabled="draft === ''"
          data-id="integrations-service-key-submit"
        >
          {{ submitLabel }}
        </LoadingButton>
      </template>
    </HilosModal>

    <HilosModal
      :model-value="resetDialog !== null"
      :title="resetTitle"
      :busy="resetBusy"
      initial-focus="dialog"
      @cancel="closeReset"
    >
      <div data-id="integrations-service-key-reset-dialog">
        <div v-if="resetReading" role="status" class="mb-3 text-body-secondary">
          Loading reset details…
        </div>
        <template v-else-if="resetUnavailable || resetPreview">
          <p v-if="showResetConfirmation && resetPreview" class="mb-2">
            This removes the key value set here.
          </p>
          <dl v-if="resetSource !== undefined" class="row mb-2">
            <dt class="col-4 fw-normal text-body-secondary">Current</dt>
            <dd class="col-8">
              <span class="fst-italic me-2">
                {{ resetSource === 'none' ? copy.notSet : copy.set }}
              </span>
              <span
                class="badge text-bg-secondary-subtle text-secondary-emphasis"
              >
                {{ copy.sources[resetSource] }}
              </span>
            </dd>
            <template v-if="showResetConfirmation && resetPreview">
              <dt class="col-4 fw-normal text-body-secondary">After reset</dt>
              <dd class="col-8 mb-0">
                <span class="fst-italic me-2">
                  {{
                    resetPreview.afterSource === 'none' ? copy.notSet : copy.set
                  }}
                </span>
                <span
                  class="badge text-bg-secondary-subtle text-secondary-emphasis"
                >
                  {{ copy.sources[resetPreview.afterSource] }}
                </span>
              </dd>
            </template>
          </dl>
          <p v-if="resetUnavailable" class="mb-2">{{ resetUnavailable }}</p>
          <p
            v-if="
              showResetConfirmation &&
              resetPreview &&
              resetPreview.warning !== null
            "
            class="alert alert-warning small py-2 mb-2"
          >
            {{ resetPreview.warning }}
          </p>
        </template>
        <p v-else-if="resetInfo && resetInfo.source !== 'here'" class="mb-2">
          {{ resetInfo.reason }}
        </p>
        <HilosFormError
          :message="resetError ?? resetInfoError"
          data-id="integrations-service-key-reset-error"
          announce
        />
      </div>
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="resetBusy"
          data-id="integrations-service-key-reset-close"
          @click="requestClose"
        >
          {{ showResetConfirmation ? 'Cancel' : 'Close' }}
        </button>
        <LoadingButton
          v-if="showResetConfirmation"
          class="btn-danger"
          :loading="resetBusy"
          :disabled="!canConfirmReset"
          data-id="integrations-service-key-reset-confirm"
          @click="submitReset"
        >
          Reset
        </LoadingButton>
      </template>
    </HilosModal>
  </HilosAdminPage>
</template>
