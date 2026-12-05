import { NgTemplateOutlet } from '@angular/common'
import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  computed,
  effect,
  inject,
  input,
  signal,
  viewChild,
} from '@angular/core'
import {
  CHANGE_LOG_OVERVIEW_SECTION,
  CHANGE_LOG_RETENTION_COPY,
  CHANGE_LOG_RETENTION_HEADING,
  CHANGE_LOG_RETENTION_OPTIONS,
  CHANGE_LOG_SECTION_NOTE,
  CHANGE_LOG_TILE_ARCHIVE_LABEL,
  CHANGE_LOG_TILE_JOURNAL_LABEL,
  CHANGE_LOG_TILE_TRACKED_LABEL,
  CHANGE_LOG_TILE_TRACKED_NOTE,
  changeLogJournalNote,
  changeLogRetentionNotice,
  createHilosChangeLogRetentionActions,
  createHilosChangeLogRetentionEdit,
  formatChangeLogArchive,
  formatChangeLogCoverage,
  formatChangeLogEntries,
  formatChangeLogRetention,
  readHilosChangeLogOverview,
  type HilosChangeLogContext,
  type HilosChangeLogOverview,
  type HilosChangeLogReceiptContext,
  type HilosChangeLogRetentionEditFields,
  type HilosChangeLogRetentionMonths,
  type HilosChangeLogRetentionNotice,
  type HilosChangeLogRetentionRow,
} from '@hilos/core/admin/change-log'
import {
  HIDDEN_VALUE,
  HilosPages,
  computedSignal,
  hilosReaderDisplay,
  hilosRowEditIdle,
  hilosTabLinks,
  isHiddenValue,
  type ReadonlySignal,
} from '@hilos/core/base'

import {
  ConflictActions,
  ConflictHeader,
  HilosActionError,
  HilosAdminPage,
  HilosEditNotice,
  HilosHiddenMark,
  HilosHideable,
  HilosLink,
  HilosModal,
  HILOS_ROUTER,
  LoadingButton,
  createHilosTrackedAction,
  hilosSignal,
  injectLookOnly,
  mirrorHilosSignal,
} from '@hilos/angular/base'

