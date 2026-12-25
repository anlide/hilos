<script setup lang="ts">
import { HilosChangeLogTableColumnsPage } from '@hilos/vue/admin/change-log'
import { hilosChangeLogContext } from './hilosChangeLogContext.js'

defineOptions({ name: 'HilosChangeLogTableColumns' })
</script>

<template>
  <HilosChangeLogTableColumnsPage :context="hilosChangeLogContext" />
</template>
