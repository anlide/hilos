// HilosSecurityOauthProviderPage — the framework Hilos OAuth provider page
// (HilosPages.SECURITY_OAUTH_PROVIDER, HIL-286): one provider's fields inside the
// admin shell. The route {providerId} names the provider; the fields and providers
// tables are global, so the core headless presets their provider filter from the
// route and the server narrows both windows to it (createHilosOAuthProviderFields /
// createHilosOAuthProviderSummary). A provider the project does not declare narrows
// them to nothing, and the page says "provider not found". Client ID and Scope
// show their effective values and sources and can be edited or reset to env or
// the recipe. The Client secret shows its status and source and links to Service
// keys. The provider's recipe is shown as reference. The context arrives via input and
// carries core signals, so an effect binds both tables once it is bound and mirrors
// the provider's own row into Angular signals. Writes are tracked actions
// (createHilosSecurityOauthActions): the value redraws from the reactive table after
// the backend echo, never optimistically, and a refusal surfaces with the backend's
// domain phrase. Editing happens in a modal — inline forms are forbidden
// (rules-and-violations.md section E) — and the modal holds its row in focus and
// merges against it through the shared row-edit helper (rowEdit.ts,
// conflict-resolution.md), saying what happened elsewhere on one line of room
// held in advance (HilosEditNotice). Bootstrap classes only (styling-rules.md).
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
  computedSignal,
  hilosRoutedPages,
  hilosRowEditIdle,
  type HilosRowDeleteNotice,
  resolveMountedHilosPath,
} from '@hilos/core/base'
import {
  createHilosOAuthProviderFields,
  createHilosOAuthProviderSummary,
  createHilosSecurityOauthActions,
  createHilosOauthProviderFieldEdit,
  createHilosOauthProviderFieldReset,
  hilosOauthFieldDisplayValue,
  hilosOAuthProviderKey,
} from '@hilos/core/admin/security'
import type {
  HilosOauthProviderFieldEditFields,
  HilosOAuthFieldRow,
  HilosOAuthProviderRow,
  HilosSecurityOauthContext,
  OAuthValueSource,
} from '@hilos/core/admin/security'
import type { Hideable, TableViewportRow } from '@hilos/core/base'

