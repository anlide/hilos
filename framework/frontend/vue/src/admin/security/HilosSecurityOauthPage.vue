<!-- HilosSecurityOauthPage — the framework Hilos OAuth providers page
(HilosPages.SECURITY_OAUTH, HIL-286): the providers table inside the admin shell,
with the one return address every provider redirects back to above it. One row per
provider the project declares (built from its provider directory, not a hardcoded
list): whether it can sign anyone in, where its client id comes from, whether a
secret is in force, and a link to its configuration page. The tables, the row
view-models and the round-trips are the core headless's
(createHilosOAuthProvidersTable / createHilosOAuthRedirect /
createHilosSecurityOauthActions); this view owns only the markup, so a project
mounts it by passing its HilosSecurityOauthContext. The address is edited in a
modal — inline forms are forbidden (rules-and-violations.md section E) — as a
tracked action: it redraws from the reactive table after the backend echo, never
optimistically, and a refusal surfaces with the backend's domain phrase. The
modal is the core row-edit session over the focused address row
(createHilosOauthRedirectEdit, rowEditSession.ts, conflict-resolution.md),
saying what happened elsewhere on one line of room held in advance
(HilosEditNotice); this view binds the input. The ↺ resets
the address to env only through a confirm dialog built like the settings orphan
delete, holding the same row in focus. Bootstrap classes only (styling-rules.md). -->
<script setup lang="ts">
import {
  createHilosOauthRedirectEdit,
  createHilosOauthRedirectReset,
  createHilosOAuthProvidersTable,
  createHilosOAuthRedirect,
  createHilosSecurityOauthActions,
  hilosOAuthProviderName,
  type HilosOAuthProviderRow,
  type HilosSecurityOauthContext,
} from '@hilos/core/admin/security'
import {
  HilosPages,
  hilosRoutedPages,
  resolveHilosPath,
  resolveMountedHilosPath,
} from '@hilos/core/base'
import {
  computed,
  effectScope,
  inject,
  onMounted,
  onScopeDispose,
  proxyRefs,
  shallowRef,
  watch,
} from 'vue'

import ConflictActions from '../../ConflictActions.vue'
import ConflictHeader from '../../ConflictHeader.vue'
import HilosActionError from '../../HilosActionError.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosHiddenMark from '../../HilosHiddenMark.vue'
import HilosHideable from '../../HilosHideable.vue'
import HilosLink from '../../HilosLink.vue'
import HilosModal from '../../HilosModal.vue'
import HilosViewportTable from '../../HilosViewportTable.vue'
import LoadingButton from '../../LoadingButton.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'

import HilosSecurityPageShell from './HilosSecurityPageShell.vue'

const props = defineProps<{
  /** The project context: connection, scope stores, and the action lifecycle. */
  context: HilosSecurityOauthContext
}>()

const router = inject(hilosRouterKey)
if (!router) {
  throw new Error(
    'HilosSecurityOauthPage requires a provided router: app.provide(hilosRouterKey, router).',
  )
}
const mountedPages = useSignal(hilosRoutedPages)
const integrationsSecretsPath = computed(() =>
  resolveMountedHilosPath(
    router.resolvePath,
    mountedPages.value,
    HilosPages.INTEGRATIONS_SECRETS,
  ),
)

/** Bind the tables and their windows to one project context. */
function bindContext(context: HilosSecurityOauthContext) {
  const providers = createHilosOAuthProvidersTable(context)
  const redirect = createHilosOAuthRedirect(context)
  const actions = createHilosSecurityOauthActions(context)
  const editor = createHilosOauthRedirectEdit(redirect.controller, actions)
  const resetter = createHilosOauthRedirectReset(
    context,
    redirect.controller,
    actions,
  )

  onScopeDispose(() => {
    editor.dispose()
    resetter.dispose()
    providers.dispose()
    redirect.dispose()
  })
  return proxyRefs({
    providers,
    editor,
    resetter,
    redirectRows: useSignal(redirect.controller.rows),
    opened: useSignal(editor.opened),
    editForm: useSignal(editor.form),
    live: useSignal(editor.state),
    editNoticeText: useSignal(editor.noticeText),
    editSaveLabel: useSignal(editor.saveLabel),
    saveAvailable: useSignal(editor.saveAvailable),
    editSaving: useSignal(editor.saving),
    resetOpen: useSignal(resetter.openState),
    resetShown: useSignal(resetter.shown),
    resetSaving: useSignal(resetter.saving),
    resetAvailable: useSignal(resetter.submitAvailable),
    resetNotice: useSignal(resetter.notice),
    start() {
      providers.start()
      redirect.start()
      editor.start()
      resetter.start()
    },
  })
}

let contextScope = effectScope()
const page = shallowRef(contextScope.run(() => bindContext(props.context))!)
onMounted(() => {
  page.value.start()
  watch(
    () => props.context,
    (context) => {
      contextScope.stop()
      contextScope = effectScope()
      page.value = contextScope.run(() => bindContext(context))!
      page.value.start()
    },
    { flush: 'sync' },
  )
})
onScopeDispose(() => contextScope.stop())

