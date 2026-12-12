<!-- The public Video page (PAGE_VIDEO): the video about Hilos. The head stands in
the static page frame like the site's other pages; the player below it takes the
full content width, as it did on the home page. The page subscribes like any
other but sends no payload, so the whole page lives here and is prerendered into
video.html. -->
<script setup lang="ts">
import { HilosStaticPage } from '@hilos/vue/base'

import VideoPlayer from './VideoPlayer.vue'

defineOptions({ name: 'VideoPage' })
</script>

<template>
  <div>
    <HilosStaticPage
      title="Video"
      icon="bi-play-btn"
      subtitle="Hilos in action: a change made in one demo window appears in another without a reload."
    />
    <VideoPlayer />
  </div>
</template>
