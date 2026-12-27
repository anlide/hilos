// HilosSettingsPage — the framework Hilos settings page (HilosPages.SETTINGS):
// the cataloged settings table inside the admin shell. Every row is a catalog key
// merged with its persisted override, so the key set is fixed — there is no free
// "add a setting" (data-model.md, "Cataloged tables"). A row's own actions are the
// only mutations: set a custom value on an on-default key (add-by-key), edit or
// reset an override, or delete an orphan. The ↺ beside the pencil resets
// through a confirm dialog built like the orphan delete — never in one click. The table, the frame it declares (its
// columns, search, and empty words), the row view-model, and the add/update/delete
// round-trips are the core headless's (createHilosSettingsTable /
// createHilosSettingsActions); this view owns only the markup, so a project mounts
// it by passing its HilosSettingsContext and declares the catalog on its backend.
// The edit dialog merges against the live row through the shared row-edit helper
// (rowEdit.ts, conflict-resolution.md) and says what happened elsewhere on one
// line of room held in advance (HilosEditNotice).
// Authoritative-backend: a submit dispatches a tracked action and the dialog
// closes on its `::success` reply (createHilosTrackedAction, step 7.4); a failure
// surfaces as a toast and leaves the dialog open with the entered value
// (toasts.md). Bootstrap classes only (styling-rules.md).
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  inject,
  input,
  signal,
  untracked,
  type Signal,
} from '@angular/core'
import {
  HilosPages,
  hilosRowEditIdle,
  type HilosRowDeleteNotice,
} from '@hilos/core/base'
import type { Hideable } from '@hilos/core/base'
import {
  createHilosSettingDelete,
  createHilosSettingEdit,
  createHilosSettingReset,
  createHilosSettingsActions,
  createHilosSettingsTable,
  hasCustomValue,
  isOrphanSetting,
} from '@hilos/core/admin/settings'
import type {
  HilosSettingEditFields,
  HilosSettingEditForm,
  HilosSettingRow,
  HilosSettingsContext,
} from '@hilos/core/admin/settings'

import {
  ConflictActions,
  ConflictHeader,
  HILOS_ROUTER,
  HilosActionError,
  HilosActionReason,
  HilosAdminPage,
  HilosEditNotice,
  HilosModal,
  HilosTableCell,
  HilosViewportTable,
  LoadingButton,
  mirrorHilosSignal,
  createHilosTrackedAction,
} from '@hilos/angular/base'
import { HilosSettingValueCell } from './HilosSettingValueCell.js'

/** Map a setting type to the value input it edits with. */
function inputType(type: string | undefined): 'text' | 'number' | 'checkbox' {
  if (type === 'boolean') {
    return 'checkbox'
  }
  if (type === 'integer' || type === 'float') {
    return 'number'
  }

  return 'text'
}

function inputStep(type: string | undefined): 'any' | undefined {
  return type === 'float' ? 'any' : undefined
}

