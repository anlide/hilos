// The controller owns the marks and sends the declared bulk operations.
// The confirmation outlives the selection strip so the reader can see why its
// captured selection became unavailable. HilosTableLive shows the run and its
// report. The panel is internal to the SDK's table bar.
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  input,
  signal,
} from '@angular/core'
import {
  createHilosTableSelectionConfirm,
  subscribeSignal,
} from '@hilos/core/base'
import type {
  HilosRowDeleteNotice,
  HilosTableProgress as HilosTableProgressState,
  HilosTableSelectionConfirmTarget,
  HilosTableSelectionTarget,
  TableViewportController,
} from '@hilos/core/base'

import { HilosActionError } from './HilosActionError.js'
import { HilosEditNotice } from './HilosEditNotice.js'
import { HilosModal } from './HilosModal.js'
import { LoadingButton } from './LoadingButton.js'
import { injectLookOnly } from './hilosLookOnly.js'
import { mirrorHilosSignal } from './hilosSignal.js'
import { createHilosTrackedAction } from './hilosTrackedAction.js'

/** The selection panel of a table that declared bulk operations. */
@Component({
  selector: 'hilos-table-selection',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosActionError, HilosEditNotice, HilosModal, LoadingButton],
  template: `
    <div
      class="d-flex flex-column gap-2 p-2 rounded border bg-body-tertiary"
      [class.invisible]="!shown()"
      [attr.aria-hidden]="shown() ? null : 'true'"
      role="group"
      aria-label="Selection"
      data-id="hilos-table-selection"
    >
      <div class="d-flex align-items-center flex-wrap gap-2">
        <span class="small fw-medium" data-id="hilos-table-selection-count">
          {{ countLabel() }}
        </span>

        <!-- Gone in the choice by condition: there it is already pressed, and a
        second press would change nothing (Flow F3). -->
        @if (!byFilter()) {
          <button
            type="button"
            class="btn btn-sm btn-outline-secondary"
            data-id="hilos-table-select-all-filtered"
            (click)="controller().selectAllByFilter()"
          >
            Select all matching the filter
          </button>
        }

        <!-- While a run is going the server refuses a second one on this table,
        and a button whose only outcome is a refusal is not a button. It is a
        courtesy and not a guarantee: a refusal that arrives anyway is still
        shown (Flow F5). In the page's area of a takeover that only looks an
        operation is an action the server refuses, so it stands disabled too
        (HIL-1170); marking rows, "Select all matching the filter" and "Clear"
        stay live — they are this window's own state. -->
        @for (action of bulkActions(); track action.key) {
          <button
            type="button"
            class="btn btn-sm"
            [class.btn-outline-danger]="action.danger === true"
            [class.btn-outline-secondary]="action.danger !== true"
            [class.ms-auto]="action.key === pinnedKey()"
            [disabled]="bulkProgress() !== null || lookOnly.locked()"
            [attr.aria-describedby]="lookOnly.describedBy() ?? null"
            [attr.data-id]="'hilos-table-bulk-' + action.key"
            (click)="confirmation().open(action)"
          >
            {{ action.label }}
          </button>
        }

        <button
          type="button"
          class="btn btn-sm btn-link text-decoration-none"
          data-id="hilos-table-selection-clear"
          (click)="controller().clearSelection()"
        >
          Clear
        </button>
      </div>
    </div>

    <!-- Outside the block above on purpose: the dialog outlives the strip, so that
    a panel going away under the reader cannot take an open dialog — and the
    page's scroll lock — with it. -->
    <hilos-modal
      [open]="confirmOpen()"
      (openChange)="$event || confirmation().close()"
      [title]="confirmAction()?.label ?? ''"
      initialFocus="dialog"
      [busy]="saving()"
    >
      <hilos-action-error
        [action]="bulkTracked()"
        [detailsTitle]="confirmAction()?.refusalTitle ?? ''"
      />
      <p class="mb-0">{{ confirmBody() }}</p>
      <hilos-edit-notice
        [kind]="notice()?.kind ?? null"
        [text]="notice()?.text ?? ''"
        dataId="hilos-table-bulk-notice"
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
          [class.btn-danger]="confirmAction()?.danger === true"
          [class.btn-primary]="confirmAction()?.danger !== true"
          [loading]="saving()"
          [disabled]="!submitAvailable()"
          data-id="hilos-table-bulk-confirm"
          (click)="submitBulk()"
        >
          {{ confirmAction()?.label }}
        </button>
      </ng-template>
    </hilos-modal>
  `,
})
export class HilosTableSelection<R> {
  /** The headless server-windowed controller the panel reads and drives. */
  readonly controller = input.required<TableViewportController<R>>()
  /**
   * Whether the panel stands in place of the bar's controls. The bar works it out,
   * because the same answer decides which of the two strips it draws.
   */
  readonly shown = input(false)

