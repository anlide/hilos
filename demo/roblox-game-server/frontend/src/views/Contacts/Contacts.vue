<script setup lang="ts">
import { HilosContactsPage } from '@hilos/vue/base'

import { scopes } from '../../bootstrap/session.js'

defineOptions({ name: 'PublicContactsPage' })
</script>

<template>
  <HilosContactsPage :scopes="scopes" />
</template>
