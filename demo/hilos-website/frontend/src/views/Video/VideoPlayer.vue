<!-- The video player of the Video page (PAGE_VIDEO): the walkthrough file from
the installation's media/, with the browser's own controls and a link to the file
for a browser that cannot play video. A video that cannot be played gives way to
a line leading to the demos. -->
<script setup lang="ts">
import { HilosLink } from '@hilos/vue/base'
import { ref } from 'vue'

import { PAGE_DEMOS } from '../../pages/keys.js'
import { router } from '../../pages/routes.js'

const VIDEO_SRC = '/media/hilos.mp4'
const missing = ref(false)
const demosHref = router.path(PAGE_DEMOS) ?? ''
</script>

<template>
  <div class="ratio ratio-16x9">
    <video
      v-if="!missing"
      controls
      preload="metadata"
      playsinline
      :src="VIDEO_SRC"
      aria-label="Hilos in action"
      @error="missing = true"
    >
      Your browser does not support video playback.
      <a :href="VIDEO_SRC">Download the Hilos walkthrough</a>.
    </video>
    <div
      v-else
      class="d-flex align-items-center justify-content-center bg-body-tertiary border rounded p-3 text-center"
    >
      <p class="mb-0">
        The video is not available right now. In the meantime, open the
        <HilosLink :to="demosHref">demos</HilosLink>.
      </p>
    </div>
  </div>
</template>
