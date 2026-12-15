<!-- Admin /hilos/contacts page: section view rendering the intro line, every
contact block and contact (including empty blocks and hidden contacts) in
`(position, id)` order under the shared section head, modal block and contact
creation and editing, and block and contact deletion confirmation. Styling is
Bootstrap classes only, no CSS of its own (styling-rules.md). -->
<script setup lang="ts">
import {
  createHilosContactAdd,
  createHilosContactDelete,
  createHilosContactEdit,
  createHilosContactsAdmin,
  createHilosContactsBlockAdd,
  createHilosContactsBlockDelete,
  createHilosContactsBlockEdit,
  createHilosContactsIntroLineEdit,
  HILOS_CONTACT_ADD_COPY,
  HILOS_CONTACT_DELETE_COPY,
  HILOS_CONTACTS_BLOCK_ADD_COPY,
  HILOS_CONTACTS_BLOCK_DELETE_COPY,
  HILOS_CONTACTS_BLOCK_EDIT_COPY,
  HILOS_CONTACTS_INTRO_LINE_EDIT_COPY,
  type HilosContactsAdminContext,
} from '@hilos/core/admin/contacts'
import {
  computedSignal,
  HilosPages,
  registerFocusReturnFallback,
} from '@hilos/core/base'
import { nextTick, onMounted, onUnmounted, ref, watch } from 'vue'

import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosSkeleton from '../../HilosSkeleton.vue'
import { useSignal } from '../../useSignal.js'
import HilosContactDelete from './HilosContactDelete.vue'
import HilosContactModal from './HilosContactModal.vue'
import HilosContactsBlockAdd from './HilosContactsBlockAdd.vue'
import HilosContactsBlockDelete from './HilosContactsBlockDelete.vue'
import HilosContactsBlockEdit from './HilosContactsBlockEdit.vue'
import HilosContactsIntroLineEdit from './HilosContactsIntroLineEdit.vue'

const props = defineProps<{
  /** The project's current page scopes and action lifecycle. */
  context: HilosContactsAdminContext
}>()

const stateSignal = createHilosContactsAdmin(props.context)
const state = useSignal(stateSignal)
const introLineEdit = createHilosContactsIntroLineEdit(
  props.context,
  stateSignal,
)
const introLineEditOpened = useSignal(introLineEdit.opened)
const blockAdd = createHilosContactsBlockAdd(
  props.context,
  computedSignal(() => stateSignal.get().loading),
)
const addContact = createHilosContactAdd(props.context, stateSignal)
const blockDelete = createHilosContactsBlockDelete(props.context, stateSignal)
const blockEdit = createHilosContactsBlockEdit(props.context, stateSignal)
const contactDelete = createHilosContactDelete(props.context, stateSignal)
const contactEdit = createHilosContactEdit(props.context, stateSignal)
const contentRoot = ref<HTMLElement | null>(null)

watch(
  contentRoot,
  (root, _previous, onCleanup) => {
    if (root !== null) {
      onCleanup(registerFocusReturnFallback(root, () => root))
    }
  },
  { flush: 'post' },
)

// When action_success arrives before a list delta, the closing modal can return
// focus to an opener that the redraw then removes. Keep focus in the root.
watch(
  () => state.value.blocks,
  () => {
    const root = contentRoot.value
    const held = root?.ownerDocument.activeElement
    if (
      !root ||
      !(held instanceof HTMLElement) ||
      held === root ||
      !root.contains(held)
    ) {
      return
    }
    void nextTick(() => {
      if (contentRoot.value !== root || !root.isConnected) {
        return
      }
      const active = root.ownerDocument.activeElement
      const lost =
        active === null ||
        active === root.ownerDocument.body ||
        (active === held && !held.isConnected)
      if (lost) {
        root.focus({ preventScroll: true })
      }
    })
  },
)

onMounted(() => {
  introLineEdit.start()
  blockAdd.start()
  addContact.start()
  blockDelete.start()
  blockEdit.start()
  contactDelete.start()
  contactEdit.start()
})
onUnmounted(() => {
  introLineEdit.dispose()
  blockAdd.dispose()
  addContact.dispose()
  blockDelete.dispose()
  blockEdit.dispose()
  contactDelete.dispose()
  contactEdit.dispose()
})
</script>

