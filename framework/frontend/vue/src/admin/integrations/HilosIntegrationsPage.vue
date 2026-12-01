<!-- Integrations overview: one Service keys tile under the shared section
head. The words and the counts come from the core; the tile waits on a
skeleton until the page answer arrives. -->
<script setup lang="ts">
import {
  createHilosIntegrationsOverview,
  hilosServiceKeysTile,
  type HilosIntegrationsOverviewContext,
} from '@hilos/core/admin/integrations'
import { HilosPages } from '@hilos/core/base'
import { computed } from 'vue'

import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosSkeleton from '../../HilosSkeleton.vue'
import { useSignal } from '../../useSignal.js'

const props = defineProps<{
  /** The project's current page scopes. */
  context: HilosIntegrationsOverviewContext
}>()

const overview = useSignal(createHilosIntegrationsOverview(props.context))
const tile = computed(() => {
  const current = overview.value
  return current === undefined ? undefined : hilosServiceKeysTile(current)
})
</script>

<template>
  <HilosAdminPage
    :page="HilosPages.INTEGRATIONS"
    head-kind="section"
    tabs-label="Integrations pages"
  >
    <div data-id="integrations-overview">
      <div v-if="tile" class="row row-cols-1 row-cols-sm-2 row-cols-lg-3 g-3">
        <div class="col">
          <section
            class="border rounded-3 p-3 h-100"
            data-id="integrations-overview-service-keys"
          >
            <h2
              class="small text-body-secondary fw-normal d-flex align-items-center gap-2"
            >
              <i class="bi bi-safe" aria-hidden="true"></i>
              {{ tile.label }}
            </h2>
            <div class="fs-4 fw-semibold lh-sm my-1">{{ tile.value }}</div>
            <div class="small text-body-secondary">{{ tile.note }}</div>
          </section>
        </div>
      </div>
      <HilosSkeleton v-else />
    </div>
  </HilosAdminPage>
</template>
