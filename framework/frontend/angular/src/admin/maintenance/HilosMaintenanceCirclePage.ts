// HilosMaintenanceCirclePage — the Maintenance Circle tab inside the admin shell
// (HIL-1682): the live verifier table and its add and remove dialogs, on their
// own address under Maintenance's shared section head. Angular counterpart of
// the Vue Circle page (HIL-1676): the table's window and row focus are bound to
// Circle, the first window arrives with the page's own answer, the remove dialog
// holds its row in focus and reports a removal in another tab, and the online
// marks stay live. The rows, actions and words belong to the core headless; a
// project supplies only HilosMaintenanceContext. Bootstrap classes only.
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  input,
  signal,
} from '@angular/core'
import { HilosPages, isHiddenValue, subscribeSignal } from '@hilos/core/base'
import {
  createHilosMaintenanceActions,
  createHilosMaintenanceCircleRemove,
  createHilosMaintenanceCircleTable,
  HILOS_MAINTENANCE_CIRCLE_COPY,
  MAINTENANCE_CIRCLE_IDENTIFIER_FIELD,
  MAINTENANCE_CIRCLE_ONLINE_FIELD,
  type HilosMaintenanceCircleRemove,
  type HilosMaintenanceCircleRemoveTarget,
  type HilosMaintenanceCircleRow,
  type HilosMaintenanceContext,
} from '@hilos/core/admin/maintenance'

import {
  HilosActionError,
  HilosAdminPage,
  HilosEditNotice,
  HilosHiddenMark,
  HilosHideable,
  HilosModal,
  HilosTableCell,
  HilosViewportTable,
  LoadingButton,
  createHilosTrackedAction,
  mirrorHilosSignal,
} from '@hilos/angular/base'

/**
 * The verifier circle as a standard table, with dialogs that close only on the
 * server's answer.
 */
@Component({
  selector: 'hilos-maintenance-circle-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosActionError,
    HilosAdminPage,
    HilosEditNotice,
    HilosHiddenMark,
    HilosHideable,
    HilosModal,
    HilosTableCell,
    HilosViewportTable,
    LoadingButton,
  ],
  template: `
    <hilos-admin-page
      [page]="page"
      headKind="section"
      tabsLabel="Maintenance pages"
    >
      <hilos-viewport-table
        dataId="hilos-maintenance-circle-table"
        [controller]="circle().controller"
      >
        <ng-template [hilosTableCell]="fields.identifier" let-row>
          <span
            [attr.data-id]="'hilos-maintenance-circle-row-' + circleKey(row)"
          >
            <hilos-hideable [value]="row.identifier" />
          </span>
        </ng-template>
        <ng-template [hilosTableCell]="fields.online" let-row>
          <span
            [class]="row.online ? 'text-success' : 'text-body-secondary'"
            [attr.data-id]="'hilos-maintenance-circle-online-' + circleKey(row)"
            >{{ row.online ? circleCopy.online : circleCopy.offline }}</span
          >
        </ng-template>
        <ng-template hilosTableCell="actions" let-row>
          <button
            type="button"
            class="btn btn-sm btn-outline-danger"
            [title]="circleCopy.removeTitle"
            [attr.aria-label]="circleCopy.removeTitle"
            [attr.data-id]="'hilos-maintenance-circle-remove-' + circleKey(row)"
            (click)="remove().open(row.memberId)"
          >
            <i class="bi bi-trash" aria-hidden="true"></i>
          </button>
        </ng-template>
      </hilos-viewport-table>

      <hilos-modal
        [open]="circleAddOpen()"
        (openChange)="circleAddOpen.set($event)"
        [title]="circleCopy.addTitle"
        [busy]="circleAdd.busy()"
      >
        <hilos-action-error
          [action]="circleAdd"
          [detailsTitle]="circleCopy.addRefusalTitle"
        />
        <p class="mb-2 text-body-secondary">{{ circleCopy.addLead }}</p>
        <form
          id="hilos-maintenance-circle-add-form"
          (submit)="submitCircleAdd($event)"
        >
          <label class="form-label" for="hilos-maintenance-circle-add-field">{{
            circleCopy.addField
          }}</label>
          <input
            id="hilos-maintenance-circle-add-field"
            type="text"
            class="form-control"
            autocomplete="off"
            [placeholder]="circleCopy.addPlaceholder"
            [disabled]="circleAdd.busy()"
            data-id="hilos-maintenance-circle-add-field"
            data-autofocus
            [value]="circleAddIdentifier()"
            (input)="onCircleAddIdentifier($event)"
          />
        </form>
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="circleAdd.busy()"
            data-id="hilos-maintenance-circle-add-cancel"
            (click)="requestClose()"
          >
            Cancel
          </button>
          <button
            hilosLoadingButton
            class="btn-primary"
            type="submit"
            form="hilos-maintenance-circle-add-form"
            [loading]="circleAdd.busy()"
            [disabled]="circleAddIdentifier().trim() === ''"
            data-id="hilos-maintenance-circle-add-confirm"
          >
            {{ circleCopy.addConfirm }}
          </button>
        </ng-template>
      </hilos-modal>

      <hilos-modal
        [open]="circleRemoveOpen()"
        (openChange)="$event || remove().close()"
        [title]="circleCopy.removeTitle"
        [busy]="removeSaving()"
        initialFocus="dialog"
      >
        <hilos-action-error
          [action]="circleRemove()"
          [detailsTitle]="circleCopy.removeRefusalTitle"
        />
        @if (removeTarget(); as member) {
          <p class="mb-0">
            {{ circleCopy.removeAskBefore }}
            @if (isHiddenValue(member.identifier)) {
              <hilos-hidden-mark />
            } @else {
              <code>{{ member.identifier }}</code>
            }
            {{ circleCopy.removeAskAfter }}
          </p>
        }
        <p class="mb-0 mt-2 text-body-secondary">{{ circleCopy.removeNote }}</p>
        <hilos-edit-notice
          [kind]="removeNotice()?.kind ?? null"
          [text]="removeNotice()?.text ?? ''"
          dataId="hilos-maintenance-circle-remove-notice"
        />
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="removeSaving()"
            data-id="hilos-maintenance-circle-remove-cancel"
            (click)="requestClose()"
          >
            Cancel
          </button>
          <button
            hilosLoadingButton
            class="btn-danger"
            [loading]="removeSaving()"
            [disabled]="!removeAvailable()"
            data-id="hilos-maintenance-circle-remove-confirm"
            (click)="remove().submit(circleRemove().run)"
          >
            {{ circleCopy.removeConfirm }}
          </button>
        </ng-template>
      </hilos-modal>
    </hilos-admin-page>
  `,
})
export class HilosMaintenanceCirclePage {
  /** The project context: scope stores, the connection and the action lifecycle. */
  readonly context = input.required<HilosMaintenanceContext>()

