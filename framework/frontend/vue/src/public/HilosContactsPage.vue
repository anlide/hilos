<!-- HilosContactsPage — the public /contacts page: live contact blocks and
links read from the `hilosPublicContacts` page list and `introLine` page data.
Shows a loading notice before the first server answer (including on SSR), the
optional intro line above either the empty state or the ordered contact blocks,
and drops empty blocks live when their last visible contact leaves. Styling is
Bootstrap classes only, no CSS of its own (styling-rules.md). -->
<script setup lang="ts">
import {
  createHilosPublicContacts,
  type HilosStaticPageNavigation,
  type ScopeManager,
} from '@hilos/core/base'

import HilosStaticPage from '../HilosStaticPage.vue'
import { useSignal } from '../useSignal.js'

const props = defineProps<{
  /** The application's scope manager carrying the live contacts page scope. */
  scopes: ScopeManager
  /** Optional navigation across sibling public pages. */
  navigation?: HilosStaticPageNavigation
}>()

const state = useSignal(createHilosPublicContacts(props.scopes))
</script>

<template>
  <HilosStaticPage
    title="Contacts"
    icon="bi-person-lines-fill"
    :navigation="props.navigation"
  >
    <p
      v-if="state.loading"
      class="text-body-secondary"
      data-id="contacts-loading"
    >
      Loading contacts…
    </p>
    <template v-else>
      <p
        v-if="state.introLine !== ''"
        class="lead mb-4"
        data-id="contacts-intro-line"
      >
        {{ state.introLine }}
      </p>
      <p
        v-if="state.blocks.length === 0"
        class="text-body-secondary mb-0"
        data-id="contacts-empty"
      >
        No contacts yet.
      </p>
      <template v-else>
        <section
          v-for="block in state.blocks"
          :key="block.id"
          class="mb-4"
          data-id="contacts-block"
        >
          <h2 class="h5 mb-1">{{ block.title }}</h2>
          <p
            v-if="block.description !== null && block.description !== ''"
            class="text-body-secondary mb-2"
          >
            {{ block.description }}
          </p>
          <ul class="list-unstyled d-flex flex-column gap-2 mb-0">
            <li v-for="contact in block.contacts" :key="contact.id">
              <a
                :href="contact.href"
                class="d-inline-flex align-items-center gap-2 text-break"
                data-id="contacts-link"
              >
                <i
                  :class="['bi', contact.icon, 'flex-shrink-0']"
                  aria-hidden="true"
                ></i>
                <span>{{ contact.displayText }}</span>
              </a>
            </li>
          </ul>
        </section>
      </template>
    </template>
  </HilosStaticPage>
</template>
