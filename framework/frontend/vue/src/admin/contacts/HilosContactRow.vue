<script setup lang="ts">
import {
  HILOS_CONTACT_DELETE_COPY,
  type HilosAdminContactItem,
  type HilosContactsAdminContext,
} from '@hilos/core/admin/contacts'

import HilosActionError from '../../HilosActionError.vue'
import HilosSwitch from '../../HilosSwitch.vue'
import type { TrackedAction } from '../../useTrackedAction.js'
import HilosContactsOrderButtons from './HilosContactsOrderButtons.vue'

defineProps<{
  contact: HilosAdminContactItem
  visibility: TrackedAction
  /** The contact's place in its block; a change says the row has moved. */
  index: number
  /** Whether the contact is the first of its block: the up arrow is off. */
  isFirst: boolean
  /** Whether the contact is the last of its block: the down arrow is off. */
  isLast: boolean
  /** The project's current page scopes and action lifecycle. */
  context: HilosContactsAdminContext
}>()
const emit = defineEmits<{
  setVisibility: [id: number, visible: boolean]
  edit: [id: number]
  remove: [id: number]
}>()

const visibilityLabel = 'Show on public page'
</script>

<template>
  <li class="list-group-item" :data-id="`contacts-admin-contact-${contact.id}`">
    <div
      class="d-flex flex-wrap align-items-center justify-content-between gap-2"
    >
      <div class="d-flex flex-wrap align-items-center gap-2 min-w-0">
        <i
          :class="['bi', contact.icon, 'flex-shrink-0 text-body-secondary']"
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
        <span class="small text-body-secondary">{{ contact.typeLabel }}</span>
      </div>
      <div class="d-flex flex-wrap align-items-center gap-2">
        <span
          v-if="!contact.visible"
          class="badge rounded-pill text-bg-secondary"
          data-id="contacts-admin-contact-hidden"
          ><i class="bi bi-eye-slash me-1" aria-hidden="true"></i>Hidden</span
        >
        <HilosSwitch
          class="mb-0"
          :checked="contact.visible"
          :busy="visibility.busy.value"
          :label="visibilityLabel"
          :aria-label="`${visibilityLabel} for ${contact.displayText}`"
          :data-id="`contacts-admin-contact-visibility-${contact.id}`"
          @toggle="emit('setVisibility', contact.id, $event)"
        />
        <HilosContactsOrderButtons
          :id="contact.id"
          kind="contact"
          :name="contact.displayText"
          :index="index"
          :is-first="isFirst"
          :is-last="isLast"
          :context="context"
        />
        <button
          type="button"
          class="btn btn-sm btn-outline-secondary"
          :aria-label="`Edit contact ${contact.displayText}`"
          :data-id="`contacts-admin-contact-edit-${contact.id}`"
          @click="emit('edit', contact.id)"
        >
          Edit
        </button>
        <button
          type="button"
          class="btn btn-sm btn-outline-danger"
          :title="HILOS_CONTACT_DELETE_COPY.open"
          :aria-label="HILOS_CONTACT_DELETE_COPY.openFor(contact.displayText)"
          :data-id="`contacts-admin-contact-delete-${contact.id}`"
          @click="emit('remove', contact.id)"
        >
          <i class="bi bi-trash" aria-hidden="true"></i>
          <span class="d-md-none ms-1">{{
            HILOS_CONTACT_DELETE_COPY.confirm
          }}</span>
        </button>
      </div>
    </div>
    <HilosActionError
      :action="visibility"
      details-title="Couldn't change the contact's public visibility"
    />
  </li>
</template>
