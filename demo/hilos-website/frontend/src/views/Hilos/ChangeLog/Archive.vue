<script setup lang="ts">
import { HilosChangeLogArchivePage } from '@hilos/vue/admin/change-log'
import { hilosChangeLogContext } from './hilosChangeLogContext.js'

defineOptions({ name: 'HilosChangeLogArchive' })
</script>

<template>
  <HilosChangeLogArchivePage :context="hilosChangeLogContext" />
</template>