import {
  ConflictActions,
  ConflictHeader,
  HilosActionError,
  HilosActionReason,
  HilosAdminPage,
  HilosEditNotice,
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

/** The source badge label: where a value comes from. */
const SOURCE_LABEL: Record<OAuthValueSource, string> = {
  db: 'Set in admin',
  env: 'From env',
  default: 'Default',
}

/** The framework OAuth provider page: one provider's fields table and its recipe. */
@Component({
  selector: 'hilos-security-oauth-provider-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosAdminPage,
    HilosActionError,
    HilosActionReason,
    HilosEditNotice,
    HilosHideable,
    HilosLink,
    HilosModal,
    HilosTableCell,
    HilosViewportTable,
    LoadingButton,
    ConflictActions,
    ConflictHeader,
  ],
  template: `
    <hilos-admin-page [page]="page">
      @if (notFound()) {
        <div
          class="alert alert-warning"
          role="status"
          data-id="hilos-oauth-provider-not-found"
        >
          Provider not found. This application declares no OAuth provider
          <code>{{ providerKey() }}</code
          >.
        </div>
      } @else {
        <p class="text-body-secondary mb-3">
          <span class="fw-semibold text-body">{{ provider()?.label }}</span>
          <code class="ms-2 small">{{ providerKey() }}</code>
        </p>

        <hilos-viewport-table [controller]="fields().controller">
          <ng-template hilosTableCell="field" let-row>
            <div class="fw-semibold">{{ row.label }}</div>
            <code class="small text-body-secondary">{{ row.field }}</code>
          </ng-template>
          <ng-template hilosTableCell="value" let-row>
            @if (row.secret) {
              <span
                class="text-body-secondary fst-italic"
                [attr.data-id]="'hilos-oauth-field-value-' + row.field"
              >
                {{ row.setState ? 'Set' : 'Not set' }}
              </span>
              {{ ' ' }}
              <span class="small text-body-secondary">{{
                secretPointerCopy.field
              }}</span>
            } @else {
              <span [attr.data-id]="'hilos-oauth-field-value-' + row.field">
                {{ displayValue(row.value) }}
              </span>
            }
          </ng-template>
          <ng-template hilosTableCell="source" let-row>
            <span
              class="badge text-bg-secondary-subtle text-secondary-emphasis"
            >
              {{ sourceLabel(row.source) }}
            </span>
          </ng-template>
          <ng-template hilosTableCell="actions" let-row>
            @if (row.secret) {
              @if (integrationsSecretsPath(); as path) {
                <a
                  hilosLink
                  [hilosLink]="path"
                  class="btn btn-sm btn-outline-secondary text-nowrap"
                  [attr.data-id]="'hilos-oauth-field-integrations-' + row.field"
                >
                  <i
                    class="bi bi-box-arrow-up-right me-1"
                    aria-hidden="true"
                  ></i>
                  Integrations
                </a>
              }
            } @else {
              <button
                type="button"
                class="btn btn-sm btn-outline-primary"
                title="Edit"
                [attr.aria-label]="'Edit ' + row.label"
                [attr.data-id]="'hilos-oauth-field-edit-' + row.field"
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
                [attr.data-id]="'hilos-oauth-field-reset-' + row.field"
                (click)="openReset(row)"
              >
                <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
              </button>
            }
          </ng-template>
        </hilos-viewport-table>

        @if (provider(); as provider) {
          <section
            class="card mt-4"
            aria-labelledby="hilos-oauth-recipe-heading"
            data-id="hilos-oauth-recipe"
          >
            <div class="card-body">
              <h2 id="hilos-oauth-recipe-heading" class="h6 mb-1">Recipe</h2>
              <p class="small text-body-secondary mb-3">
                {{
                  provider.builtIn
                    ? 'Shipped by Hilos for this provider. It is not edited here.'
                    : 'Declared by this application for a provider Hilos ships no recipe for.'
                }}
              </p>
              <dl class="row small mb-0">
                <dt class="col-sm-4">Authorization endpoint</dt>
                <dd class="col-sm-8">
                  <code>{{ provider.authorizeUrl }}</code>
                </dd>
                <dt class="col-sm-4">Token endpoint</dt>
                <dd class="col-sm-8">
                  <code>{{ provider.tokenUrl }}</code>
                </dd>
                <dt class="col-sm-4">Userinfo endpoint</dt>
                <dd class="col-sm-8">
                  <code>{{ provider.userInfoUrl }}</code>
                </dd>
                <dt class="col-sm-4">Account id field</dt>
                <dd class="col-sm-8">
                  <code>{{ provider.subjectKey }}</code>
                </dd>
                <dt class="col-sm-4">Email field</dt>
                <dd class="col-sm-8">
                  <code>{{ provider.emailKey }}</code>
                </dd>
                <dt class="col-sm-4">Name field</dt>
                <dd class="col-sm-8 mb-0">
                  <code>{{ provider.nameKey }}</code>
                </dd>
              </dl>
            </div>
          </section>
        }
      }

      <hilos-modal
        [open]="editOpen()"
        (openChange)="$event ? undefined : closeEdit()"
        [confirmOnClose]="live().dirty"
        [busy]="editSaving()"
        [aria-label]="editTitle()"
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
            <label class="form-label" for="hilos-oauth-field-input">
              {{ row.label }}
            </label>
            <input
              id="hilos-oauth-field-input"
              type="text"
              autocomplete="off"
              class="form-control"
              data-id="hilos-oauth-field-input"
              data-autofocus
              [value]="editValue()"
              (input)="onValueInput($event)"
            />
            <hilos-edit-notice
              [kind]="editNotice()"
              [text]="editNoticeText()"
              dataId="hilos-oauth-field-edit-notice"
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
                data-id="hilos-oauth-field-save"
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
        (openChange)="!$event && closeReset()"
        [title]="resetTitle()"
        [busy]="resetSaving()"
        initialFocus="dialog"
      >
        <hilos-action-error
          [action]="resetAction()"
          detailsTitle="Couldn't reset the field"
        />
        @if (resetShown(); as row) {
          <dl class="row mb-0">
            <dt class="col-4">Now</dt>
            <dd class="col-8 text-break" data-id="hilos-oauth-field-reset-now">
              {{ displayValue(row.value) }}
            </dd>
            <dt class="col-4">Back to</dt>
            <dd
              class="col-8 text-break"
              data-id="hilos-oauth-field-reset-default"
            >
              <hilos-hideable [value]="row.defaultValue">
                <ng-template let-value>
                  {{ displayValue(value) }}
                </ng-template>
              </hilos-hideable>
              <span
                class="badge text-bg-secondary-subtle text-secondary-emphasis ms-2"
              >
                {{ sourceLabel(row.defaultSource) }}
              </span>
            </dd>
          </dl>
        }
        <div class="hilos-stack mt-2 text-body-secondary">
          <p class="mb-0 invisible" aria-hidden="true" inert>
            After this reset, sign-in with {{ provider()?.label }} stops being
            offered.
          </p>
          @if (resetStopsSignIn()) {
            <p class="mb-0" data-id="hilos-oauth-field-reset-signin">
              After this reset, sign-in with {{ provider()?.label }} stops being
              offered.
            </p>
          }
        </div>
        <hilos-edit-notice
          [kind]="resetNotice()?.kind ?? null"
          [text]="resetNotice()?.text ?? ''"
          dataId="hilos-oauth-field-reset-gone"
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
            data-id="hilos-oauth-field-reset-confirm"
            (click)="submitReset()"
          >
            Reset
          </button>
        </ng-template>
      </hilos-modal>
    </hilos-admin-page>
  `,
})
export class HilosSecurityOauthProviderPage {
  /** The project context: connection, scope stores, and the action lifecycle. */
  readonly context = input.required<HilosSecurityOauthContext>()

