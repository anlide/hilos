<script setup lang="ts">
import { HilosContactsPage } from '@hilos/vue/admin/contacts'
import { scopes } from '../../../bootstrap/session.js'

defineOptions({ name: 'HilosContacts' })
</script>

<template>
  <HilosContactsPage :context="{ scopes }" />
</template>
