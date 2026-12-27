<script setup lang="ts">
import {
  createHilosIntegrationsServiceKeyWindows,
  createHilosIntegrationsServiceKeysTable,
  HILOS_INTEGRATIONS_SERVICE_KEYS_COPY,
  hilosServiceKeySectionSearch,
  hilosServiceKeyValue,
  type HilosIntegrationsServiceKeysContext,
  type HilosServiceKeyRow,
} from '@hilos/core/admin/integrations'
import {
  HilosPages,
  hilosReaderDisplay,
  hilosRoutedPages,
  resolveMountedHilosPath,
} from '@hilos/core/base'
import {
  computed,
  effectScope,
  inject,
  onMounted,
  onScopeDispose,
  proxyRefs,
  shallowRef,
  useId,
  watch,
} from 'vue'

import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosFormError from '../../HilosFormError.vue'
import HilosLink from '../../HilosLink.vue'
import HilosModal from '../../HilosModal.vue'
import HilosViewportTable from '../../HilosViewportTable.vue'
import LoadingButton from '../../LoadingButton.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import { useSignal } from '../../useSignal.js'

const props = defineProps<{ context: HilosIntegrationsServiceKeysContext }>()
const router = inject(hilosRouterKey)
if (!router)
  throw new Error(
    'HilosIntegrationsSecretsPage requires a provided Hilos router.',
  )
const { resolvePath } = router

const copy = HILOS_INTEGRATIONS_SERVICE_KEYS_COPY
function bindContext(context: HilosIntegrationsServiceKeysContext) {
  const table = createHilosIntegrationsServiceKeysTable(context)
  const windows = createHilosIntegrationsServiceKeyWindows(context, table)
  onScopeDispose(() => {
    windows.dispose()
    table.dispose()
  })
  const resetTitle = useSignal(windows.resetTitle)
  return proxyRefs({
    table,
    windows,
    editRow: useSignal(windows.editing),
    resetRow: useSignal(windows.resetting),
    busy: useSignal(windows.busy),
    editTitle: useSignal(windows.editTitle),
    editLabel: useSignal(windows.editLabel),
    editError: useSignal(windows.editError),
    canSubmitEdit: useSignal(windows.canSubmitEdit),
    resetTitle,
    resetConfirmationOpen: computed(() =>
      resetTitle.value.startsWith(`${copy.resetToDefault} · `),
    ),
    resetSource: useSignal(windows.resetSource),
    resetInfo: useSignal(windows.resetInfo),
    resetPreview: useSignal(windows.resetPreview),
    resetError: useSignal(windows.resetError),
    resetUnavailable: useSignal(windows.resetUnavailable),
    readingReset: useSignal(windows.readingReset),
    showResetConfirmation: useSignal(windows.showResetConfirmation),
    canConfirmReset: useSignal(windows.canConfirmReset),
    draftValue: useSignal(windows.draft),
  })
}

let contextScope = effectScope()
const page = shallowRef(contextScope.run(() => bindContext(props.context))!)
onMounted(() => {
  page.value.table.start()
  watch(
    () => props.context,
    (context) => {
      contextScope.stop()
      contextScope = effectScope()
      page.value = contextScope.run(() => bindContext(context))!
      page.value.table.start()
    },
    { flush: 'sync' },
  )
})
onScopeDispose(() => contextScope.stop())

const mountedPages = useSignal(hilosRoutedPages)
const readerDisplay = useSignal(hilosReaderDisplay)
const formId = useId()
const inputId = useId()
const hintId = useId()
const draft = computed({
  get: () => page.value.draftValue,
  set: (value) => page.value.windows.updateDraft(value),
})

function sectionPath(row: HilosServiceKeyRow): string | undefined {
  return row.sectionPage === null
    ? undefined
    : resolveMountedHilosPath(
        resolvePath,
        mountedPages.value,
        row.sectionPage,
        row.sectionParams,
      )
}

function valueCell(row: HilosServiceKeyRow) {
  void readerDisplay.value

  return hilosServiceKeyValue(row, mountedPages.value, resolvePath)
}
</script>

