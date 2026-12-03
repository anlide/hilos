import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  inject,
  input,
  signal,
  untracked,
} from '@angular/core'
import {
  createHilosIntegrationsServiceKeyActions,
  createHilosIntegrationsServiceKeysTable,
  HILOS_INTEGRATIONS_SERVICE_KEYS_COPY,
  SERVICE_KEY_LABEL_FIELD,
  SERVICE_KEY_SERVICE_FIELD,
  SERVICE_KEY_SOURCE_FIELD,
  type HilosIntegrationsServiceKeysContext,
  type HilosServiceKeyRow,
  type ServiceKeyResetInfo,
} from '@hilos/core/admin/integrations'
import {
  ActionError,
  computedSignal,
  formatNumber,
  HILOS_TABLE_ACTIONS_KEY,
  HilosPages,
  hilosReaderDisplay,
  hilosRoutedPages,
  hilosToasts,
  subscribeSignal,
  type Scope,
} from '@hilos/core/base'
import {
  createHilosTrackedAction,
  HILOS_ROUTER,
  HilosAdminPage,
  HilosFormError,
  HilosLink,
  HilosModal,
  hilosSignal,
  HilosTableCell,
  HilosViewportTable,
  injectLookOnly,
  LoadingButton,
  mirrorHilosSignal,
} from '@hilos/angular/base'

const page = HilosPages.INTEGRATIONS_SECRETS
let formSequence = 0

interface ServiceKeysBinding {
  readonly context: HilosIntegrationsServiceKeysContext
  readonly scope: Scope
  readonly controller: ReturnType<
    typeof createHilosIntegrationsServiceKeysTable
  >['controller']
  readonly actions: ReturnType<typeof createHilosIntegrationsServiceKeyActions>
}

interface KeyDialog {
  readonly kind: 'edit' | 'reset'
  readonly row: HilosServiceKeyRow
  readonly action: ReturnType<typeof createHilosTrackedAction>
}

