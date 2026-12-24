<!-- HilosBackupPage — the framework Hilos backup page (HilosPages.BACKUP): the
stored-backup list inside the admin shell, with its row actions. The list is live
— rows arrive over the socket from the backup runtime index, and a run in flight is
not one of them: it stands as the bar above the table, with the caption the core
assembles out of the bar's own figures (HIL-820). Its actions (create, asked for
its scope in the dialog the table's main action opens; per-row delete, per-row
keep toggle, per-row restore) are the core headless's
(createHilosBackupsActions); each dispatches a tracked action and
surfaces the backend's failure (authoritative-backend). Restore is the
destructive one: it is offered as a button only where the backend says so
(everywhere but production), it confirms by typing the archive id, and while it
runs the addressed progress frames are the only live thing on the page — the
node is frozen and the table sends nothing. Once it ends, the node stands in a
verification window, and the one browser that started the restore is offered a
link to the Maintenance controls — the backend answers that personally in the
page-data section, so a second admin looking at the same page sees nothing. A
separate pointer leads to the verifier circle tab in Maintenance. All table logic,
the row view-model, and what the list declares about its frame — columns, search,
the scope and period filters, the create button as its main action, empty state —
are the core headless's too; this view owns only the markup (and the create dialog
that main action opens), so a project mounts it by passing its HilosBackupsContext.
Bootstrap classes only (styling-rules.md). -->
<script setup lang="ts">
import {
  backupMigrationBehind,
  backupMigrationNotes,
  backupProgressPercent,
  createBackupProgressClock,
  createHilosBackupDelete,
  createHilosBackupsActions,
  createHilosBackupsReopenGate,
  createHilosBackupsRestoreGate,
  createHilosBackupsTable,
  createHilosRestoreProgress,
  formatBackupChecksum,
  formatBackupOutOfReach,
  formatBackupShipping,
  formatBackupDuration,
  formatBackupProgressLabel,
  formatBackupRunCaption,
  formatBackupJournalArchiveBadge,
  formatBackupJournalArchiveBadgeName,
  formatBackupJournalArchiveMonth,
  formatBackupJournalArchiveNotice,
  formatBackupJournalArchiveReason,
  formatBackupRunTitle,
  formatBackupSize,
  formatRestoreCliCommand,
  formatRestoreOutcomeLine,
  hasBackupFailureDetail,
  hasRestoreOutcome,
  HILOS_BACKUP_CIRCLE_TAB_POINTER_COPY,
  HILOS_BACKUP_CIRCLE_TAB_POINTER_PATH,
  HILOS_BACKUP_MAINTENANCE_PATH,
  HILOS_BACKUP_VERIFICATION_COPY,
  HILOS_BACKUP_SCOPES,
  isBackupChecksumMismatch,
  isBackupShipFailed,
  isBackupJournalArchiveIncomplete,
  isBackupDeletable,
  isBackupKeepable,
  isBackupMigrationRefused,
  isBackupOutOfReach,
  isBackupRestorable,
  isBackupSubsystemBusy,
  offersBackupRestore,
  type HilosBackupRow,
  type HilosBackupsContext,
} from '@hilos/core/admin/backup'
import { formatHilosNodeLabel } from '@hilos/core/admin/daemon'
import {
  formatMoment,
  HilosPages,
  hilosReaderDisplay,
  isHiddenValue,
  type Hideable,
} from '@hilos/core/base'
import { computed, onMounted, onUnmounted, ref, shallowRef, watch } from 'vue'

import HilosActionError from '../../HilosActionError.vue'
import HilosActionReason from '../../HilosActionReason.vue'
import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosHiddenMark from '../../HilosHiddenMark.vue'
import HilosHideable from '../../HilosHideable.vue'
import HilosLink from '../../HilosLink.vue'
import HilosLongText from '../../HilosLongText.vue'
import HilosModal from '../../HilosModal.vue'
import HilosSwitch from '../../HilosSwitch.vue'
import HilosViewportTable from '../../HilosViewportTable.vue'
import LoadingButton from '../../LoadingButton.vue'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'

const props = defineProps<{
  /** The project context: scope stores, the connection, and the action lifecycle. */
  context: HilosBackupsContext
}>()

const readerDisplay = useSignal(hilosReaderDisplay)

function time(moment: string | null | undefined): string {
  void readerDisplay.value
  return formatMoment(moment ?? '', { kind: 'dateTime' }) ?? '—'
}