<template>
  <HilosAdminPage
    :page="HilosPages.INTEGRATIONS_SECRETS"
    head-kind="section"
    tabs-label="Integrations pages"
  >
    <HilosViewportTable :controller="page.table.controller">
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
            <HilosLink
              v-if="path"
              :to="path"
              :search="hilosServiceKeySectionSearch(row)"
            >
              {{ row.sectionLabel }}
            </HilosLink>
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
            <HilosLink :to="cell.mismatchPath">
              {{ copy.environmentDifferences }}
            </HilosLink>
          </div>
        </template>
      </template>
      <template #cell-actions="{ row, rowKey }">
        <div v-if="row.settable" class="d-flex justify-content-end gap-1">
          <LoadingButton
            class="btn-sm btn-outline-primary"
            :aria-label="`${row.source === 'none' ? copy.set : copy.replace} ${row.label}`"
            data-id="integrations-service-key-set"
            @click="page.windows.openEditor(rowKey)"
          >
            <i class="bi bi-key" aria-hidden="true"></i>
          </LoadingButton>
          <button
            v-if="row.source !== 'here'"
            type="button"
            class="btn btn-sm btn-outline-secondary"
            :aria-label="`${copy.whyResetUnavailable} for ${row.label}`"
            data-id="integrations-service-key-reset-info"
            @click="page.windows.openExplanation(rowKey)"
          >
            <i class="bi bi-question-circle" aria-hidden="true"></i>
          </button>
          <LoadingButton
            class="btn-sm btn-outline-secondary"
            :disabled="row.source !== 'here'"
            :aria-label="`Reset ${row.label} to default`"
            data-id="integrations-service-key-reset"
            @click="page.windows.openReset(rowKey)"
          >
            <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
          </LoadingButton>
        </div>
      </template>
    </HilosViewportTable>

    <HilosModal
      :model-value="page.editRow !== null"
      :title="page.editTitle"
      :busy="page.busy"
      @cancel="page.windows.close"
    >
      <form
        v-if="page.editRow"
        :id="formId"
        data-id="integrations-service-key-form"
        @submit.prevent="page.windows.submitEdit"
      >
        <label :for="inputId" class="form-label">{{
          page.editRow.label
        }}</label>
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
        <p :id="hintId" class="form-text mb-0">{{ copy.valuePrecedence }}</p>
        <p class="form-text mb-0">{{ copy.usedBy(page.editRow.service) }}</p>
        <HilosFormError
          :message="page.editError"
          data-id="integrations-service-key-error"
          announce
        />
      </form>
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="page.busy"
          data-id="integrations-service-key-cancel"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          :form="formId"
          type="submit"
          class="btn-primary"
          :loading="page.busy"
          :disabled="!page.canSubmitEdit"
          data-id="integrations-service-key-submit"
        >
          {{ page.editLabel }}
        </LoadingButton>
      </template>
    </HilosModal>

    <HilosModal
      :model-value="page.resetRow !== null"
      :title="page.resetTitle"
      :busy="page.busy"
      initial-focus="dialog"
      @cancel="page.windows.close"
    >
      <div data-id="integrations-service-key-reset-dialog">
        <div
          v-if="page.readingReset"
          role="status"
          class="mb-3 text-body-secondary"
        >
          {{ copy.loadingReset }}
        </div>
        <template
          v-else-if="page.resetUnavailable || page.resetInfo?.source === 'here'"
        >
          <p v-if="page.resetPreview" class="mb-2">
            {{ copy.removingValue }}
          </p>
          <dl
            v-if="page.resetRow && page.resetSource !== undefined"
            class="row mb-2"
          >
            <dt class="col-4 fw-normal text-body-secondary">
              {{ copy.current }}
            </dt>
            <dd class="col-8">
              <span class="fst-italic me-2">
                {{ page.resetRow.source === 'none' ? copy.notSet : copy.set }}
              </span>
              <span
                class="badge text-bg-secondary-subtle text-secondary-emphasis"
              >
                {{ copy.sources[page.resetRow.source] }}
              </span>
            </dd>
            <template v-if="page.resetPreview">
              <dt class="col-4 fw-normal text-body-secondary">
                {{ copy.afterReset }}
              </dt>
              <dd class="col-8 mb-0">
                <span class="fst-italic me-2">
                  {{
                    page.resetPreview.afterSource === 'none'
                      ? copy.notSet
                      : copy.set
                  }}
                </span>
                <span
                  class="badge text-bg-secondary-subtle text-secondary-emphasis"
                >
                  {{ copy.sources[page.resetPreview.afterSource] }}
                </span>
              </dd>
            </template>
          </dl>
          <p
            v-if="!page.resetConfirmationOpen && page.resetUnavailable"
            class="mb-2"
          >
            {{ page.resetUnavailable }}
          </p>
          <p
            v-if="page.resetPreview && page.resetPreview.warning !== null"
            class="alert alert-warning small py-2 mb-2"
          >
            {{ page.resetPreview.warning }}
          </p>
        </template>
        <p v-else-if="page.resetInfo" class="mb-2">
          {{ page.resetInfo.reason }}
        </p>
        <HilosEditNotice
          v-if="page.resetConfirmationOpen"
          :kind="page.resetUnavailable ? 'deleted' : null"
          :text="page.resetUnavailable ?? ''"
          data-id="integrations-service-key-reset-notice"
        />
        <HilosFormError
          :message="page.resetError"
          data-id="integrations-service-key-reset-error"
          announce
        />
      </div>
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="page.busy"
          data-id="integrations-service-key-reset-close"
          @click="requestClose"
        >
          {{ page.showResetConfirmation ? 'Cancel' : 'Close' }}
        </button>
        <LoadingButton
          v-if="page.showResetConfirmation"
          class="btn-danger"
          :loading="page.busy"
          :disabled="!page.canConfirmReset"
          data-id="integrations-service-key-reset-confirm"
          @click="page.windows.submitReset"
        >
          Reset
        </LoadingButton>
      </template>
    </HilosModal>
  </HilosAdminPage>
</template>