  protected readonly page = HilosPages.MAINTENANCE_CIRCLE
  protected readonly isHiddenValue = isHiddenValue
  protected readonly circleCopy = HILOS_MAINTENANCE_CIRCLE_COPY
  protected readonly fields = {
    identifier: MAINTENANCE_CIRCLE_IDENTIFIER_FIELD,
    online: MAINTENANCE_CIRCLE_ONLINE_FIELD,
  } as const

  // The factory's default page is still Overview: Circle names its own address,
  // so the window, its requests and the row focus all go to this page.
  protected readonly circle = computed(() =>
    createHilosMaintenanceCircleTable(
      this.context(),
      { openAdd: () => this.openCircleAdd() },
      HilosPages.MAINTENANCE_CIRCLE,
    ),
  )
  private readonly actions = computed(() =>
    createHilosMaintenanceActions(this.context()),
  )
  // The add dialog. It closes on the server's word only: a refusal keeps it open
  // with what was typed, and the named row arrives over the live table.
  protected readonly circleAddOpen = signal(false)
  protected readonly circleAddIdentifier = signal('')
  protected readonly circleAdd = createHilosTrackedAction()

  protected readonly remove = computed(() =>
    createHilosMaintenanceCircleRemove(
      this.context(),
      this.circle(),
      this.actions(),
    ),
  )
  protected readonly circleRemoveOpen = signal(false)
  protected readonly removeTarget =
    signal<HilosMaintenanceCircleRemoveTarget | null>(null)
  protected readonly removeSaving = signal(false)
  protected readonly removeAvailable = signal(false)
  protected readonly removeNotice =
    signal<ReturnType<HilosMaintenanceCircleRemove['notice']['get']>>(null)
  protected readonly circleRemove = signal(createHilosTrackedAction())

  constructor() {
    effect((onCleanup) => {
      const circle = this.circle()
      const remove = this.remove()
      circle.start()
      remove.start()
      const stop = [
        mirrorHilosSignal(remove.openState, this.circleRemoveOpen),
        mirrorHilosSignal(remove.target, this.removeTarget),
        mirrorHilosSignal(remove.saving, this.removeSaving),
        mirrorHilosSignal(remove.submitAvailable, this.removeAvailable),
        mirrorHilosSignal(remove.notice, this.removeNotice),
        subscribeSignal(remove.target, (target) => {
          this.circleRemove.set(
            createHilosTrackedAction({
              isCurrent: () =>
                target !== null && remove.target.get() === target,
            }),
          )
        }),
      ]
      onCleanup(() => {
        remove.dispose()
        for (const release of stop) release()
        circle.dispose()
        this.circleAddOpen.set(false)
      })
    })
  }

  protected openCircleAdd(): void {
    this.circleAdd.clearError()
    this.circleAddIdentifier.set('')
    this.circleAddOpen.set(true)
  }

  protected onCircleAddIdentifier(event: Event): void {
    this.circleAddIdentifier.set((event.target as HTMLInputElement).value)
  }

  protected async submitCircleAdd(event: Event): Promise<void> {
    event.preventDefault()
    if (this.circleAdd.busy() || this.circleAddIdentifier().trim() === '') {
      return
    }
    if (
      await this.circleAdd.run(
        this.actions().sendMaintenanceCircleAdd(this.circleAddIdentifier()),
      )
    ) {
      this.circleAddOpen.set(false)
    }
  }

  /**
   * What tells a circle row apart in its data-ids: the address, or the membership
   * id while the address is hidden — every hidden row would share one otherwise.
   *
   * @param row The circle row.
   */
  protected circleKey(row: HilosMaintenanceCircleRow): string {
    return isHiddenValue(row.identifier)
      ? `member-${row.memberId}`
      : row.identifier
  }
}
