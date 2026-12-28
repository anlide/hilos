<script setup lang="ts">
import {
  HilosProfileHead,
  HilosProfileDevices,
  useSignal,
} from '@hilos/vue/base'

import { actions, connection } from '../../bootstrap/connection.js'
import { scopes } from '../../bootstrap/session.js'

import { profileDeviceActions } from './profileDevicesActions.js'
import { profileDevices } from './profileDevicesPage.js'

defineOptions({ name: 'ProfileDevicesPage' })

const snapshot = useSignal(profileDevices)
const context = { connection, scopes, actions }
</script>

<template>
  <section>
    <HilosProfileHead :context="context" />
    <HilosProfileDevices
      v-if="snapshot"
      :key="snapshot.userId"
      :devices="snapshot.devices"
      :actions="profileDeviceActions"
      :connection="connection"
      :push-channel="snapshot.pushChannel"
    />
  </section>
</template>
