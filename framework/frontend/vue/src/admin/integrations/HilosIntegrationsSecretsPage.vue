<script setup lang="ts">
import {
  createHilosIntegrationsServiceKeyActions,
  createHilosIntegrationsServiceKeysTable,
  HILOS_INTEGRATIONS_SERVICE_KEYS_COPY,
  type HilosIntegrationsServiceKeysContext,
  type HilosServiceKeyRow,
} from '@hilos/core/admin/integrations'
import { HilosPages, hilosToasts } from '@hilos/core/base'
import {
  computed,
  inject,
  onBeforeUnmount,
  onMounted,
  onUnmounted,
  ref,
  shallowRef,
  useId,
} from 'vue'

import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosFormError from '../../HilosFormError.vue'
import HilosLink from '../../HilosLink.vue'
import HilosModal from '../../HilosModal.vue'
import HilosViewportTable from '../../HilosViewportTable.vue'
import LoadingButton from '../../LoadingButton.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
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

const { sendSet } = createHilosIntegrationsServiceKeyActions(props.context)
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
onBeforeUnmount(closeEditor)

function sectionPath(row: HilosServiceKeyRow): string | undefined {
  return row.sectionPage === null
    ? undefined
    : resolvePath(row.sectionPage, row.sectionParams)
}

function actionLabel(row: HilosServiceKeyRow): string {
  return row.source === 'none' ? 'Set' : 'Replace'
}

function openEditor(row: HilosServiceKeyRow): void {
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
        <span
          class="fst-italic small me-2"
          data-id="integrations-service-key-value"
        >
          {{ row.source === 'none' ? copy.notSet : copy.set }}
        </span>
        <span
          class="badge text-bg-secondary-subtle text-secondary-emphasis"
          data-id="integrations-service-key-source"
        >
          {{ copy.sources[row.source] }}
        </span>
      </template>
      <template #cell-actions="{ row }">
        <LoadingButton
          v-if="row.settable"
          class="btn-sm btn-outline-primary"
          :aria-label="`${actionLabel(row)} ${row.label}`"
          data-id="integrations-service-key-set"
          @click="openEditor(row)"
        >
          <i class="bi bi-key" aria-hidden="true"></i>
        </LoadingButton>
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
  </HilosAdminPage>
</template>
