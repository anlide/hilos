<!-- The Hilos rotation-history page (HilosPages.LOGS_ROTATIONS): a thin project
binding of the framework HilosLogsRotationsPage to this app's context. The history
table, the row view-model, the filters, the header and the four empty states are
the framework's; the project supplies only the context (the same connection, scope
stores and action lifecycle the other Hilos pages use) and registers the
hilosLogRotations table on its backend. Bootstrap classes only (styling-rules.md). -->
<script setup lang="ts">
import { HilosLogsRotationsPage } from '@hilos/vue/admin/logs'

import { hilosLogsContext } from './hilosLogsContext.js'

defineOptions({ name: 'LogsRotationsPage' })
</script>

<template>
  <HilosLogsRotationsPage :context="hilosLogsContext" />
</template>
