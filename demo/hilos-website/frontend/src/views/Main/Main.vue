<!-- The public introduction, independent of the session. -->
<script setup lang="ts">
import { HilosPages } from '@hilos/core/base'
import { HilosLink } from '@hilos/vue/base'

import {
  PAGE_DEMOS,
  PAGE_FACTORY,
  PAGE_HISTORY,
  PAGE_VIDEO,
} from '../../pages/keys.js'
import { router } from '../../pages/routes.js'

defineOptions({ name: 'MainPage' })

const factoryHref = router.path(PAGE_FACTORY) ?? ''
const demosHref = router.path(PAGE_DEMOS) ?? ''
const videoHref = router.path(PAGE_VIDEO) ?? ''
const historyHref = router.path(PAGE_HISTORY) ?? ''
const contactsHref = router.path(HilosPages.PUBLIC_CONTACTS) ?? ''
</script>

<template>
  <div class="d-flex flex-column gap-5">
    <div>
      <header>
        <h1>Hilos</h1>
        <p class="lead">
          A real-time PHP framework, built by an AI software factory.
        </p>
        <p>
          Hilos keeps a PHP application running as a daemon: workers do its
          work, and agents look after the people, data and live pages it is made
          of. When something changes, every open screen that shows it is updated
          without a reload. In the browser, an SDK brings the same model to Vue,
          React and Angular.
        </p>
        <p>
          Since July 2026 Hilos has been built by an AI software factory: one
          person sets the goals and accepts the result; agents write, review and
          test the code. Software Factory is the only supported way to build
          with Hilos. Manual development and standalone AI coding workflows are
          unsupported.
        </p>
      </header>
      <ul class="mb-0">
        <li>
          <strong><HilosLink :to="factoryHref">The factory</HilosLink></strong>
          — How Hilos is built: one person, agents from four vendors, 40,000+
          tests.
        </li>
        <li>
          <strong><HilosLink :to="demosHref">Demos</HilosLink></strong> —
          Applications built on Hilos. Open one in two windows.
        </li>
        <li>
          <strong><HilosLink :to="videoHref">Video</HilosLink></strong> — Hilos
          in action.
        </li>
        <li>
          <strong><HilosLink :to="historyHref">History</HilosLink></strong> —
          From a module for an engine without a name, in 2009, to v2.
        </li>
      </ul>
    </div>

    <p class="mb-0">
      To write to the author, see
      <HilosLink :to="contactsHref">Contacts</HilosLink>.
    </p>
  </div>
</template>
