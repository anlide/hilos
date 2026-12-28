import {
  computedSignal,
  hilosNotificationPreferencesSnapshot,
  hilosPushSubscription,
  profilePushChannel,
  resolveHilosProfileDevices,
  type EntityRef,
} from '@hilos/core/base'

import { scopes } from '../../bootstrap/session.js'
import { PushSubscriptions } from '../../types/PushSubscription.js'

/** Page list key declared by the PMD backend. */
export const PROFILE_DEVICES_LIST = 'profileDevices'

/** Page slot declared by the PMD backend source collection. */
const PUSH_SUBSCRIPTIONS_SLOT = 'pushSubscriptions'

function references(slot: unknown): readonly EntityRef[] {
  return Array.isArray(slot) ? (slot as EntityRef[]) : []
}

const deviceItems = scopes.pageListSignal(PROFILE_DEVICES_LIST)

const preferences = hilosNotificationPreferencesSnapshot(scopes)

/** Keep the devices and the browser action on the same confirmed account. */
export const profileDevices = computedSignal(() => {
  const section = preferences.get()
  if (!section) return null

  const owner = deviceItems
    .get()
    .find((item) => item.itemKey === String(section.userId))
  const rows = references(owner?.slots[PUSH_SUBSCRIPTIONS_SLOT]).flatMap(
    (reference) => {
      const subscription = PushSubscriptions.signal(reference).get()
      return subscription === undefined ? [] : [{ ...subscription }]
    },
  )

  return {
    userId: section.userId,
    devices: resolveHilosProfileDevices(
      rows,
      hilosPushSubscription.endpointHash.get(),
    ),
    pushChannel: profilePushChannel(section.channels),
  }
})
