import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  computed,
  effect,
  inject,
  input,
  signal,
} from '@angular/core'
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

import { hilosSignal } from '../hilosSignal.js'
import { HilosEditNotice } from '../HilosEditNotice.js'
import { HilosFormError } from '../HilosFormError.js'
import { HilosModal } from '../HilosModal.js'
import { HilosPushDeviceToggle } from '../HilosPushDeviceToggle.js'
import { LoadingButton } from '../LoadingButton.js'
import {
  createHilosTrackedAction,
  type HilosTrackedAction,
} from '../hilosTrackedAction.js'

const DEVICE_KIND_ICONS: Record<HilosProfileDeviceKind, string> = {
  phone: 'bi bi-phone',
  tablet: 'bi bi-tablet',
  laptop: 'bi bi-laptop',
  display: 'bi bi-display',
}

/** The shared push-device list and its remove/current-device controls. */
@Component({
  selector: 'hilos-profile-devices',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosPushDeviceToggle,
    LoadingButton,
    HilosFormError,
    HilosEditNotice,
    HilosModal,
  ],
  template: `
    <section aria-label="Devices" data-id="profile-devices">
      <p>
        Push subscriptions. A device stays here long after its session ended, so
        this is not the same list as sessions.
      </p>
      @for (device of devices(); track device.id) {
        <article
          class="d-flex align-items-center gap-3 py-3 border-bottom"
          data-id="profile-device-row"
        >
          <i
            [class]="
              deviceIcon(device.deviceName) +
              ' fs-5 text-body-secondary flex-shrink-0'
            "
            aria-hidden="true"
          ></i>
          <div class="flex-grow-1 text-break">
            <h3 class="fw-semibold small mb-0">
              {{ device.deviceName ?? 'Unknown device' }}
              @if (device.current) {
                <span
                  class="badge text-bg-success ms-1"
                  data-id="profile-device-this"
                  >this one</span
                >
              }
            </h3>
            @if (device.expired) {
              <div
                class="small text-body-secondary"
                data-id="profile-device-expired"
              >
                Subscription expired
              </div>
            } @else {
              <div class="small text-body-secondary">
                Registered · added {{ date(device.createdAt) }}
              </div>
            }
          </div>
          <div class="flex-shrink-0 text-nowrap">
            @if (device.current && pushChannel(); as channel) {
              <hilos-push-device-toggle
                [connection]="connection()"
                [channel]="channel.channel"
                [label]="channel.label"
                [vapidPublicKey]="channel.vapidPublicKey"
                [store]="store()"
              />
            } @else {
              <button
                hilosLoadingButton
                class="btn-outline-secondary btn-sm"
                [disabled]="!refreshed()"
                [opensWindow]="true"
                data-id="profile-device-remove"
                (click)="openRemove(device.id)"
              >
                Remove
              </button>
            }
          </div>
        </article>
      }
      @if (showUnsubscribedCurrent()) {
        <article class="card" data-id="profile-device-none-this">
          <div class="card-body">
            <h3 class="h6">This browser · Not subscribed</h3>
            @if (pushChannel(); as channel) {
              <hilos-push-device-toggle
                [connection]="connection()"
                [channel]="channel.channel"
                [label]="channel.label"
                [vapidPublicKey]="channel.vapidPublicKey"
                [store]="store()"
              />
            }
          </div>
        </article>
      }

      <hilos-modal
        [open]="open()"
        (openChange)="closeRemove($event)"
        [title]="removeTitle()"
        initialFocus="dialog"
        [busy]="saving()"
      >
        <p>
          This device will stop receiving notifications. To receive them again,
          subscribe from that device.
        </p>
        <hilos-form-error
          [message]="removeAction()?.error() ?? null"
          dataId="profile-device-remove-error"
          [announce]="true"
        />
        <hilos-edit-notice
          [kind]="notice()?.kind ?? null"
          [text]="notice()?.text ?? ''"
          dataId="profile-device-remove-notice"
        />
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="saving()"
            (click)="requestClose()"
          >
            Cancel
          </button>
          <button
            hilosLoadingButton
            class="btn-danger"
            [loading]="saving()"
            [disabled]="!submitAvailable()"
            data-id="profile-device-remove-confirm"
            (click)="confirmRemove()"
          >
            Remove
          </button>
        </ng-template>
      </hilos-modal>
    </section>
  `,
})
export class HilosProfileDevices {
  readonly devices = input.required<readonly HilosProfileDevice[]>()
  readonly actions = input.required<HilosProfileDeviceActions>()
  readonly connection = input.required<HilosConnection>()
  readonly pushChannel = input.required<HilosProfilePushChannel | null>()
  readonly store = input<HilosPushSubscriptionStore>(hilosPushSubscription)

  private readonly source = createSignal<{
    devices: readonly HilosProfileDevice[]
    hasPushChannel: boolean
    pushStore: HilosPushSubscriptionStore
  }>({
    devices: [],
    hasPushChannel: false,
    pushStore: hilosPushSubscription,
  })
  private readonly pushRefreshed = computedSignal(() =>
    this.source.get().pushStore.refreshed.get(),
  )
  private readonly remove = createHilosProfileDeviceRemove(
    { removeDevice: (id) => this.actions().removeDevice(id) },
    {
      devices: computedSignal(() => this.source.get().devices),
      hasPushChannel: computedSignal(() => this.source.get().hasPushChannel),
      refreshed: this.pushRefreshed,
    },
  )
  private readonly supported = hilosSignal(
    computedSignal(() => this.source.get().pushStore.supported.get()),
  )
  private readonly target = hilosSignal(this.remove.target)
  protected readonly refreshed = hilosSignal(this.pushRefreshed)
  protected readonly open = hilosSignal(this.remove.openState)
  protected readonly saving = hilosSignal(this.remove.saving)
  protected readonly submitAvailable = hilosSignal(this.remove.submitAvailable)
  protected readonly notice = hilosSignal(this.remove.notice)
  protected readonly removeAction = signal<HilosTrackedAction | null>(null)
  protected readonly removeTitle = computed(
    () => `Remove ${this.target()?.deviceName ?? 'Unknown device'}?`,
  )
  protected readonly showUnsubscribedCurrent = computed(
    () =>
      !this.devices().some((device) => device.current) &&
      this.refreshed() &&
      this.pushChannel() !== null &&
      this.supported(),
  )
  private readonly readerDisplay = hilosSignal(hilosReaderDisplay)

  constructor() {
    this.remove.start()
    inject(DestroyRef).onDestroy(this.remove.dispose)
    effect(() => {
      this.source.set({
        devices: this.devices(),
        hasPushChannel: this.pushChannel() !== null,
        pushStore: this.store(),
      })
    })
    effect((onCleanup) => {
      const store = this.store()
      const releasePermission = store.observePermission?.()
      if (releasePermission === undefined) {
        void store.refresh()
      } else {
        onCleanup(releasePermission)
      }
    })
  }

  protected deviceIcon(deviceName: string | null): string {
    return DEVICE_KIND_ICONS[hilosProfileDeviceKind(deviceName)]
  }

  protected date(value: number): string {
    this.readerDisplay()
    return formatProfileDateTime(value)
  }

  protected openRemove(id: number): void {
    if (!this.remove.open(id)) return
    const action = createHilosTrackedAction({
      isCurrent: () =>
        this.removeAction() === action && this.remove.openState.get(),
    })
    this.removeAction.set(action)
  }

  protected closeRemove(open: boolean): void {
    if (!open) this.remove.close()
  }

  protected confirmRemove(): void {
    const action = this.removeAction()
    if (action !== null) void this.remove.submit(action.run)
  }
}