/** The database retention rule and its edit session inside the admin shell. */
@Component({
  selector: 'hilos-change-log-retention',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    ConflictActions,
    ConflictHeader,
    HilosActionError,
    HilosEditNotice,
    HilosHiddenMark,
    HilosHideable,
    HilosModal,
    LoadingButton,
  ],
  template: `
    <h2 class="h6 text-uppercase text-body-secondary mb-2">{{ heading }}</h2>
    <div class="d-flex flex-wrap align-items-center gap-3 border rounded-3 p-3">
      <i class="bi bi-hourglass text-body-secondary" aria-hidden="true"></i>
      <p
        id="hilos-change-log-retention-rule"
        class="fw-semibold small mb-0 flex-grow-1"
        data-id="hilos-change-log-retention-rule"
      >
        <hilos-hideable [value]="overview()?.retentionMonths">
          <ng-template let-value>{{ formatRetentionRule(value) }}</ng-template>
        </hilos-hideable>
      </p>
      @if (editor()) {
        <button
          type="button"
          class="btn btn-sm btn-outline-secondary text-nowrap"
          aria-haspopup="dialog"
          aria-describedby="hilos-change-log-retention-rule"
          data-id="hilos-change-log-retention-edit"
          [disabled]="overview()?.retentionMonths === undefined"
          (click)="openEdit()"
        >
          {{ copy.edit }}
        </button>
      }
    </div>

    @if (editor(); as retentionEditor) {
      <hilos-modal
        [open]="editOpen()"
        [confirmOnClose]="editState().dirty"
        [busy]="editSaving()"
        [aria-label]="copy.title"
        (openChange)="$event || retentionEditor.close()"
      >
        <h5
          hilosConflictHeader
          modalHeader
          [title]="copy.title"
          [conflict]="editState().conflict"
        ></h5>
        <hilos-action-error
          [action]="editAction()"
          detailsTitle="Couldn't save"
        />
        @if (editRow()) {
          <form (submit)="submitEdit($event)">
            <p class="small">{{ copy.intro }}</p>
            @let term = currentTerm();
            @if (term !== null) {
              <p
                class="small text-body-secondary mb-2"
                data-id="hilos-change-log-retention-current"
              >
                {{ copy.current(term) }}
              </p>
            }
            @if (editHidden()) {
              <hilos-hidden-mark class="d-block mb-3" />
            } @else {
              <fieldset class="d-flex flex-column gap-1 mb-3">
                <legend class="visually-hidden">{{ copy.title }}</legend>
                @for (option of options; track option.months) {
                  <div class="form-check">
                    <input
                      [id]="
                        'hilos-change-log-retention-option-' +
                        option.months +
                        '-field'
                      "
                      class="form-check-input"
                      type="radio"
                      name="hilos-change-log-retention"
                      [value]="option.months"
                      [checked]="editForm().retentionMonths === option.months"
                      [attr.data-id]="
                        'hilos-change-log-retention-option-' + option.months
                      "
                      data-autofocus
                      (change)="changeTerm(option.months)"
                    />
                    <label
                      class="form-check-label"
                      [for]="
                        'hilos-change-log-retention-option-' +
                        option.months +
                        '-field'
                      "
                      >{{ option.label }}</label
                    >
                  </div>
                }
              </fieldset>
            }
            <div class="hilos-stack mb-3" role="status" aria-live="polite">
              @for (twin of retentionNoticeReserve(); track twin.text) {
                <div
                  class="alert small py-2 mb-0 invisible"
                  [class]="noticeClass(twin)"
                  aria-hidden="true"
                  inert
                >
                  @if (twin.kind === 'transfer') {
                    <i class="bi bi-truck me-1" aria-hidden="true"></i>
                  }
                  {{ twin.text }}
                </div>
              }
              @if (retentionNotice(); as notice) {
                <div
                  class="alert small py-2 mb-0"
                  [class]="noticeClass(notice)"
                  data-id="hilos-change-log-retention-notice"
                  [attr.data-kind]="notice.kind"
                >
                  @if (notice.kind === 'transfer') {
                    <i class="bi bi-truck me-1" aria-hidden="true"></i>
                  }
                  {{ notice.text }}
                </div>
              } @else {
                <div class="bg-body-tertiary rounded"></div>
              }
            </div>
            <hilos-edit-notice
              [kind]="editState().notice?.kind ?? null"
              [text]="editNoticeText()"
              dataId="hilos-change-log-retention-conflict"
            />
          </form>
        }
        <ng-template #modalActions let-requestClose="requestClose">
          <div
            hilosConflictActions
            [conflict]="editState().conflict"
            [disableSave]="!editSaveAvailable()"
            [saveLabel]="editSaveLabel()"
            (save)="submitEdit()"
            (acceptMine)="retentionEditor.keepMine()"
            (acceptTheirs)="retentionEditor.takeTheirs()"
          >
            <ng-template #cancelButton>
              <button
                #retentionCancel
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
                #retentionSave
                hilosLoadingButton
                class="btn-primary"
                [loading]="editAction().busy()"
                [disabled]="disabled"
                data-id="hilos-change-log-retention-save"
                (click)="onSave()"
              >
                {{ editSaveLabel() }}
              </button>
            </ng-template>
          </div>
        </ng-template>
      </hilos-modal>
    }
  `,
})
export class HilosChangeLogRetention {
  /** The live row for the retention edit session. */
  readonly overviewSource =
    input.required<ReadonlySignal<HilosChangeLogOverview | null>>()
  /** The overview currently shown on the page. */
  readonly overview = input.required<HilosChangeLogOverview | null>()
  /** The project's action lifecycle, when retention editing is available. */
  readonly actions = input<HilosChangeLogReceiptContext['actions']>()

