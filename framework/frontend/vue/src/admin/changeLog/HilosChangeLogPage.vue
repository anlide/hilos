<script setup lang="ts">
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
  type HilosChangeLogReceiptContext,
  type HilosChangeLogRetentionMonths,
  type HilosChangeLogRetentionNotice,
} from '@hilos/core/admin/change-log'
import {
  HilosPages,
  computedSignal,
  hilosTabLinks,
  hilosReaderDisplay,
  isHiddenValue,
} from '@hilos/core/base'
import { computed, inject, onMounted, onUnmounted } from 'vue'

import ConflictActions from '../../ConflictActions.vue'
import ConflictHeader from '../../ConflictHeader.vue'
import HilosActionError from '../../HilosActionError.vue'
import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosHiddenMark from '../../HilosHiddenMark.vue'
import HilosHideable from '../../HilosHideable.vue'
import HilosLink from '../../HilosLink.vue'
import HilosModal from '../../HilosModal.vue'
import LoadingButton from '../../LoadingButton.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'

const props = defineProps<{
  /** The project's connection, page scope and action lifecycle. */
  context: HilosChangeLogReceiptContext
}>()

const router = inject(hilosRouterKey)
if (!router) {
  throw new Error('HilosChangeLogPage requires a provided Hilos router.')
}
const identity = useSignal(router.pageIdentity)
const route = useSignal(router.currentRoute)
const tabs = computed(() =>
  hilosTabLinks(
    identity.value?.pageTabs ?? [],
    route.value.params,
    router.resolvePath,
  ),
)
const feedPath = computed(
  () => tabs.value.find((tab) => tab.page === HilosPages.CHANGE_LOG_FEED)?.to,
)
const archivePath = computed(
  () =>
    tabs.value.find((tab) => tab.page === HilosPages.CHANGE_LOG_ARCHIVE)?.to,
)
const tablesPath = computed(
  () => tabs.value.find((tab) => tab.page === HilosPages.CHANGE_LOG_TABLES)?.to,
)

const pageOverview = props.context.scopes.pageDataSignal(
  CHANGE_LOG_OVERVIEW_SECTION,
)
const overviewSignal = computedSignal(() =>
  readHilosChangeLogOverview(pageOverview.get()),
)
const overview = useSignal(overviewSignal)
const readerDisplay = useSignal(hilosReaderDisplay)
const journalEntries = computed(() => {
  void readerDisplay.value
  return overview.value
    ? formatChangeLogEntries(overview.value.journalEntries)
    : '—'
})
const journalNote = computed(() => {
  void readerDisplay.value
  return overview.value ? changeLogJournalNote(overview.value) : '—'
})
const archive = computed(() => {
  void readerDisplay.value
  return formatChangeLogArchive(overview.value?.archive)
})

function formatRetentionRule(
  months: Parameters<typeof formatChangeLogRetention>[0],
): string {
  void readerDisplay.value
  return formatChangeLogRetention(months)
}

// The retention window: the core row-edit session over the Overview's page
// data; this view binds the radio group. Save closes it on the server's
// answer, whose sentence is the toast, and a refusal stays in it. A viewer
// finds Save disabled by the SDK's own controls; Change only opens the window
// and stays live.
const editor = createHilosChangeLogRetentionEdit(
  overviewSignal,
  createHilosChangeLogRetentionActions(props.context),
)
onMounted(() => editor.start())
onUnmounted(() => editor.dispose())

const opened = useSignal(editor.opened)
const editOpen = computed({
  get: () => opened.value,
  set: (next: boolean) => {
    if (!next) editor.close()
  },
})
const editRow = useSignal(editor.row)
const editForm = useSignal(editor.form)
const live = useSignal(editor.state)
const editNoticeText = useSignal(editor.noticeText)
const editSaveLabel = useSignal(editor.saveLabel)
const saveAvailable = useSignal(editor.saveAvailable)
// The session's save in flight: the window stays locked until the reply.
const editSaving = useSignal(editor.saving)
const editHidden = computed(() => isHiddenValue(editForm.value.retentionMonths))
const editTerm = computed({
  get: () => editForm.value.retentionMonths,
  set: (retentionMonths: HilosChangeLogRetentionMonths) =>
    editor.patchForm({ retentionMonths }),
})
const editAction = useTrackedAction()
const { busy: editBusy, run: runEdit, clearError: clearEditError } = editAction
const editNotice = computed(() => live.value.notice?.kind ?? null)

