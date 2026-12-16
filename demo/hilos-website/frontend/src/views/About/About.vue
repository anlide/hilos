<!-- The public About page (HilosPages.ABOUT). A framework-declared static page:
the framework owns the route, the frame, the heading and the support block at the
end of the text (HilosAboutPage), and this project owns the content. The page
subscribes like any other but the framework page sends no payload, so nothing
here depends on the socket. -->
<script setup lang="ts">
import { HilosPages } from '@hilos/core/base'
import { HilosAboutPage, HilosLink } from '@hilos/vue/base'

import {
  PAGE_DEMOS,
  PAGE_FACTORY,
  PAGE_HISTORY,
  PAGE_VIDEO,
} from '../../pages/keys.js'
import { router } from '../../pages/routes.js'

defineOptions({ name: 'AboutPage' })

const factoryHref = router.path(PAGE_FACTORY) ?? ''
const demosHref = router.path(PAGE_DEMOS) ?? ''
const videoHref = router.path(PAGE_VIDEO) ?? ''
const historyHref = router.path(PAGE_HISTORY) ?? ''
const contactsHref = router.path(HilosPages.PUBLIC_CONTACTS) ?? ''
</script>

<template>
  <HilosAboutPage>
    <p class="lead">
      This is the official website of Hilos — a PHP framework for real-time,
      no-refresh web applications, where a daemon, its workers and agents hold
      the live state and the browser follows it over a WebSocket.
    </p>
    <p>
      The site is itself an application on Hilos, built from the same SDK as the
      framework's demos and by the same factory that builds the framework.
    </p>
    <p>
      On it: what Hilos is,
      <HilosLink :to="factoryHref">how the factory works</HilosLink>,
      <HilosLink :to="demosHref">the demos</HilosLink>,
      <HilosLink :to="videoHref">a video</HilosLink> and
      <HilosLink :to="historyHref">the history of the project</HilosLink> since
      2009.
    </p>
    <p>
      To write to the author, see
      <HilosLink :to="contactsHref">Contacts</HilosLink>.
    </p>
  </HilosAboutPage>
</template>