<template>
  <HilosAdminPage :page="HilosPages.CONTACTS" head-kind="section">
    <HilosSkeleton v-if="state.loading" />
    <!-- Preserve the open dialog's focus return target during a temporary load. -->
    <div
      v-if="!state.loading || introLineEditOpened"
      v-show="!state.loading"
      ref="contentRoot"
      tabindex="-1"
      data-id="contacts-admin-content"
    >
      <section class="border rounded-3 p-3 mb-4" data-id="contacts-admin-intro">
        <div
          class="d-flex align-items-center justify-content-between gap-2 mb-1"
        >
          <h2 class="h6 text-uppercase text-body-secondary mb-0">Intro line</h2>
          <button
            type="button"
            class="btn btn-sm btn-outline-secondary"
            :aria-label="HILOS_CONTACTS_INTRO_LINE_EDIT_COPY.title"
            data-id="contacts-intro-line-edit-open"
            @click="introLineEdit.open()"
          >
            {{ HILOS_CONTACTS_INTRO_LINE_EDIT_COPY.open }}
          </button>
        </div>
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
        class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3"
      >
        <h2 class="h6 text-uppercase text-body-secondary mb-0">Blocks</h2>
        <button
          type="button"
          class="btn btn-primary btn-sm"
          data-id="contacts-admin-block-add-open"
          @click="blockAdd.open()"
        >
          <i class="bi bi-plus-lg me-1" aria-hidden="true"></i
          >{{ HILOS_CONTACTS_BLOCK_ADD_COPY.open }}
        </button>
      </div>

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
          <div
            class="card-header d-flex flex-wrap align-items-start justify-content-between gap-2"
          >
            <div class="min-w-0">
              <h3 class="h5 mb-0 text-break">{{ block.title }}</h3>
              <p
                v-if="block.description"
                class="small text-body-secondary mb-0 mt-1 text-break"
              >
                {{ block.description }}
              </p>
            </div>
            <div
              class="d-flex flex-wrap align-items-center gap-2 flex-shrink-0"
            >
              <button
                type="button"
                class="btn btn-sm btn-outline-primary"
                :data-id="`contacts-admin-add-contact-${block.id}`"
                @click="addContact.open(block.id)"
              >
                <i class="bi bi-plus-lg me-1" aria-hidden="true"></i
                >{{ HILOS_CONTACT_ADD_COPY.openLabel }}
              </button>
              <button
                type="button"
                class="btn btn-sm btn-outline-secondary"
                :aria-label="
                  HILOS_CONTACTS_BLOCK_EDIT_COPY.openForBlock(block.title)
                "
                :data-id="`contacts-block-edit-open-${block.id}`"
                @click="blockEdit.open(block.id)"
              >
                {{ HILOS_CONTACTS_BLOCK_EDIT_COPY.open }}
              </button>
              <button
                type="button"
                class="btn btn-sm btn-outline-danger"
                :title="HILOS_CONTACTS_BLOCK_DELETE_COPY.open"
                :aria-label="
                  HILOS_CONTACTS_BLOCK_DELETE_COPY.openForBlock(block.title)
                "
                :data-id="`contacts-block-delete-open-${block.id}`"
                @click="blockDelete.open(block.id)"
              >
                <i class="bi bi-trash" aria-hidden="true"></i>
                <span class="d-md-none ms-1">{{
                  HILOS_CONTACTS_BLOCK_DELETE_COPY.confirm
                }}</span>
              </button>
            </div>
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
              <div class="d-flex flex-wrap align-items-center gap-2">
                <span
                  v-if="!contact.visible"
                  class="badge rounded-pill text-bg-secondary"
                  data-id="contacts-admin-contact-hidden"
                  ><i class="bi bi-eye-slash me-1" aria-hidden="true"></i
                  >Hidden</span
                >
                <button
                  type="button"
                  class="btn btn-sm btn-outline-secondary"
                  :aria-label="`Edit contact ${contact.displayText}`"
                  :data-id="`contacts-admin-contact-edit-${contact.id}`"
                  @click="contactEdit.open(contact.id)"
                >
                  Edit
                </button>
                <button
                  type="button"
                  class="btn btn-sm btn-outline-danger"
                  :title="HILOS_CONTACT_DELETE_COPY.open"
                  :aria-label="
                    HILOS_CONTACT_DELETE_COPY.openFor(contact.displayText)
                  "
                  :data-id="`contacts-admin-contact-delete-${contact.id}`"
                  @click="contactDelete.open(contact.id)"
                >
                  <i class="bi bi-trash" aria-hidden="true"></i>
                  <span class="d-md-none ms-1">{{
                    HILOS_CONTACT_DELETE_COPY.confirm
                  }}</span>
                </button>
              </div>
            </li>
          </ul>
        </section>
      </template>
    </div>
    <HilosContactsIntroLineEdit :edit="introLineEdit" />
    <HilosContactsBlockAdd :add="blockAdd" />
    <HilosContactsBlockEdit :edit="blockEdit" />
    <HilosContactsBlockDelete :remove="blockDelete" />
    <HilosContactModal
      :add="addContact"
      :edit="contactEdit"
      :blocks="state.blocks"
      :contact-types="state.contactTypes"
    />
    <HilosContactDelete :remove="contactDelete" />
  </HilosAdminPage>
</template>
