<!-- The factory section page "Checks and acceptance" (PAGE_FACTORY_CHECKS): how
work is checked and accepted. A project's own static page in the frame the footer
pages use, under the tab row the section's four pages share; the page subscribes
like any other but sends no payload, so the whole text lives here and is
prerendered into factory/checks.html. -->
<script setup lang="ts">
import { HilosStaticPage } from '@hilos/vue/base'

import { PAGE_FACTORY_CHECKS } from '../../pages/keys.js'
import { factoryNavigation } from './factorySection.js'

defineOptions({ name: 'FactoryChecksPage' })
</script>

<template>
  <HilosStaticPage
    title="Checks and acceptance"
    icon="bi-building-gear"
    subtitle="Whether a task is done is decided by checks, not by the agent that did it."
    :navigation="factoryNavigation(PAGE_FACTORY_CHECKS)"
  >
    <section aria-labelledby="checks-guards-title">
      <h2 id="checks-guards-title">Guards</h2>
      <p>
        Guards are static checks over the code: they catch a departure from the
        framework's rules before any test runs. When agents repeat a mistake, it
        becomes a guard, and it does not get through again.
      </p>
    </section>

    <section aria-labelledby="checks-tests-title">
      <h2 id="checks-tests-title">Tests</h2>
      <p>
        More than 40,000 automated tests: unit, integration, end-to-end in real
        browsers, and compatibility with outside services, which the test stand
        replaces with emulators.
      </p>
    </section>

    <section aria-labelledby="checks-run-title">
      <h2 id="checks-run-title">The pass and the full run</h2>
      <p>
        Before the full run, a short pass checks whether the task is worth
        running in full. The full run is 79 steps on 7 parallel lanes and takes
        about 40 minutes on a dedicated test server. It is the gate: red work
        does not reach the framework.
      </p>
    </section>

    <section aria-labelledby="checks-sharing-title">
      <h2 id="checks-sharing-title">Sharing the run</h2>
      <p>
        The factory measured itself on 237 tasks: the line spent 30% of its time
        waiting for its own full run. The bottleneck was the test stand, not the
        models. Since then several tasks travel together and pass one shared
        full run.
      </p>
    </section>

    <section aria-labelledby="checks-flaky-title">
      <h2 id="checks-flaky-title">Flaky tests</h2>
      <p>
        A test that fails at random is put in quarantine so that it does not
        stop the conveyor, and it gets its own repair task with top priority. A
        green quarantined test is not yet a cured one.
      </p>
    </section>

    <section aria-labelledby="checks-review-title">
      <h2 id="checks-review-title">Review</h2>
      <p>
        A reviewer agent reads every diff on Verify. As of 7 December 2026, 68%
        of tasks (1,115 of 1,638) passed review the first time; the rest went
        back and were fixed before merging.
      </p>
    </section>

    <section aria-labelledby="checks-acceptance-title">
      <h2 id="checks-acceptance-title">Acceptance</h2>
      <p>
        Backend work is accepted by agents and checks; the maintainer is called
        only by exception. Interface work is accepted by the maintainer by hand,
        on purpose: checking that what was built is what was meant is the part
        that stays with a person.
      </p>
    </section>

    <section aria-labelledby="checks-learning-title">
      <h2 id="checks-learning-title">Learning from mistakes</h2>
      <p>
        Every role may file a proposal: a recurring problem, a rule that did not
        work, a check that is missing. The maintainer reviews the proposals; an
        accepted one changes a charter, a skill or a guard.
      </p>
    </section>
  </HilosStaticPage>
</template>
