<script setup lang="ts">
import { HilosMaintenanceNodesPage } from '@hilos/vue/admin/maintenance'
import { hilosMaintenanceContext } from './hilosMaintenanceContext.js'

defineOptions({ name: 'HilosMaintenanceNodes' })
</script>

<template>
  <HilosMaintenanceNodesPage :context="hilosMaintenanceContext" />
</template>
