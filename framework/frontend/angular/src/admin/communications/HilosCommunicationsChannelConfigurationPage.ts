// HilosCommunicationsChannelConfigurationPage — the field table, editor and
// reset dialogs for one channel. The shared entity head and Overview controls
// remain on the other channel pages. Bootstrap classes only.
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  inject,
  input,
  signal,
} from '@angular/core'
import {
  HILOS_INTEGRATIONS_SECRET_POINTER_COPY,
  HilosPages,
  bindPageInstanceName,
  computedSignal,
  hilosRoutedPages,
  resolveMountedHilosPath,
  hilosRowEditIdle,
} from '@hilos/core/base'
import type { Hideable } from '@hilos/core/base'
import {
  createHilosChannelFields,
  createHilosChannelSummary,
  createHilosCommunicationsActions,
  createHilosChannelFieldEdit,
  hilosChannelDisplayValue,
} from '@hilos/core/admin/communications'
import type {
  HilosChannelFieldEditFields,
  HilosChannelFieldEditForm,
  ChannelValueSource,
  HilosChannelFieldRow,
  HilosChannelSummary,
  HilosCommunicationsContext,
} from '@hilos/core/admin/communications'

import {
  ConflictActions,
  ConflictHeader,
  HilosActionError,
  HilosActionReason,
  HilosAdminPage,
  HilosEditNotice,
  HilosHiddenMark,
  HilosHideable,
  HilosLink,
  HilosModal,
  HilosTableCell,
  HilosViewportTable,
  LoadingButton,
  HILOS_ROUTER,
  hilosSignal,
  mirrorHilosSignal,
  createHilosTrackedAction,
} from '@hilos/angular/base'
import { HilosCommunicationsChannelHead } from './HilosCommunicationsChannelHead.js'

/** Map a field type to the value input it edits with. */
function inputType(type: string | undefined): 'text' | 'number' | 'checkbox' {
  if (type === 'boolean') {
    return 'checkbox'
  }
  if (type === 'integer' || type === 'float') {
    return 'number'
  }

  return 'text'
}

/** The source badge label: where the effective value comes from. */
const SOURCE_LABEL: Record<ChannelValueSource, string> = {
  settings: 'Override',
  env: 'From env',
  default: 'Default',
}