  protected readonly page = HilosPages.SECURITY_OAUTH_PROVIDER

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

  // Both tables follow the full key restored from the route name. Navigation
  // sets their provider filter again and asks the server for its windows.
  private readonly providerSignal = computedSignal(() => {
    if (!this.router) {
      throw new Error(
        'HilosSecurityOauthProviderPage requires a provided router: { provide: HILOS_ROUTER, useValue: router }.',
      )
    }

    return hilosOAuthProviderKey(
      (this.router.currentRoute.get().params['providerId'] as
        string | undefined) ?? '',
    )
  })
  protected readonly providerKey = hilosSignal(this.providerSignal)

  private readonly summary = computed(() =>
    createHilosOAuthProviderSummary(this.context(), this.providerSignal),
  )
  protected readonly fields = computed(() =>
    createHilosOAuthProviderFields(this.context(), this.providerSignal),
  )
  private readonly actions = computed(() =>
    createHilosSecurityOauthActions(this.context()),
  )

  // The route provider's own row and whether its window has arrived, mirrored from
  // the summary's core controller: the handle arrives through a computed, so
  // hilosSignal cannot take it at field init.
  private readonly summaryRows = signal<
    readonly TableViewportRow<HilosOAuthProviderRow>[]
  >([])
  private readonly summaryLoaded = signal(false)
  /** The route provider's own row, or null until it arrives (or when it is not declared). */
  protected readonly provider = computed(
    () => this.summaryRows()[0]?.row ?? null,
  )
  /** A provider the project does not declare: the window came back empty. */
  protected readonly notFound = computed(
    () => this.summaryLoaded() && this.summaryRows().length === 0,
  )

