<script setup lang="ts">
import { HilosChangeLogPage } from '@hilos/vue/admin/change-log'
import { hilosChangeLogContext } from './hilosChangeLogContext.js'

defineOptions({ name: 'HilosChangeLog' })
</script>

<template>
  <HilosChangeLogPage :context="hilosChangeLogContext" />
</template>
