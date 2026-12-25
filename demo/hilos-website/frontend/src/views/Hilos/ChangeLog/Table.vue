<script setup lang="ts">
import { HilosChangeLogTablePage } from '@hilos/vue/admin/change-log'
import { hilosChangeLogContext } from './hilosChangeLogContext.js'

defineOptions({ name: 'HilosChangeLogTable' })
</script>

<template>
  <HilosChangeLogTablePage :context="hilosChangeLogContext" />
</template>