/** The framework channel Configuration tab: fields, edits and resets. */
@Component({
  selector: 'hilos-communications-channel-configuration-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosAdminPage,
    HilosCommunicationsChannelHead,
    HilosModal,
    HilosActionError,
    HilosActionReason,
    HilosEditNotice,
    HilosHiddenMark,
    HilosHideable,
    HilosLink,
    HilosTableCell,
    HilosViewportTable,
    LoadingButton,
    ConflictActions,
    ConflictHeader,
  ],
  template: `
    <hilos-admin-page [page]="page" headKind="entity" tabsLabel="Channel pages">
      <ng-template #headVisual>
        <hilos-communications-channel-head
          [summary]="summary()"
          part="visual"
        />
      </ng-template>
      <ng-template #headBadges>
        <hilos-communications-channel-head
          [summary]="summary()"
          part="badges"
        />
      </ng-template>
      <ng-template #headDescription>
        <hilos-communications-channel-head
          [summary]="summary()"
          part="description"
        />
      </ng-template>
      <hilos-viewport-table [controller]="fields().controller">
        <ng-template hilosTableCell="field" let-row>
          <div class="fw-semibold">{{ row.label }}</div>
          <code class="small text-body-secondary">{{ row.field }}</code>
        </ng-template>
        <ng-template hilosTableCell="value" let-row>
          @if (row.secret) {
            <span class="text-body-secondary fst-italic">
              {{ row.valueSource === 'env' ? 'Set in env' : 'Not set' }}
            </span>
            {{ ' ' }}
            <span class="small text-body-secondary">{{
              secretPointerCopy.field
            }}</span>
          } @else {
            <hilos-hideable [value]="row.value">
              <ng-template let-value>
                <span>{{ displayValue(value) }}</span>
              </ng-template>
            </hilos-hideable>
          }
        </ng-template>
        <ng-template hilosTableCell="valueSource" let-row>
          <span class="badge text-bg-secondary-subtle text-secondary-emphasis">
            {{ sourceLabel(row) }}
          </span>
        </ng-template>
        <ng-template hilosTableCell="actions" let-row>
          @if (row.secret) {
            @if (integrationsSecretsPath(); as path) {
              <a
                hilosLink
                [hilosLink]="path"
                class="btn btn-sm btn-outline-secondary text-nowrap"
                [attr.data-id]="'hilos-channel-field-integrations-' + row.field"
              >
                <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>
                Integrations
              </a>
            }
          } @else if (row.editable) {
            <button
              type="button"
              class="btn btn-sm btn-outline-primary"
              title="Edit"
              aria-label="Edit"
              [attr.data-id]="'hilos-channel-field-edit-' + row.field"
              (click)="openEdit(row)"
            >
              <i class="bi bi-pencil" aria-hidden="true"></i>
            </button>
            <button
              hilosActionReason
              [reason]="resetReason(row)"
              data-id="hilos-action-reason"
            ></button>
            <button
              type="button"
              class="btn btn-sm btn-outline-secondary"
              title="Reset to default"
              aria-label="Reset to default"
              [disabled]="!canReset(row)"
              [attr.data-id]="'hilos-channel-field-reset-' + row.field"
              (click)="openReset(row)"
            >
              <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
            </button>
          }
        </ng-template>
      </hilos-viewport-table>

      <hilos-modal
        [open]="editOpen()"
        (openChange)="$event ? undefined : closeEdit()"
        [confirmOnClose]="live().dirty"
        [busy]="editSaving()"
      >
        <h5
          hilosConflictHeader
          modalHeader
          [title]="editTitle()"
          [conflict]="live().conflict"
        ></h5>
        <hilos-action-error [action]="edit" detailsTitle="Couldn't save" />
        @if (editRow(); as row) {
          <form (submit)="submitEdit($event)">
            @if (editHidden()) {
              <div class="form-label">{{ row.label }}</div>
              <hilos-hidden-mark />
            } @else if (editInputType() === 'checkbox') {
              <div class="form-check form-switch">
                <input
                  id="hilos-channel-edit-value"
                  type="checkbox"
                  class="form-check-input"
                  role="switch"
                  data-id="hilos-channel-edit-value"
                  data-autofocus
                  [checked]="editValue() === '1'"
                  (change)="onValueCheckbox($event)"
                />
                <label class="form-check-label" for="hilos-channel-edit-value">
                  {{ row.label }}
                </label>
              </div>
            } @else {
              <label class="form-label" for="hilos-channel-edit-value">{{
                row.label
              }}</label>
              <input
                id="hilos-channel-edit-value"
                [type]="editInputType()"
                [attr.step]="editStep()"
                class="form-control"
                data-id="hilos-channel-edit-value"
                data-autofocus
                [value]="editValue()"
                (input)="onValueInput($event)"
              />
            }
            <hilos-edit-notice
              [kind]="editNotice()"
              [text]="editNoticeText()"
              dataId="hilos-channel-edit-notice"
            />
          </form>
        }
        <ng-template #modalActions let-requestClose="requestClose">
          <div
            hilosConflictActions
            [conflict]="live().conflict"
            [disableSave]="!saveAvailable()"
            [saveLabel]="editSaveLabel()"
            (save)="submitEdit()"
            (acceptMine)="acceptMine()"
            (acceptTheirs)="acceptTheirs()"
          >
            <ng-template #cancelButton>
              <button
                type="button"
                class="btn btn-secondary"
                [disabled]="editSaving()"
                (click)="requestClose()"
              >
                Cancel
              </button>
            </ng-template>
            <ng-template
              #saveButton
              let-disabled="disabled"
              let-onSave="onSave"
            >
              <button
                hilosLoadingButton
                class="btn-primary"
                [loading]="edit.busy()"
                [disabled]="disabled"
                data-id="hilos-channel-edit-save"
                (click)="onSave()"
              >
                {{ editSaveLabel() }}
              </button>
            </ng-template>
          </div>
        </ng-template>
      </hilos-modal>

      <hilos-modal
        [open]="resetOpen()"
        (openChange)="$event ? resetOpen.set(true) : closeReset()"
        [title]="resetTitle()"
        [busy]="reset.busy()"
        initialFocus="dialog"
      >
        <hilos-action-error
          [action]="reset"
          detailsTitle="Couldn't reset the field"
        />
        @if (resetShown(); as row) {
          <dl class="row mb-0">
            <dt class="col-4">Now</dt>
            <dd class="col-8" data-id="hilos-channel-reset-now">
              <hilos-hideable [value]="row.value">
                <ng-template let-value>{{ displayValue(value) }}</ng-template>
              </hilos-hideable>
            </dd>
            <dt class="col-4">Back to</dt>
            <dd class="col-8 text-break" data-id="hilos-channel-reset-default">
              <hilos-hideable [value]="row.defaultValue">
                <ng-template let-value>{{ displayValue(value) }}</ng-template>
              </hilos-hideable>
              <span
                class="badge text-bg-secondary-subtle text-secondary-emphasis ms-2"
              >
                {{ defaultSourceLabel(row.defaultValueSource) }}
              </span>
            </dd>
          </dl>
        }
        @if (resetGone()) {
          <p
            class="mb-0 mt-2 text-body-secondary"
            data-id="hilos-channel-reset-gone"
          >
            Already reset elsewhere.
          </p>
        }
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="reset.busy()"
            (click)="requestClose()"
          >
            Cancel
          </button>
          <button
            hilosLoadingButton
            class="btn-danger"
            [loading]="reset.busy()"
            [disabled]="resetGone()"
            data-id="hilos-channel-reset-confirm"
            (click)="submitReset()"
          >
            Reset
          </button>
        </ng-template>
      </hilos-modal>
    </hilos-admin-page>
  `,
})
export class HilosCommunicationsChannelConfigurationPage {
  /** The project context: connection, scope stores, and the action lifecycle. */
  readonly context = input.required<HilosCommunicationsContext>()

