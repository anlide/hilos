<script setup lang="ts">
import { HilosMaintenanceWordsPage } from '@hilos/vue/admin/maintenance'
import { hilosMaintenanceContext } from './hilosMaintenanceContext.js'

defineOptions({ name: 'HilosMaintenanceWords' })
</script>

<template>
  <HilosMaintenanceWordsPage :context="hilosMaintenanceContext" />
</template>
