<script setup lang="ts">
import { HilosChangeLogNoisyPage } from '@hilos/vue/admin/change-log'
import { hilosChangeLogContext } from './hilosChangeLogContext.js'

defineOptions({ name: 'HilosChangeLogNoisy' })
</script>

<template>
  <HilosChangeLogNoisyPage :context="hilosChangeLogContext" />
</template>
