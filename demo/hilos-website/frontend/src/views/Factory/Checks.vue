<!-- The factory section page "Checks and acceptance" (PAGE_FACTORY_CHECKS).
The page subscribes like any other but sends no payload; its body comes
with HIL-2515, until then the page shows its head and the section's tab row. -->
<script setup lang="ts">
import { HilosStaticPage } from '@hilos/vue/base'

import { PAGE_FACTORY_CHECKS } from '../../pages/keys.js'
import { factoryNavigation } from './factorySection.js'

defineOptions({ name: 'FactoryChecksPage' })
</script>

<template>
  <HilosStaticPage
    title="Checks and acceptance"
    icon="bi-building-gear"
    subtitle="Whether a task is done is decided by checks, not by the agent that did it."
    :navigation="factoryNavigation(PAGE_FACTORY_CHECKS)"
  />
</template>
