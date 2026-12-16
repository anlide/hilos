<!-- The public Contacts page (HilosPages.PUBLIC_CONTACTS). The page is the
framework's: its blocks, contacts and intro line are the data of the /hilos/contacts
section, live for every guest. This project supplies only its scope stores. -->
<script setup lang="ts">
import { HilosContactsPage } from '@hilos/vue/base'

import { scopes } from '../../bootstrap/session.js'

defineOptions({ name: 'PublicContactsPage' })
</script>

<template>
  <HilosContactsPage :scopes="scopes" />
</template>
