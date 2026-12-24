<script setup lang="ts">
import { HilosStatusWorksPage } from '@hilos/vue/admin/status'
import { hilosStatusContext } from './hilosStatusContext.js'

defineOptions({ name: 'HilosStatusWorks' })
</script>

<template>
  <HilosStatusWorksPage :context="hilosStatusContext" />
</template>
