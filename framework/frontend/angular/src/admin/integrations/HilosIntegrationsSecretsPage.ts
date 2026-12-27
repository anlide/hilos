import {
  ChangeDetectionStrategy,
  Component,
  effect,
  inject,
  input,
  signal,
  untracked,
} from '@angular/core'
import {
  createHilosIntegrationsServiceKeyWindows,
  createHilosIntegrationsServiceKeysTable,
  HILOS_INTEGRATIONS_SERVICE_KEYS_COPY,
  hilosServiceKeySectionSearch,
  hilosServiceKeyValue,
  SERVICE_KEY_LABEL_FIELD,
  SERVICE_KEY_SERVICE_FIELD,
  SERVICE_KEY_SOURCE_FIELD,
  type HilosIntegrationsServiceKeyWindows,
  type HilosIntegrationsServiceKeysContext,
  type HilosServiceKeyRow,
  type ServiceKeyResetInfo,
} from '@hilos/core/admin/integrations'
import {
  computedSignal,
  HILOS_TABLE_ACTIONS_KEY,
  HilosPages,
  hilosReaderDisplay,
  hilosRoutedPages,
  resolveMountedHilosPath,
  subscribeSignal,
  type Scope,
} from '@hilos/core/base'
import {
  HILOS_ROUTER,
  HilosAdminPage,
  HilosEditNotice,
  HilosFormError,
  HilosLink,
  HilosModal,
  hilosSignal,
  HilosTableCell,
  HilosViewportTable,
  LoadingButton,
  mirrorHilosSignal,
} from '@hilos/angular/base'

const page = HilosPages.INTEGRATIONS_SECRETS
let formSequence = 0

interface ServiceKeysBinding {
  readonly controller: ReturnType<
    typeof createHilosIntegrationsServiceKeysTable
  >['controller']
  readonly windows: HilosIntegrationsServiceKeyWindows
}

