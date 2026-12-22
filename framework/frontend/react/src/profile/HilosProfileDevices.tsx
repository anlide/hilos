import {
  computedSignal,
  createHilosProfileDeviceRemove,
  createSignal,
  formatProfileDateTime,
  hilosProfileDeviceKind,
  hilosPushSubscription,
  type HilosConnection,
  type HilosProfileDevice,
  type HilosProfileDeviceActions,
  type HilosProfileDeviceKind,
  type HilosProfileDeviceRemove,
  type HilosProfileDeviceRemoveTarget,
  type HilosProfilePushChannel,
  type HilosPushSubscriptionStore,
  hilosReaderDisplay,
} from '@hilos/core/base'
import { useEffect, useLayoutEffect, useState } from 'react'

import { HilosEditNotice } from '../HilosEditNotice.js'
import { HilosFormError } from '../HilosFormError.js'
import { HilosModal } from '../HilosModal.js'
import { HilosPushDeviceToggle } from '../HilosPushDeviceToggle.js'
import { LoadingButton } from '../LoadingButton.js'
import { useSignal } from '../useSignal.js'
import { useTrackedAction } from '../useTrackedAction.js'

const DEVICE_KIND_ICONS: Record<HilosProfileDeviceKind, string> = {
  phone: 'bi bi-phone',
  tablet: 'bi bi-tablet',
  laptop: 'bi bi-laptop',
  display: 'bi bi-display',
}

/** Props for {@link HilosProfileDevices}. */
export interface HilosProfileDevicesProps {
  readonly devices: readonly HilosProfileDevice[]
  readonly actions: HilosProfileDeviceActions
  readonly connection: HilosConnection
  readonly pushChannel: HilosProfilePushChannel | null
  readonly pushStore?: HilosPushSubscriptionStore
}

/** The shared push-device list and its remove/current-device controls. */
export function HilosProfileDevices({
  devices,
  actions,
  connection,
  pushChannel,
  pushStore = hilosPushSubscription,
}: HilosProfileDevicesProps) {
  useSignal(hilosReaderDisplay)
  const supported = useSignal(pushStore.supported)
  const refreshed = useSignal(pushStore.refreshed)
  const [source] = useState(() =>
    createSignal({
      devices,
      actions,
      hasPushChannel: pushChannel !== null,
      pushStore,
    }),
  )
  const [remove] = useState(() =>
    createHilosProfileDeviceRemove(
      { removeDevice: (id) => source.get().actions.removeDevice(id) },
      {
        devices: computedSignal(() => source.get().devices),
        hasPushChannel: computedSignal(() => source.get().hasPushChannel),
        refreshed: computedSignal(() => source.get().pushStore.refreshed.get()),
      },
    ),
  )
  const [opening, setOpening] = useState(0)
  const open = useSignal(remove.openState)
  const target = useSignal(remove.target)
  const hasCurrent = devices.some((device) => device.current)
  const showUnsubscribedCurrent =
    !hasCurrent && refreshed && pushChannel !== null && supported

  useLayoutEffect(() => {
    source.set({
      devices,
      actions,
      hasPushChannel: pushChannel !== null,
      pushStore,
    })
  }, [source, devices, actions, pushChannel, pushStore])

  useEffect(() => {
    remove.start()
    return remove.dispose
  }, [remove])

  useEffect(() => {
    if (pushStore.observePermission) {
      return pushStore.observePermission()
    }

    void pushStore.refresh()
  }, [pushStore])

  return (
    <section aria-label="Devices" data-id="profile-devices">
      <p>
        Push subscriptions. A device stays here long after its session ended, so
        this is not the same list as sessions.
      </p>
      {devices.map((device) => (
        <article
          key={device.id}
          className="d-flex align-items-center gap-3 py-3 border-bottom"
          data-id="profile-device-row"
        >
          <i
            className={`${DEVICE_KIND_ICONS[hilosProfileDeviceKind(device.deviceName)]} fs-5 text-body-secondary flex-shrink-0`}
            aria-hidden="true"
          />
          <div className="flex-grow-1 text-break">
            <h3 className="fw-semibold small mb-0">
              {device.deviceName ?? 'Unknown device'}
              {device.current ? (
                <span
                  className="badge text-bg-success ms-1"
                  data-id="profile-device-this"
                >
                  this one
                </span>
              ) : null}
            </h3>
            {device.expired ? (
              <div
                className="small text-body-secondary"
                data-id="profile-device-expired"
              >
                Subscription expired
              </div>
            ) : (
              <div className="small text-body-secondary">
                Registered · added {formatProfileDateTime(device.createdAt)}
              </div>
            )}
          </div>
          <div className="flex-shrink-0 text-nowrap">
            {device.current && pushChannel !== null ? (
              <HilosPushDeviceToggle
                connection={connection}
                channel={pushChannel.channel}
                label={pushChannel.label}
                vapidPublicKey={pushChannel.vapidPublicKey}
                store={pushStore}
              />
            ) : (
              <LoadingButton
                className="btn-outline-secondary btn-sm"
                disabled={!refreshed}
                opensWindow={true}
                data-id="profile-device-remove"
                onClick={() => {
                  if (remove.open(device.id))
                    setOpening((previous) => previous + 1)
                }}
              >
                Remove
              </LoadingButton>
            )}
          </div>
        </article>
      ))}
      {showUnsubscribedCurrent && pushChannel !== null ? (
        <article className="card" data-id="profile-device-none-this">
          <div className="card-body">
            <h3 className="h6">This browser · Not subscribed</h3>
            <HilosPushDeviceToggle
              connection={connection}
              channel={pushChannel.channel}
              label={pushChannel.label}
              vapidPublicKey={pushChannel.vapidPublicKey}
              store={pushStore}
            />
          </div>
        </article>
      ) : null}

      {open && target !== null && (
        <ProfileDeviceRemoveDialog
          key={opening}
          remove={remove}
          target={target}
        />
      )}
    </section>
  )
}

function ProfileDeviceRemoveDialog({
  remove,
  target,
}: {
  remove: HilosProfileDeviceRemove
  target: HilosProfileDeviceRemoveTarget
}) {
  const saving = useSignal(remove.saving)
  const submitAvailable = useSignal(remove.submitAvailable)
  const notice = useSignal(remove.notice)
  const removeAction = useTrackedAction({
    isCurrent: () => remove.target.get() === target,
  })

  return (
    <HilosModal
      open
      title={`Remove ${target.deviceName ?? 'Unknown device'}?`}
      initialFocus="dialog"
      onClose={remove.close}
      busy={saving}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            className="btn-danger"
            loading={saving}
            disabled={!submitAvailable}
            data-id="profile-device-remove-confirm"
            onClick={() => void remove.submit(removeAction.run)}
          >
            Remove
          </LoadingButton>
        </>
      )}
    >
      <p>
        This device will stop receiving notifications. To receive them again,
        subscribe from that device.
      </p>
      <HilosFormError
        message={removeAction.error}
        dataId="profile-device-remove-error"
        announce
      />
      <HilosEditNotice
        kind={notice?.kind ?? null}
        text={notice?.text ?? ''}
        dataId="profile-device-remove-notice"
      />
    </HilosModal>
  )
}
