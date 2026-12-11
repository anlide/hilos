<!-- The factory section page "Dark factory" (PAGE_FACTORY_DARK).
The page subscribes like any other but sends no payload; its body comes
with HIL-2516, until then the page shows its head and the section's tab row. -->
<script setup lang="ts">
import { HilosStaticPage } from '@hilos/vue/base'

import { PAGE_FACTORY_DARK } from '../../pages/keys.js'
import { factoryNavigation } from './factorySection.js'

defineOptions({ name: 'FactoryDarkPage' })
</script>

<template>
  <HilosStaticPage
    title="Dark factory"
    icon="bi-building-gear"
    subtitle="A dark factory runs with nobody on the floor. Hilos's factory keeps a person in the loop, on purpose."
    :navigation="factoryNavigation(PAGE_FACTORY_DARK)"
  />
</template>