/** The framework settings admin page: the cataloged table with edit / reset / delete dialogs. */
@Component({
  selector: 'hilos-settings-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosAdminPage,
    HilosTableCell,
    HilosViewportTable,
    HilosModal,
    HilosActionError,
    HilosActionReason,
    HilosEditNotice,
    LoadingButton,
    HilosSettingValueCell,
    ConflictActions,
    ConflictHeader,
  ],
  template: `
    <hilos-admin-page [page]="page" headKind="section">
      <hilos-viewport-table [controller]="settings().controller">
        <ng-template hilosTableCell="key" let-row>
          <code class="text-break">{{ row.key }}</code>
        </ng-template>
        <ng-template hilosTableCell="value" let-row>
          <hilos-setting-value-cell
            [value]="row.value"
            [type]="row.type"
            [valueSource]="row.valueSource"
            [defaultReferenceKey]="row.defaultReferenceKey"
            [wrap]="true"
          />
        </ng-template>
        <ng-template hilosTableCell="actions" let-row>
          <button
            type="button"
            class="btn btn-sm btn-outline-primary"
            [title]="
              hasCustom(row) || isOrphan(row) ? 'Edit' : 'Set custom value'
            "
            [attr.aria-label]="
              hasCustom(row) || isOrphan(row) ? 'Edit' : 'Set custom value'
            "
            [attr.data-id]="'hilos-settings-edit-' + row.key"
            (click)="openEdit(row)"
          >
            <i
              [class]="
                hasCustom(row) || isOrphan(row)
                  ? 'bi bi-pencil'
                  : 'bi bi-plus-lg'
              "
              aria-hidden="true"
            ></i>
          </button>
          @if (!isOrphan(row)) {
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
              [disabled]="!hasCustom(row)"
              [attr.data-id]="'hilos-settings-reset-' + row.key"
              (click)="openReset(row)"
            >
              <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
            </button>
          }
          @if (isOrphan(row)) {
            <button
              type="button"
              class="btn btn-sm btn-outline-danger"
              title="Delete orphan setting"
              aria-label="Delete orphan setting"
              [attr.data-id]="'hilos-settings-delete-' + row.key"
              (click)="openDelete(row)"
            >
              <i class="bi bi-trash" aria-hidden="true"></i>
            </button>
          }
        </ng-template>
      </hilos-viewport-table>

      <hilos-modal
        [open]="editOpen()"
        (openChange)="$event ? undefined : closeEdit()"
        [confirmOnClose]="editDirty()"
        [busy]="editSaving()"
      >
        <div modalHeader class="d-flex align-items-center gap-2 flex-grow-1">
          <h5
            hilosConflictHeader
            class="text-break"
            [title]="editTitle()"
            [conflict]="live().conflict"
          ></h5>
          @if (editRow()?.type) {
            <span
              class="font-monospace small px-1 border rounded bg-body-tertiary text-body-secondary flex-shrink-0 ms-auto"
              data-id="hilos-settings-edit-type"
              >{{ editRow()?.type }}</span
            >
          }
        </div>
        <div id="hilos-settings-edit-error">
          <hilos-action-error [action]="edit" detailsTitle="Couldn't save" />
        </div>
        @if (editRow(); as row) {
          <form (submit)="submitEdit($event)">
            @if (isOrphan(row)) {
              <div class="mb-3">
                <span
                  class="badge rounded-pill bg-warning-subtle text-warning-emphasis border border-warning-subtle flex-shrink-0"
                  title="This key is not in the project catalog"
                  data-id="hilos-settings-edit-orphan"
                  >not in catalog</span
                >
              </div>
            }
            @if (editHidden()) {
              <div class="mb-3">
                <span class="form-label d-block">{{ row.key }}</span>
                <hilos-setting-value-cell
                  [value]="row.value"
                  [type]="row.type"
                  [valueSource]="row.valueSource"
                  [defaultReferenceKey]="row.defaultReferenceKey"
                />
              </div>
            } @else {
              @if (!isOrphan(row)) {
                <div class="mb-3">
                  <span class="form-label d-block">Catalog default</span>
                  <hilos-setting-value-cell
                    [value]="row.defaultValue"
                    [type]="row.type"
                    [valueSource]="row.valueSource"
                    [defaultReferenceKey]="row.defaultReferenceKey"
                  />
                </div>
                <div class="form-check form-switch mb-3">
                  <input
                    id="hilos-settings-edit-custom"
                    type="checkbox"
                    class="form-check-input"
                    data-id="hilos-settings-edit-custom"
                    [checked]="editUseCustom()"
                    (change)="onUseCustom($event)"
                  />
                  <label
                    class="form-check-label"
                    for="hilos-settings-edit-custom"
                  >
                    Custom value
                  </label>
                </div>
              }
              <div class="mb-0" [class.opacity-50]="!editUseCustom()">
                @if (editValueOptions().length > 0) {
                  <label class="form-label" for="hilos-settings-edit-value">{{
                    row.key
                  }}</label>
                  <select
                    id="hilos-settings-edit-value"
                    class="form-select"
                    data-id="hilos-settings-edit-value"
                    data-autofocus
                    [disabled]="!editUseCustom()"
                    [class.is-invalid]="editValueInvalid()"
                    [attr.aria-invalid]="editValueInvalid() ? 'true' : null"
                    [attr.aria-describedby]="
                      editValueInvalid() ? 'hilos-settings-edit-error' : null
                    "
                    (change)="onValueSelect($event)"
                    (keydown.enter)="onValueSelectEnter($event)"
                  >
                    @if (editValueOutsideOptions()) {
                      <option
                        [value]="editValue()"
                        [selected]="editValueOutsideOptions()"
                        disabled
                      >
                        {{ editValue() }}
                      </option>
                    }
                    @for (option of editValueOptions(); track option.value) {
                      <option
                        [value]="option.value"
                        [selected]="option.value === editValue()"
                      >
                        {{ option.label }}
                      </option>
                    }
                  </select>
                } @else if (editInputType() === 'checkbox') {
                  <div class="form-check">
                    <input
                      id="hilos-settings-edit-value"
                      type="checkbox"
                      class="form-check-input"
                      data-id="hilos-settings-edit-value"
                      data-autofocus
                      [disabled]="!editUseCustom()"
                      [class.is-invalid]="editValueInvalid()"
                      [attr.aria-invalid]="editValueInvalid() ? 'true' : null"
                      [attr.aria-describedby]="
                        editValueInvalid() ? 'hilos-settings-edit-error' : null
                      "
                      [checked]="editValue() === '1'"
                      (change)="onValueCheckbox($event)"
                    />
                    <label
                      class="form-check-label"
                      for="hilos-settings-edit-value"
                    >
                      Enabled
                    </label>
                  </div>
                } @else {
                  <label class="form-label" for="hilos-settings-edit-value">{{
                    row.key
                  }}</label>
                  <input
                    id="hilos-settings-edit-value"
                    [type]="editInputType()"
                    [attr.step]="editStep()"
                    class="form-control"
                    data-id="hilos-settings-edit-value"
                    data-autofocus
                    [disabled]="!editUseCustom()"
                    [class.is-invalid]="editValueInvalid()"
                    [attr.aria-invalid]="editValueInvalid() ? 'true' : null"
                    [attr.aria-describedby]="
                      editValueInvalid() ? 'hilos-settings-edit-error' : null
                    "
                    [value]="editValue()"
                    (input)="onValueInput($event)"
                  />
                }
              </div>
            }
            <hilos-edit-notice
              [kind]="editNotice()"
              [text]="editNoticeText()"
              dataId="hilos-settings-edit-notice"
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
                data-id="hilos-settings-edit-cancel"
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
                data-id="hilos-settings-edit-save"
                (click)="onSave()"
              >
                {{ editSaveLabel() }}
              </button>
            </ng-template>
          </div>
        </ng-template>
      </hilos-modal>

      <hilos-modal
        [open]="deleteOpen()"
        (openChange)="!$event && closeDelete()"
        [title]="deleteTitle()"
        [busy]="deleteSaving()"
        initialFocus="dialog"
      >
        <hilos-action-error
          [action]="deleteAction()"
          detailsTitle="Couldn't delete the setting"
        />
        <p class="mb-0 text-body-secondary">
          This removes the orphan row from the database. Orphan keys are not in
          the catalog.
        </p>
        @if (deleteRow(); as row) {
          <p class="mb-0 mt-2">
            <code class="text-break">{{ row.key }}</code>
          </p>
        }
        <hilos-edit-notice
          [kind]="deleteNotice()?.kind ?? null"
          [text]="deleteNotice()?.text ?? ''"
          dataId="hilos-settings-delete-gone"
        />
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="deleteSaving()"
            (click)="requestClose()"
          >
            Cancel
          </button>
          <button
            hilosLoadingButton
            class="btn-danger"
            [loading]="deleteSaving()"
            [disabled]="!deleteAvailable()"
            data-id="hilos-settings-delete-confirm"
            (click)="submitDelete()"
          >
            Delete
          </button>
        </ng-template>
      </hilos-modal>

      <hilos-modal
        [open]="resetOpen()"
        (openChange)="!$event && closeReset()"
        [title]="resetTitle()"
        [busy]="resetSaving()"
        initialFocus="dialog"
      >
        <hilos-action-error
          [action]="resetAction()"
          detailsTitle="Couldn't reset the setting"
        />
        @if (resetShown(); as row) {
          <dl class="row mb-0">
            <dt class="col-4">Now</dt>
            <dd class="col-8" data-id="hilos-settings-reset-now">
              <hilos-setting-value-cell
                [value]="row.value"
                [type]="row.type"
                [valueSource]="row.valueSource"
                [defaultReferenceKey]="row.defaultReferenceKey"
              />
            </dd>
            <dt class="col-4">Back to</dt>
            <dd class="col-8" data-id="hilos-settings-reset-default">
              <hilos-setting-value-cell
                [value]="row.defaultValue"
                [type]="row.type"
                [valueSource]="
                  row.defaultReferenceKey !== null ? 'reference' : 'default'
                "
                [defaultReferenceKey]="row.defaultReferenceKey"
              />
            </dd>
          </dl>
        }
        <hilos-edit-notice
          [kind]="resetNotice()?.kind ?? null"
          [text]="resetNotice()?.text ?? ''"
          dataId="hilos-settings-reset-gone"
        />
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="resetSaving()"
            (click)="requestClose()"
          >
            Cancel
          </button>
          <button
            hilosLoadingButton
            class="btn-danger"
            [loading]="resetSaving()"
            [disabled]="!resetAvailable()"
            data-id="hilos-settings-reset-confirm"
            (click)="submitReset()"
          >
            Reset
          </button>
        </ng-template>
      </hilos-modal>
    </hilos-admin-page>
  `,
})
export class HilosSettingsPage {
  /** The project context: scope stores and the action lifecycle. */
  readonly context = input.required<HilosSettingsContext>()