  protected readonly page = HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION

  protected readonly secretPointerCopy = HILOS_INTEGRATIONS_SECRET_POINTER_COPY

  private readonly router = inject(HILOS_ROUTER, { optional: true })
  private readonly routedPages = hilosSignal(hilosRoutedPages)
  protected readonly integrationsSecretsPath = computed(() =>
    this.router
      ? resolveMountedHilosPath(
          this.router.resolvePath,
          this.routedPages(),
          HilosPages.INTEGRATIONS_SECRETS,
        )
      : undefined,
  )

  // The route channel, as a core signal the fields table follows: navigating to
  // another channel sets the table's channel filter again and asks for its window.
  private readonly channelSignal = computedSignal(() => {
    if (!this.router) {
      throw new Error(
        'HilosCommunicationsChannelConfigurationPage requires a provided router: { provide: HILOS_ROUTER, useValue: router }.',
      )
    }

    return (
      (this.router.currentRoute.get().params['channelId'] as
        string | undefined) ?? ''
    )
  })
  protected readonly summary = signal<HilosChannelSummary | null>(null)

  protected readonly fields = computed(() =>
    createHilosChannelFields(
      this.context(),
      this.channelSignal,
      HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION,
    ),
  )
  private readonly actions = computed(() =>
    createHilosCommunicationsActions(this.context()),
  )

  // Showing the backend's own phrase on a rejected write is the driver's default
  // since HIL-779; this page used to be the one screen that asked for it.
  protected readonly edit = createHilosTrackedAction()

  // Edit dialog: one field's override value, as the core window has it; this
  // view binds the input through mirrors of the session's signals.
  protected readonly editor = computed(() =>
    createHilosChannelFieldEdit(this.fields().controller, this.actions()),
  )
  protected readonly editOpen = signal(false)
  protected readonly editRow = signal<HilosChannelFieldRow | null>(null)
  protected readonly editForm = signal<HilosChannelFieldEditForm>({
    hidden: false,
    text: '',
  })
  protected readonly live = signal(
    hilosRowEditIdle<HilosChannelFieldEditFields>({ value: null }),
  )
  protected readonly editNoticeText = signal('')
  protected readonly editSaveLabel = signal('Save')
  protected readonly saveAvailable = signal(false)
  protected readonly editSaving = signal(false)
  protected readonly editHidden = computed(() => this.editForm().hidden)
  protected readonly editValue = computed(() => this.editForm().text)
  // The live row the open reset dialog is about: the row the table holds in
  // focus, which the server follows wherever it goes; undefined once the row is
  // gone. Mirrored the way the viewport table mirrors its rows.
  protected readonly liveRow = signal<HilosChannelFieldRow | undefined>(
    undefined,
  )
  protected readonly editInputType = computed(() =>
    inputType(this.editRow()?.type),
  )
  protected readonly editStep = computed(() =>
    this.editRow()?.type === 'float' ? 'any' : undefined,
  )
  protected readonly editTitle = computed(() => {
    const row = this.editRow()

    return row ? `Edit · ${row.label}` : 'Edit field'
  })
  protected readonly editNotice = computed(
    () => this.live().notice?.kind ?? null,
  )

  // Reset dialog: back to env/default, only on confirm. It reads the same live
  // row the edit dialog does — one dialog is open at a time, and the focus is one.
  protected readonly resetOpen = signal(false)
  protected readonly resetRow = signal<HilosChannelFieldRow | null>(null)
  protected readonly reset = createHilosTrackedAction()
  protected readonly resetShown = computed(
    () => this.liveRow() ?? this.resetRow(),
  )
  protected readonly resetGone = computed(() => {
    const row = this.liveRow()

    return row === undefined || row.valueSource !== 'settings'
  })
  protected canReset(row: HilosChannelFieldRow): boolean {
    return row.valueSource === 'settings'
  }
  protected resetReason(row: HilosChannelFieldRow): Hideable<string | null> {
    return this.canReset(row) ? null : row.resetDisabledReason
  }
  protected readonly resetTitle = computed(() => {
    const row = this.resetRow()

    return row ? `Reset · ${row.label}` : 'Reset field'
  })

