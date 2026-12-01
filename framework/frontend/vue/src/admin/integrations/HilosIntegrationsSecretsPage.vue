<script setup lang="ts">
import {
  createHilosIntegrationsServiceKeysTable,
  HILOS_INTEGRATIONS_SERVICE_KEYS_COPY,
  type HilosIntegrationsServiceKeysContext,
  type HilosServiceKeyRow,
} from '@hilos/core/admin/integrations'
import { HilosPages } from '@hilos/core/base'
import { inject, onMounted, onUnmounted } from 'vue'

import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosLink from '../../HilosLink.vue'
import HilosViewportTable from '../../HilosViewportTable.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'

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

function sectionPath(row: HilosServiceKeyRow): string | undefined {
  return row.sectionPage === null
    ? undefined
    : resolvePath(row.sectionPage, row.sectionParams)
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
    </HilosViewportTable>
  </HilosAdminPage>
</template>
