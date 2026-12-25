<script setup lang="ts">
import { HilosChangeLogTableHistoryPage } from '@hilos/vue/admin/change-log'
import { hilosChangeLogContext } from './hilosChangeLogContext.js'

defineOptions({ name: 'HilosChangeLogTableHistory' })
</script>

<template>
  <HilosChangeLogTableHistoryPage :context="hilosChangeLogContext" />
</template>