function size(row: HilosBackupRow): string {
  void readerDisplay.value
  return formatBackupSize(row)
}

function checksum(row: HilosBackupRow): string {
  void readerDisplay.value
  return formatBackupChecksum(row)
}

function shipping(row: HilosBackupRow): string {
  void readerDisplay.value
  return formatBackupShipping(row)
}

// The create dialog's open state stands above the factory: what the table's main
// action presses is the opener below, and the factory takes it as an argument.
const createOpen = ref(false)
const backups = createHilosBackupsTable(props.context, { openCreate })
const backupsTable = backups.controller
const backupDelete = createHilosBackupDelete(props.context, backups)
const { sendBackupCreate, sendBackupSetKeep, sendBackupRestore } =
  createHilosBackupsActions(props.context)

// What this installation offers for restoring, and the live frames a restore this
// tab started sends back while the node is frozen.
const restoreGate = useSignal(createHilosBackupsRestoreGate(props.context))
// Whether THIS browser is the one that may end the verification window a restore left
// the node in. Personal to the subscription, so a second admin's tab reads false.
const reopenOffered = useSignal(createHilosBackupsReopenGate(props.context))
const restoreProgress = createHilosRestoreProgress(props.context.connection)
const restoreStatus = useSignal(restoreProgress.status)

// The ticker of the restore panel: its percentage moves with wall time, while its
// addressed frame only speaks on a change of phase. The create run needs none of this —
// its figures arrive counted on the table's bar.
const progressClock = createBackupProgressClock()
const progressNow = useSignal(progressClock.now)
const restorePercent = computed(() =>
  restoreStatus.value === null
    ? null
    : backupProgressPercent(restoreStatus.value, progressNow.value),
)
const restoreProgressLabel = computed(() =>
  restoreStatus.value === null
    ? ''
    : formatBackupProgressLabel(restoreStatus.value, progressNow.value),
)
// The run in flight is the table's own bar, which lives outside the window: the button
// therefore stays honest on every page of the list, not only on the one the run was on.
const tableProgress = useSignal(backupsTable.progress.table)
const subsystemBusy = computed(() =>
  isBackupSubsystemBusy(tableProgress.value, restoreStatus.value),
)

// Bind the server-windowed table to the connection on mount, request the first
// window, and unbind on unmount.
onMounted(() => {
  backups.start()
  backupDelete.start()
  restoreProgress.start()
})
onUnmounted(() => {
  backupDelete.dispose()
  backups.dispose()
  restoreProgress.dispose()
  progressClock.dispose()
})

/**
 * Why an archive cannot be restored right now, or null when it can; the hidden
 * value when the reason is the migration gate's notice and a viewer of the admin
 * view mode is sent it hidden — the dialog then shows the mark. The button
 * stays visible and a live "why" button beside it opens this sentence, so the
 * answer arrives before the click rather than as a toast after it. It is not the
 * button's title: a disabled button gets no mouse events, so its title never shows
 * (docs/agents/frontend/accessibility.md).
 *
 * @param row The backup row the button belongs to.
 */
function restoreBlockedReason(row: HilosBackupRow): Hideable<string> | null {
  // An archive on another node's disk is out of reach whatever else is true of it.
  const outOfReach = formatBackupOutOfReach(row)
  if (outOfReach !== null) {
    return outOfReach
  }
  if (isBackupChecksumMismatch(row)) {
    return 'This archive does not match its recorded checksum'
  }
  // What makes the archive unusable forever comes before what the subsystem is
  // doing right now: waiting for the current run would not make this one restorable.
  if (isBackupMigrationRefused(row)) {
    return (
      row.restoreMigrationNotice ??
      'This archive was taken on newer code; there is no downgrade path'
    )
  }
  // The shared predicate has the last word on whether the archive may be replayed at
  // all: a rule added there and not worded here must still disable the button.
  if (!isBackupRestorable(row)) {
    return 'This archive cannot be restored'
  }

  return subsystemBusy.value
    ? 'The backup subsystem is busy; wait for the current run to end'
    : null
}

// An archive another node holds stays in the list, muted cell by cell: the row and its
// cells belong to the table, so the mark is worn by a wrapper this page draws inside
// each cell. The controls take none: a button carries its own color, and a wrapper
// around them would fold the controls a card stacks full width into a single item.
function outOfReachClass(row: HilosBackupRow): string | undefined {
  return isBackupOutOfReach(row) ? 'text-body-secondary' : undefined
}

