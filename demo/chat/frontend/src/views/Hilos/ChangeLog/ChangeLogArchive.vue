<!-- Mount the framework Change Log page with the project context. -->
<script setup lang="ts">
import { HilosChangeLogArchivePage } from '@hilos/vue/admin/change-log'

import { hilosChangeLogContext } from './hilosChangeLogContext.js'

defineOptions({ name: 'ChangeLogArchive' })
</script>

<template>
  <HilosChangeLogArchivePage :context="hilosChangeLogContext" />
</template>