  // The declaration does not change over the life of a table, so its operations are
  // read off it rather than mirrored as a signal (tableFrame.ts,
  // HilosTableFrameState); they follow only the controller input itself.
  protected readonly bulkActions = computed(
    () => this.controller().frame.declaration.bulkActions ?? [],
  )

  private readonly target = signal<HilosTableSelectionTarget | null>(null)
  private readonly count = signal(0)
  protected readonly bulkProgress = signal<HilosTableProgressState | null>(null)
  protected readonly lookOnly = injectLookOnly()

  // The choice by condition says words and not a number: the size of a large set is
  // a ceiling rather than a count, so "12 480 marked" would be a lie, while what is
  // on this page is the truth about what is on screen (Flow F3).
  protected readonly byFilter = computed(() => this.target()?.kind === 'filter')
  protected readonly countLabel = computed(() =>
    this.byFilter()
      ? 'All rows matching the filter'
      : `${this.count()} marked on this page`,
  )

  // The button the mockup pins to the right, away from the two that only narrow or
  // drop the choice: the destructive operation where the page declared one, and the
  // first operation otherwise — the shape of the row is the same either way.
  protected readonly pinnedKey = computed(() => {
    const actions = this.bulkActions()

    return (actions.find((action) => action.danger === true) ?? actions[0])?.key
  })

  protected readonly confirmation = computed(() =>
    createHilosTableSelectionConfirm(this.controller()),
  )
  private readonly confirmTarget =
    signal<HilosTableSelectionConfirmTarget | null>(null)
  protected readonly confirmAction = computed(
    () => this.confirmTarget()?.action,
  )
  protected readonly confirmOpen = signal(false)
  protected readonly saving = signal(false)
  protected readonly submitAvailable = signal(false)
  protected readonly notice = signal<HilosRowDeleteNotice | null>(null)
  protected readonly bulkTracked = signal(createHilosTrackedAction())
  protected readonly confirmBody = computed(() => {
    const held = this.confirmTarget()?.target
    if (held?.kind === 'filter') {
      return 'Every row matching the current filter will be affected, including rows that are not on this page'
    }
    if (held === undefined) return ''
    const marked = held.rowKeys.length
    return `${marked} ${marked === 1 ? 'row' : 'rows'} on this page will be affected`
  })

  constructor() {
    // The controller arrives via input (not at construction) and carries core
    // signals, so mirror them into the Angular signals above once it is bound;
    // the cleanup drops the subscriptions if the controller is replaced.
    effect((onCleanup) => {
      const controller = this.controller()
      const confirmation = this.confirmation()
      confirmation.start()
      const subscriptions = [
        mirrorHilosSignal(controller.selection.target, this.target),
        mirrorHilosSignal(controller.selection.count, this.count),
        mirrorHilosSignal(controller.progress.bulk, this.bulkProgress),
        mirrorHilosSignal(confirmation.openState, this.confirmOpen),
        mirrorHilosSignal(confirmation.target, this.confirmTarget),
        mirrorHilosSignal(confirmation.saving, this.saving),
        mirrorHilosSignal(confirmation.submitAvailable, this.submitAvailable),
        mirrorHilosSignal(confirmation.notice, this.notice),
        subscribeSignal(confirmation.target, (held) => {
          this.bulkTracked.set(
            createHilosTrackedAction({
              isCurrent: () =>
                held !== null && confirmation.target.get() === held,
            }),
          )
        }),
      ]
      onCleanup(() => {
        confirmation.dispose()
        for (const unsubscribe of subscriptions) {
          unsubscribe()
        }
      })
    })
  }

  protected submitBulk(): void {
    if (!this.lookOnly.locked()) {
      void this.confirmation().submit(this.bulkTracked().run)
    }
  }
}