  constructor() {
    // Bind the fields table to the connection and request its window once the
    // context input is bound; unbind on destroy / swap. Mirror the row in focus
    // the same way the viewport table mirrors its rows: the controller arrives
    // through a computed, so hilosSignal cannot take it at field init.
    effect((onCleanup) => {
      const fields = this.fields()
      const editor = this.editor()
      const context = this.context()
      const channelSummary = createHilosChannelSummary(context)
      const currentSummary = computedSignal(() => {
        const page = context.scopes.page()?.key
        if (
          page !== HilosPages.COMMUNICATIONS_CHANNEL &&
          page !== HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION &&
          page !== HilosPages.COMMUNICATIONS_DELIVERIES
        ) {
          return null
        }

        const summary = channelSummary.get()

        return summary?.channel === this.channelSignal.get() ? summary : null
      })
      const unbindName = bindPageInstanceName(
        context.scopes,
        HilosPages.COMMUNICATIONS_CHANNEL,
        computedSignal(() => currentSummary.get()?.label),
      )
      fields.start()
      editor.start()
      const off = [
        mirrorHilosSignal(currentSummary, this.summary),
        mirrorHilosSignal(fields.controller.focusedRow, this.liveRow),
        mirrorHilosSignal(editor.opened, this.editOpen),
        mirrorHilosSignal(editor.row, this.editRow),
        mirrorHilosSignal(editor.form, this.editForm),
        mirrorHilosSignal(editor.state, this.live),
        mirrorHilosSignal(editor.noticeText, this.editNoticeText),
        mirrorHilosSignal(editor.saveLabel, this.editSaveLabel),
        mirrorHilosSignal(editor.saveAvailable, this.saveAvailable),
        mirrorHilosSignal(editor.saving, this.editSaving),
      ]
      onCleanup(() => {
        unbindName()
        for (const stop of off) stop()
        editor.dispose()
        fields.dispose()
      })
    })
  }

  protected openEdit(row: HilosChannelFieldRow): void {
    // The window takes the row into focus, so the dialog edits the latest
    // committed row and follows it from here; a row that is gone declines to open.
    this.edit.clearError()
    this.editor().open(row.key)
  }

  protected closeEdit(): void {
    this.editor().close()
  }

  protected acceptMine(): void {
    this.editor().keepMine()
  }

  protected acceptTheirs(): void {
    this.editor().takeTheirs()
  }

  // Save and Enter go through the window's one door: it refuses, closes an
  // unchanged draft, or dispatches the tracked action and closes on its
  // `::success` reply; a failure stays open with the entered value.
  protected submitEdit(event?: Event): void {
    event?.preventDefault()
    void this.editor().save(this.edit.run)
  }

  protected openReset(row: HilosChannelFieldRow): void {
    // Flush pending and take the row into focus; a row already removed by someone
    // else does not open a reset.
    const fresh = this.fields().controller.focusRow(row.key)
    if (!fresh) {
      return
    }
    this.reset.clearError()
    this.resetRow.set(fresh)
    this.resetOpen.set(true)
  }

  protected closeReset(): void {
    this.resetOpen.set(false)
    this.fields().controller.releaseFocus()
  }

  protected async submitReset(): Promise<void> {
    const row = this.resetRow()
    if (!row || this.reset.busy() || this.resetGone()) {
      return
    }
    if (
      await this.reset.run(
        this.actions().sendChannelReset(row.channel, row.field),
      )
    ) {
      this.closeReset()
    }
  }

  protected onValueCheckbox(event: Event): void {
    this.editor().patchForm({
      text: (event.target as HTMLInputElement).checked ? '1' : '0',
    })
  }

  protected onValueInput(event: Event): void {
    this.editor().patchForm({ text: (event.target as HTMLInputElement).value })
  }

  /**
   * The words for where a field's value comes from, read through a typed method
   * because the row a projected template hands over carries no type of its own.
   *
   * @param row The field row.
   * @returns The source label.
   */
  protected sourceLabel(row: HilosChannelFieldRow): string {
    return SOURCE_LABEL[row.valueSource]
  }

  /** The words for where the field's fallback comes from. */
  protected defaultSourceLabel(source: 'env' | 'default'): string {
    return SOURCE_LABEL[source]
  }

  /**
   * Human-readable effective value of a non-secret field that is not hidden.
   *
   * @param value The field's effective value.
   * @returns The text the screen shows for it.
   */
  protected displayValue(value: boolean | number | string | null): string {
    return hilosChannelDisplayValue(value)
  }
}
