<!-- HilosSecurityOauthProviderPage — the framework Hilos OAuth provider page
(HilosPages.SECURITY_OAUTH_PROVIDER, HIL-286): one provider's fields inside the
admin shell. The route {providerId} names the provider; the fields and providers
tables are global, so the core headless presets their provider filter from the
route and the server narrows both windows to it (createHilosOAuthProviderFields /
createHilosOAuthProviderSummary). A provider the project does not declare narrows
them to nothing, and the page says "provider not found". Each non-secret field
shows its effective value and where it comes from and can be edited or reset to
env / the recipe — the ↺ asks first, in a confirm dialog built like the settings
orphan delete. The client secret is shown as set / not set and leads to
Integrations; this page opens neither replace nor reset dialogs for the secret.
The provider's recipe is shown as reference, without actions. Writes are tracked
actions (createHilosSecurityOauthActions): the value redraws from the reactive
table after the backend echo, never optimistically, and a refusal surfaces with
the backend's domain phrase. Editing happens in a modal — inline forms are
forbidden (rules-and-violations.md section E) — and the modal holds its row in
focus and merges against it through the shared row-edit helper (rowEdit.ts,
conflict-resolution.md), saying what happened elsewhere on one line of room held
in advance (HilosEditNotice). Bootstrap classes only (styling-rules.md). -->
<script setup lang="ts">
import {
  bindPageInstanceName,
  computedSignal,
  HILOS_INTEGRATIONS_SECRET_POINTER_COPY,
  type Hideable,
  HilosPages,
  hilosRoutedPages,
  resolveMountedHilosPath,
} from '@hilos/core/base'
import {
  createHilosOauthProviderFieldEdit,
  createHilosOauthProviderFieldReset,
  createHilosOAuthProviderFields,
  createHilosOAuthProviderHead,
  createHilosOAuthProviderSummary,
  createHilosSecurityOauthActions,
  hilosOauthFieldDisplayValue,
  hilosOAuthProviderKey,
  type HilosOAuthFieldRow,
  type HilosOAuthProviderHead,
  type HilosSecurityOauthContext,
} from '@hilos/core/admin/security'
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
import HilosActionReason from '../../HilosActionReason.vue'
import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosHideable from '../../HilosHideable.vue'
import HilosLink from '../../HilosLink.vue'
import HilosModal from '../../HilosModal.vue'
import HilosSkeleton from '../../HilosSkeleton.vue'
import HilosViewportTable from '../../HilosViewportTable.vue'
import LoadingButton from '../../LoadingButton.vue'
import { hilosAuthMethodIcon } from '../../auth/authMethodIcons.js'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'

const props = defineProps<{
  /** The project context: connection, scope stores, and the action lifecycle. */
  context: HilosSecurityOauthContext
}>()