/** The live Service keys window, rendered inside the admin page's permission scope. */
@Component({
  selector: 'hilos-integrations-service-keys',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosEditNotice,
    HilosFormError,
    HilosLink,
    HilosModal,
    HilosTableCell,
    HilosViewportTable,
    LoadingButton,
  ],
  template: `
    @if (binding(); as current) {
      <hilos-viewport-table [controller]="current.controller">
        <ng-template [hilosTableCell]="labelField" let-row>
          {{ row.label }}
          <div
            class="small text-body-secondary text-break"
            data-id="integrations-service-key-code"
          >
            {{ row.code }}
          </div>
        </ng-template>
        <ng-template [hilosTableCell]="serviceField" let-row>
          {{ row.service }}
          @if (row.sectionLabel !== null) {
            <div class="small" data-id="integrations-service-key-section">
              @if (sectionPath(row); as path) {
                <a [hilosLink]="path" [hilosLinkSearch]="sectionSearch(row)">{{
                  row.sectionLabel
                }}</a>
              } @else {
                <span class="text-body-secondary">{{ row.sectionLabel }}</span>
              }
            </div>
          }
        </ng-template>
        <ng-template [hilosTableCell]="sourceField" let-row>
          @let cell = valueCell(row);
          <span
            class="fst-italic small me-2"
            data-id="integrations-service-key-value"
          >
            {{ cell.label }}
          </span>
          @if (cell.sourceLabel) {
            <span
              class="badge bg-secondary-subtle text-secondary-emphasis"
              data-id="integrations-service-key-source"
            >
              {{ cell.sourceLabel }}
            </span>
          }
          @if (cell.mismatchPath; as path) {
            <div class="small">
              <a [hilosLink]="path">{{ copy.environmentDifferences }}</a>
            </div>
          }
        </ng-template>
        <ng-template
          [hilosTableCell]="actionsField"
          let-row
          let-rowKey="rowKey"
        >
          @if (row.settable) {
            <div class="d-flex justify-content-end gap-1">
              <button
                hilosLoadingButton
                class="btn-sm btn-outline-primary"
                [attr.aria-label]="actionLabel(row) + ' ' + row.label"
                data-id="integrations-service-key-set"
                (click)="current.windows.openEditor(rowKey)"
              >
                <i class="bi bi-key" aria-hidden="true"></i>
              </button>
              @if (row.source !== 'here') {
                <button
                  type="button"
                  class="btn btn-sm btn-outline-secondary"
                  [attr.aria-label]="
                    copy.whyResetUnavailable + ' for ' + row.label
                  "
                  data-id="integrations-service-key-reset-info"
                  (click)="current.windows.openExplanation(rowKey)"
                >
                  <i class="bi bi-question-circle" aria-hidden="true"></i>
                </button>
              }
              <button
                hilosLoadingButton
                class="btn-sm btn-outline-secondary"
                [disabled]="row.source !== 'here'"
                [attr.aria-label]="'Reset ' + row.label + ' to default'"
                data-id="integrations-service-key-reset"
                (click)="current.windows.openReset(rowKey)"
              >
                <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
              </button>
            </div>
          }
        </ng-template>
      </hilos-viewport-table>
    }

    <hilos-modal
      [open]="editing() !== null"
      [title]="editTitle()"
      [busy]="busy()"
      (cancel)="binding()?.windows.close()"
    >
      @if (editing(); as edit) {
        <form
          [id]="formId"
          data-id="integrations-service-key-form"
          (submit)="submitEdit($event)"
        >
          <label [for]="inputId" class="form-label">{{ edit.label }}</label>
          <input
            [id]="inputId"
            [value]="draft()"
            (input)="updateDraft($event)"
            type="password"
            autocomplete="new-password"
            [attr.aria-describedby]="hintId"
            class="form-control"
            data-id="integrations-service-key-input"
            data-autofocus
          />
          <p [id]="hintId" class="form-text mb-0">
            {{ copy.valuePrecedence }}
          </p>
          <p class="form-text mb-0">{{ copy.usedBy(edit.service) }}</p>
          <hilos-form-error
            [message]="editError()"
            dataId="integrations-service-key-error"
            [announce]="true"
          />
        </form>
      }
      <ng-template #modalActions let-requestClose="requestClose">
        @if (editing()) {
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="busy()"
            data-id="integrations-service-key-cancel"
            (click)="requestClose()"
          >
            Cancel
          </button>
          <button
            hilosLoadingButton
            type="submit"
            [attr.form]="formId"
            class="btn-primary"
            [loading]="busy()"
            [disabled]="!canSubmitEdit()"
            data-id="integrations-service-key-submit"
          >
            {{ editLabel() }}
          </button>
        }
      </ng-template>
    </hilos-modal>

    <hilos-modal
      [open]="resetting() !== null"
      [title]="resetTitle()"
      [busy]="busy()"
      initialFocus="dialog"
      (cancel)="binding()?.windows.close()"
    >
      @if (resetting(); as row) {
        <div data-id="integrations-service-key-reset-dialog">
          @let resetConfirmationOpen =
            resetTitle().startsWith(copy.resetToDefault + ' · ');
          @let unavailable = resetUnavailable();
          <div class="text-body-secondary text-truncate" role="status">
            @if (readingReset()) {
              {{ copy.loadingReset }}
            } @else {
              <span aria-hidden="true">&nbsp;</span>
            }
          </div>
          @if (!readingReset()) {
            @let preview = resetPreview();
            @let info = resetInfo();
            @if (unavailable || info?.source === 'here') {
              @if (preview) {
                <p class="mb-2">{{ copy.removingValue }}</p>
              }
              <dl class="row mb-2">
                @if (resetSource() !== undefined) {
                  <dt class="col-4 fw-normal text-body-secondary">
                    {{ copy.current }}
                  </dt>
                  <dd class="col-8">
                    <span class="fst-italic me-2">{{
                      row.source === 'none' ? copy.notSet : copy.set
                    }}</span>
                    <span
                      class="badge bg-secondary-subtle text-secondary-emphasis"
                      >{{ copy.sources[row.source] }}</span
                    >
                  </dd>
                }
                @if (preview) {
                  <dt class="col-4 fw-normal text-body-secondary">
                    {{ copy.afterReset }}
                  </dt>
                  <dd class="col-8 mb-0">
                    <span class="fst-italic me-2">{{
                      preview.afterSource === 'none' ? copy.notSet : copy.set
                    }}</span>
                    <span
                      class="badge bg-secondary-subtle text-secondary-emphasis"
                      >{{ copy.sources[preview.afterSource] }}</span
                    >
                  </dd>
                }
              </dl>
              @if (unavailable && !resetConfirmationOpen) {
                <p class="mb-2">{{ unavailable }}</p>
              }
              @if (preview?.warning; as warning) {
                <p
                  [id]="resetWarningId"
                  class="alert alert-warning small py-2 mb-2"
                >
                  {{ warning }}
                </p>
              }
            } @else if (info) {
              <p class="mb-2">{{ info.reason }}</p>
            }
          }
          @if (resetConfirmationOpen) {
            <hilos-edit-notice
              [kind]="unavailable ? 'deleted' : null"
              [text]="unavailable ?? ''"
              dataId="integrations-service-key-reset-notice"
            />
          }
          <hilos-form-error
            [message]="resetError()"
            dataId="integrations-service-key-reset-error"
            [announce]="true"
          />
        </div>
      }
      <ng-template #modalActions let-requestClose="requestClose">
        @if (resetting()) {
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="busy()"
            data-id="integrations-service-key-reset-close"
            (click)="requestClose()"
          >
            {{ showResetConfirmation() ? 'Cancel' : 'Close' }}
          </button>
          @if (showResetConfirmation()) {
            <button
              hilosLoadingButton
              class="btn-danger"
              [loading]="busy()"
              [disabled]="!canConfirmReset()"
              [aria-describedby]="
                resetPreview()?.warning ? resetWarningId : undefined
              "
              data-id="integrations-service-key-reset-confirm"
              (click)="binding()?.windows.submitReset()"
            >
              Reset
            </button>
          }
        }
      </ng-template>
    </hilos-modal>
  `,
})
class HilosIntegrationsServiceKeys {
  readonly context = input.required<HilosIntegrationsServiceKeysContext>()