/** The one return-address row, once its window has arrived. */
const redirectRow = computed(() => page.value.redirectRows[0]?.row ?? null)

/** The source badge label: where a value comes from. */
const SOURCE_LABEL: Record<string, string> = {
  db: 'Set in admin',
  env: 'From env',
  default: 'Default',
}

/** The provider's configuration page path (its {providerId} route param is the name). */
function providerPath(row: HilosOAuthProviderRow): string {
  return resolveHilosPath(HilosPages.SECURITY_OAUTH_PROVIDER, {
    providerId: hilosOAuthProviderName(row.providerKey),
  })
}

const editor = computed(() => page.value.editor)
const editOpen = computed({
  get: () => page.value.opened,
  set: (next: boolean) => {
    if (!next) editor.value.close()
  },
})
const editHidden = computed(() => page.value.editForm.hidden)
const editValue = computed({
  get: () => page.value.editForm.text,
  set: (typed: string) => editor.value.patchForm({ text: typed }),
})
const editAction = shallowRef(useTrackedAction())
const editBusy = computed(() => editAction.value.busy.value)
const editNotice = computed(() => page.value.live.notice?.kind ?? null)
const resetter = computed(() => page.value.resetter)
const resetAction = shallowRef(useTrackedAction())

function openEdit(): void {
  const row = redirectRow.value
  if (!row || resetter.value.saving.get()) return
  resetter.value.close()
  // The window takes the row into focus, so the dialog edits the latest
  // committed row and follows it from here; a row that is gone declines to open.
  const window = editor.value
  if (window.open(row.key)) {
    const action = useTrackedAction({
      isCurrent: () => editAction.value === action && window.opened.get(),
    })
    editAction.value = action
  }
}

function closeEdit(): void {
  editor.value.close()
}

function acceptMine(): void {
  editor.value.keepMine()
}

function acceptTheirs(): void {
  editor.value.takeTheirs()
}

// Save and Enter go through the window's one door: it refuses, closes an
// unchanged draft, or dispatches the tracked action with the address trimmed
// and closes on its `::success` reply; a refusal stays in the dialog.
function submitEdit(): void {
  void editor.value.save(editAction.value.run)
}

function openReset(): void {
  const row = redirectRow.value
  if (!row || editor.value.saving.get()) return
  editor.value.close()
  const window = resetter.value
  if (window.open(row.key)) {
    const action = useTrackedAction({
      isCurrent: () => resetAction.value === action && window.openState.get(),
    })
    resetAction.value = action
  }
}

function closeReset(): void {
  resetter.value.close()
}

function submitReset(): void {
  void resetter.value.submit(resetAction.value.run)
}
</script>

