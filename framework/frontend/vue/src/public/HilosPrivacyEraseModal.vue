<!-- HilosPrivacyEraseModal — the confirmation the erase on /privacy asks for: one
question, two answers, no fields, the dangerous answer in red, the shape the
component mockup draws for a destructive confirmation.

Its body names the browser values captured by the erase window, one label per
registry entry. Under it the three sentences of the boundary: this device only,
irreversible, and the account untouched.

Not exported from the package. It is this page's own confirmation and has no
second caller; a modal in the public surface of the SDK would be a component
projects are invited to reuse, and this one answers for one button.
Bootstrap classes only (styling-rules.md). -->
<script setup lang="ts">
import { HILOS_BROWSER_ERASE_COPY } from '@hilos/core/base'

import HilosActionError from '../HilosActionError.vue'
import HilosModal from '../HilosModal.vue'
import LoadingButton from '../LoadingButton.vue'
import type { TrackedAction } from '../useTrackedAction.js'

defineProps<{
  /** Whether the confirmation is open (v-model). */
  modelValue: boolean
  /** One line per registry entry captured when this window opened. */
  labels: readonly string[]
  /** The erase is in flight: the answers are held and the dialog cannot be dismissed. */
  busy: boolean
  /** The tracked action for this opening's refusal. */
  action: TrackedAction
}>()

const emit = defineEmits<{
  'update:modelValue': [open: boolean]
  confirm: []
}>()
</script>

<template>
  <HilosModal
    :model-value="modelValue"
    title="Erase everything this browser keeps?"
    :busy="busy"
    initial-focus="dialog"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div data-id="privacy-erase-error">
      <HilosActionError
        :action="action"
        :details-title="HILOS_BROWSER_ERASE_COPY.refusalTitle"
      />
    </div>
    <p class="mb-2">This will remove from this browser:</p>
    <ul class="mb-3 ps-3" data-id="privacy-erase-list">
      <li v-for="label in labels" :key="label" class="small">{{ label }}</li>
    </ul>
    <p class="mb-2 small text-body-secondary">
      Only this device is affected, and only this browser on it.
    </p>
    <p class="mb-2 small text-body-secondary">
      It cannot be undone: nothing here is kept anywhere to put back.
    </p>
    <p class="mb-0 small text-body-secondary">
      Your account and everything in it are untouched — this is not account
      deletion.
    </p>

    <template #actions="{ requestClose }">
      <button
        type="button"
        class="btn btn-secondary"
        :disabled="busy"
        data-id="privacy-erase-cancel"
        @click="requestClose"
      >
        Cancel
      </button>
      <LoadingButton
        class="btn-danger"
        :loading="busy"
        data-id="privacy-erase-confirm"
        @click="emit('confirm')"
      >
        Erase and sign out
      </LoadingButton>
    </template>
  </HilosModal>
</template>