// What the chosen term does tonight, and every strip the choice can reach:
// their invisible twins hold the room of the tallest one.
const retentionNotice = computed(() => {
  void readerDisplay.value
  return changeLogRetentionNotice(
    editForm.value.retentionMonths,
    overview.value?.retentionMonths,
    overview.value?.retentionPreview,
  )
})
const retentionNoticeReserve = computed(() => {
  void readerDisplay.value
  const reserve = new Map<string, HilosChangeLogRetentionNotice>()
  for (const option of CHANGE_LOG_RETENTION_OPTIONS) {
    const notice = changeLogRetentionNotice(
      option.months,
      overview.value?.retentionMonths,
      overview.value?.retentionPreview,
    )
    if (notice !== null) reserve.set(notice.text, notice)
  }
  return [...reserve.values()]
})
// The term in force, unless it is hidden from a viewer.
const currentTerm = computed(() => {
  const months = overview.value?.retentionMonths
  return typeof months === 'number' ? months : null
})

/**
 * The plate classes of a strip: a transfer warns, the rest only inform.
 *
 * @param notice The strip.
 */
function noticeClass(notice: HilosChangeLogRetentionNotice): string {
  return notice.kind === 'transfer' ? 'alert-warning' : 'alert-secondary'
}

function openEdit(): void {
  clearEditError()
  editor.open()
}

function closeEdit(): void {
  editor.close()
}

// Save and Enter go through the window's one door: it refuses, closes an
// unchanged term, or dispatches the tracked action and closes on its
// `::success` reply; a refusal stays in the modal.
function submitEdit(): void {
  void editor.save(runEdit)
}
</script>