  protected readonly page = HilosPages.SETTINGS
  protected readonly hasCustom = hasCustomValue
  protected readonly isOrphan = isOrphanSetting

  protected resetReason(row: HilosSettingRow): Hideable<string | null> {
    return this.hasCustom(row) ? null : row.resetDisabledReason
  }

  private readonly router = inject(HILOS_ROUTER, { optional: true })

  protected readonly settings = computed(() =>
    createHilosSettingsTable(this.context(), this.router ?? undefined),
  )
  private readonly actions = computed(() =>
    createHilosSettingsActions(this.context()),
  )

  // Edit dialog: one row's custom value (or a reset back to the catalog
  // default), as the core window has it; this view binds the switch and the text
  // through mirrors of the session's signals.
  protected readonly editor = computed(() =>
    createHilosSettingEdit(this.settings().controller, this.actions()),
  )
  protected readonly editOpen = signal(false)
  protected readonly editRow = signal<HilosSettingRow | null>(null)
  protected readonly editForm = signal<HilosSettingEditForm>({
    hidden: false,
    useCustom: false,
    text: '',
  })
  protected readonly live = signal(
    hilosRowEditIdle<HilosSettingEditFields>({ overrideValue: null }),
  )
  protected readonly editNoticeText = signal('')
  protected readonly editSaveLabel = signal('Save')
  protected readonly saveAvailable = signal(false)
  protected readonly editSaving = signal(false)
  protected readonly edit = createHilosTrackedAction()

