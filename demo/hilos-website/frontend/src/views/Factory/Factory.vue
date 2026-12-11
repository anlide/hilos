<!-- The opening page of the factory section (PAGE_FACTORY): what the AI
software factory that builds Hilos is. A project's own static page in the frame
the footer pages use, under the tab row the section's four pages share; the page
subscribes like any other but sends no payload, so the whole text lives here and
is prerendered into factory.html. -->
<script setup lang="ts">
import { HilosLink, HilosStaticPage } from '@hilos/vue/base'

import {
  PAGE_FACTORY,
  PAGE_FACTORY_CHECKS,
  PAGE_FACTORY_DARK,
  PAGE_FACTORY_PIPELINE,
} from '../../pages/keys.js'
import { router } from '../../pages/routes.js'
import { factoryNavigation } from './factorySection.js'

defineOptions({ name: 'FactoryPage' })

const pipelineHref = router.path(PAGE_FACTORY_PIPELINE) ?? ''
const checksHref = router.path(PAGE_FACTORY_CHECKS) ?? ''
const darkHref = router.path(PAGE_FACTORY_DARK) ?? ''
</script>

<template>
  <HilosStaticPage
    title="The factory"
    icon="bi-building-gear"
    subtitle="Hilos is built by an AI software factory. One person sets the goals and accepts the result; AI agents write, review and test the code."
    :navigation="factoryNavigation(PAGE_FACTORY)"
  >
    <section aria-labelledby="factory-what-title">
      <h2 id="factory-what-title">What it is</h2>
      <p>
        Hilos is a real-time PHP framework, and since July 2026 it has been
        built by the factory. A change starts as a ticket and reaches the
        framework only after one agent has written it, another has reviewed it
        and the full test suite has passed. One person, the maintainer, owns the
        plan, answers the questions no agent can answer and accepts the result.
        Nobody writes the code by hand.
      </p>
      <p><em>Figures as of 7 December 2026:</em></p>
      <ul>
        <li>
          <strong>2,000+</strong> tasks through the factory since July 2026
        </li>
        <li><strong>90–150</strong> tasks a week in November</li>
        <li>
          <strong>40,000+</strong> automated tests; a full run takes about 40
          minutes
        </li>
        <li>
          <strong>1 + 4</strong> — one person and AI from four vendors: Claude,
          Codex, Gemini and Cursor
        </li>
      </ul>
    </section>

    <section aria-labelledby="factory-makes-title">
      <h2 id="factory-makes-title">What makes it a factory</h2>
      <p>
        <strong>Standard parts.</strong> The framework itself is a set of
        standard parts: on the PHP backend, agents, signals, the ORM, pages and
        tables; in the browser, an SDK for Vue, React and Angular. More than ten
        demo projects are assembled from them. How to assemble them is written
        down in 33 skills and held in place by guards, static checks that catch
        a departure from the rules before any test runs. The factory came after
        years of making the framework standard: machines pay off once the parts
        exist.
      </p>
      <p>
        <strong>Division of labour.</strong> The work is split into narrow
        roles, and a role is not a person. Each role has its own charter with a
        defined input and output: design, epic and sprint planning, the
        interview, cutting epics into tasks, the executor, the coordinator,
        scouts, the reviewer, judges of test results, estimation, code reading,
        proposals, and the master plan, which is the maintainer's. Knowledge is
        split the same way, by layer: data, signals, pages, code style, each in
        its own skill. The charters and the skills are the same for every
        vendor.
      </p>
      <p>
        <strong>A conveyor.</strong> One funnel from idea to merged code:
        Backlog → Interview → In Progress → Verify → Ready → Done. A dispatcher
        hands ready tasks to executor posts once a minute. See
        <HilosLink :to="pipelineHref">How a task travels</HilosLink>.
      </p>
      <p>
        <strong>Machines.</strong> Tests and guards decide whether work is done,
        not the agent that did it. See
        <HilosLink :to="checksHref">Checks and acceptance</HilosLink>.
      </p>
    </section>

    <section aria-labelledby="factory-not-needed-title">
      <h2 id="factory-not-needed-title">What a factory does not need</h2>
      <p>
        <strong>Agile rituals.</strong> There are no stand-ups, no story points
        and no fixed iterations. A sprint is not two weeks but the window up to
        the next review milestone. Uncertainty is removed by an interview before
        the code, not by iterating on the code.
      </p>
      <p>
        <strong>One strong model doing everything.</strong> A single model on a
        long task accumulates errors step by step. The factory divides the work
        instead: an epic is cut into tasks, a large task into slices, and each
        step is checked before the next one starts.
      </p>
    </section>

    <section aria-labelledby="factory-practices-title">
      <h2 id="factory-practices-title">Four practices</h2>
      <p>
        <strong>The process follows the goal.</strong> There is one funnel, with
        variants by kind of task: an ordinary task, a large task run slice by
        slice, research whose result is a recorded decision rather than code,
        and the maintainer's urgent fix outside the funnel. Every task says what
        "done" means; the executor chooses the path. If the goal cannot be
        reached that way, the task goes back to the interview.
      </p>
      <p>
        <strong>Facts arrive in order and stay written down.</strong> The
        interview runs Design → Flow → Data, each phase records its result in
        the ticket, and the next phase builds on it. The executor receives
        facts, not guesses. State lives outside the agent, in the ticket, in git
        and in the task's notes, so a session that breaks off is continued by
        the next one from the recorded point.
      </p>
      <p>
        <strong>Tacit knowledge is made explicit.</strong> The main tool is a
        structured interview led by an AI: it asks the maintainer only about
        real forks, decides the rest itself and writes down why. What the
        factory knows lives in the skills, in the rules for agents and in a log
        of past estimates. There is no RAG and no fine-tuning. The knowledge
        base is cleaned regularly, because it degrades.
      </p>
      <p>
        <strong>The contract comes first.</strong> The interview goes from the
        outside in: from the screen to the behavior to the data. In its last
        phase the maintainer sees a contract card with the data schema, the
        signals and the migrations. The code is then written from the data up to
        the interface; since the contract is already agreed, layers do not have
        to be reworked on the way up.
      </p>
    </section>

    <section aria-labelledby="factory-vendors-title">
      <h2 id="factory-vendors-title">Four vendors, one rulebook</h2>
      <p>
        The charters and skills are shared; each vendor gets only a thin wrapper
        of its own. Each has its own quotas and windows, and a task goes to a
        free post of the right level. Cheaper lanes take tasks up to medium
        complexity. Engineering documentation, on the contrary, goes to flagship
        models.
      </p>
    </section>

    <section aria-labelledby="factory-watches-title">
      <h2 id="factory-watches-title">The factory watches itself</h2>
      <p>
        A panel shows which tasks are on which posts, how much context each
        session used and how long it ran, where the shared test run is, how much
        test debt has piled up and how estimates compared with the result.
        Measurements change the factory: when the line turned out to wait for
        its test runs a third of the time, the runs were shared between tasks.
        Dependencies between tasks are a graph, so it is visible that one task
        unblocks five others and holds three hundred more behind it.
      </p>
      <p>
        Agents measure the factory's work, such as test stand idle time,
        estimate accuracy and flaky tests, and propose changes to themselves and
        to every role. A change is made only after the maintainer approves it.
        See <HilosLink :to="darkHref">Dark factory</HilosLink> for why.
      </p>
    </section>

    <p>
      <strong>Pages of this section:</strong> How a task travels · Checks and
      acceptance · Dark factory
    </p>
  </HilosStaticPage>
</template>