// Create dialog: the table's main action opens it, the scope is picked inside, and
// the command leaves from its confirm button as a tracked action. Opening resets
// the scope to the first one on purpose — a choice remembered from a minute ago is
// the very slip the dialog exists to prevent — and clears the last refusal, which
// otherwise stands as the first line of the body for as long as the dialog is open.
const createScope = ref(HILOS_BACKUP_SCOPES[0].value)
const createAction = useTrackedAction()
const {
  busy: createBusy,
  run: runCreateAction,
  clearError: clearCreateError,
} = createAction

function openCreate(): void {
  clearCreateError()
  createScope.value = HILOS_BACKUP_SCOPES[0].value
  createOpen.value = true
}

function closeCreate(): void {
  createOpen.value = false
}

async function submitCreate(): Promise<void> {
  if (createBusy.value) {
    return
  }
  if (await runCreateAction(sendBackupCreate(createScope.value))) {
    closeCreate()
  }
}

// Keep toggle: a per-row switch dispatched as a tracked action; the row stays
// authoritative (the switch reflects the live row's keep, never an optimistic flip).
const { busy: keepBusy, run: runKeepAction } = useTrackedAction()
const keepPendingId = ref<string | null>(null)

async function toggleKeep(row: HilosBackupRow, next: boolean): Promise<void> {
  if (keepBusy.value) {
    return
  }
  keepPendingId.value = row.id
  await runKeepAction(sendBackupSetKeep(row.id, next))
  keepPendingId.value = null
}

const deleteOpenState = useSignal(backupDelete.openState)
const deleteTarget = useSignal(backupDelete.target)
const deleteSaving = useSignal(backupDelete.saving)
const deleteAvailable = useSignal(backupDelete.submitAvailable)
const deleteNotice = useSignal(backupDelete.notice)
const deleteOpen = computed({
  get: () => deleteOpenState.value,
  set: (open: boolean) => {
    if (!open) backupDelete.close()
  },
})
const deleteAction = shallowRef(useTrackedAction())
watch(
  deleteTarget,
  (target) => {
    deleteAction.value = useTrackedAction({
      isCurrent: () => target !== null && backupDelete.target.get() === target,
    })
  },
  { flush: 'sync' },
)

// Failure-detail dialog: a read-only view of a failed backup's stored reason. It
// holds a snapshot of the row it opened on, so a parallel delete or rotation does
// not close it; the text is already in the row, so there is no server request.
const detailsOpen = ref(false)
const detailsRow = ref<HilosBackupRow | null>(null)

function openDetails(row: HilosBackupRow): void {
  detailsRow.value = row
  detailsOpen.value = true
}

// Copy-failure dialog: why the last copy of an archive off the machine did not make
// it. The word stays in the cell; the reason is one click away rather than in a title
// no phone and no screen reader reaches.
const shipErrorOpen = ref(false)
const shipErrorRow = ref<HilosBackupRow | null>(null)

function openShipError(row: HilosBackupRow): void {
  shipErrorRow.value = row
  shipErrorOpen.value = true
}

// Journal archive dialog: the months a completed full copy was published without,
// each with why its file was not taken. The status stays success; the badge beside it
// or under it, itself the button, is what says the copy is short of them.
const journalArchiveOpen = ref(false)
const journalArchiveRow = ref<HilosBackupRow | null>(null)

function openJournalArchive(row: HilosBackupRow): void {
  journalArchiveRow.value = row
  journalArchiveOpen.value = true
}

// Restore dialog: the destructive one. Confirmation is typing the archive's id —
// the one barrier muscle memory cannot pass, and the one that makes the operator
// read WHICH archive they picked, since the likely mistake here is restoring the
// wrong one rather than clicking the wrong button.
const restoreOpen = ref(false)
const restoreRow = ref<HilosBackupRow | null>(null)
// The migration notes the confirmation lists — one mark when they are hidden.
const restoreNotes = computed(() =>
  restoreRow.value ? backupMigrationNotes(restoreRow.value) : [],
)
const restoreTyped = ref('')
const restoreAction = useTrackedAction()
const {
  busy: restoreBusy,
  run: runRestoreAction,
  clearError: clearRestoreError,
} = restoreAction
const restoreConfirmed = computed(
  () => restoreRow.value !== null && restoreTyped.value === restoreRow.value.id,
)

