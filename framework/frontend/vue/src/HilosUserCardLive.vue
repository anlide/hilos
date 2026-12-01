<script setup lang="ts">
import type { HilosUserCardLiveStatus } from './hilosUserCardLiveKey.js'

defineProps<{ status: HilosUserCardLiveStatus | null }>()
</script>

<template>
  <div class="visually-hidden" role="status" aria-live="polite">
    {{ status?.standing }}
  </div>
  <!-- The open observation announces its own stage inside the dialog. -->
  <div
    class="visually-hidden"
    role="status"
    :aria-live="status?.mergeOpened ? 'off' : 'polite'"
    data-id="hilos-user-merge-status-live"
  >
    {{ status?.merge }}
  </div>
</template>