  protected readonly heading = CHANGE_LOG_RETENTION_HEADING
  protected readonly copy = CHANGE_LOG_RETENTION_COPY
  protected readonly options = CHANGE_LOG_RETENTION_OPTIONS
  protected readonly editor = computed(() => {
    const actions = this.actions()
    if (!actions) return null
    return createHilosChangeLogRetentionEdit(
      this.overviewSource(),
      createHilosChangeLogRetentionActions({ actions }),
    )
  })
  protected readonly editOpen = signal(false)
  protected readonly editRow = signal<HilosChangeLogRetentionRow | null>(null)
  protected readonly editForm = signal<HilosChangeLogRetentionEditFields>({
    retentionMonths: HIDDEN_VALUE,
  })
  protected readonly editState = signal(
    hilosRowEditIdle<HilosChangeLogRetentionEditFields>({
      retentionMonths: HIDDEN_VALUE,
    }),
  )
  protected readonly editNoticeText = signal('')
  protected readonly editSaveLabel = signal('Save')
  protected readonly editSaving = signal(false)
  protected readonly editAction = signal(createHilosTrackedAction())
  protected readonly editHidden = computed(() =>
    isHiddenValue(this.editForm().retentionMonths),
  )
  protected readonly currentTerm = computed(() => {
    const months = this.overview()?.retentionMonths
    return typeof months === 'number' ? months : null
  })
  // The session closes a valid unchanged draft without dispatching a write.
  protected readonly editSaveAvailable = computed(() => {
    const { gone, conflict } = this.editState()
    const { retentionMonths } = this.editForm()
    return (
      this.editOpen() &&
      !gone &&
      !conflict &&
      this.currentTerm() !== null &&
      this.options.some((option) => option.months === retentionMonths)
    )
  })
  private readonly readerDisplay = hilosSignal(hilosReaderDisplay)
  private readonly lookOnly = injectLookOnly()
  private readonly saveButton = viewChild<
    unknown,
    ElementRef<HTMLButtonElement>
  >('retentionSave', { read: ElementRef })
  private readonly cancelButton =
    viewChild<ElementRef<HTMLButtonElement>>('retentionCancel')

  protected readonly formatRetentionRule = (
    months: Parameters<typeof formatChangeLogRetention>[0],
  ): string => {
    this.readerDisplay()
    return formatChangeLogRetention(months)
  }

  protected readonly retentionNotice = computed(() => {
    this.readerDisplay()
    const overview = this.overview()
    return changeLogRetentionNotice(
      this.editForm().retentionMonths,
      overview?.retentionMonths,
      overview?.retentionPreview,
    )
  })

  protected readonly retentionNoticeReserve = computed(() => {
    this.readerDisplay()
    const overview = this.overview()
    const reserve = new Map<string, HilosChangeLogRetentionNotice>()
    for (const option of this.options) {
      const notice = changeLogRetentionNotice(
        option.months,
        overview?.retentionMonths,
        overview?.retentionPreview,
      )
      if (notice !== null) reserve.set(notice.text, notice)
    }
    return [...reserve.values()]
  })

  constructor() {
    effect((onCleanup) => {
      const editor = this.editor()
      if (!editor) return
      editor.start()
      const stops = [
        mirrorHilosSignal(editor.opened, this.editOpen),
        mirrorHilosSignal(editor.row, this.editRow),
        mirrorHilosSignal(editor.form, this.editForm),
        mirrorHilosSignal(editor.state, this.editState),
        mirrorHilosSignal(editor.noticeText, this.editNoticeText),
        mirrorHilosSignal(editor.saveLabel, this.editSaveLabel),
        mirrorHilosSignal(editor.saving, this.editSaving),
      ]
      onCleanup(() => {
        for (const stop of stops) stop()
        editor.dispose()
      })
    })

    // Move focus before Save turns natively disabled.
    effect(() => {
      if (
        !this.editOpen() ||
        (this.editSaveAvailable() && !this.lookOnly.locked())
      )
        return
      const save = this.saveButton()?.nativeElement
      if (!save || save.ownerDocument.activeElement !== save) return
      const cancel = this.cancelButton()?.nativeElement
      const next =
        !this.editSaving() && cancel && !cancel.matches(':disabled')
          ? cancel
          : save.closest<HTMLElement>('[role="dialog"]')
      next?.focus({ preventScroll: true })
    })
  }

