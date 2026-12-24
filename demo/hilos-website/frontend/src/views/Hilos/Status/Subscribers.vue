<script setup lang="ts">
import { HilosStatusSubscribersPage } from '@hilos/vue/admin/status'
import { hilosStatusContext } from './hilosStatusContext.js'

defineOptions({ name: 'HilosStatusSubscribers' })
</script>

<template>
  <HilosStatusSubscribersPage :context="hilosStatusContext" />
</template>