  protected readonly copy = HILOS_INTEGRATIONS_SERVICE_KEYS_COPY
  protected readonly labelField = SERVICE_KEY_LABEL_FIELD
  protected readonly serviceField = SERVICE_KEY_SERVICE_FIELD
  protected readonly sourceField = SERVICE_KEY_SOURCE_FIELD
  protected readonly actionsField = HILOS_TABLE_ACTIONS_KEY
  protected readonly formId = `integrations-service-key-form-${++formSequence}`
  protected readonly inputId = `${this.formId}-value`
  protected readonly hintId = `${this.formId}-hint`
  protected readonly resetWarningId = `${this.formId}-reset-warning`

  private readonly router = inject(HILOS_ROUTER)
  private readonly readerDisplay = hilosSignal(hilosReaderDisplay)
  private readonly routedPages = hilosSignal(hilosRoutedPages)
  protected readonly binding = signal<ServiceKeysBinding | null>(null)
  protected readonly editing = signal<HilosServiceKeyRow | null>(null)
  protected readonly resetting = signal<HilosServiceKeyRow | null>(null)
  protected readonly busy = signal(false)
  protected readonly draft = signal('')
  protected readonly editTitle = signal('')
  protected readonly editLabel = signal('')
  protected readonly editError = signal<string | null>(null)
  protected readonly canSubmitEdit = signal(false)
  protected readonly resetTitle = signal('')
  protected readonly resetSource = signal<
    HilosServiceKeyRow['source'] | undefined
  >(undefined)
  protected readonly resetInfo = signal<ServiceKeyResetInfo | null>(null)
  protected readonly resetPreview = signal<Extract<
    ServiceKeyResetInfo,
    { source: 'here' }
  > | null>(null)
  protected readonly resetError = signal<string | null>(null)
  protected readonly resetUnavailable = signal<string | null>(null)
  protected readonly readingReset = signal(false)
  protected readonly showResetConfirmation = signal(false)
  protected readonly canConfirmReset = signal(false)

