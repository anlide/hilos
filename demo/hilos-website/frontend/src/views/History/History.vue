<!-- The public History page (PAGE_HISTORY): how Hilos came to be, from the
unnamed project of 2007–2009 to the factory. A project's own static page in the
frame the footer pages use; the page subscribes like any other but sends no
payload, so the whole text lives here and is prerendered into history.html. -->
<script setup lang="ts">
import { HilosLink, HilosStaticPage } from '@hilos/vue/base'

import { PAGE_FACTORY } from '../../pages/keys.js'
import { router } from '../../pages/routes.js'

defineOptions({ name: 'HistoryPage' })

const factoryHref = router.path(PAGE_FACTORY) ?? ''
</script>

<template>
  <HilosStaticPage
    title="History"
    icon="bi-clock-history"
    subtitle="Hilos began in 2009. The code you see today is its third major rework, called v2."
  >
    <section aria-labelledby="history-2007-2009-title">
      <h2 id="history-2007-2009-title">2007–2009 — Before the name</h2>
      <p>
        Hilos grew out of a large project of 2007–2009, which stays unnamed
        here. That project laid down how a site in several languages should
        work, and it was the reason to start a framework at all.
      </p>
    </section>

    <section aria-labelledby="history-2009-title">
      <h2 id="history-2009-title">2009 — The beginning</h2>
      <p>
        On 18 September 2009 the first task was set: a database tool in the
        manner of phpMyAdmin, built as a module for an engine of our own. The
        first code was written by a fellow student, then in the fifth year of
        study, working through weekly goal sheets; the first part was delivered
        on 3 October. On 10 October the engine got its name: Hilos, short for Hi
        Load Site. The project had been registered on SourceForge on 25
        September, the first revision of the core went into Subversion on 15
        October, and the domain
        <a
          href="https://hilos-dev.org"
          target="_blank"
          rel="noopener noreferrer"
          >hilos-dev.org<i
            class="bi bi-box-arrow-up-right ms-1"
            aria-hidden="true"
          ></i
          ><span class="visually-hidden"> (opens in a new tab)</span></a
        >
        was registered on 28 November 2009. The plan for the year, written the
        same week, already included an official Hilos site.
      </p>
    </section>

    <section aria-labelledby="history-2009-2017-title">
      <h2 id="history-2009-2017-title">2009–2017 — The Subversion years</h2>
      <p>
        Hilos was a server-side PHP framework built in layers: a core, modules
        for sign-in, administration, payments, languages and statistics,
        components, and the projects built on them. The languages module was the
        first attempt to build the multilingual system understood in 2007–2009.
        By 2011 hilos-dev.org itself ran on Hilos, with a page on building for
        high load. The core went through four generations.
      </p>
      <p>
        The one rewritten in 2015 ran
        <a href="https://kosk.online" target="_blank" rel="noopener noreferrer"
          >kosk.online<i
            class="bi bi-box-arrow-up-right ms-1"
            aria-hidden="true"
          ></i
          ><span class="visually-hidden"> (opens in a new tab)</span></a
        >, a browser game with about ten thousand players and real payments. For
        it the core learned to run work in parallel processes by the framework's
        own means, and the game already talked to the browser over WebSockets
        through a background service. From that experience came the wish for a
        framework in which the page never needs a reload: it follows directly
        from running in parallel.
      </p>
    </section>

    <section aria-labelledby="history-2018-title">
      <h2 id="history-2018-title">2018 — v1</h2>
      <p>
        Hilos moved to git as a Composer package, with an event-driven daemon,
        WebSockets and process control at its center. The next version of
        kosk.online was built on it, and hilos-dev.org got a new homepage: an
        Angular application over a PHP API, the direct ancestor of today's model
        of an SDK in the browser and a PHP daemon on the server. The
        multilingual system was done better in v1 than in the Subversion years.
      </p>
    </section>

    <section aria-labelledby="history-2023-title">
      <h2 id="history-2023-title">2023 — The intent to publish</h2>
      <p>In 2023 the maintainer set the goal down in writing:</p>
      <blockquote class="blockquote">
        <p class="mb-0">
          "An old project, rewritten from scratch five times in about fifteen
          years. I really want to bring it to a presentable state, as a free
          public Composer package."
        </p>
      </blockquote>
    </section>

    <section aria-labelledby="history-2025-title">
      <h2 id="history-2025-title">2025 — hleb.studio and the reason for v2</h2>
      <p>
        Later v1 carried
        <a href="https://hleb.studio" target="_blank" rel="noopener noreferrer"
          >hleb.studio<i
            class="bi bi-box-arrow-up-right ms-1"
            aria-hidden="true"
          ></i
          ><span class="visually-hidden"> (opens in a new tab)</span></a
        >
        (Palianytsia, as the project was named in Ukrainian), and most of v1's
        later commits came from that work. It was there that an application
        without page reloads became a deliberate goal. There, too, the
        multilingual system was built almost completely, the way it should one
        day work in Hilos, but as part of the application rather than of the
        framework. Bringing it into the framework is still ahead.
      </p>
      <p>
        In 2025 hleb.studio came under real load, and the load exposed a bug in
        the core of v1 that showed itself only under load. It could have been
        patched, but it was the year of the AI boom, and the decision went the
        other way: rewrite Hilos from scratch once more, this time with AI,
        finish it properly, publish it as open source, and rebuild hleb.studio
        as one of its applications. The work began in summer 2025 with ChatGPT;
        from the autumn Cursor led the coding while ChatGPT helped with the hard
        architectural decisions, and step by step the work moved to development
        by agents. On 27 October 2025 a single "big bang" commit in the same git
        history started v2: a daemon with workers and agents, WebSocket-first,
        with SDKs for Vue, React and Angular.
      </p>
    </section>

    <section aria-labelledby="history-2026-title">
      <h2 id="history-2026-title">2026 — The factory</h2>
      <p>
        From April 2026 every change was a ticket. In May the main assistant was
        Codex, for six weeks, and then Claude. On 19 July 2026 the first ticket
        went through the factory end to end: one agent wrote email-and-password
        registration, and another reviewed it. Today the factory employs agents
        from four vendors: Claude, which also runs the factory, Codex, Cursor
        and Gemini. The maintainer sets the goals and accepts the result. See
        <HilosLink :to="factoryHref">how the factory works</HilosLink>.
      </p>
      <p class="mb-0">
        In November 2026 the official site returned to hilos-dev.org, built on
        Hilos, as it had been in 2011.
      </p>
    </section>
  </HilosStaticPage>
</template>