<template>
  <HilosSecurityPageShell :page="HilosPages.SECURITY_OAUTH">
    <section class="card mb-4" aria-labelledby="hilos-oauth-redirect-heading">
      <div class="card-body">
        <div class="d-flex justify-content-between align-items-start gap-3">
          <div>
            <h2 id="hilos-oauth-redirect-heading" class="h6 mb-1">
              Return address
            </h2>
            <p class="small text-body-secondary mb-2">
              Where every provider sends the browser back after sign-in.
              Register this address with each provider.
            </p>
            <code
              v-if="redirectRow?.setState"
              data-id="hilos-oauth-redirect-value"
            >
              <HilosHideable :value="redirectRow.value" />
            </code>
            <span
              v-else
              class="text-body-secondary fst-italic"
              data-id="hilos-oauth-redirect-value"
            >
              Not set
            </span>
            <span
              v-if="redirectRow"
              class="badge text-bg-secondary-subtle text-secondary-emphasis ms-2"
            >
              {{ SOURCE_LABEL[redirectRow.source] ?? redirectRow.source }}
            </span>
          </div>
          <div class="d-flex gap-1 flex-shrink-0">
            <button
              type="button"
              class="btn btn-sm btn-outline-primary"
              title="Edit"
              aria-label="Edit return address"
              data-id="hilos-oauth-redirect-edit"
              @click="openEdit"
            >
              <i class="bi bi-pencil" aria-hidden="true"></i>
            </button>
            <button
              type="button"
              class="btn btn-sm btn-outline-secondary"
              title="Reset to default"
              aria-label="Reset to default"
              :disabled="redirectRow?.source !== 'db'"
              data-id="hilos-oauth-redirect-reset"
              @click="openReset"
            >
              <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
            </button>
          </div>
        </div>
      </div>
    </section>

    <HilosViewportTable :controller="page.providers.controller">
      <template #cell-label="{ row }">
        <div class="fw-semibold">{{ row.label }}</div>
        <code class="small text-body-secondary">{{ row.providerKey }}</code>
      </template>
      <template #cell-configured="{ row }">
        <span
          v-if="row.configured"
          class="badge text-bg-success-subtle text-success-emphasis"
        >
          Configured
        </span>
        <span
          v-else
          class="badge text-bg-warning-subtle text-warning-emphasis"
          :title="`${row.missingFields} required field(s) not set`"
        >
          {{ row.missingFields }} missing
        </span>
      </template>
      <template #cell-clientIdSource="{ row }">
        <span class="badge text-bg-secondary-subtle text-secondary-emphasis">
          {{ SOURCE_LABEL[row.clientIdSource] ?? row.clientIdSource }}
        </span>
      </template>
      <template #cell-secretSet="{ row }">
        <span class="text-body-secondary fst-italic">
          {{ row.secretSet ? 'Set' : 'Not set' }}
        </span>
        <div v-if="integrationsSecretsPath" class="small">
          <HilosLink
            :to="integrationsSecretsPath"
            class="text-decoration-none"
            :data-id="`hilos-oauth-provider-integrations-${row.providerKey}`"
          >
            in Integrations
          </HilosLink>
        </div>
      </template>
      <template #cell-actions="{ row }">
        <HilosLink
          :to="providerPath(row)"
          class="btn btn-sm btn-outline-primary"
          :aria-label="`Configure ${row.label}`"
          :data-id="`hilos-oauth-provider-open-${row.providerKey}`"
        >
          Configure
        </HilosLink>
      </template>
    </HilosViewportTable>

    <HilosModal
      v-model="editOpen"
      :confirm-on-close="page.live.dirty"
      :busy="page.editSaving"
      aria-label="Edit · Return address"
      @cancel="closeEdit"
    >
      <template #header>
        <ConflictHeader
          title="Edit · Return address"
          :conflict="page.live.conflict"
        />
      </template>
      <HilosActionError :action="editAction" details-title="Couldn't save" />
      <form @submit.prevent="submitEdit">
        <template v-if="editHidden">
          <div class="form-label">Return address</div>
          <HilosHiddenMark />
        </template>
        <template v-else>
          <label class="form-label" for="hilos-oauth-redirect-input">
            Return address
          </label>
          <input
            id="hilos-oauth-redirect-input"
            v-model="editValue"
            type="url"
            class="form-control"
            placeholder="https://app.example/auth/callback"
            data-id="hilos-oauth-redirect-input"
            data-autofocus
          />
        </template>
        <HilosEditNotice
          :kind="editNotice"
          :text="page.editNoticeText"
          data-id="hilos-oauth-redirect-edit-notice"
        />
      </form>
      <template #actions="{ requestClose }">
        <ConflictActions
          :conflict="page.live.conflict"
          :disable-save="!page.saveAvailable"
          :save-label="page.editSaveLabel"
          @save="submitEdit"
          @accept-mine="acceptMine"
          @accept-theirs="acceptTheirs"
        >
          <template #cancel-button>
            <button
              type="button"
              class="btn btn-secondary"
              :disabled="page.editSaving"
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
              data-id="hilos-oauth-redirect-save"
              @click="onSave"
            >
              {{ page.editSaveLabel }}
            </LoadingButton>
          </template>
        </ConflictActions>
      </template>
    </HilosModal>

    <HilosModal
      :model-value="page.resetOpen"
      title="Reset · Return address"
      :busy="page.resetSaving"
      initial-focus="dialog"
      @update:model-value="closeReset"
    >
      <HilosActionError
        :action="resetAction"
        details-title="Couldn't reset the return address"
      />
      <dl v-if="page.resetShown" class="row mb-0">
        <dt class="col-4">Now</dt>
        <dd class="col-8 text-break" data-id="hilos-oauth-redirect-reset-now">
          <HilosHideable
            v-if="page.resetShown.setState"
            :value="page.resetShown.value"
          />
          <template v-else>Not set</template>
        </dd>
        <dt class="col-4">Back to</dt>
        <dd
          class="col-8 text-break"
          data-id="hilos-oauth-redirect-reset-default"
        >
          <HilosHideable :value="page.resetShown.defaultValue">
            <template #default="{ value }">
              {{ page.resetShown.defaultSetState ? value : '—' }}
            </template>
          </HilosHideable>
          {{ ' ' }}
          <span
            class="badge text-bg-secondary-subtle text-secondary-emphasis ms-2"
          >
            {{ SOURCE_LABEL[page.resetShown.defaultSource] }}
          </span>
        </dd>
      </dl>
      <HilosEditNotice
        :kind="page.resetNotice?.kind ?? null"
        :text="page.resetNotice?.text ?? ''"
        data-id="hilos-oauth-redirect-reset-gone"
      />
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="page.resetSaving"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-danger"
          :loading="page.resetSaving"
          :disabled="!page.resetAvailable"
          data-id="hilos-oauth-redirect-reset-confirm"
          @click="submitReset"
        >
          Reset
        </LoadingButton>
      </template>
    </HilosModal>
  </HilosSecurityPageShell>
</template>
