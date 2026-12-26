<script setup lang="ts">
import { HilosMaintenancePage } from '@hilos/vue/admin/maintenance'
import { hilosMaintenanceContext } from './hilosMaintenanceContext.js'

defineOptions({ name: 'HilosMaintenance' })
</script>

<template>
  <HilosMaintenancePage :context="hilosMaintenanceContext" />
</template>
