<script setup lang="ts">
import { HilosIntegrationsPage } from '@hilos/vue/admin/integrations'
import { scopes } from '../../../bootstrap/session.js'

defineOptions({ name: 'HilosIntegrations' })
</script>

<template>
  <HilosIntegrationsPage :context="{ scopes }" />
</template>