  protected noticeClass(notice: HilosChangeLogRetentionNotice): string {
    return notice.kind === 'transfer' ? 'alert-warning' : 'alert-secondary'
  }

  protected openEdit(): void {
    this.editAction.set(createHilosTrackedAction())
    this.editor()?.open()
  }

  protected changeTerm(retentionMonths: HilosChangeLogRetentionMonths): void {
    this.editor()?.patchForm({ retentionMonths })
  }

  protected submitEdit(event?: Event): void {
    event?.preventDefault()
    if (
      this.editSaveAvailable() &&
      !this.lookOnly.locked() &&
      !this.editSaving()
    )
      void this.editor()?.save(this.editAction().run)
  }
}

/** The Change Log overview and its journal and archive figures. */
@Component({
  selector: 'hilos-change-log-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosAdminPage,
    HilosChangeLogRetention,
    HilosLink,
    NgTemplateOutlet,
  ],
  template: `
    @let current = overview();
    <hilos-admin-page
      [page]="page"
      headKind="section"
      tabsLabel="Change Log pages"
    >
      <p class="text-body-secondary">{{ text.sectionNote }}</p>

      <div class="row row-cols-1 row-cols-sm-3 g-3 mb-4">
        <div class="col">
          @if (feedPath(); as path) {
            <a
              [hilosLink]="path"
              class="d-block border rounded-3 p-3 h-100 text-body text-decoration-none"
              data-id="hilos-change-log-link-feed"
            >
              <div
                class="d-flex align-items-center gap-2 text-body-secondary mb-1"
              >
                <i class="bi bi-database" aria-hidden="true"></i>
                <span class="small">{{ text.journalLabel }}</span>
              </div>
              <div
                class="fs-4 lh-1 mb-1"
                data-id="hilos-change-log-tile-journal"
              >
                {{ current ? journalEntries(current.journalEntries) : '—' }}
              </div>
              <div class="small text-body-secondary">
                {{ current ? journalNote(current) : '—' }}
              </div>
            </a>
          } @else {
            <div class="border rounded-3 p-3 h-100">
              <div
                class="d-flex align-items-center gap-2 text-body-secondary mb-1"
              >
                <i class="bi bi-database" aria-hidden="true"></i>
                <span class="small">{{ text.journalLabel }}</span>
              </div>
              <div
                class="fs-4 lh-1 mb-1"
                data-id="hilos-change-log-tile-journal"
              >
                {{ current ? journalEntries(current.journalEntries) : '—' }}
              </div>
              <div class="small text-body-secondary">
                {{ current ? journalNote(current) : '—' }}
              </div>
            </div>
          }
        </div>
        <div class="col">
          <ng-template #archiveTile>
            @let figures = archive();
            <div
              class="d-flex align-items-center gap-2 text-body-secondary mb-1"
            >
              <i class="bi bi-archive" aria-hidden="true"></i>
              <span class="small">{{ text.archiveLabel }}</span>
            </div>
            <div class="fs-4 lh-1 mb-1" data-id="hilos-change-log-tile-archive">
              {{ figures.count }}
            </div>
            @if (figures.databaseNote) {
              <div class="small text-body-secondary">
                {{ figures.databaseNote }}
              </div>
            }
            @if (figures.fileNote) {
              <div class="small text-body-secondary">
                {{ figures.fileNote }}
              </div>
            }
          </ng-template>
          @if (archivePath(); as path) {
            <a
              [hilosLink]="path"
              [attr.aria-label]="text.archiveLabel"
              class="d-block border rounded-3 p-3 h-100 text-body text-decoration-none"
              data-id="hilos-change-log-link-archive"
            >
              <ng-container [ngTemplateOutlet]="archiveTile" />
            </a>
          } @else {
            <div class="border rounded-3 p-3 h-100">
              <ng-container [ngTemplateOutlet]="archiveTile" />
            </div>
          }
        </div>
        <div class="col">
          @if (tablesPath(); as path) {
            <a
              [hilosLink]="path"
              class="d-block border rounded-3 p-3 h-100 text-body text-decoration-none"
              data-id="hilos-change-log-link-tables"
            >
              <div
                class="d-flex align-items-center gap-2 text-body-secondary mb-1"
              >
                <i class="bi bi-table" aria-hidden="true"></i>
                <span class="small">{{ text.trackedLabel }}</span>
              </div>
              <div
                class="fs-4 lh-1 mb-1"
                data-id="hilos-change-log-tile-tracked"
              >
                {{ current ? coverage(current) : '—' }}
              </div>
              <div class="small text-body-secondary">
                {{ text.trackedNote }}
              </div>
            </a>
          } @else {
            <div class="border rounded-3 p-3 h-100">
              <div
                class="d-flex align-items-center gap-2 text-body-secondary mb-1"
              >
                <i class="bi bi-table" aria-hidden="true"></i>
                <span class="small">{{ text.trackedLabel }}</span>
              </div>
              <div
                class="fs-4 lh-1 mb-1"
                data-id="hilos-change-log-tile-tracked"
              >
                {{ current ? coverage(current) : '—' }}
              </div>
              <div class="small text-body-secondary">
                {{ text.trackedNote }}
              </div>
            </div>
          }
        </div>
      </div>
      <hilos-change-log-retention
        [overviewSource]="overviewSource()"
        [overview]="current"
        [actions]="context().actions"
      />
    </hilos-admin-page>
  `,
})
export class HilosChangeLogPage {
  /** The project's connection, page scope, and optional retention actions. */
  readonly context = input.required<
    HilosChangeLogContext &
      Partial<Pick<HilosChangeLogReceiptContext, 'actions'>>
  >()