  constructor() {
    effect((onCleanup) => {
      const context = this.context()
      const scope = computedSignal(() => context.scopes.page())
      let stopWindow: (() => void) | undefined
      const followScope = (active: Scope | undefined) => {
        stopWindow?.()
        stopWindow = undefined
        if (active?.key !== page) return

        const window = this.createWindow(context)
        stopWindow = window.dispose
        window.start()
      }
      const stopScope = subscribeSignal(scope, followScope)
      untracked(() => followScope(scope.get()))
      onCleanup(() => {
        stopScope()
        stopWindow?.()
      })
    })
  }

  private createWindow(context: HilosIntegrationsServiceKeysContext): {
    start(): void
    dispose(): void
  } {
    const table = createHilosIntegrationsServiceKeysTable(context)
    const windows = createHilosIntegrationsServiceKeyWindows(context, table)
    const stops = [
      mirrorHilosSignal(windows.editing, this.editing),
      mirrorHilosSignal(windows.resetting, this.resetting),
      mirrorHilosSignal(windows.busy, this.busy),
      mirrorHilosSignal(windows.draft, this.draft),
      mirrorHilosSignal(windows.editTitle, this.editTitle),
      mirrorHilosSignal(windows.editLabel, this.editLabel),
      mirrorHilosSignal(windows.editError, this.editError),
      mirrorHilosSignal(windows.canSubmitEdit, this.canSubmitEdit),
      mirrorHilosSignal(windows.resetTitle, this.resetTitle),
      mirrorHilosSignal(windows.resetSource, this.resetSource),
      mirrorHilosSignal(windows.resetInfo, this.resetInfo),
      mirrorHilosSignal(windows.resetPreview, this.resetPreview),
      mirrorHilosSignal(windows.resetError, this.resetError),
      mirrorHilosSignal(windows.resetUnavailable, this.resetUnavailable),
      mirrorHilosSignal(windows.readingReset, this.readingReset),
      mirrorHilosSignal(
        windows.showResetConfirmation,
        this.showResetConfirmation,
      ),
      mirrorHilosSignal(windows.canConfirmReset, this.canConfirmReset),
    ]
    this.binding.set({ controller: table.controller, windows })
    return {
      start: table.start,
      dispose: () => {
        windows.dispose()
        for (const stop of stops) stop()
        this.binding.set(null)
        table.dispose()
      },
    }
  }

  protected sectionPath(row: HilosServiceKeyRow): string | undefined {
    return row.sectionPage === null
      ? undefined
      : resolveMountedHilosPath(
          this.router.resolvePath,
          this.routedPages(),
          row.sectionPage,
          row.sectionParams,
        )
  }

  protected sectionSearch(row: HilosServiceKeyRow): string | undefined {
    return hilosServiceKeySectionSearch(row)
  }

  protected valueCell(row: HilosServiceKeyRow) {
    this.readerDisplay()
    return hilosServiceKeyValue(
      row,
      this.routedPages(),
      this.router.resolvePath,
    )
  }

  protected actionLabel(row: HilosServiceKeyRow): string {
    return row.source === 'none' ? this.copy.set : this.copy.replace
  }

  protected updateDraft(event: Event): void {
    this.binding()?.windows.updateDraft(
      (event.target as HTMLInputElement).value,
    )
  }

  protected submitEdit(event: Event): void {
    event.preventDefault()
    void this.binding()?.windows.submitEdit()
  }
}

/** Integrations service keys and their configuration sources. */
@Component({
  selector: 'hilos-integrations-secrets-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosAdminPage, HilosIntegrationsServiceKeys],
  template: `
    <hilos-admin-page
      [page]="page"
      headKind="section"
      tabsLabel="Integrations pages"
    >
      <hilos-integrations-service-keys [context]="context()" />
    </hilos-admin-page>
  `,
})
export class HilosIntegrationsSecretsPage {
  /** The project's current page scopes, connection, and action lifecycle. */
  readonly context = input.required<HilosIntegrationsServiceKeysContext>()

  protected readonly page = HilosPages.INTEGRATIONS_SECRETS
}
