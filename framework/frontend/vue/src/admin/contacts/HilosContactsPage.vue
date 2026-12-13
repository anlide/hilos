<!-- Admin /hilos/contacts page: read-only section view rendering the intro line
and every contact block and contact (including empty blocks and hidden contacts)
in `(position, id)` order under the shared section head. Styling is Bootstrap
classes only, no CSS of its own (styling-rules.md). -->
<script setup lang="ts">
import {
  createHilosContactsAdmin,
  type HilosContactsAdminContext,
} from '@hilos/core/admin/contacts'
import { HilosPages } from '@hilos/core/base'

import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosSkeleton from '../../HilosSkeleton.vue'
import { useSignal } from '../../useSignal.js'

const props = defineProps<{
  /** The project's current page scopes. */
  context: HilosContactsAdminContext
}>()

const state = useSignal(createHilosContactsAdmin(props.context))
</script>

<template>
  <HilosAdminPage :page="HilosPages.CONTACTS" head-kind="section">
    <HilosSkeleton v-if="state.loading" />
    <div v-else data-id="contacts-admin-content">
      <section class="border rounded-3 p-3 mb-4" data-id="contacts-admin-intro">
        <h2 class="h6 text-uppercase text-body-secondary mb-1">Intro line</h2>
        <p
          v-if="state.introLine !== ''"
          class="mb-0 text-break"
          data-id="contacts-admin-intro-line"
        >
          {{ state.introLine }}
        </p>
        <p
          v-else
          class="mb-0 text-body-secondary"
          data-id="contacts-admin-intro-empty"
        >
          No intro line set.
        </p>
      </section>

      <div
        v-if="state.blocks.length === 0"
        class="border rounded-3 p-4 text-center text-body-secondary"
        data-id="contacts-admin-empty"
      >
        No contact blocks yet.
      </div>
      <template v-else>
        <section
          v-for="block in state.blocks"
          :key="block.id"
          class="card mb-3"
          :data-id="`contacts-admin-block-${block.id}`"
        >
          <div class="card-header">
            <h2 class="h5 mb-0 text-break">{{ block.title }}</h2>
            <p
              v-if="block.description"
              class="small text-body-secondary mb-0 mt-1 text-break"
            >
              {{ block.description }}
            </p>
          </div>
          <div v-if="block.contacts.length === 0" class="card-body">
            <p
              class="small text-body-secondary mb-0"
              data-id="contacts-admin-block-empty"
            >
              No contacts in this block yet.
            </p>
          </div>
          <ul v-else class="list-group list-group-flush">
            <li
              v-for="contact in block.contacts"
              :key="contact.id"
              class="list-group-item d-flex flex-wrap align-items-center justify-content-between gap-2"
              :data-id="`contacts-admin-contact-${contact.id}`"
            >
              <div class="d-flex flex-wrap align-items-center gap-2 min-w-0">
                <i
                  :class="[
                    'bi',
                    contact.icon,
                    'flex-shrink-0 text-body-secondary',
                  ]"
                  aria-hidden="true"
                ></i>
                <a :href="contact.href" class="fw-medium text-break">{{
                  contact.displayText
                }}</a>
                <span
                  v-if="contact.label !== null && contact.label !== ''"
                  class="small text-body-secondary text-break"
                  >{{ contact.value }}</span
                >
                <span class="small text-body-secondary">{{
                  contact.typeLabel
                }}</span>
              </div>
              <span
                v-if="!contact.visible"
                class="badge rounded-pill text-bg-secondary"
                data-id="contacts-admin-contact-hidden"
                ><i class="bi bi-eye-slash me-1" aria-hidden="true"></i
                >Hidden</span
              >
            </li>
          </ul>
        </section>
      </template>
    </div>
  </HilosAdminPage>
</template>
