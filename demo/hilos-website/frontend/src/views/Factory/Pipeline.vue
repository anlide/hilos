<!-- The factory section page "How a task travels" (PAGE_FACTORY_PIPELINE).
The page subscribes like any other but sends no payload; its body comes
with HIL-2514, until then the page shows its head and the section's tab row. -->
<script setup lang="ts">
import { HilosStaticPage } from '@hilos/vue/base'

import { PAGE_FACTORY_PIPELINE } from '../../pages/keys.js'
import { factoryNavigation } from './factorySection.js'

defineOptions({ name: 'FactoryPipelinePage' })
</script>

<template>
  <HilosStaticPage
    title="How a task travels"
    icon="bi-building-gear"
    subtitle="From a line in the plan to code merged into the framework, every task goes the same way."
    :navigation="factoryNavigation(PAGE_FACTORY_PIPELINE)"
  />
</template>
