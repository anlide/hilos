<script setup lang="ts">
import { HilosChangeLogFeedPage } from '@hilos/vue/admin/change-log'
import { hilosChangeLogContext } from './hilosChangeLogContext.js'

defineOptions({ name: 'HilosChangeLogFeed' })
</script>

<template>
  <HilosChangeLogFeedPage :context="hilosChangeLogContext" />
</template>