const router = inject(hilosRouterKey)
if (!router) {
  throw new Error(
    'HilosSecurityOauthProviderPage requires a provided router: app.provide(hilosRouterKey, router).',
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

// Both tables follow the full key restored from the route name. Navigation
// sets their provider filter again and asks the server for its windows.
const { currentRoute, pageLoading } = router
const providerSignal = computedSignal(() =>
  hilosOAuthProviderKey(
    (currentRoute.get().params.providerId as string | undefined) ?? '',
  ),
)
const providerKey = useSignal(providerSignal)

/** Bind the tables and their windows to one project context. */
function bindContext(context: HilosSecurityOauthContext) {
  const summary = createHilosOAuthProviderSummary(context, providerSignal)
  const fields = createHilosOAuthProviderFields(context, providerSignal)
  const actions = createHilosSecurityOauthActions(context)
  const editor = createHilosOauthProviderFieldEdit(fields.controller, actions)
  const resetter = createHilosOauthProviderFieldReset(
    context,
    fields.controller,
    actions,
    providerSignal,
  )
  const firstHead = createHilosOAuthProviderHead(context)
  const headSignal = computedSignal<HilosOAuthProviderHead | null | undefined>(
    () => {
      if (
        context.scopes.page()?.key !== HilosPages.SECURITY_OAUTH_PROVIDER ||
        currentRoute.get().page !== HilosPages.SECURITY_OAUTH_PROVIDER ||
        pageLoading.get()
      ) {
        return undefined
      }
      const snapshot = firstHead.get()
      if (snapshot === null || snapshot === undefined) return snapshot
      const key = providerSignal.get()
      if (snapshot.providerKey !== key) return undefined

      // A table window may still belong to the previous provider. Only this
      // route's row can take over from its complete first-answer head.
      return (
        summary.controller.rows
          .get()
          .find(({ row }) => row?.providerKey === key)?.row ?? snapshot
      )
    },
  )
  const unbindName = bindPageInstanceName(
    context.scopes,
    HilosPages.SECURITY_OAUTH_PROVIDER,
    computedSignal(() => headSignal.get()?.label),
  )
  onScopeDispose(unbindName)

  onScopeDispose(() => {
    editor.dispose()
    resetter.dispose()
    summary.dispose()
    fields.dispose()
  })
  return proxyRefs({
    fields,
    editor,
    resetter,
    summaryRows: useSignal(summary.controller.rows),
    head: useSignal(headSignal),
    opened: useSignal(editor.opened),
    editRow: useSignal(editor.row),
    editForm: useSignal(editor.form),
    live: useSignal(editor.state),
    editNoticeText: useSignal(editor.noticeText),
    editSaveLabel: useSignal(editor.saveLabel),
    saveAvailable: useSignal(editor.saveAvailable),
    editSaving: useSignal(editor.saving),
    resetOpen: useSignal(resetter.openState),
    resetRow: useSignal(resetter.target),
    resetShown: useSignal(resetter.shown),
    resetSaving: useSignal(resetter.saving),
    resetAvailable: useSignal(resetter.submitAvailable),
    resetNotice: useSignal(resetter.notice),
    start() {
      summary.start()
      fields.start()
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

/** The route provider's own row, or null until it arrives (or when it is not declared). */
const provider = computed(() => page.value.summaryRows[0]?.row ?? null)
/** Only an explicit first-answer null declares an unknown provider. */
const notFound = computed(() => page.value.head === null)

/** The source badge label: where a value comes from. */
const SOURCE_LABEL: Record<string, string> = {
  db: 'Set in admin',
  env: 'From env',
  default: 'Default',
}

const editor = computed(() => page.value.editor)
const editOpen = computed({
  get: () => page.value.opened,
  set: (next: boolean) => {
    if (!next) editor.value.close()
  },
})
const editValue = computed({
  get: () => page.value.editForm.value,
  set: (typed: string) => editor.value.setForm({ value: typed }),
})
const editAction = shallowRef(useTrackedAction())
const editBusy = computed(() => editAction.value.busy.value)
const editNotice = computed(() => page.value.live.notice?.kind ?? null)
const editTitle = computed(() =>
  page.value.editRow ? `Edit · ${page.value.editRow.label}` : 'Edit field',
)
const resetter = computed(() => page.value.resetter)
const resetAction = shallowRef(useTrackedAction())

// Resetting the client id may take a configured provider off the sign-in page.
const heldResetStopsSignIn = shallowRef(false)
const resetStopsSignIn = computed(() =>
  page.value.resetSaving
    ? heldResetStopsSignIn.value
    : page.value.resetNotice === null &&
      provider.value?.configured === true &&
      page.value.resetShown?.field === 'client_id' &&
      !page.value.resetShown.defaultSetState,
)

/** What the reset dialog shows as the value now. */
function resetNowText(row: HilosOAuthFieldRow): string {
  return hilosOauthFieldDisplayValue(row.value)
}

function openEdit(row: HilosOAuthFieldRow): void {
  if (resetter.value.saving.get()) return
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
// unchanged draft, or dispatches the tracked action and closes on its
// `::success` reply; a refusal stays in the dialog.
function submitEdit(): void {
  void editor.value.save(editAction.value.run)
}

/** Whether a stored value is in force — the only one a reset removes. */
function canReset(row: HilosOAuthFieldRow): boolean {
  return row.source === 'db'
}

/**
 * Why the field's reset is off, in the server's words, or null while it
 * applies: read only while the button is off, so the ? and the disabled reset
 * follow one current state of the row.
 */
function resetReason(row: HilosOAuthFieldRow): Hideable<string | null> {
  return canReset(row) ? null : row.resetDisabledReason
}

function openReset(row: HilosOAuthFieldRow): void {
  if (editor.value.saving.get()) return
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
  if (!resetter.value.canSubmit.get()) return
  heldResetStopsSignIn.value = resetStopsSignIn.value
  void resetter.value.submit(resetAction.value.run)
}
</script>

<template>
  <HilosAdminPage :page="HilosPages.SECURITY_OAUTH_PROVIDER" head-kind="entity">
    <template #head-visual>
      <span
        v-if="page.head"
        class="bg-body-secondary rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0 p-3 fs-3 lh-1"
        aria-hidden="true"
      >
        <i
          :class="hilosAuthMethodIcon(page.head.providerKey)"
          aria-hidden="true"
          data-id="oauth-provider-head-icon"
        ></i>
      </span>
    </template>
    <template #head-badges>
      <span
        v-if="page.head"
        class="badge"
        :class="
          page.head.configured
            ? 'text-bg-success-subtle text-success-emphasis'
            : 'text-bg-warning-subtle text-warning-emphasis'
        "
        data-id="oauth-provider-head-state"
      >
        <i
          :class="
            page.head.configured
              ? 'bi bi-check-circle me-1'
              : 'bi bi-exclamation-triangle me-1'
          "
          aria-hidden="true"
        ></i>
        {{
          page.head.configured
            ? 'Configured'
            : `${page.head.missingFields} missing`
        }}
      </span>
    </template>
    <template #head-description>
      <p v-if="page.head" class="text-body-secondary mb-0">
        Provider
        <code data-id="oauth-provider-head-key">{{
          page.head.providerKey
        }}</code>
      </p>
    </template>
    <div
      v-if="notFound"
      class="alert alert-warning"
      role="status"
      data-id="hilos-oauth-provider-not-found"
    >
      Provider not found. This application declares no OAuth provider
      <code>{{ providerKey }}</code
      >.
    </div>
    <HilosSkeleton v-else-if="page.head === undefined" />
    <template v-else>
      <HilosViewportTable :controller="page.fields.controller">
        <template #cell-field="{ row }">
          <div class="fw-semibold">{{ row.label }}</div>
          <code class="small text-body-secondary">{{ row.field }}</code>
        </template>
        <template #cell-value="{ row }">
          <template v-if="row.secret">
            <span
              class="text-body-secondary fst-italic"
              :data-id="`hilos-oauth-field-value-${row.field}`"
            >
              {{ row.setState ? 'Set' : 'Not set' }}
            </span>
            {{ ' ' }}
            <span class="small text-body-secondary">{{
              HILOS_INTEGRATIONS_SECRET_POINTER_COPY.field
            }}</span>
          </template>
          <span v-else :data-id="`hilos-oauth-field-value-${row.field}`">
            {{ hilosOauthFieldDisplayValue(row.value) }}
          </span>
        </template>
        <template #cell-source="{ row }">
          <span class="badge text-bg-secondary-subtle text-secondary-emphasis">
            {{ SOURCE_LABEL[row.source] ?? row.source }}
          </span>
        </template>
        <template #cell-actions="{ row }">
          <template v-if="row.secret">
            <HilosLink
              v-if="integrationsSecretsPath"
              :to="integrationsSecretsPath"
              class="btn btn-sm btn-outline-secondary text-nowrap"
              :data-id="`hilos-oauth-field-integrations-${row.field}`"
            >
              <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>
              Integrations
            </HilosLink>
          </template>
          <template v-else>
            <button
              type="button"
              class="btn btn-sm btn-outline-primary"
              title="Edit"
              :aria-label="`Edit ${row.label}`"
              :data-id="`hilos-oauth-field-edit-${row.field}`"
              @click="openEdit(row)"
            >
              <i class="bi bi-pencil" aria-hidden="true"></i>
            </button>
            <HilosActionReason :reason="resetReason(row)" />
            <button
              type="button"
              class="btn btn-sm btn-outline-secondary"
              title="Reset to default"
              aria-label="Reset to default"
              :disabled="!canReset(row)"
              :data-id="`hilos-oauth-field-reset-${row.field}`"
              @click="openReset(row)"
            >
              <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
            </button>
          </template>
        </template>
      </HilosViewportTable>

      <section
        v-if="provider"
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
    </template>

    <HilosModal
      v-model="editOpen"
      :confirm-on-close="page.live.dirty"
      :busy="page.editSaving"
      :aria-label="editTitle"
      @cancel="closeEdit"
    >
      <template #header>
        <ConflictHeader :title="editTitle" :conflict="page.live.conflict" />
      </template>
      <HilosActionError :action="editAction" details-title="Couldn't save" />
      <form v-if="page.editRow" @submit.prevent="submitEdit">
        <label class="form-label" for="hilos-oauth-field-input">
          {{ page.editRow.label }}
        </label>
        <input
          id="hilos-oauth-field-input"
          v-model="editValue"
          type="text"
          autocomplete="off"
          class="form-control"
          data-id="hilos-oauth-field-input"
          data-autofocus
        />
        <HilosEditNotice
          :kind="editNotice"
          :text="page.editNoticeText"
          data-id="hilos-oauth-field-edit-notice"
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
              data-id="hilos-oauth-field-save"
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
      :title="page.resetRow ? `Reset · ${page.resetRow.label}` : 'Reset field'"
      :busy="page.resetSaving"
      initial-focus="dialog"
      @update:model-value="closeReset"
    >
      <HilosActionError
        :action="resetAction"
        details-title="Couldn't reset the field"
      />
      <dl v-if="page.resetShown" class="row mb-0">
        <dt class="col-4">Now</dt>
        <dd class="col-8 text-break" data-id="hilos-oauth-field-reset-now">
          {{ resetNowText(page.resetShown) }}
        </dd>
        <dt class="col-4">Back to</dt>
        <dd class="col-8 text-break" data-id="hilos-oauth-field-reset-default">
          <HilosHideable :value="page.resetShown.defaultValue">
            <template #default="{ value }">
              {{ hilosOauthFieldDisplayValue(value) }}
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
      <div class="hilos-stack mt-2 text-body-secondary">
        <p class="mb-0 invisible" aria-hidden="true" inert>
          After this reset, sign-in with {{ provider?.label }} stops being
          offered.
        </p>
        <p
          v-if="resetStopsSignIn"
          class="mb-0"
          data-id="hilos-oauth-field-reset-signin"
        >
          After this reset, sign-in with {{ provider?.label }} stops being
          offered.
        </p>
      </div>
      <HilosEditNotice
        :kind="page.resetNotice?.kind ?? null"
        :text="page.resetNotice?.text ?? ''"
        data-id="hilos-oauth-field-reset-gone"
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
          data-id="hilos-oauth-field-reset-confirm"
          @click="submitReset"
        >
          Reset
        </LoadingButton>
      </template>
    </HilosModal>
  </HilosAdminPage>
</template>
