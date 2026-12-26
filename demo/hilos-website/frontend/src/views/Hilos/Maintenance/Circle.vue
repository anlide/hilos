<script setup lang="ts">
import { HilosMaintenanceCirclePage } from '@hilos/vue/admin/maintenance'
import { hilosMaintenanceContext } from './hilosMaintenanceContext.js'

defineOptions({ name: 'HilosMaintenanceCircle' })
</script>

<template>
  <HilosMaintenanceCirclePage :context="hilosMaintenanceContext" />
</template>