  private readonly deleter = computed(() =>
    createHilosSettingDelete(
      this.context(),
      this.settings().controller,
      this.actions(),
    ),
  )
  protected readonly deleteOpen = signal(false)
  protected readonly deleteRow = signal<HilosSettingRow | null>(null)
  protected readonly deleteSaving = signal(false)
  protected readonly deleteAvailable = signal(false)
  protected readonly deleteNotice = signal<HilosRowDeleteNotice | null>(null)
  protected readonly deleteAction = signal(createHilosTrackedAction())

  private readonly resetter = computed(() =>
    createHilosSettingReset(
      this.context(),
      this.settings().controller,
      this.actions(),
    ),
  )
  protected readonly resetOpen = signal(false)
  protected readonly resetRow = signal<HilosSettingRow | null>(null)
  protected readonly resetShown = signal<HilosSettingRow | null>(null)
  protected readonly resetSaving = signal(false)
  protected readonly resetAvailable = signal(false)
  protected readonly resetNotice = signal<HilosRowDeleteNotice | null>(null)
  protected readonly resetAction = signal(createHilosTrackedAction())

  protected readonly editInputType = computed(() =>
    inputType(this.editRow()?.type),
  )
  protected readonly editStep = computed(() => inputStep(this.editRow()?.type))
  protected readonly editValueOptions: Signal<
    NonNullable<HilosSettingRow['valueOptions']>
  > = computed(() => this.editRow()?.valueOptions ?? [])
  protected readonly editValueOutsideOptions = computed(
    () =>
      !this.editValueOptions().some(
        (option) => option.value === this.editValue(),
      ),
  )
  protected readonly editHidden = computed(() => this.editForm().hidden)
  protected readonly editUseCustom = computed(() => this.editForm().useCustom)
  protected readonly editValue = computed(() => this.editForm().text)
  protected readonly editValueInvalid = computed(
    () =>
      !this.editHidden() &&
      this.editUseCustom() &&
      this.edit.failure()?.outcome === 'fail',
  )
  protected readonly editDirty = computed(() => this.live().dirty)
  protected readonly editNotice = computed(
    () => this.live().notice?.kind ?? null,
  )
  protected readonly editTitle = computed(() => {
    const row = this.editRow()

    return row ? `Edit · ${row.key}` : 'Edit setting'
  })
  protected readonly deleteTitle = computed(() => {
    const row = this.deleteRow()

    return row ? `Delete · ${row.key}` : 'Delete setting'
  })
  protected readonly resetTitle = computed(() => {
    const row = this.resetRow()

    return row ? `Reset · ${row.key}` : 'Reset setting'
  })

