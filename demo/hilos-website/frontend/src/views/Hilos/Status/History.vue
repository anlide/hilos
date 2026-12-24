<script setup lang="ts">
import { HilosStatusHistoryPage } from '@hilos/vue/admin/status'
import { hilosStatusContext } from './hilosStatusContext.js'

defineOptions({ name: 'HilosStatusHistory' })
</script>

<template>
  <HilosStatusHistoryPage :context="hilosStatusContext" />
</template>
