<script setup lang="ts">
import { HilosStatusComponentsPage } from '@hilos/vue/admin/status'
import { hilosStatusContext } from './hilosStatusContext.js'

defineOptions({ name: 'HilosStatusComponents' })
</script>

<template>
  <HilosStatusComponentsPage :context="hilosStatusContext" />
</template>
