<script setup lang="ts">
import {
  computedSignal,
  createHilosProfileDeviceRemove,
  createSignal,
  formatProfileDateTime,
  hilosProfileDeviceKind,
  hilosPushSubscription,
  hilosReaderDisplay,
  type HilosConnection,
  type HilosProfileDevice,
  type HilosProfileDeviceActions,
  type HilosProfileDeviceKind,
  type HilosProfilePushChannel,
  type HilosPushSubscriptionStore,
} from '@hilos/core/base'
import { computed, onBeforeUnmount, onMounted, shallowRef, watch } from 'vue'

import HilosEditNotice from '../HilosEditNotice.vue'
import HilosFormError from '../HilosFormError.vue'
import HilosModal from '../HilosModal.vue'
import HilosPushDeviceToggle from '../HilosPushDeviceToggle.vue'
import LoadingButton from '../LoadingButton.vue'
import { useSignal } from '../useSignal.js'
import { useTrackedAction, type TrackedAction } from '../useTrackedAction.js'

const DEVICE_KIND_ICONS: Record<HilosProfileDeviceKind, string> = {
  phone: 'bi bi-phone',
  tablet: 'bi bi-tablet',
  laptop: 'bi bi-laptop',
  display: 'bi bi-display',
}

const props = withDefaults(
  defineProps<{
    /** Durable push destinations, including expired rows. */
    devices: readonly HilosProfileDevice[]
    /** Tracked command that removes one destination. */
    actions: HilosProfileDeviceActions
    /** Connection used by the local push toggle. */
    connection: HilosConnection
    /** Enabled push channel and public VAPID key, or null when unavailable. */
    pushChannel: HilosProfilePushChannel | null
    /** Local browser push state. */
    pushStore?: HilosPushSubscriptionStore
  }>(),
  { pushStore: () => hilosPushSubscription },
)

const readerDisplay = useSignal(hilosReaderDisplay)
const readSource = () => ({
  devices: props.devices,
  hasPushChannel: props.pushChannel !== null,
  pushStore: props.pushStore,
})
const source = createSignal(readSource())
watch(readSource, (next) => source.set(next))
const pushRefreshed = computedSignal(() =>
  source.get().pushStore.refreshed.get(),
)
const refreshed = useSignal(pushRefreshed)
const supported = useSignal(
  computedSignal(() => source.get().pushStore.supported.get()),
)
const remove = createHilosProfileDeviceRemove(
  { removeDevice: (id) => props.actions.removeDevice(id) },
  {
    devices: computedSignal(() => source.get().devices),
    hasPushChannel: computedSignal(() => source.get().hasPushChannel),
    refreshed: pushRefreshed,
  },
)
const open = useSignal(remove.openState)
const target = useSignal(remove.target)
const saving = useSignal(remove.saving)
const submitAvailable = useSignal(remove.submitAvailable)
const notice = useSignal(remove.notice)
const removeAction = shallowRef<TrackedAction | null>(null)
const hasCurrent = computed(() =>
  props.devices.some((device) => device.current),
)
const showUnsubscribedCurrent = computed(
  () =>
    !hasCurrent.value &&
    refreshed.value &&
    props.pushChannel !== null &&
    supported.value,
)

const modalTitle = computed(
  () => `Remove ${target.value?.deviceName ?? 'Unknown device'}?`,
)

let stopPermission: (() => void) | undefined
onMounted(() => {
  remove.start()
  stopPermission = watch(
    () => props.pushStore,
    (store, _previous, onCleanup) => {
      if (store.observePermission) {
        onCleanup(store.observePermission())
      } else {
        void store.refresh()
      }
    },
    { immediate: true },
  )
})
onBeforeUnmount(() => {
  remove.dispose()
  stopPermission?.()
})

/** Format a device moment again when the reader's zone or formats change. */
function dateTime(moment: number): string {
  void readerDisplay.value
  return formatProfileDateTime(moment)
}

function openRemove(id: number): void {
  if (!remove.open(id)) return
  const action = useTrackedAction({
    isCurrent: () => removeAction.value === action && remove.openState.get(),
  })
  removeAction.value = action
}

function confirmRemove(): void {
  const action = removeAction.value
  if (action !== null) void remove.submit(action.run)
}
</script>

<template>
  <section aria-label="Devices" data-id="profile-devices">
    <p>
      Push subscriptions. A device stays here long after its session ended, so
      this is not the same list as sessions.
    </p>

    <article
      v-for="device in devices"
      :key="device.id"
      class="d-flex align-items-center gap-3 py-3 border-bottom"
      data-id="profile-device-row"
    >
      <i
        :class="[
          DEVICE_KIND_ICONS[hilosProfileDeviceKind(device.deviceName)],
          'fs-5 text-body-secondary flex-shrink-0',
        ]"
        aria-hidden="true"
      />
      <div class="flex-grow-1 text-break">
        <h3 class="fw-semibold small mb-0">
          {{ device.deviceName ?? 'Unknown device'
          }}<span
            v-if="device.current"
            class="badge text-bg-success ms-1"
            data-id="profile-device-this"
            >this one</span
          >
        </h3>
        <div
          v-if="device.expired"
          class="small text-body-secondary"
          data-id="profile-device-expired"
        >
          Subscription expired
        </div>
        <div v-else class="small text-body-secondary">
          Registered · added {{ dateTime(device.createdAt) }}
        </div>
      </div>
      <HilosPushDeviceToggle
        v-if="device.current && pushChannel !== null"
        :connection="connection"
        :channel="pushChannel.channel"
        :label="pushChannel.label"
        :vapid-public-key="pushChannel.vapidPublicKey"
        :store="pushStore"
      />
      <LoadingButton
        v-else
        class="btn-outline-secondary btn-sm"
        :disabled="!refreshed"
        :opens-window="true"
        data-id="profile-device-remove"
        @click="openRemove(device.id)"
      >
        Remove
      </LoadingButton>
    </article>

    <article
      v-if="showUnsubscribedCurrent"
      class="card"
      data-id="profile-device-none-this"
    >
      <div class="card-body">
        <h3 class="h6">This browser · Not subscribed</h3>
        <HilosPushDeviceToggle
          v-if="pushChannel !== null"
          :connection="connection"
          :channel="pushChannel.channel"
          :label="pushChannel.label"
          :vapid-public-key="pushChannel.vapidPublicKey"
          :store="pushStore"
        />
      </div>
    </article>

    <HilosModal
      :model-value="open"
      :title="modalTitle"
      :busy="saving"
      initial-focus="dialog"
      @update:model-value="$event || remove.close()"
    >
      <p>
        This device will stop receiving notifications. To receive them again,
        subscribe from that device.
      </p>
      <HilosFormError
        :message="removeAction?.error.value ?? null"
        data-id="profile-device-remove-error"
        announce
      />
      <HilosEditNotice
        :kind="notice?.kind ?? null"
        :text="notice?.text ?? ''"
        data-id="profile-device-remove-notice"
      />
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="saving"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-danger"
          :loading="saving"
          :disabled="!submitAvailable"
          data-id="profile-device-remove-confirm"
          @click="confirmRemove"
        >
          Remove
        </LoadingButton>
      </template>
    </HilosModal>
  </section>
</template>