  constructor() {
    // Bind the server-windowed table to the connection and request the first
    // window once the context input is bound; unbind on destroy or context swap.
    effect((onCleanup) => {
      const settings = this.settings()
      const editor = this.editor()
      const deleter = this.deleter()
      const resetter = this.resetter()
      settings.start()
      editor.start()
      deleter.start()
      resetter.start()
      const off = [
        mirrorHilosSignal(editor.opened, this.editOpen),
        mirrorHilosSignal(editor.row, this.editRow),
        mirrorHilosSignal(editor.form, this.editForm),
        mirrorHilosSignal(editor.state, this.live),
        mirrorHilosSignal(editor.noticeText, this.editNoticeText),
        mirrorHilosSignal(editor.saveLabel, this.editSaveLabel),
        mirrorHilosSignal(editor.saveAvailable, this.saveAvailable),
        mirrorHilosSignal(editor.saving, this.editSaving),
        mirrorHilosSignal(deleter.openState, this.deleteOpen),
        mirrorHilosSignal(deleter.target, this.deleteRow),
        mirrorHilosSignal(deleter.saving, this.deleteSaving),
        mirrorHilosSignal(deleter.submitAvailable, this.deleteAvailable),
        mirrorHilosSignal(deleter.notice, this.deleteNotice),
        mirrorHilosSignal(resetter.openState, this.resetOpen),
        mirrorHilosSignal(resetter.target, this.resetRow),
        mirrorHilosSignal(resetter.shown, this.resetShown),
        mirrorHilosSignal(resetter.saving, this.resetSaving),
        mirrorHilosSignal(resetter.submitAvailable, this.resetAvailable),
        mirrorHilosSignal(resetter.notice, this.resetNotice),
      ]
      onCleanup(() => {
        for (const stop of off) stop()
        editor.dispose()
        deleter.dispose()
        resetter.dispose()
        settings.dispose()
      })
    })
    effect(() => {
      this.editHidden()
      this.editUseCustom()
      this.editValue()
      untracked(() => this.edit.clearError())
    })
  }

  private windowSaving(): boolean {
    return (
      this.editor().saving.get() ||
      this.deleter().saving.get() ||
      this.resetter().saving.get()
    )
  }

  protected openEdit(row: HilosSettingRow): void {
    if (this.windowSaving()) return
    this.deleter().close()
    this.resetter().close()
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

  protected openDelete(row: HilosSettingRow): void {
    if (this.windowSaving()) return
    this.editor().close()
    this.resetter().close()
    // Each opening owns its refusal and its in-flight action.
    const window = this.deleter()
    if (window.open(row.key)) {
      const action = createHilosTrackedAction({
        isCurrent: () =>
          this.deleteAction() === action && window.openState.get(),
      })
      this.deleteAction.set(action)
    }
  }

  protected closeDelete(): void {
    this.deleter().close()
  }

  protected submitDelete(): void {
    void this.deleter().submit(this.deleteAction().run)
  }

  protected openReset(row: HilosSettingRow): void {
    if (this.windowSaving()) return
    this.editor().close()
    this.deleter().close()
    const window = this.resetter()
    if (window.open(row.key)) {
      const action = createHilosTrackedAction({
        isCurrent: () =>
          this.resetAction() === action && window.openState.get(),
      })
      this.resetAction.set(action)
    }
  }

  protected closeReset(): void {
    this.resetter().close()
  }

  protected submitReset(): void {
    void this.resetter().submit(this.resetAction().run)
  }

  protected onUseCustom(event: Event): void {
    this.editor().patchForm({
      useCustom: (event.target as HTMLInputElement).checked,
    })
  }

  protected onValueCheckbox(event: Event): void {
    this.editor().patchForm({
      text: (event.target as HTMLInputElement).checked ? '1' : '0',
    })
  }

  protected onValueInput(event: Event): void {
    this.editor().patchForm({ text: (event.target as HTMLInputElement).value })
  }

  protected onValueSelect(event: Event): void {
    this.editor().patchForm({ text: (event.target as HTMLSelectElement).value })
  }

  protected onValueSelectEnter(event: Event): void {
    if (
      !(event instanceof KeyboardEvent) ||
      event.defaultPrevented ||
      event.isComposing ||
      (event.currentTarget as HTMLSelectElement).matches(':open')
    ) {
      return
    }

    event.preventDefault()
    if (!event.repeat && this.saveAvailable() && !this.editSaving()) {
      this.submitEdit()
    }
  }
}