<template>
  <HilosAdminPage
    :page="HilosPages.CHANGE_LOG"
    head-kind="section"
    tabs-label="Change Log pages"
  >
    <p class="text-body-secondary">{{ CHANGE_LOG_SECTION_NOTE }}</p>

    <div class="row row-cols-1 row-cols-sm-3 g-3 mb-4">
      <div class="col">
        <component
          :is="feedPath === undefined ? 'div' : HilosLink"
          :to="feedPath"
          :data-id="
            feedPath === undefined ? undefined : 'hilos-change-log-link-feed'
          "
          class="d-block border rounded-3 p-3 h-100 text-body text-decoration-none"
        >
          <div class="d-flex align-items-center gap-2 text-body-secondary mb-1">
            <i class="bi bi-database" aria-hidden="true"></i>
            <span class="small">{{ CHANGE_LOG_TILE_JOURNAL_LABEL }}</span>
          </div>
          <div class="fs-4 lh-1 mb-1" data-id="hilos-change-log-tile-journal">
            {{ journalEntries }}
          </div>
          <div class="small text-body-secondary">
            {{ journalNote }}
          </div>
        </component>
      </div>
      <div class="col">
        <component
          :is="archivePath === undefined ? 'div' : HilosLink"
          :to="archivePath"
          :aria-label="
            archivePath === undefined
              ? undefined
              : CHANGE_LOG_TILE_ARCHIVE_LABEL
          "
          :data-id="
            archivePath === undefined
              ? undefined
              : 'hilos-change-log-link-archive'
          "
          class="d-block border rounded-3 p-3 h-100 text-body text-decoration-none"
        >
          <div class="d-flex align-items-center gap-2 text-body-secondary mb-1">
            <i class="bi bi-archive" aria-hidden="true"></i>
            <span class="small">{{ CHANGE_LOG_TILE_ARCHIVE_LABEL }}</span>
          </div>
          <div class="fs-4 lh-1 mb-1" data-id="hilos-change-log-tile-archive">
            {{ archive.count }}
          </div>
          <div v-if="archive.databaseNote" class="small text-body-secondary">
            {{ archive.databaseNote }}
          </div>
          <div v-if="archive.fileNote" class="small text-body-secondary">
            {{ archive.fileNote }}
          </div>
        </component>
      </div>
      <div class="col">
        <component
          :is="tablesPath === undefined ? 'div' : HilosLink"
          :to="tablesPath"
          :data-id="
            tablesPath === undefined
              ? undefined
              : 'hilos-change-log-link-tables'
          "
          class="d-block border rounded-3 p-3 h-100 text-body text-decoration-none"
        >
          <div class="d-flex align-items-center gap-2 text-body-secondary mb-1">
            <i class="bi bi-table" aria-hidden="true"></i>
            <span class="small">{{ CHANGE_LOG_TILE_TRACKED_LABEL }}</span>
          </div>
          <div class="fs-4 lh-1 mb-1" data-id="hilos-change-log-tile-tracked">
            {{ overview ? formatChangeLogCoverage(overview) : '—' }}
          </div>
          <div class="small text-body-secondary">
            {{ CHANGE_LOG_TILE_TRACKED_NOTE }}
          </div>
        </component>
      </div>
    </div>

    <h2 class="h6 text-uppercase text-body-secondary mb-2">
      {{ CHANGE_LOG_RETENTION_HEADING }}
    </h2>
    <div class="d-flex flex-wrap align-items-center gap-3 border rounded-3 p-3">
      <i class="bi bi-hourglass text-body-secondary" aria-hidden="true"></i>
      <p
        id="hilos-change-log-retention-rule"
        class="fw-semibold small mb-0 flex-grow-1"
        data-id="hilos-change-log-retention-rule"
      >
        <HilosHideable :value="overview?.retentionMonths">
          <template #default="{ value }">{{
            formatRetentionRule(value)
          }}</template>
        </HilosHideable>
      </p>
      <button
        type="button"
        class="btn btn-sm btn-outline-secondary text-nowrap"
        aria-describedby="hilos-change-log-retention-rule"
        data-id="hilos-change-log-retention-edit"
        :disabled="overview?.retentionMonths === undefined"
        @click="openEdit"
      >
        {{ CHANGE_LOG_RETENTION_COPY.edit }}
      </button>
    </div>

    <HilosModal
      v-model="editOpen"
      :confirm-on-close="live.dirty"
      :busy="editSaving"
      :aria-label="CHANGE_LOG_RETENTION_COPY.title"
      @cancel="closeEdit"
    >
      <template #header>
        <ConflictHeader
          :title="CHANGE_LOG_RETENTION_COPY.title"
          :conflict="live.conflict"
        />
      </template>
      <HilosActionError :action="editAction" details-title="Couldn't save" />
      <form v-if="editRow" @submit.prevent="submitEdit">
        <p class="small">{{ CHANGE_LOG_RETENTION_COPY.intro }}</p>
        <p
          v-if="currentTerm !== null"
          class="small text-body-secondary mb-2"
          data-id="hilos-change-log-retention-current"
        >
          {{ CHANGE_LOG_RETENTION_COPY.current(currentTerm) }}
        </p>
        <HilosHiddenMark v-if="editHidden" class="d-block mb-3" />
        <fieldset v-else class="d-flex flex-column gap-1 mb-3">
          <legend class="visually-hidden">
            {{ CHANGE_LOG_RETENTION_COPY.title }}
          </legend>
          <div
            v-for="option in CHANGE_LOG_RETENTION_OPTIONS"
            :key="option.months"
            class="form-check"
          >
            <input
              :id="`hilos-change-log-retention-option-${option.months}-field`"
              v-model="editTerm"
              class="form-check-input"
              type="radio"
              name="hilos-change-log-retention"
              :value="option.months"
              :data-id="`hilos-change-log-retention-option-${option.months}`"
              data-autofocus
            />
            <label
              class="form-check-label"
              :for="`hilos-change-log-retention-option-${option.months}-field`"
              >{{ option.label }}</label
            >
          </div>
        </fieldset>
        <!-- The twins share the strip's grid cell and reserve its tallest
        state; with nothing to say, a quiet fill holds the room. -->
        <div class="hilos-stack mb-3" role="status" aria-live="polite">
          <div
            v-for="twin in retentionNoticeReserve"
            :key="twin.text"
            :class="['alert small py-2 mb-0 invisible', noticeClass(twin)]"
            aria-hidden="true"
            inert
          >
            <i
              v-if="twin.kind === 'transfer'"
              class="bi bi-truck me-1"
              aria-hidden="true"
            ></i
            >{{ twin.text }}
          </div>
          <div
            v-if="retentionNotice !== null"
            :class="['alert small py-2 mb-0', noticeClass(retentionNotice)]"
            data-id="hilos-change-log-retention-notice"
            :data-kind="retentionNotice.kind"
          >
            <i
              v-if="retentionNotice.kind === 'transfer'"
              class="bi bi-truck me-1"
              aria-hidden="true"
            ></i
            >{{ retentionNotice.text }}
          </div>
          <div v-else class="bg-body-tertiary rounded"></div>
        </div>
        <HilosEditNotice
          :kind="editNotice"
          :text="editNoticeText"
          data-id="hilos-change-log-retention-conflict"
        />
      </form>
      <template #actions="{ requestClose }">
        <ConflictActions
          :conflict="live.conflict"
          :disable-save="!saveAvailable"
          :save-label="editSaveLabel"
          @save="submitEdit"
          @accept-mine="editor.keepMine()"
          @accept-theirs="editor.takeTheirs()"
        >
          <template #cancel-button>
            <button
              type="button"
              class="btn btn-secondary"
              :disabled="editSaving"
              @click="requestClose"
            >
              Cancel
            </button>
          </template>
          <template #save-button="{ disabled, onSave }">
            <LoadingButton
              class="btn-primary"
              :loading="editBusy"
              :disabled="disabled"
              data-id="hilos-change-log-retention-save"
              @click="onSave"
            >
              {{ editSaveLabel }}
            </LoadingButton>
          </template>
        </ConflictActions>
      </template>
    </HilosModal>
  </HilosAdminPage>
</template>
