<script setup lang="ts">
import { HilosChangeLogTablesPage } from '@hilos/vue/admin/change-log'
import { hilosChangeLogContext } from './hilosChangeLogContext.js'

defineOptions({ name: 'HilosChangeLogTables' })
</script>

<template>
  <HilosChangeLogTablesPage :context="hilosChangeLogContext" />
</template>