function openRestore(row: HilosBackupRow): void {
  clearRestoreError()
  restoreRow.value = row
  restoreTyped.value = ''
  restoreOpen.value = true
}

function closeRestore(): void {
  restoreOpen.value = false
}

async function submitRestore(): Promise<void> {
  const row = restoreRow.value
  if (!row || restoreBusy.value || !restoreConfirmed.value) {
    return
  }
  if (await runRestoreAction(sendBackupRestore(row.id))) {
    closeRestore()
  }
}

// CLI instruction dialog: what the production surface offers instead of a button.
const cliOpen = ref(false)
const cliRow = ref<HilosBackupRow | null>(null)
// The migration notes the command dialog lists — one mark when they are hidden.
const cliNotes = computed(() =>
  cliRow.value ? backupMigrationNotes(cliRow.value) : [],
)

function openCli(row: HilosBackupRow): void {
  cliRow.value = row
  cliOpen.value = true
}

// Restore-outcome dialog: how the last restore of this archive ended, read from the
// row, so it survives the reload the successful path ends with.
const outcomeOpen = ref(false)
const outcomeRow = ref<HilosBackupRow | null>(null)

function openOutcome(row: HilosBackupRow): void {
  outcomeRow.value = row
  outcomeOpen.value = true
}
</script>

