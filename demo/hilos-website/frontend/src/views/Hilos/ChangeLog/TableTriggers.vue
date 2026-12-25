<script setup lang="ts">
import { HilosChangeLogTableTriggersPage } from '@hilos/vue/admin/change-log'
import { hilosChangeLogContext } from './hilosChangeLogContext.js'

defineOptions({ name: 'HilosChangeLogTableTriggers' })
</script>

<template>
  <HilosChangeLogTableTriggersPage :context="hilosChangeLogContext" />
</template>
