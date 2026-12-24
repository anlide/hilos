<script setup lang="ts">
import { HilosStatusPage } from '@hilos/vue/admin/status'
import { hilosStatusContext } from './hilosStatusContext.js'

defineOptions({ name: 'HilosStatus' })
</script>

<template>
  <HilosStatusPage :context="hilosStatusContext" />
</template>