  // Edit dialog: one field of the provider, as the core window has it; this view
  // binds the input through mirrors of the session's signals.
  protected readonly editor = computed(() =>
    createHilosOauthProviderFieldEdit(this.fields().controller, this.actions()),
  )
  protected readonly editOpen = signal(false)
  protected readonly editRow = signal<HilosOAuthFieldRow | null>(null)
  protected readonly editForm = signal<HilosOauthProviderFieldEditFields>({
    value: '',
  })
  protected readonly live = signal(
    hilosRowEditIdle<HilosOauthProviderFieldEditFields>({ value: '' }),
  )
  protected readonly editNoticeText = signal('')
  protected readonly editSaveLabel = signal('Save')
  protected readonly saveAvailable = signal(false)
  protected readonly editSaving = signal(false)
  protected readonly edit = createHilosTrackedAction()
  protected readonly editValue = computed(() => this.editForm().value)
  protected readonly editTitle = computed(() => {
    const row = this.editRow()

    return row ? `Edit · ${row.label}` : 'Edit field'
  })
  protected readonly editNotice = computed(
    () => this.live().notice?.kind ?? null,
  )
  private readonly resetter = computed(() =>
    createHilosOauthProviderFieldReset(
      this.context(),
      this.fields().controller,
      this.actions(),
      this.providerSignal,
    ),
  )
  protected readonly resetOpen = signal(false)
  protected readonly resetRow = signal<HilosOAuthFieldRow | null>(null)
  protected readonly resetShown = signal<HilosOAuthFieldRow | null>(null)
  protected readonly resetSaving = signal(false)
  protected readonly resetAvailable = signal(false)
  protected readonly resetNotice = signal<HilosRowDeleteNotice | null>(null)
  protected readonly resetAction = signal(createHilosTrackedAction())
  private readonly heldResetStopsSignIn = signal(false)

  protected canReset(row: HilosOAuthFieldRow): boolean {
    return row.source === 'db'
  }
  protected resetReason(row: HilosOAuthFieldRow): Hideable<string | null> {
    return this.canReset(row) ? null : row.resetDisabledReason
  }
  protected readonly resetTitle = computed(() => {
    const row = this.resetRow()

    return row ? `Reset · ${row.label}` : 'Reset field'
  })
  // Resetting the client id may take a configured provider off the sign-in page.
  protected readonly resetStopsSignIn = computed(() => {
    if (this.resetSaving()) return this.heldResetStopsSignIn()

    const row = this.resetShown()
    return (
      this.resetNotice() === null &&
      this.provider()?.configured === true &&
      row !== null &&
      row.field === 'client_id' &&
      !row.defaultSetState
    )
  })

  constructor() {
    // Bind both tables to the connection and request their windows once the
    // context input is bound; unbind on destroy / swap.
    effect((onCleanup) => {
      const summary = this.summary()
      const fields = this.fields()
      const editor = this.editor()
      const resetter = this.resetter()
      summary.start()
      fields.start()
      editor.start()
      resetter.start()
      const off = [
        mirrorHilosSignal(summary.controller.rows, this.summaryRows),
        mirrorHilosSignal(summary.controller.loaded, this.summaryLoaded),
        mirrorHilosSignal(editor.opened, this.editOpen),
        mirrorHilosSignal(editor.row, this.editRow),
        mirrorHilosSignal(editor.form, this.editForm),
        mirrorHilosSignal(editor.state, this.live),
        mirrorHilosSignal(editor.noticeText, this.editNoticeText),
        mirrorHilosSignal(editor.saveLabel, this.editSaveLabel),
        mirrorHilosSignal(editor.saveAvailable, this.saveAvailable),
        mirrorHilosSignal(editor.saving, this.editSaving),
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
        resetter.dispose()
        summary.dispose()
        fields.dispose()
      })
    })
  }

  /**
   * The words for where a value comes from.
   *
   * @param source Where the value comes from.
   * @returns The source badge label.
   */
  protected sourceLabel(source: OAuthValueSource): string {
    return SOURCE_LABEL[source]
  }

  /** Human-readable effective value of an ordinary field; nothing reads as a dash. */
  protected readonly displayValue = hilosOauthFieldDisplayValue

  protected openReset(row: HilosOAuthFieldRow): void {
    if (this.editor().saving.get()) return
    this.editor().close()
    const resetter = this.resetter()
    if (resetter.open(row.key)) {
      const action = createHilosTrackedAction({
        isCurrent: () =>
          this.resetAction() === action && resetter.openState.get(),
      })
      this.resetAction.set(action)
    }
  }

  protected closeReset(): void {
    this.resetter().close()
  }

  protected submitReset(): void {
    if (!this.resetter().canSubmit.get()) return
    this.heldResetStopsSignIn.set(this.resetStopsSignIn())
    void this.resetter().submit(this.resetAction().run)
  }

  protected openEdit(row: HilosOAuthFieldRow): void {
    if (this.resetter().saving.get()) return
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

  protected onValueInput(event: Event): void {
    this.editor().setForm({ value: (event.target as HTMLInputElement).value })
  }
}
