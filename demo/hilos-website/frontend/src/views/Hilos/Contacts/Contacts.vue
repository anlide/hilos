<!-- The Contacts admin section (HilosPages.CONTACTS): a thin project binding of
the framework HilosContactsPage to this app's context. The blocks, contacts,
intro line and their actions are the framework's; the project supplies only its
scope stores and outbound actions. -->
<script setup lang="ts">
import { HilosContactsPage } from '@hilos/vue/admin/contacts'

import { actions } from '../../../bootstrap/connection.js'
import { scopes } from '../../../bootstrap/session.js'

defineOptions({ name: 'HilosContacts' })
</script>

<template>
  <HilosContactsPage :context="{ scopes, actions }" />
</template>