  protected readonly page = HilosPages.CHANGE_LOG
  protected readonly text = {
    sectionNote: CHANGE_LOG_SECTION_NOTE,
    journalLabel: CHANGE_LOG_TILE_JOURNAL_LABEL,
    archiveLabel: CHANGE_LOG_TILE_ARCHIVE_LABEL,
    trackedLabel: CHANGE_LOG_TILE_TRACKED_LABEL,
    trackedNote: CHANGE_LOG_TILE_TRACKED_NOTE,
  } as const
  protected readonly journalEntries = (entries: number): string => {
    this.readerDisplay()
    return formatChangeLogEntries(entries)
  }
  protected readonly journalNote = (
    overview: HilosChangeLogOverview,
  ): string => {
    this.readerDisplay()
    return changeLogJournalNote(overview)
  }
  protected readonly coverage = formatChangeLogCoverage
  private readonly readerDisplay = hilosSignal(hilosReaderDisplay)
  private readonly router = inject(HILOS_ROUTER)
  private readonly identity = hilosSignal(this.router.pageIdentity)
  private readonly route = hilosSignal(this.router.currentRoute)
  private readonly tabs = computed(() =>
    hilosTabLinks(
      this.identity()?.pageTabs ?? [],
      this.route().params,
      this.router.resolvePath,
    ),
  )
  protected readonly feedPath = computed(
    () =>
      this.tabs().find((tab) => tab.page === HilosPages.CHANGE_LOG_FEED)?.to,
  )
  protected readonly archivePath = computed(
    () =>
      this.tabs().find((tab) => tab.page === HilosPages.CHANGE_LOG_ARCHIVE)?.to,
  )
  protected readonly tablesPath = computed(
    () =>
      this.tabs().find((tab) => tab.page === HilosPages.CHANGE_LOG_TABLES)?.to,
  )
  protected readonly overviewSource = computed(() => {
    const section = this.context().scopes.pageDataSignal(
      CHANGE_LOG_OVERVIEW_SECTION,
    )
    return computedSignal(() => readHilosChangeLogOverview(section.get()))
  })
  protected readonly overview = signal<HilosChangeLogOverview | null>(null)
  protected readonly archive = computed(() => {
    this.readerDisplay()
    return formatChangeLogArchive(this.overview()?.archive)
  })

  constructor() {
    effect((onCleanup) => {
      onCleanup(mirrorHilosSignal(this.overviewSource(), this.overview))
    })
  }
}
