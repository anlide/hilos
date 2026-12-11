<script setup lang="ts">
import { ref } from 'vue'
import { connection } from './connection.js'

/** Declared by the Vue package alone: only a Vue test proves it. */
const LAMP_FLICKERED_SIGNAL = 'lamp_flickered'

const flickers = ref(0)

connection.on('unknownSignal', (signal) => {
  if (signal.type === LAMP_FLICKERED_SIGNAL) flickers.value += 1
})
</script>

<template>
  <p>{{ flickers }}</p>
</template>
