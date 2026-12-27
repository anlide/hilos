<script setup lang="ts">
import type { HilosBackupsContext } from '@hilos/core/admin/backup'
import { HilosBackupPage } from '@hilos/vue/admin/backup'

import { actions, connection } from '../../../bootstrap/connection.js'
import { scopes } from '../../../bootstrap/session.js'

defineOptions({ name: 'HilosBackup' })

const context: HilosBackupsContext = { connection, actions, scopes }
</script>

<template>
  <HilosBackupPage :context="context" />
</template>
