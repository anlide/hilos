<!-- The factory section page "Dark factory" (PAGE_FACTORY_DARK): why the
factory keeps a person in the loop. A project's own static page in the frame the
footer pages use, under the tab row the section's four pages share; the page
subscribes like any other but sends no payload, so the whole text lives here and
is prerendered into factory/dark.html. -->
<script setup lang="ts">
import { HilosStaticPage } from '@hilos/vue/base'

import { PAGE_FACTORY_DARK } from '../../pages/keys.js'
import { factoryNavigation } from './factorySection.js'

defineOptions({ name: 'FactoryDarkPage' })
</script>

<template>
  <HilosStaticPage
    title="Dark factory"
    icon="bi-building-gear"
    subtitle="A dark factory runs with nobody on the floor. Hilos's factory keeps a person in the loop, on purpose."
    :navigation="factoryNavigation(PAGE_FACTORY_DARK)"
  >
    <section aria-labelledby="dark-what-title">
      <h2 id="dark-what-title">What "dark" means</h2>
      <p>
        A lights-out factory makes things with nobody on the floor, so the
        lights can stay off. A dark software factory does the same with code:
        agents plan, write, check and accept the work, and a person is called
        only when something goes wrong.
      </p>
    </section>

    <section aria-labelledby="dark-person-title">
      <h2 id="dark-person-title">Where the person stays</h2>
      <table class="table" aria-labelledby="dark-person-title">
        <thead>
          <tr>
            <th scope="col">Step</th>
            <th scope="col">Who does it</th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <td>Starting each piece of work</td>
            <td>The person: a button, a task assignment, a message</td>
          </tr>
          <tr>
            <td>Deciding the forks in an interview</td>
            <td>The person; agents decide the rest</td>
          </tr>
          <tr>
            <td>Moving a task through the stages, handing out work</td>
            <td>Agents, fully</td>
          </tr>
          <tr>
            <td>Checking backend work</td>
            <td>Agents and checks; the person only by exception</td>
          </tr>
          <tr>
            <td>Checking interface work</td>
            <td>The person, on purpose</td>
          </tr>
          <tr>
            <td>Improving the factory itself</td>
            <td>Agents propose, the person approves</td>
          </tr>
          <tr>
            <td>The plan and publishing</td>
            <td>The person</td>
          </tr>
        </tbody>
      </table>
      <p>Three reasons keep the person in the loop.</p>
    </section>

    <section aria-labelledby="dark-money-title">
      <h2 id="dark-money-title">Money</h2>
      <p>
        Removing the person means paying for every token. Counted at API prices,
        Claude's sessions alone would have cost about
        <strong>$17,600 in November 2026</strong>, and Claude was not even the
        main executor: it handled about 160 of the month's 564 tasks, under a
        third, while Codex handled nearly twice as many. The subscriptions cost
        a few hundred dollars a month. Besides them there is a dedicated server,
        about <strong>€150 a month</strong>, and it is there for the tests, not
        for the models.
      </p>
    </section>

    <section aria-labelledby="dark-subscriptions-title">
      <h2 id="dark-subscriptions-title">Subscriptions need a person</h2>
      <p>
        The factory runs on the maintainer's personal subscriptions, and these
        work only with a person in the loop: every session is started by a
        human, with a button, a task assignment or a message.
      </p>
    </section>

    <section aria-labelledby="dark-checks-title">
      <h2 id="dark-checks-title">Some checks are worth keeping</h2>
      <p>
        Accepting interface work by hand keeps the maintainer aware of what the
        factory does and makes a drift visible early. Uncontrolled
        self-improvement is a risk of its own: a factory that changes its own
        rules unchecked can break a vendor's terms, leak tokens or run in
        circles. So agents propose changes to the factory, and the person
        approves them.
      </p>
    </section>

    <section aria-labelledby="dark-published-title">
      <h2 id="dark-published-title">When Hilos is published</h2>
      <p>
        A factory that other people run cannot lean on the maintainer's
        subscriptions. The factory that ships with Hilos will run dark by
        default, paying for what its agents use through API keys: building with
        Hilos means building with this factory. Running it with a person in the
        loop on one's own subscriptions, as the maintainer does, stays possible.
      </p>
    </section>

    <section aria-labelledby="dark-commercial-title">
      <h2 id="dark-commercial-title">Commercial projects</h2>
      <p>
        Hilos itself is open source. A project built on Hilos may be anything.
        If it is open source or non-commercial too, its factory may run on
        personal subscriptions, like the maintainer's. If it is commercial, its
        factory runs on commercial plans from the model vendors. The factory
        treats a project as commercial if any one of three signs is true:
      </p>
      <ul>
        <li>money already comes in;</li>
        <li>
          concrete steps towards money are under way: payments, prices, finding
          clients, a contract;
        </li>
        <li>the project is set up as a business.</li>
      </ul>
      <p>
        Once a sign is true, further development moves to commercial plans.
        Support for commercial plans in the factory is planned.
      </p>
    </section>
  </HilosStaticPage>
</template>
