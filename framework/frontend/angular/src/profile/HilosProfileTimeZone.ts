import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  input,
  model,
  signal,
  untracked,
} from '@angular/core'
import {
  computedSignal,
  createSignal,
  hilosImpersonation,
  hilosSignedIn,
  type HilosTimeZonePicker,
  type HilosTimeZonePickerRegion,
  type HilosTimeZonePickerRow,
} from '@hilos/core/base'
import { HilosActionError } from '../HilosActionError.js'
import { HilosModal } from '../HilosModal.js'
import { hilosSignal, mirrorHilosSignal } from '../hilosSignal.js'
import { createHilosTrackedAction } from '../hilosTrackedAction.js'

interface TimeZoneGroupRow {
  readonly id: string
  readonly row: HilosTimeZonePickerRow
}

interface TimeZoneGroup {
  readonly key: string
  readonly heading: string | null
  readonly rows: readonly TimeZoneGroupRow[]
}

/** Immediate account-zone choice over the core catalog, search and clock. */
@Component({
  selector: 'hilos-profile-time-zone',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosActionError, HilosModal],
  template: `
    <hilos-modal
      [open]="shown()"
      title="Time zone"
      [busy]="action.busy()"
      (openChange)="open.set($event)"
    >
      <div data-id="profile-time-zone-modal">
        <hilos-action-error
          [action]="action"
          detailsTitle="Could not change time zone"
        />
        <input
          type="search"
          class="form-control"
          placeholder="Search time zones"
          aria-label="Search time zones"
          data-id="profile-time-zone-search"
          data-autofocus
          [value]="query()"
          [disabled]="action.busy()"
          (input)="picker().setQuery($any($event.target).value)"
        />
        @for (group of groups(); track group.key) {
          <div class="mt-3">
            @if (group.heading) {
              <h6 class="small fw-semibold text-body-secondary mb-1">
                {{ group.heading }}
              </h6>
            }
            <div class="list-group">
              @for (entry of group.rows; track entry.id) {
                <button
                  type="button"
                  class="list-group-item list-group-item-action d-flex align-items-center gap-2 position-relative"
                  [class.active]="entry.row.selected"
                  [attr.aria-current]="entry.row.selected ? 'true' : null"
                  [disabled]="action.busy() || !entry.row.available"
                  [attr.aria-busy]="pending(entry.id) ? true : null"
                  [attr.data-id]="entry.id"
                  (click)="choose(entry.row, entry.id)"
                >
                  <span class="flex-grow-1 text-break">
                    {{
                      entry.row.timeZone === null
                        ? 'Automatic'
                        : entry.row.label
                    }}
                    @if (entry.row.timeZone === null || !entry.row.available) {
                      <span
                        class="d-block small"
                        [class.text-body-secondary]="!entry.row.selected"
                        >{{
                          entry.row.timeZone === null
                            ? entry.row.label + ' — from this browser'
                            : 'Unavailable in this browser'
                        }}</span
                      >
                    }
                  </span>
                  <span class="small text-nowrap">{{
                    entry.row.time ?? '—'
                  }}</span>
                  <i
                    class="bi bi-check2"
                    [class.invisible]="
                      !entry.row.selected || spinning(entry.id)
                    "
                    aria-hidden="true"
                  ></i>
                  @if (spinning(entry.id)) {
                    <span
                      class="position-absolute top-50 end-0 translate-middle-y me-3 spinner-border spinner-border-sm"
                      role="status"
                      data-id="profile-time-zone-loading"
                      ><span class="visually-hidden">Loading…</span></span
                    >
                  }
                </button>
              }
            </div>
          </div>
        }
        @if (rows().length === 0) {
          <p
            class="small text-body-secondary mt-3 mb-0"
            data-id="profile-time-zone-empty"
          >
            No time zones match
          </p>
        }
      </div>
      <ng-template #modalActions let-requestClose="requestClose">
        <button
          type="button"
          class="btn btn-outline-secondary"
          [disabled]="action.busy()"
          data-id="profile-time-zone-close"
          (click)="requestClose()"
        >
          Close
        </button>
      </ng-template>
    </hilos-modal>
  `,
})
export class HilosProfileTimeZone {
  /** The profile's picker, disposed by its owner on context replacement. */
  readonly picker = input.required<HilosTimeZonePicker>()
  /** Whether Change asked for the window, two-way through `[(open)]`. */
  readonly open = model(false)
  private readonly signedIn = hilosSignal(hilosSignedIn)
  private readonly impersonation = hilosSignal(hilosImpersonation)
  private readonly allowed = computed(
    () => this.signedIn() && this.impersonation() === null,
  )
  protected readonly shown = computed(() => this.open() && this.allowed())
  protected readonly query = signal('')
  protected readonly rows = signal<readonly HilosTimeZonePickerRow[]>([])
  private readonly automatic = signal<HilosTimeZonePickerRow | null>(null)
  private readonly region = signal<HilosTimeZonePickerRegion | null>(null)
  protected readonly groups = computed<readonly TimeZoneGroup[]>(() => {
    const automatic = this.automatic()
    const region = this.region()
    return [
      ...(automatic
        ? [
            {
              key: 'automatic',
              heading: null,
              rows: [
                {
                  id: 'profile-time-zone-automatic',
                  row: automatic,
                },
              ],
            },
          ]
        : []),
      ...(region
        ? [
            {
              key: 'region',
              heading: `Your region · ${region.countryName}`,
              rows: region.rows.map((row) => ({
                id: `profile-time-zone-region-option-${row.timeZone}`,
                row,
              })),
            },
          ]
        : []),
      {
        key: 'all',
        heading: automatic ? 'All time zones' : 'Found',
        rows: this.rows().map((row) => ({
          id:
            row.timeZone === null
              ? 'profile-time-zone-automatic'
              : `profile-time-zone-option-${row.timeZone}`,
          row,
        })),
      },
    ]
  })
  protected readonly action = createHilosTrackedAction()
  /** The data-id of the row whose write is out, the one its spinner stands on. */
  protected readonly submitted = signal<string | null>(null)
  private opening = 0

