<!-- The factory section page "How a task travels" (PAGE_FACTORY_PIPELINE): the
path of a task from the plan to merged code. A project's own static page under
the tab row the section's four pages share; the page subscribes like any other
but sends no payload, so the whole text lives here and is prerendered into
factory/pipeline.html. -->
<script setup lang="ts">
import { HilosLink, HilosStaticPage } from '@hilos/vue/base'

import { PAGE_FACTORY_CHECKS, PAGE_FACTORY_PIPELINE } from '../../pages/keys.js'
import { router } from '../../pages/routes.js'
import { factoryNavigation } from './factorySection.js'

defineOptions({ name: 'FactoryPipelinePage' })

const checksHref = router.path(PAGE_FACTORY_CHECKS) ?? ''
</script>

<template>
  <HilosStaticPage
    title="How a task travels"
    icon="bi-building-gear"
    subtitle="From a line in the plan to code merged into the framework, every task goes the same way."
    :navigation="factoryNavigation(PAGE_FACTORY_PIPELINE)"
  >
    <section aria-labelledby="pipeline-who-title">
      <h2 id="pipeline-who-title">Who leads the way</h2>
      <p>
        A task is led along this way by a coordinator, an agent that writes no
        code itself. At each step it calls the right role, such as scouts, an
        executor, the reviewer or judges of test results, checks what comes
        back, sends it back when it is wrong and moves the task to the next
        stage. The dispatcher decides which task runs on which post; the
        coordinator decides what happens to the task there. The rest of this
        page is, in effect, the coordinator's route.
      </p>
    </section>

    <section aria-labelledby="pipeline-plan-title">
      <h2 id="pipeline-plan-title">The plan</h2>
      <p>
        The maintainer keeps a master plan of review milestones, from R1 to R8.
        A milestone is a set of epics, and a sprint is simply the window up to
        the next review, not a fixed number of weeks. A large epic is first
        divided into phases, each of which can be shown working on its own; each
        phase is then cut into tasks in a separate session. Every task states
        what "done" means and what it stands on, and the dependencies form a
        graph the dispatcher reads.
      </p>
    </section>

    <section aria-labelledby="pipeline-estimate-title">
      <h2 id="pipeline-estimate-title">The estimate</h2>
      <p>
        An agent estimates each task on two scales: complexity, from E1 to E7,
        and volume, from V1 to V9, against a log of past tasks. The estimate
        decides who may take the task: cheaper lanes work only up to medium
        complexity.
      </p>
    </section>

    <section aria-labelledby="pipeline-interview-title">
      <h2 id="pipeline-interview-title">The interview</h2>
      <p>Before any code, a task goes through an interview in three phases.</p>
      <ul>
        <li>
          <strong>Design.</strong> A task with an interface is held against its
          screens, drawn as interactive mockups and agreed before any code. The
          mockup is the source of truth for what the interface shows.
        </li>
        <li>
          <strong>Flow.</strong> What happens, in what order, and what a person
          sees when something fails.
        </li>
        <li>
          <strong>Data.</strong> The contract: the data schema, the signals
          between browser and server, the migrations. The maintainer sees it as
          one card.
        </li>
      </ul>
      <p>
        The AI leads the interview. It brings only the forks the maintainer has
        to decide, each with a recommendation, and decides everything else
        itself, writing down the reason in the ticket.
      </p>
    </section>

    <section aria-labelledby="pipeline-work-title">
      <h2 id="pipeline-work-title">The work</h2>
      <p>
        A dispatcher checks once a minute for tasks that are ready and free of
        blockers and hands them to the executor posts. There are four posts,
        sized to the test server: up to four tasks run at once.
      </p>
      <p>
        Scouts read the code first and report what is there. A large task is cut
        into slices; each slice is written by a fresh session with a narrow
        context, and a coordinator checks every slice and sends it back when it
        is wrong. If the executor reaches a fork the interview did not cover, it
        stops and asks; the question reaches the maintainer in a messenger, and
        the answer is a decision plus the condition under which it should be
        revisited.
      </p>
    </section>

    <section aria-labelledby="pipeline-verify-title">
      <h2 id="pipeline-verify-title">Verify</h2>
      <p>
        A finished task goes to Verify. A reviewer agent reads the diff. A short
        pass decides whether the task may take a full test run; then the full
        run decides whether it is merged. Several tasks share one full run. See
        <HilosLink :to="checksHref">Checks and acceptance</HilosLink>.
      </p>
    </section>

    <section aria-labelledby="pipeline-ready-title">
      <h2 id="pipeline-ready-title">Ready and Done</h2>
      <p>
        Ready means the factory has finished. Done means the maintainer has
        checked. Backend tasks are accepted by agents and checks. A task with an
        interface is accepted by the maintainer by hand, from a short
        instruction: open this, press that, you should see this.
      </p>
      <p>
        Only the maintainer publishes to the public repository: nothing reaches
        it until the maintainer pushes it.
      </p>
    </section>
  </HilosStaticPage>
</template>
