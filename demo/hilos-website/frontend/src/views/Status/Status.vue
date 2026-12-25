<!-- The public Status page (HilosPages.PUBLIC_STATUS). The page is the framework's:
it reads the two published Status files served by nginx, so it opens during
maintenance and without a live connection. This project supplies only its connection
and actions, which carry the guest email subscription. -->
<script setup lang="ts">
import { HilosStatusPage } from '@hilos/vue/status'

import { actions, connection } from '../../bootstrap/connection.js'

defineOptions({ name: 'PublicStatusPage' })
</script>

<template>
  <HilosStatusPage :connection="connection" :actions="actions" />
</template>
