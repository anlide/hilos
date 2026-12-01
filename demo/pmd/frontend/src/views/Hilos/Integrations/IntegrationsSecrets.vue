<script setup lang="ts">
import { HilosIntegrationsSecretsPage } from '@hilos/vue/admin/integrations'
import { actions, connection } from '../../../bootstrap/connection.js'
import { scopes } from '../../../bootstrap/session.js'

defineOptions({ name: 'HilosIntegrationsSecrets' })
</script>

<template>
  <HilosIntegrationsSecretsPage :context="{ scopes, connection, actions }" />
</template>