  constructor() {
    effect((onCleanup) => {
      const picker = this.picker()
      const asked = this.open()
      const allowed = this.allowed()
      untracked(() => {
        this.opening++
        // Only this browser opening reads previews. Shared worker/node state
        // has no reader here (framework-first.md, runtime/rt-context.md).
        const previewOpen = createSignal(false)
        const off = [
          mirrorHilosSignal(picker.query, this.query),
          mirrorHilosSignal(
            computedSignal(() => (previewOpen.get() ? picker.rows.get() : [])),
            this.rows,
          ),
          mirrorHilosSignal(
            computedSignal(() =>
              previewOpen.get() ? picker.automatic.get() : null,
            ),
            this.automatic,
          ),
          mirrorHilosSignal(
            computedSignal(() =>
              previewOpen.get() ? picker.region.get() : null,
            ),
            this.region,
          ),
        ]
        if (asked && allowed) {
          this.action.clearError()
          this.submitted.set(null)
          picker.start()
          previewOpen.set(true)
        } else {
          this.submitted.set(null)
          if (asked) {
            this.open.set(false)
          }
        }
        onCleanup(() => {
          this.opening++
          previewOpen.set(false)
          picker.stop()
          off.forEach((stop) => stop())
        })
      })
    })
  }

  /**
   * Whether the row's own write is out: the row is aria-busy.
   *
   * @param buttonId The row's data-id.
   */
  protected pending(buttonId: string): boolean {
    return this.action.busy() && this.submitted() === buttonId
  }

  /**
   * Whether the row's own write has outlasted the deferred-loading delay: the
   * row's spinner stands in place of its mark.
   *
   * @param buttonId The row's data-id.
   */
  protected spinning(buttonId: string): boolean {
    return this.action.loading() && this.submitted() === buttonId
  }

  /**
   * Submit a picked time zone row and tie the pending state to its button id.
   *
   * @param row The picker row to send.
   * @param buttonId The pressed button's data-id.
   */
  protected async choose(
    row: HilosTimeZonePickerRow,
    buttonId: string,
  ): Promise<void> {
    if (
      !this.open() ||
      this.action.busy() ||
      !row.available ||
      !hilosSignedIn.get() ||
      hilosImpersonation.get() !== null
    ) {
      return
    }
    const sentFrom = this.opening
    this.submitted.set(buttonId)
    let success: boolean
    try {
      success = await this.action.run(this.picker().pick(row.timeZone))
    } finally {
      if (this.opening === sentFrom) {
        this.submitted.set(null)
      }
    }
    if (success && this.opening === sentFrom && this.shown()) {
      this.open.set(false)
    }
  }
}