<template>
  <HilosAdminPage :page="HilosPages.BACKUP" head-kind="section">
    <div
      v-if="restoreStatus"
      class="alert"
      :class="
        restoreStatus.outcome === 'error'
          ? 'alert-danger'
          : restoreStatus.outcome === 'success'
            ? 'alert-success'
            : 'alert-info'
      "
      role="status"
      data-id="hilos-backup-restore-phase"
    >
      <div class="fw-semibold">
        Restore {{ restoreStatus.backupId }} · {{ restoreStatus.phase }}
      </div>
      <div v-if="restoreStatus.outcome === 'success'" class="small">
        {{ formatRestoreOutcomeLine(restoreStatus) }}
      </div>
      <div v-else-if="restoreStatus.outcome === 'error'" class="small">
        <div>{{ restoreStatus.failureReason }}</div>
        <div v-if="restoreStatus.databaseTouched">
          The database was already being replaced when this failed.
        </div>
        <div v-if="!restoreStatus.rehydrateComplete">
          The system stays closed: not every process re-read the replaced
          database. Open it in Maintenance (<code>{{
            HILOS_BACKUP_MAINTENANCE_PATH
          }}</code
          >) or from the CLI with <code>php cli.php protected-mode:open</code>.
        </div>
      </div>
      <template v-else>
        <div
          class="progress mt-2"
          role="progressbar"
          aria-label="Restore progress"
          aria-valuemin="0"
          aria-valuemax="100"
          :aria-valuenow="restorePercent ?? undefined"
          data-id="hilos-backup-progress-bar"
        >
          <div
            :class="
              restorePercent === null
                ? 'progress-bar progress-bar-striped progress-bar-animated'
                : 'progress-bar'
            "
            :style="{ width: `${restorePercent ?? 100}%` }"
          ></div>
        </div>
        <div class="small" data-id="hilos-backup-progress-label">
          {{ restoreProgressLabel }}
        </div>
      </template>
    </div>

    <div
      v-if="reopenOffered"
      class="alert alert-warning"
      role="status"
      data-id="hilos-backup-reopen-panel"
    >
      <div class="fw-semibold">{{ HILOS_BACKUP_VERIFICATION_COPY.title }}</div>
      <div class="small">{{ HILOS_BACKUP_VERIFICATION_COPY.body }}</div>
      <HilosLink
        :to="HILOS_BACKUP_MAINTENANCE_PATH"
        class="btn btn-warning btn-sm mt-2"
        data-id="hilos-backup-reopen"
      >
        {{ HILOS_BACKUP_VERIFICATION_COPY.button }}
        <i class="bi bi-box-arrow-up-right ms-1" aria-hidden="true"></i>
      </HilosLink>
    </div>

    <div class="card mb-3" data-id="hilos-backup-circle-pointer">
      <div class="card-body d-flex flex-wrap align-items-start gap-3">
        <i class="bi bi-people fs-3 text-body-secondary" aria-hidden="true"></i>
        <div class="flex-grow-1">
          <div class="fw-semibold">
            {{ HILOS_BACKUP_CIRCLE_TAB_POINTER_COPY.title }}
          </div>
          <div class="small text-body-secondary">
            {{ HILOS_BACKUP_CIRCLE_TAB_POINTER_COPY.body }}
          </div>
        </div>
        <HilosLink
          :to="HILOS_BACKUP_CIRCLE_TAB_POINTER_PATH"
          class="btn btn-outline-primary btn-sm text-nowrap"
          data-id="hilos-backup-circle-pointer-open"
          >{{ HILOS_BACKUP_CIRCLE_TAB_POINTER_COPY.open
          }}<i class="bi bi-box-arrow-up-right ms-1" aria-hidden="true"></i
        ></HilosLink>
      </div>
    </div>

    <HilosViewportTable :controller="backupsTable">
      <template #table-progress="{ progress }">
        <template v-if="formatBackupRunTitle(progress)">
          <strong>{{ formatBackupRunTitle(progress) }}</strong
          >{{ ` — ${formatBackupRunCaption(progress, false)}` }}
        </template>
        <template v-else>{{
          formatBackupRunCaption(progress, false)
        }}</template>
      </template>
      <template #table-progress-announcement="{ progress }">{{
        formatBackupRunCaption(progress)
      }}</template>
      <template #cell-createdAt="{ row }">
        <span :class="outOfReachClass(row)" data-id="hilos-backup-created-at">
          <span class="text-nowrap">{{ time(row.createdAt) }}</span>
          <template v-if="row.holderNode !== null">
            {{ ' ' }}
            <span
              class="badge text-bg-secondary"
              :title="formatBackupOutOfReach(row) ?? undefined"
              :data-id="`hilos-backup-holder-${row.id}`"
              >{{
                formatHilosNodeLabel(row.holderNode, row.holderNodeName)
              }}</span
            ><span class="visually-hidden">{{
              formatBackupOutOfReach(row)
            }}</span>
          </template>
        </span>
      </template>
      <template #cell-env="{ row }">
        <span :class="outOfReachClass(row)">{{ row.env || '—' }}</span>
      </template>
      <template #cell-scope="{ row }">
        <span :class="outOfReachClass(row)">
          <code>{{ row.scope || '—' }}</code>
        </span>
      </template>
      <template #cell-sizeBytes="{ row }">
        <span :class="outOfReachClass(row)">{{ size(row) }}</span>
      </template>
      <template #cell-checksumState="{ row }">
        <span :class="outOfReachClass(row)">
          <span
            data-id="hilos-backup-checksum"
            :class="
              isBackupChecksumMismatch(row)
                ? 'text-danger fw-semibold'
                : undefined
            "
            >{{ checksum(row) }}</span
          >
        </span>
      </template>
      <template #cell-shipState="{ row }">
        <span :class="outOfReachClass(row)">
          <span
            data-id="hilos-backup-shipping"
            :class="
              isBackupShipFailed(row) ? 'text-danger fw-semibold' : undefined
            "
            >{{ shipping(row) }}</span
          >
          <button
            v-if="isBackupShipFailed(row) && row.shipError !== null"
            type="button"
            class="btn btn-sm btn-outline-secondary ms-1"
            title="Why the copy failed"
            aria-label="Why the copy failed"
            :data-id="`hilos-backup-ship-why-${row.id}`"
            @click="openShipError(row)"
          >
            <i class="bi bi-question-circle" aria-hidden="true"></i>
          </button>
        </span>
      </template>
      <template #cell-durationSeconds="{ row }">
        <span :class="outOfReachClass(row)">{{
          formatBackupDuration(row)
        }}</span>
      </template>
      <template #cell-status="{ row }">
        <div :class="outOfReachClass(row)">
          <span class="d-inline-flex flex-wrap align-items-center gap-1">
            <span v-if="row.finished === true" class="badge text-bg-success">{{
              row.status
            }}</span>
            <span v-else class="badge text-bg-danger">{{ row.status }}</span>
            <button
              v-if="isBackupJournalArchiveIncomplete(row)"
              type="button"
              class="badge text-bg-warning border-0"
              :title="formatBackupJournalArchiveBadgeName(row)"
              :aria-label="formatBackupJournalArchiveBadgeName(row)"
              :data-id="`hilos-backup-journal-archive-${row.id}`"
              @click="openJournalArchive(row)"
            >
              <i class="bi bi-journal-x me-1" aria-hidden="true"></i
              >{{ formatBackupJournalArchiveBadge(row) }}
            </button>
          </span>
        </div>
      </template>
      <template #cell-restoreOutcome="{ row }">
        <span :class="outOfReachClass(row)">
          <button
            v-if="hasRestoreOutcome(row)"
            type="button"
            class="btn btn-sm p-0 border-0 bg-transparent"
            :title="`Show how the restore of ${row.id} ended`"
            :data-id="`hilos-backup-restore-outcome-${row.id}`"
            @click="openOutcome(row)"
          >
            <span
              class="badge"
              :class="
                row.restoreOutcome === 'success'
                  ? 'text-bg-success'
                  : 'text-bg-danger'
              "
              >{{ row.restoreOutcome }}</span
            >
          </button>
          <span v-else-if="row.restorePhase" class="badge text-bg-info">{{
            row.restorePhase
          }}</span>
          <!-- What happened to this archive outranks what could: the badge speaks
          only where no restore of it has anything to report. -->
          <span
            v-else-if="isBackupMigrationRefused(row)"
            class="badge text-bg-danger"
            :data-id="`hilos-backup-migration-${row.id}`"
            >incompatible</span
          >
          <span
            v-else-if="backupMigrationBehind(row) !== null"
            class="badge text-bg-warning"
            :data-id="`hilos-backup-migration-${row.id}`"
            >+{{ backupMigrationBehind(row) }} migrations</span
          >
          <span v-else class="text-body-secondary">—</span>
        </span>
      </template>
      <template #cell-keep="{ row }">
        <div :class="outOfReachClass(row)">
          <div v-if="isBackupKeepable(row)" class="d-inline-block">
            <HilosSwitch
              class="m-0"
              :checked="row.keep"
              :busy="keepBusy && keepPendingId === row.id"
              :disabled="keepBusy"
              :aria-label="
                row.keep ? 'Unpin from rotation' : 'Pin out of rotation'
              "
              :title="row.keep ? 'Unpin from rotation' : 'Pin out of rotation'"
              :data-id="`hilos-backup-keep-${row.id}`"
              @toggle="toggleKeep(row, $event)"
            />
          </div>
          <span v-else class="text-body-secondary">—</span>
        </div>
      </template>
      <template #cell-actions="{ row }">
        <button
          v-if="hasBackupFailureDetail(row)"
          type="button"
          class="btn btn-sm btn-outline-secondary"
          title="Show failure reason"
          aria-label="Show failure reason"
          :data-id="`hilos-backup-details-${row.id}`"
          @click="openDetails(row)"
        >
          <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
        </button>
        <template v-if="offersBackupRestore(row)">
          <template v-if="restoreGate.uiEnabled">
            <!-- The shared "why" of a dark restore button shows whatever
            restoreBlockedReason() returns rather than knowing the cases, so a
            reason added there is shown here without a word changed. -->
            <HilosActionReason
              :reason="restoreBlockedReason(row)"
              label="Why this backup cannot be restored"
              :title="`Cannot restore · ${row.id}`"
            />
            <button
              type="button"
              class="btn btn-sm btn-outline-warning"
              :disabled="restoreBlockedReason(row) !== null"
              title="Restore this backup"
              aria-label="Restore this backup"
              :data-id="`hilos-backup-restore-${row.id}`"
              @click="openRestore(row)"
            >
              <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
            </button>
          </template>
          <button
            v-else
            type="button"
            class="btn btn-sm btn-outline-secondary"
            title="How to restore this backup"
            aria-label="How to restore this backup"
            :data-id="`hilos-backup-restore-cli-${row.id}`"
            @click="openCli(row)"
          >
            <i class="bi bi-terminal" aria-hidden="true"></i>
          </button>
        </template>
        <button
          v-if="isBackupDeletable(row)"
          type="button"
          class="btn btn-sm btn-outline-danger"
          title="Delete backup"
          aria-label="Delete backup"
          :data-id="`hilos-backup-delete-${row.id}`"
          @click="backupDelete.open(row.id)"
        >
          <i class="bi bi-trash" aria-hidden="true"></i>
        </button>
      </template>
    </HilosViewportTable>

    <HilosModal
      v-model="deleteOpen"
      :title="deleteTarget ? `Delete · ${deleteTarget.id}` : 'Delete backup'"
      :busy="deleteSaving"
      initial-focus="dialog"
    >
      <HilosActionError
        :action="deleteAction"
        details-title="Couldn't delete the backup"
      />
      <p class="mb-0 text-body-secondary">
        This permanently deletes the backup archive and its metadata. A pinned
        backup is deleted too — the pin only protects it from rotation.
      </p>
      <p v-if="deleteTarget" class="mb-0 mt-2">
        <code>{{ deleteTarget.id }}</code>
      </p>
      <HilosEditNotice
        :kind="deleteNotice?.kind ?? null"
        :text="deleteNotice?.text ?? ''"
        data-id="hilos-backup-delete-notice"
      />
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="deleteSaving"
          data-id="hilos-backup-delete-cancel"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-danger"
          :loading="deleteSaving"
          :disabled="!deleteAvailable"
          data-id="hilos-backup-delete-confirm"
          @click="backupDelete.submit(deleteAction.run)"
        >
          Delete
        </LoadingButton>
      </template>
    </HilosModal>

    <HilosModal
      v-model="detailsOpen"
      :title="detailsRow ? `Backup failed · ${detailsRow.id}` : 'Backup failed'"
      initial-focus="dialog"
    >
      <HilosHideable
        v-slot="{ value }"
        :value="detailsRow?.failureReason ?? ''"
      >
        <HilosLongText
          kind="prose"
          :text="value"
          data-id="hilos-backup-details-text"
        />
      </HilosHideable>
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          data-id="hilos-backup-details-close"
          @click="requestClose"
        >
          Close
        </button>
      </template>
    </HilosModal>

    <HilosModal
      v-model="shipErrorOpen"
      :title="shipErrorRow ? `Copy failed · ${shipErrorRow.id}` : 'Copy failed'"
      initial-focus="dialog"
    >
      <HilosHideable v-slot="{ value }" :value="shipErrorRow?.shipError ?? ''">
        <HilosLongText
          kind="prose"
          :text="value"
          data-id="hilos-backup-ship-error-text"
        />
      </HilosHideable>
      <template #actions="{ requestClose }">
        <button type="button" class="btn btn-secondary" @click="requestClose">
          Close
        </button>
      </template>
    </HilosModal>

    <HilosModal
      v-model="journalArchiveOpen"
      :title="
        journalArchiveRow
          ? `Journal incomplete · ${journalArchiveRow.id}`
          : 'Journal incomplete'
      "
      initial-focus="dialog"
    >
      <template v-if="journalArchiveRow">
        <p class="mb-2">
          {{ formatBackupJournalArchiveNotice(journalArchiveRow) }}
        </p>
        <ul class="list-group" data-id="hilos-backup-journal-archive-months">
          <li
            v-for="omission in journalArchiveRow.journalArchiveOmissions"
            :key="omission.month"
            class="list-group-item d-flex justify-content-between gap-3 px-2 py-1"
          >
            <span class="fw-medium">{{
              formatBackupJournalArchiveMonth(omission)
            }}</span>
            <span class="text-body-secondary text-end">{{
              formatBackupJournalArchiveReason(omission)
            }}</span>
          </li>
        </ul>
      </template>
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          data-id="hilos-backup-journal-archive-close"
          @click="requestClose"
        >
          Close
        </button>
      </template>
    </HilosModal>

    <HilosModal
      v-model="restoreOpen"
      :title="restoreRow ? `Restore · ${restoreRow.id}` : 'Restore backup'"
      :busy="restoreBusy"
      @cancel="closeRestore"
    >
      <HilosActionError
        :action="restoreAction"
        details-title="Couldn't start the restore"
      />
      <p class="mb-2">
        This overwrites every database of this installation with the contents of
        the archive. Everyone else is shown a maintenance screen until it ends,
        and if the system does not come back on its own it is reopened from the
        CLI.
      </p>
      <p v-if="restoreRow" class="mb-2 text-body-secondary">
        Archive taken in
        <code>{{ restoreRow.env || 'an unnamed environment' }}</code> → this
        installation is <code>{{ restoreGate.targetEnv || 'unnamed' }}</code>
      </p>
      <p
        v-if="isHiddenValue(restoreNotes)"
        class="mb-2"
        data-id="hilos-backup-migration-notes"
      >
        <HilosHiddenMark />
      </p>
      <ul
        v-else-if="restoreNotes.length > 0"
        class="mb-2 ps-3 text-body-secondary"
        data-id="hilos-backup-migration-notes"
      >
        <li v-for="note in restoreNotes" :key="note">
          {{ note }}
        </li>
      </ul>
      <label class="form-label" for="hilos-backup-restore-id">
        Type the archive id to confirm
      </label>
      <input
        id="hilos-backup-restore-id"
        v-model="restoreTyped"
        type="text"
        class="form-control"
        autocomplete="off"
        :disabled="restoreBusy"
        :placeholder="restoreRow?.id"
        data-id="hilos-backup-restore-id"
        data-autofocus
      />
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="restoreBusy"
          data-id="hilos-backup-restore-cancel"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-warning"
          :loading="restoreBusy"
          :disabled="!restoreConfirmed"
          data-id="hilos-backup-restore-confirm"
          @click="submitRestore"
        >
          Restore
        </LoadingButton>
      </template>
    </HilosModal>

    <HilosModal
      v-model="cliOpen"
      :title="cliRow ? `How to restore · ${cliRow.id}` : 'How to restore'"
      :copy-text="cliRow ? formatRestoreCliCommand(cliRow) : ''"
      initial-focus="dialog"
    >
      <p class="mb-2 text-body-secondary">
        Restoring is not offered from the browser on this environment. Run this
        on the machine that hosts the installation:
      </p>
      <HilosLongText
        kind="output"
        :text="cliRow ? formatRestoreCliCommand(cliRow) : ''"
        data-id="hilos-backup-restore-cli-text"
      />
      <!-- What the "why" dialog of a dark restore button says where there is a
      button: an operator on production learns of an incompatible archive here, not
      from the command refusing after they have walked to the terminal. -->
      <p
        v-if="isHiddenValue(cliNotes)"
        class="mt-2 mb-0"
        data-id="hilos-backup-migration-cli-notes"
      >
        <HilosHiddenMark />
      </p>
      <ul
        v-else-if="cliNotes.length > 0"
        class="mt-2 mb-0 ps-3 text-body-secondary"
        data-id="hilos-backup-migration-cli-notes"
      >
        <li v-for="note in cliNotes" :key="note">
          {{ note }}
        </li>
      </ul>
      <template #actions="{ requestClose }">
        <button type="button" class="btn btn-primary" @click="requestClose">
          Close
        </button>
      </template>
    </HilosModal>

    <HilosModal
      v-model="outcomeOpen"
      :title="
        outcomeRow ? `Restore · ${outcomeRow.id}` : 'Restore of this backup'
      "
      initial-focus="dialog"
    >
      <p class="mb-2" data-id="hilos-backup-restore-outcome-finished">
        Finished {{ time(outcomeRow?.restoreFinishedAt) }} ·
        <span class="fw-semibold">{{ outcomeRow?.restoreOutcome }}</span>
      </p>
      <p v-if="outcomeRow?.restoreDatabaseTouched" class="mb-2">
        The database was already being replaced when this run ended.
      </p>
      <HilosHideable
        v-slot="{ value }"
        :value="outcomeRow?.restoreFailureReason || 'No failure recorded.'"
      >
        <HilosLongText
          kind="prose"
          :text="value"
          data-id="hilos-backup-restore-outcome-text"
        />
      </HilosHideable>
      <template #actions="{ requestClose }">
        <button type="button" class="btn btn-secondary" @click="requestClose">
          Close
        </button>
      </template>
    </HilosModal>

    <HilosModal
      v-model="createOpen"
      title="Create backup"
      :busy="createBusy"
      @cancel="closeCreate"
    >
      <HilosActionError
        :action="createAction"
        details-title="Couldn't start the backup"
      />
      <label class="form-label" for="hilos-backup-create-scope">Scope</label>
      <select
        id="hilos-backup-create-scope"
        v-model="createScope"
        class="form-select"
        :disabled="createBusy"
        data-id="hilos-backup-create-scope"
        data-autofocus
      >
        <option
          v-for="scope in HILOS_BACKUP_SCOPES"
          :key="scope.value"
          :value="scope.value"
        >
          {{ scope.label }}
        </option>
      </select>
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="createBusy"
          data-id="hilos-backup-create-cancel"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-primary"
          :loading="createBusy"
          data-id="hilos-backup-create-confirm"
          @click="submitCreate"
        >
          Create
        </LoadingButton>
      </template>
    </HilosModal>
  </HilosAdminPage>
</template>
