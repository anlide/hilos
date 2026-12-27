<!-- Immediate account choice: core owns the catalog, search and one clock;
the window tracks its write and only the session echo moves the mark. -->
<script setup lang="ts">
import {
  computedSignal,
  createSignal,
  hilosImpersonation,
  hilosSignedIn,
  type HilosTimeZonePicker,
  type HilosTimeZonePickerRow,
} from '@hilos/core/base'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import HilosActionError from '../HilosActionError.vue'
import HilosModal from '../HilosModal.vue'
import { useSignal } from '../useSignal.js'
import { useTrackedAction } from '../useTrackedAction.js'

const props = defineProps<{
  modelValue: boolean
  picker: HilosTimeZonePicker
}>()
const emit = defineEmits<{ 'update:modelValue': [value: boolean] }>()
const query = useSignal(props.picker.query)
// A mounted, closed window must not make the lazy core previews eager. This
// gate belongs to this browser opening only, like the picker's local clock;
// no worker or node reads it (framework-first.md, runtime/rt-context.md).
const previewOpen = createSignal(false)
const rows = useSignal(
  computedSignal<readonly HilosTimeZonePickerRow[]>(() =>
    previewOpen.get() ? props.picker.rows.get() : [],
  ),
)
const automatic = useSignal(
  computedSignal(() =>
    previewOpen.get() ? props.picker.automatic.get() : null,
  ),
)
const region = useSignal(
  computedSignal(() => (previewOpen.get() ? props.picker.region.get() : null)),
)

interface TimeZoneGroupRow {
  readonly id: string
  readonly row: HilosTimeZonePickerRow
}

interface TimeZoneGroup {
  readonly key: string
  readonly heading: string | null
  readonly rows: readonly TimeZoneGroupRow[]
}

// Automatic's and region's presence is core's normalized-search verdict,
// including spaces and underscores. The view groups rows without searching again.
const groups = computed<readonly TimeZoneGroup[]>(() => [
  ...(automatic.value
    ? [
        {
          key: 'automatic',
          heading: null,
          rows: [
            {
              id: 'profile-time-zone-automatic',
              row: automatic.value,
            },
          ],
        },
      ]
    : []),
  ...(region.value
    ? [
        {
          key: 'region',
          heading: `Your region · ${region.value.countryName}`,
          rows: region.value.rows.map((row) => ({
            id: `profile-time-zone-region-option-${row.timeZone}`,
            row,
          })),
        },
      ]
    : []),
  {
    key: 'all',
    heading: automatic.value ? 'All time zones' : 'Found',
    rows: rows.value.map((row) => ({
      id:
        row.timeZone === null
          ? 'profile-time-zone-automatic'
          : `profile-time-zone-option-${row.timeZone}`,
      row,
    })),
  },
])
const signedIn = useSignal(hilosSignedIn)
const impersonation = useSignal(hilosImpersonation)
const available = computed(() => signedIn.value && impersonation.value === null)
const action = useTrackedAction()
const busy = computed(() => action.busy.value)
const loading = computed(() => action.loading.value)
/** The data-id of the row whose write is out, the one its spinner stands on. */
const submitted = ref<string | null>(null)
const open = computed({
  get: () => props.modelValue && available.value,
  set: (value: boolean) => emit('update:modelValue', value),
})
// A reply belongs to its opening, including when the owner closes or unmounts
// the window while the action is still pending.
let opening = 0
watch(
  [() => props.modelValue, available],
  ([shown, allowed]) => {
    opening++
    if (shown && allowed) {
      action.clearError()
      props.picker.start()
      previewOpen.set(true)
    } else {
      previewOpen.set(false)
      props.picker.stop()
      if (shown) emit('update:modelValue', false)
    }
  },
  { flush: 'sync', immediate: true },
)
onBeforeUnmount(() => {
  opening++
  previewOpen.set(false)
  props.picker.stop()
})

/**
 * Whether the row's own write is out: the row is aria-busy.
 *
 * @param key The row's data-id.
 */
function pending(key: string): boolean {
  return busy.value && submitted.value === key
}

/**
 * Whether the row's own write has outlasted the deferred-loading delay: the
 * row's spinner stands in place of its mark.
 *
 * @param key The row's data-id.
 */
function spinning(key: string): boolean {
  return loading.value && submitted.value === key
}

/**
 * Submit a picked time zone row and tie the pending state to its button id.
 *
 * @param row The picker row to send.
 * @param key The pressed button's data-id.
 */
async function choose(row: HilosTimeZonePickerRow, key: string): Promise<void> {
  if (
    !props.modelValue ||
    action.busy.value ||
    !row.available ||
    !hilosSignedIn.get() ||
    hilosImpersonation.get() !== null
  ) {
    return
  }
  const sentFrom = opening
  submitted.value = key
  const success = await action.run(props.picker.pick(row.timeZone))
  submitted.value = null
  if (success && opening === sentFrom && open.value) {
    emit('update:modelValue', false)
  }
}
</script>

<template>
  <HilosModal v-model="open" title="Time zone" :busy="busy">
    <div data-id="profile-time-zone-modal">
      <HilosActionError
        :action="action"
        details-title="Could not change time zone"
      />
      <input
        type="search"
        class="form-control"
        placeholder="Search time zones"
        aria-label="Search time zones"
        data-id="profile-time-zone-search"
        data-autofocus
        :value="query"
        :disabled="busy"
        @input="picker.setQuery(($event.target as HTMLInputElement).value)"
      />
      <div v-for="group in groups" :key="group.key" class="mt-3">
        <h6
          v-if="group.heading"
          class="small fw-semibold text-body-secondary mb-1"
        >
          {{ group.heading }}
        </h6>
        <div class="list-group">
          <button
            v-for="entry in group.rows"
            :key="entry.id"
            type="button"
            class="list-group-item list-group-item-action d-flex align-items-center gap-2 position-relative"
            :class="{ active: entry.row.selected }"
            :aria-current="entry.row.selected ? 'true' : undefined"
            :disabled="busy || !entry.row.available"
            :aria-busy="pending(entry.id) || undefined"
            :data-id="entry.id"
            @click="choose(entry.row, entry.id)"
          >
            <span class="flex-grow-1 text-break">
              {{ entry.row.timeZone === null ? 'Automatic' : entry.row.label }}
              <span
                v-if="entry.row.timeZone === null || !entry.row.available"
                class="d-block small"
                :class="{ 'text-body-secondary': !entry.row.selected }"
                >{{
                  entry.row.timeZone === null
                    ? `${entry.row.label} — from this browser`
                    : 'Unavailable in this browser'
                }}</span
              >
            </span>
            <span class="small text-nowrap">{{ entry.row.time ?? '—' }}</span>
            <i
              class="bi bi-check2"
              :class="{
                invisible: !entry.row.selected || spinning(entry.id),
              }"
              aria-hidden="true"
            ></i>
            <span
              v-if="spinning(entry.id)"
              class="position-absolute top-50 end-0 translate-middle-y me-3 spinner-border spinner-border-sm"
              role="status"
              data-id="profile-time-zone-loading"
              ><span class="visually-hidden">Loading…</span></span
            >
          </button>
        </div>
      </div>
      <p
        v-if="rows.length === 0"
        class="small text-body-secondary mt-3 mb-0"
        data-id="profile-time-zone-empty"
      >
        No time zones match
      </p>
    </div>
    <template #actions="{ requestClose }">
      <button
        type="button"
        class="btn btn-outline-secondary"
        :disabled="busy"
        data-id="profile-time-zone-close"
        @click="requestClose"
      >
        Close
      </button>
    </template>
  </HilosModal>
</template>