/** The live Service keys window, rendered inside the admin page's permission scope. */
@Component({
  selector: 'hilos-integrations-service-keys',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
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
                <a [hilosLink]="path">{{ row.sectionLabel }}</a>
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
              <a [hilosLink]="path">Environment differences</a>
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
                (click)="openDialog('edit', rowKey)"
              >
                <i class="bi bi-key" aria-hidden="true"></i>
              </button>
              @if (row.source !== 'here') {
                <button
                  type="button"
                  class="btn btn-sm btn-outline-secondary"
                  [attr.aria-label]="
                    'Why reset is unavailable for ' + row.label
                  "
                  data-id="integrations-service-key-reset-info"
                  (click)="openDialog('reset', rowKey, true)"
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
                (click)="openDialog('reset', rowKey)"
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
      [busy]="editing()?.action.busy() ?? false"
      (cancel)="closeDialog()"
    >
      @if (editing(); as edit) {
        <form
          [id]="formId"
          data-id="integrations-service-key-form"
          (submit)="submitEdit($event)"
        >
          <label [for]="inputId" class="form-label">{{ edit.row.label }}</label>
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
            The value entered here takes precedence over the environment.
          </p>
          <p class="form-text mb-0">Used by {{ edit.row.service }}.</p>
          <hilos-form-error
            [message]="edit.action.error()"
            dataId="integrations-service-key-error"
            [announce]="true"
          />
        </form>
      }
      <ng-template #modalActions let-requestClose="requestClose">
        @if (editing(); as edit) {
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="edit.action.busy()"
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
            [loading]="edit.action.busy()"
            [disabled]="!canSubmitEdit()"
            data-id="integrations-service-key-submit"
          >
            {{ focusedRow()?.settable ? actionLabel(edit.row) : 'Deleted' }}
          </button>
        }
      </ng-template>
    </hilos-modal>

    <hilos-modal
      [open]="resetting() !== null"
      [title]="resetTitle()"
      [busy]="resetting()?.action.busy() ?? false"
      initialFocus="dialog"
      (cancel)="closeDialog()"
    >
      @if (resetting(); as reset) {
        <div data-id="integrations-service-key-reset-dialog">
          <div class="text-body-secondary text-truncate" role="status">
            @if (readingReset()) {
              Loading reset details…
            } @else {
              <span aria-hidden="true">&nbsp;</span>
            }
          </div>
          @if (!readingReset()) {
            @let unavailable = resetUnavailable();
            @let current = resetSource();
            @let preview = resetPreview();
            @let info = resetInfo();
            @if (unavailable || preview) {
              @if (preview) {
                <p class="mb-2">This removes the key value set here.</p>
              }
              <dl class="row mb-2">
                @if (current) {
                  <dt class="col-4 fw-normal text-body-secondary">Current</dt>
                  <dd class="col-8">
                    <span class="fst-italic me-2">{{
                      current === 'none' ? copy.notSet : copy.set
                    }}</span>
                    <span
                      class="badge bg-secondary-subtle text-secondary-emphasis"
                      >{{ copy.sources[current] }}</span
                    >
                  </dd>
                }
                @if (preview) {
                  <dt class="col-4 fw-normal text-body-secondary">
                    After reset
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
              @if (unavailable) {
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
            } @else if (info && info.source !== 'here') {
              <p class="mb-2">{{ info.reason }}</p>
            }
          }
          <hilos-form-error
            [message]="reset.action.error() ?? resetInfoError()"
            dataId="integrations-service-key-reset-error"
            [announce]="true"
          />
        </div>
      }
      <ng-template #modalActions let-requestClose="requestClose">
        @if (resetting(); as reset) {
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="reset.action.busy()"
            data-id="integrations-service-key-reset-close"
            (click)="requestClose()"
          >
            {{ showResetConfirmation() ? 'Cancel' : 'Close' }}
          </button>
          @if (showResetConfirmation()) {
            <button
              hilosLoadingButton
              class="btn-danger"
              [loading]="reset.action.busy()"
              [disabled]="!canConfirmReset()"
              [aria-describedby]="
                resetPreview()?.warning ? resetWarningId : undefined
              "
              data-id="integrations-service-key-reset-confirm"
              (click)="submitReset()"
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
  private readonly lookOnly = injectLookOnly()
  private readonly readerDisplay = hilosSignal(hilosReaderDisplay)
  private readonly routedPages = hilosSignal(hilosRoutedPages)
  protected readonly binding = signal<ServiceKeysBinding | null>(null)
  protected readonly focusedRow = signal<HilosServiceKeyRow | undefined>(
    undefined,
  )
  private readonly windowReady = signal(false)
  // An unsent replacement can cancel tracking while Reset still needs a fresh window.
  private readonly awaitingResetWindow = signal(false)
  private readonly dialog = signal<KeyDialog | null>(null)
  protected readonly draft = signal('')
  protected readonly editing = computed(() => {
    const dialog = this.dialog()

    return dialog?.kind === 'edit' ? dialog : null
  })
  protected readonly resetting = computed(() => {
    const dialog = this.dialog()

    return dialog?.kind === 'reset' ? dialog : null
  })
  protected readonly editTitle = computed(() => {
    const row = this.editing()?.row

    return row ? `${this.actionLabel(row)} · ${row.label}` : ''
  })
  protected readonly canSubmitEdit = computed(() => {
    const row = this.focusedRow()

    return (
      this.windowReady() &&
      row?.settable === true &&
      row.code === this.editing()?.row.code &&
      this.draft() !== ''
    )
  })

  private resetRead = 0
  private readonly resetReadResult = signal<{
    info: ServiceKeyResetInfo
    windowRevision: number
  } | null>(null)
  protected readonly resetInfo = computed(
    () => this.resetReadResult()?.info ?? null,
  )
  protected readonly resetInfoError = signal<string | null>(null)
  protected readonly readingReset = signal(false)
  protected readonly resetSource = computed(() => {
    const row = this.focusedRow()

    return row?.settable && row.code === this.resetting()?.row.code
      ? row.source
      : undefined
  })
  private readonly openedForReset = computed(
    () => this.resetting()?.row.source === 'here',
  )
  protected readonly resetTitle = computed(() => {
    const row = this.resetting()?.row
    const title = this.openedForReset()
      ? 'Reset to default'
      : 'Why reset is unavailable'

    return row ? `${title} · ${row.label}` : ''
  })
  protected readonly resetPreview = computed(() => {
    const info = this.resetInfo()

    return this.openedForReset() && info?.source === 'here' ? info : null
  })
  protected readonly showResetConfirmation = computed(
    () =>
      this.openedForReset() &&
      (this.resetInfo() === null || this.resetPreview() !== null),
  )
  protected readonly resetUnavailable = computed(() => {
    const source = this.resetSource()
    if (source === undefined) return 'This key is no longer available.'
    if (this.openedForReset() && source !== 'here')
      return 'Already reset elsewhere.'

    return null
  })
  protected readonly canConfirmReset = computed(
    () =>
      this.windowReady() &&
      !this.awaitingResetWindow() &&
      this.resetUnavailable() === null &&
      this.resetPreview() !== null,
  )

  constructor() {
    effect((onCleanup) => {
      const context = this.context()
      const scope = computedSignal(() => context.scopes.page())
      let stopWindow: (() => void) | undefined
      const followScope = (active: Scope | undefined) => {
        stopWindow?.()
        stopWindow = undefined
        if (active?.key !== page) return

        const window = this.createWindow(context, active)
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

  private createWindow(
    context: HilosIntegrationsServiceKeysContext,
    scope: Scope,
  ): { start(): void; dispose(): void } {
    const table = createHilosIntegrationsServiceKeysTable(context, () => {
      if (!this.isCurrent(binding)) return
      this.awaitingResetWindow.set(true)
      this.clearResetInfo()
    })
    const { controller } = table
    const binding = {
      context,
      scope,
      controller,
      actions: createHilosIntegrationsServiceKeyActions(context),
    }
    const { connection } = context
    const focusedSource = computedSignal(() => {
      const row = controller.focusedRow.get()

      return row?.settable ? row.source : undefined
    })
    this.binding.set(binding)
    const stops = [
      mirrorHilosSignal(controller.focusedRow, this.focusedRow),
      subscribeSignal(focusedSource, () => void this.readResetInfo()),
      // Reconnect can leave old rows on screen. Only an applied window renews row focus.
      connection.on('state', (state) => {
        if (state !== 'connected') this.suspendWindow()
      }),
      subscribeSignal(controller.frame.refusal, (reason) => {
        if (reason !== null) this.suspendWindow()
      }),
      subscribeSignal(controller.frozenSince, (since) => {
        if (since !== null) this.suspendWindow()
      }),
      subscribeSignal(controller.appliedWindowRevision, () => {
        if (
          this.isCurrent(binding) &&
          connection.state === 'connected' &&
          !controller.hasPendingWindowRequest
        ) {
          this.windowReady.set(true)
          this.awaitingResetWindow.set(false)
          void this.readResetInfo()
        }
      }),
    ]
    return {
      start: table.start,
      dispose: () => {
        for (const stop of stops) stop()
        this.closeDialog()
        this.binding.set(null)
        this.focusedRow.set(undefined)
        this.windowReady.set(false)
        table.dispose()
      },
    }
  }

  private suspendWindow(): void {
    this.windowReady.set(false)
    this.clearResetInfo()
  }

  protected sectionPath(row: HilosServiceKeyRow): string | undefined {
    if (row.sectionPage !== null && this.routedPages().has(row.sectionPage)) {
      return this.router.resolvePath(row.sectionPage, row.sectionParams)
    }

    return undefined
  }

  protected valueCell(row: HilosServiceKeyRow): {
    label: string
    sourceLabel?: string
    mismatchPath?: string
  } {
    const { envPresence, source, daemonMismatchPage } = row
    const sourceLabel = this.copy.sources[source]
    if (source === 'here' || envPresence === undefined) {
      return {
        label: source === 'none' ? this.copy.notSet : this.copy.set,
        sourceLabel,
      }
    }
    if (envPresence.state === 'pending')
      return { label: 'Checking environment coverage' }

    const { setNodes, totalNodes, unansweredNodes } = envPresence
    const reportedNodes = totalNodes - unansweredNodes
    if (reportedNodes === 0) return { label: 'No nodes have reported' }
    if (unansweredNodes === 0 && (setNodes === 0 || setNodes === totalNodes)) {
      return {
        label: setNodes === 0 ? this.copy.notSet : this.copy.set,
        sourceLabel,
      }
    }

    this.readerDisplay()
    const status =
      setNodes === 0
        ? 'Not set on reporting nodes'
        : `Set on ${formatNumber(setNodes)} of ${formatNumber(totalNodes)} nodes`
    const unanswered =
      unansweredNodes === 1
        ? '1 node has not reported'
        : `${formatNumber(unansweredNodes)} nodes have not reported`
    const mismatchPath =
      setNodes > 0 &&
      setNodes < reportedNodes &&
      daemonMismatchPage !== undefined &&
      this.routedPages().has(daemonMismatchPage)
        ? this.router.resolvePath(daemonMismatchPage, {})
        : undefined

    return {
      label: unansweredNodes === 0 ? status : `${status} · ${unanswered}`,
      sourceLabel: setNodes === 0 ? undefined : sourceLabel,
      mismatchPath,
    }
  }

  protected actionLabel(row: HilosServiceKeyRow): string {
    return row.source === 'none' ? 'Set' : 'Replace'
  }

  protected openDialog(
    kind: KeyDialog['kind'],
    rowKey: string,
    reasonOnly = false,
  ): void {
    const binding = this.binding()
    if (!this.isCurrent(binding) || (!reasonOnly && this.lookOnly.locked()))
      return

    this.closeDialog()
    const row = binding.controller.focusRow(rowKey)
    if (!row?.settable || (reasonOnly && row.source === 'here')) {
      binding.controller.releaseFocus()
      return
    }

    this.dialog.set({
      kind,
      row,
      action: createHilosTrackedAction({ toast: false }),
    })
    if (kind === 'reset') void this.readResetInfo()
  }

  protected closeDialog(): void {
    this.dialog.set(null)
    this.draft.set('')
    this.clearResetInfo()
    this.binding()?.controller.releaseFocus()
  }

  protected updateDraft(event: Event): void {
    this.draft.set((event.target as HTMLInputElement).value)
  }

  protected async submitEdit(event: Event): Promise<void> {
    event.preventDefault()
    const binding = this.binding()
    const edit = this.editing()
    if (
      !this.isCurrent(binding) ||
      !edit ||
      !this.canSubmitEdit() ||
      edit.action.busy() ||
      this.lookOnly.locked()
    )
      return

    if (
      await edit.action.run(
        binding.actions.sendSet(edit.row.code, this.draft()),
      )
    ) {
      const outcome = edit.row.source === 'none' ? 'set' : 'replaced'
      this.finish(binding, edit, `${edit.row.label} ${outcome}.`)
    }
  }

  private clearResetInfo(): void {
    this.resetRead += 1
    this.resetReadResult.set(null)
    this.resetInfoError.set(null)
    this.readingReset.set(false)
  }

  private currentResetWindow(binding: ServiceKeysBinding): number | undefined {
    if (
      !this.isCurrent(binding) ||
      binding.context.connection.state !== 'connected' ||
      !this.windowReady() ||
      this.awaitingResetWindow() ||
      binding.controller.hasPendingWindowRequest ||
      this.resetUnavailable() !== null
    )
      return

    return binding.controller.appliedWindowRevision.get()
  }

  private async readResetInfo(): Promise<void> {
    this.clearResetInfo()
    const binding = this.binding()
    const reset = this.resetting()
    if (!binding || !reset || reset.action.busy()) return
    const windowRevision = this.currentResetWindow(binding)
    if (windowRevision === undefined) return

    const read = this.resetRead
    const source = this.resetSource()
    this.readingReset.set(true)
    const accept = () =>
      read === this.resetRead &&
      this.resetting() === reset &&
      this.currentResetWindow(binding) === windowRevision &&
      this.resetSource() === source
    try {
      const { reply } = await binding.actions.sendResetInfo(reset.row.code).done
      if (accept() && reply !== undefined) {
        this.resetReadResult.set({ info: reply, windowRevision })
      }
    } catch (error) {
      if (accept()) {
        this.resetInfoError.set(
          error instanceof ActionError && error.outcome === 'fail'
            ? error.message
            : 'Could not read reset details. Please try again.',
        )
      }
    } finally {
      if (accept()) this.readingReset.set(false)
    }
  }

  protected async submitReset(): Promise<void> {
    const binding = this.binding()
    const reset = this.resetting()
    const preview = this.resetPreview()
    if (
      !this.isCurrent(binding) ||
      !reset ||
      !preview ||
      !this.canConfirmReset() ||
      this.currentResetWindow(binding) !==
        this.resetReadResult()?.windowRevision ||
      reset.action.busy() ||
      this.lookOnly.locked()
    )
      return

    const handle = binding.actions.sendReset(
      reset.row.code,
      preview.afterSource,
      preview.warning !== null,
    )
    if (await reset.action.run(handle)) {
      this.finish(binding, reset, (await handle.done).message)
    } else if (this.isCurrent(binding) && this.resetting() === reset) {
      void this.readResetInfo()
    }
  }

  private isCurrent(
    binding: ServiceKeysBinding | null,
  ): binding is ServiceKeysBinding {
    return (
      binding !== null &&
      this.binding() === binding &&
      this.context() === binding.context &&
      binding.context.scopes.page() === binding.scope
    )
  }

  private finish(
    binding: ServiceKeysBinding,
    dialog: KeyDialog,
    message?: string,
  ): void {
    if (this.isCurrent(binding) && this.dialog() === dialog) {
      this.closeDialog()
      if (message !== undefined)
        hilosToasts.push(message, { severity: 'success' })
    }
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
