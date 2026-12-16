<!-- Admin /hilos/contacts page: section view rendering the intro line, every
contact block and contact (including empty blocks and hidden contacts) in
`(position, id)` order under the shared section head, modal block and contact
creation and editing, up and down arrows ordering blocks and contacts, and block
and contact deletion confirmation. Styling is Bootstrap classes only, no CSS of
its own (styling-rules.md). -->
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
  dispatchHilosContactVisibility,
  HILOS_CONTACT_ADD_COPY,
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
import {
  nextTick,
  onMounted,
  onUnmounted,
  ref,
  shallowReactive,
  watch,
} from 'vue'

import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosSkeleton from '../../HilosSkeleton.vue'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction, type TrackedAction } from '../../useTrackedAction.js'
import HilosContactDelete from './HilosContactDelete.vue'
import HilosContactModal from './HilosContactModal.vue'
import HilosContactRow from './HilosContactRow.vue'
import HilosContactsBlockAdd from './HilosContactsBlockAdd.vue'
import HilosContactsBlockDelete from './HilosContactsBlockDelete.vue'
import HilosContactsBlockEdit from './HilosContactsBlockEdit.vue'
import HilosContactsIntroLineEdit from './HilosContactsIntroLineEdit.vue'
import HilosContactsOrderButtons from './HilosContactsOrderButtons.vue'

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

// A contact can move between block lists while its visibility request runs.
const visibilityByContact = shallowReactive(new Map<number, TrackedAction>())
const idleVisibility = useTrackedAction({ toast: false })

function setContactVisibility(id: number, visible: boolean): void {
  let action = visibilityByContact.get(id)
  if (action?.busy.value) {
    return
  }
  if (action === undefined) {
    action = useTrackedAction({ toast: false })
    visibilityByContact.set(id, action)
  }
  void action.run(
    dispatchHilosContactVisibility(props.context.actions, id, visible),
  )
}

// Reconcile before rendering, after a snapshot has cleared and refilled its lists.
watch(state, ({ loading, blocks }) => {
  if (loading || visibilityByContact.size === 0) {
    return
  }
  const contactIds = new Set(
    blocks.flatMap((block) => block.contacts.map((contact) => contact.id)),
  )
  for (const id of visibilityByContact.keys()) {
    if (!contactIds.has(id)) {
      visibilityByContact.delete(id)
    }
  }
})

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
  visibilityByContact.clear()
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
          v-for="(block, blockIndex) in state.blocks"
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
              <HilosContactsOrderButtons
                :id="block.id"
                kind="block"
                :name="block.title"
                :index="blockIndex"
                :is-first="blockIndex === 0"
                :is-last="blockIndex === state.blocks.length - 1"
                :context="context"
              />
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
            <HilosContactRow
              v-for="(contact, contactIndex) in block.contacts"
              :key="contact.id"
              :contact="contact"
              :visibility="
                visibilityByContact.get(contact.id) ?? idleVisibility
              "
              :index="contactIndex"
              :is-first="contactIndex === 0"
              :is-last="contactIndex === block.contacts.length - 1"
              :context="context"
              @set-visibility="setContactVisibility"
              @edit="contactEdit.open"
              @remove="contactDelete.open"
            />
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
