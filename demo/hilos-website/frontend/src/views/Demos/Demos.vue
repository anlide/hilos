<!-- The public Demos page (PAGE_DEMOS): the catalog of the applications built
on Hilos. The head stands in the static page frame like the site's other pages;
the catalog below it takes the full content width, three cards a row on a wide
screen. The page subscribes like any other but sends no payload, so the whole
catalog lives here and is prerendered into demos.html. -->
<script setup lang="ts">
import { HilosStaticPage } from '@hilos/vue/base'

import DemoCatalog from './DemoCatalog.vue'

defineOptions({ name: 'DemosPage' })
</script>

<template>
  <div>
    <HilosStaticPage
      title="Demos"
      icon="bi-window-stack"
      subtitle="Applications built on Hilos. Open a demo in two windows: a change made in one appears in the other without a reload."
    />
    <DemoCatalog />
  </div>
</template>
