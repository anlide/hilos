<!-- HilosProfileSecurityPage — the profile's security page
(HilosPages.PROFILE_SECURITY, /profile/security, HIL-494): two-step
verification for the person signed in. The connected authenticator apps, each
with Remove; the backup codes left of the set, with Show; Add an app; and "If
you lose access" — the removal wait and the delayed removal itself. Every
mutation is a modal (the modal-only editing rule), and every one but the first
connection, the wait and the removal starts with a code from an app or a backup
code: a stolen live session must not strip or copy the factor. The first
connection is the protected operation "Add an authenticator app" (HIL-1138): its
modal opens on the server's word, at the confirmation step or straight at the
name.
While the administrator has turned the factor off for everyone (HIL-1303) the
page is one plate saying so — and, beside it, a removal that stands with its
date and Cancel. Enroll, codes and wait close when it turns off. The two
removal confirmations keep their snapshots and show why the action is unavailable.
The section, its live copy and the actions are the core's
(createHilosSecondFactorStore / createHilosSecondFactorActions); this view owns
only the markup. The page is drawn from text — the mockup's node is a debt
(D-113). Bootstrap classes only (styling-rules.md). -->
<script setup lang="ts">
import {
  ADD_AUTHENTICATOR_APP_OPERATION,
  createHilosSecondFactorActions,
  createHilosSecondFactorRemoveWindow,
  createHilosSecondFactorResetRequestWindow,
  createHilosSecondFactorStore,
  createHilosStepUpActions,
  createHilosStepUpStep,
  focusInitial,
  formatCalendarDate,
  hilosReaderDisplay,
  HILOS_STEP_UP_COPY,
  sendProgressLine,
  type HilosBackupCodeEntry,
  type HilosSecondFactorContext,
  type HilosSecondFactorEnrollment,
  type HilosSecondFactorProof,
} from '@hilos/core/base'
import {
  computed,
  nextTick,
  onMounted,
  onUnmounted,
  ref,
  shallowRef,
  watch,
  type Ref,
} from 'vue'

import HilosStepUpStep from '../auth/HilosStepUpStep.vue'
import HilosActionError from '../HilosActionError.vue'
import HilosBackupCodes from '../HilosBackupCodes.vue'
import HilosEditNotice from '../HilosEditNotice.vue'
import HilosModal from '../HilosModal.vue'
import HilosProfileHead from './HilosProfileHead.vue'
import HilosQrCode from '../HilosQrCode.vue'
import LoadingButton from '../LoadingButton.vue'
import { useSignal } from '../useSignal.js'
import { useTrackedAction, type TrackedAction } from '../useTrackedAction.js'

defineOptions({ name: 'HilosProfileSecurityPage' })

const props = defineProps<{
  /** The project context: connection, scope stores, and the action lifecycle. */
  context: HilosSecondFactorContext
}>()

/** One day in ms — the unit of the removal wait. */
const DAY_MS = 86_400_000

const store = createHilosSecondFactorStore(props.context)
const actions = createHilosSecondFactorActions(props.context)

onMounted(() => store.start())
onUnmounted(() => store.dispose())

const state = useSignal(store.state)
const readerDisplay = useSignal(hilosReaderDisplay)
const view = useSignal(store.view)
const apps = computed(() => state.value?.authenticators ?? [])
const factorOn = computed(() => apps.value.length > 0)
/** The last app of a factor an administrator requires cannot be removed. */
const removalLocked = computed(
  () => (state.value?.required ?? false) && apps.value.length === 1,
)

/**
 * A moment as the day it falls on.
 *
 * @param moment The absolute server epoch-ms moment.
 */
function day(moment: number): string {
  void readerDisplay.value
  return formatCalendarDate(moment)
}

/**
 * Put focus on the field of the step a modal has just moved to, or on the
 * dialog when the step has none: the field that held it is gone, and the modal
 * places focus only when it opens.
 *
 * @param form The modal's form, whose dialog is searched once the step is drawn.
 */
function focusStep(form: Ref<HTMLFormElement | null>): void {
  void nextTick(() => {
    const dialog = form.value?.closest<HTMLElement>('[role="dialog"]')
    if (dialog) {
      focusInitial(dialog)
    }
  })
}

// ---- The proof a modal starts with: a code from an app, or a backup code. ----
const proofCode = ref('')
const proofBackup = ref(false)

function resetProof(): void {
  proofCode.value = ''
  proofBackup.value = false
}

function proof(): HilosSecondFactorProof {
  return { code: proofCode.value.trim(), backupCode: proofBackup.value }
}

// ---- Connect an app: the server's word on the confirmation → (the
// confirmation step, for the first app) → name → (a code, when one is
// connected) → scan and confirm → the backup codes, for the first app only →
// "connect another?" ----
type EnrollStep =
  | 'opening'
  | 'step-up'
  | 'refused'
  | 'name'
  | 'proof'
  | 'scan'
  | 'codes'
  | 'more'
const enrollStepUp = createHilosStepUpStep(
  createHilosStepUpActions(props.context.actions),
  () => {
    if (enrollStep.value === 'step-up') enrollStep.value = 'name'
  },
)
const enrollStepUpOpening = useSignal(enrollStepUp.opening)
const enrollStepUpRefusal = useSignal(enrollStepUp.refusal)
const enrollStepUpSendProgress = useSignal(enrollStepUp.sendProgress)
const enrollStepUpBusy = useSignal(enrollStepUp.busy)
const enrollOpen = ref(false)
const enrollStep = ref<EnrollStep>('name')
const enrollTitle = computed(() =>
  enrollStep.value === 'step-up' || enrollStep.value === 'refused'
    ? HILOS_STEP_UP_COPY.title
    : 'Add an authenticator app',
)
// What the window's calm region says: the confirmation's send line, to the
// address its block names, while it stands in front of the steps and only when
// it sent a code. The app's own code is typed, not sent: every other step says
// nothing. The block only shows it (accessibility.md, "Live regions").
const enrollSendVoice = computed(() => {
  const confirmation = enrollStepUpOpening.value
  return enrollOpen.value &&
    enrollStep.value === 'step-up' &&
    (confirmation?.method === 'email_code' ||
      confirmation?.method === 'sms_code')
    ? (sendProgressLine(
        enrollStepUpSendProgress.value,
        confirmation.destination ?? '',
      )?.text ?? '')
    : ''
})
// A modal closed while its opening is out drops the answer when it comes.
watch(enrollOpen, (open) => {
  if (!open && enrollStep.value === 'opening') enrollStep.value = 'name'
})
const enrollLabel = ref('')
const enrollCode = ref('')
const enrollment = ref<HilosSecondFactorEnrollment | null>(null)
const issuedCodes = ref<readonly string[]>([])
const issuedSaved = ref(false)
const enrollAction = useTrackedAction()
// Every request of this window in flight - its steps and its own confirmation:
// nothing closes the window, its body stays locked and Cancel waits with it.
const enrollInFlight = computed(
  () => enrollAction.busy.value || enrollStepUpBusy.value,
)
const enrollForm = ref<HTMLFormElement | null>(null)
watch(enrollStep, () => focusStep(enrollForm))
/** Issued codes not yet marked saved: closing asks first, they are shown once. */
const enrollCodesUnsaved = computed(
  () => enrollStep.value === 'codes' && !issuedSaved.value,
)

/**
 * Ask the server whether connecting an app needs a confirmation, and open the
 * modal on its answer: at the confirmation step, at the name, or on a refusal.
 * A second click while the answer is out sends nothing.
 */
async function openEnroll(): Promise<void> {
  if (enrollStep.value === 'opening') {
    return
  }
  enrollAction.clearError()
  resetProof()
  enrollLabel.value = ''
  enrollCode.value = ''
  enrollment.value = null
  issuedCodes.value = []
  issuedSaved.value = false
  enrollStep.value = 'opening'
  const verdict = await enrollStepUp.open(ADD_AUTHENTICATOR_APP_OPERATION)
  if (enrollStep.value !== 'opening') {
    return
  }
  enrollStep.value =
    verdict === 'skip' ? 'name' : verdict === 'ask' ? 'step-up' : 'refused'
  enrollOpen.value = true
}

/** Send the confirmation step's proof; the name follows a success. */
async function confirmEnrollStepUp(): Promise<void> {
  if ((await enrollStepUp.confirm()) && enrollStep.value === 'step-up') {
    enrollStep.value = 'name'
  }
}

async function enrollNext(): Promise<void> {
  if (enrollStep.value === 'name' && factorOn.value) {
    enrollStep.value = 'proof'

    return
  }
  const handle = actions.enrollStart(factorOn.value ? proof() : null)
  if (await enrollAction.run(handle)) {
    enrollment.value = (await handle.done).reply ?? null
    enrollStep.value = 'scan'
  }
}

async function enrollConfirm(): Promise<void> {
  const started = enrollment.value
  if (started === null) {
    return
  }
  const handle = actions.enrollConfirm(
    started.authenticatorId,
    enrollCode.value.trim(),
    enrollLabel.value.trim(),
  )
  if (await enrollAction.run(handle)) {
    const codes = (await handle.done).reply?.backupCodes
    if (codes !== undefined) {
      issuedCodes.value = codes
      enrollStep.value = 'codes'

      return
    }
    enrollStep.value = 'more'
  }
}

const enrollSubmitLabel = computed(
  () =>
    ({
      opening: 'Next',
      'step-up': HILOS_STEP_UP_COPY.confirm,
      refused: HILOS_STEP_UP_COPY.confirm,
      name: 'Next',
      proof: 'Next',
      scan: 'Connect',
      codes: 'Done',
      more: 'Connect another',
    })[enrollStep.value],
)

const enrollSubmitDisabled = computed(() => {
  switch (enrollStep.value) {
    case 'refused':
      return true
    case 'proof':
      return proofCode.value.trim() === ''
    case 'scan':
      return enrollCode.value.trim() === ''
    case 'codes':
      return !issuedSaved.value
    default:
      return false
  }
})

function enrollSubmit(): void {
  // Enter submits the form past the button, so what holds the button holds
  // here too: a flight in progress, which only blocks it, and the step's own
  // verdict, which disables it.
  if (
    enrollAction.busy.value ||
    enrollStepUpBusy.value ||
    enrollSubmitDisabled.value
  ) {
    return
  }
  switch (enrollStep.value) {
    case 'step-up':
      void confirmEnrollStepUp()

      return
    case 'name':
    case 'proof':
      void enrollNext()

      return
    case 'scan':
      void enrollConfirm()

      return
    case 'codes':
      enrollStep.value = 'more'

      return
    case 'more':
      void openEnroll()
  }
}

// ---- Show the backup codes, and issue a new set. ----
type CodesStep = 'proof' | 'list' | 'renew' | 'new'
const codesOpen = ref(false)
const codesStep = ref<CodesStep>('proof')
const listedCodes = ref<readonly HilosBackupCodeEntry[]>([])
const renewedCodes = ref<readonly string[]>([])
const renewedSaved = ref(false)
const codesAction = useTrackedAction()
const codesForm = ref<HTMLFormElement | null>(null)
watch(codesStep, () => focusStep(codesForm))
// One tracked action runs both steps that can be refused, so the refusal
// details name the one that was: showing the codes, or issuing new ones.
const codesRefusalTitle = computed(() =>
  codesStep.value === 'renew'
    ? "Couldn't create new backup codes"
    : "Couldn't show the backup codes",
)
/** A new set not yet marked saved: closing asks first, it is shown once. */
const renewedUnsaved = computed(
  () => codesStep.value === 'new' && !renewedSaved.value,
)

function openCodes(): void {
  codesAction.clearError()
  resetProof()
  listedCodes.value = []
  renewedCodes.value = []
  renewedSaved.value = false
  codesStep.value = 'proof'
  codesOpen.value = true
}

async function codesSubmit(): Promise<void> {
  if (codesAction.busy.value || codesSubmitDisabled.value) {
    return
  }
  if (codesStep.value === 'list') {
    // A new set asks for the NEXT code: the one that opened the list is spent.
    resetProof()
    codesAction.clearError()
    codesStep.value = 'renew'

    return
  }
  if (codesStep.value === 'new') {
    codesOpen.value = false

    return
  }
  if (codesStep.value === 'proof') {
    const handle = actions.showCodes(proof())
    if (await codesAction.run(handle)) {
      listedCodes.value = (await handle.done).reply?.codes ?? []
      codesStep.value = 'list'
    }

    return
  }
  const handle = actions.renewCodes(proof())
  if (await codesAction.run(handle)) {
    renewedCodes.value = (await handle.done).reply?.backupCodes ?? []
    codesStep.value = 'new'
  }
}

const codesSubmitLabel = computed(
  () =>
    ({ proof: 'Show', list: 'Issue new codes', renew: 'Issue', new: 'Done' })[
      codesStep.value
    ],
)

const codesSubmitDisabled = computed(() =>
  codesStep.value === 'new'
    ? !renewedSaved.value
    : codesStep.value !== 'list' && proofCode.value.trim() === '',
)

// ---- Remove an app. ----
const removeWindow = createHilosSecondFactorRemoveWindow(props.context, store)
const removeOpenState = useSignal(removeWindow.openState)
const removeTarget = useSignal(removeWindow.target)
const removeSaving = useSignal(removeWindow.saving)
const removeSubmitAvailable = useSignal(removeWindow.submitAvailable)
const removeNotice = useSignal(removeWindow.notice)
const removeAction = shallowRef(useTrackedAction())
const removeOpen = computed({
  get: () => removeOpenState.value,
  set: (open: boolean) => {
    if (!open) removeWindow.close()
  },
})
const removeSubmitDisabled = computed(
  () => !removeSubmitAvailable.value || proofCode.value.trim() === '',
)

onMounted(removeWindow.start)
onUnmounted(removeWindow.dispose)

function openRemove(id: number): void {
  if (!removeWindow.open(id)) return
  resetProof()
  const runner: TrackedAction = useTrackedAction({
    isCurrent: () =>
      removeAction.value === runner && removeWindow.openState.get(),
  })
  removeAction.value = runner
}

async function removeSubmit(): Promise<void> {
  if (removeSubmitDisabled.value) return
  await removeWindow.submit(proof(), removeAction.value.run)
}

// ---- The removal wait. ----
const waitOpen = ref(false)
const waitDays = ref('')
const waitAction = useTrackedAction()
/** The wait that will hold: a shorter one chosen and not yet in force wins. */
const currentWait = computed(
  () => state.value?.resetWait.pendingDays ?? state.value?.resetWait.days ?? 0,
)
const waitChosen = computed(() => Number.parseInt(waitDays.value, 10))
const waitSubmitDisabled = computed(
  () =>
    Number.isNaN(waitChosen.value) || waitChosen.value === currentWait.value,
)
/** A shorter wait waits out the wait in force first; the modal names that day. */
const waitTakesEffect = computed(() => {
  const wait = state.value?.resetWait
  if (wait === undefined || Number.isNaN(waitChosen.value)) {
    return null
  }

  return waitChosen.value < wait.days ? Date.now() + wait.days * DAY_MS : null
})

function openWait(): void {
  waitAction.clearError()
  waitDays.value = String(currentWait.value)
  waitOpen.value = true
}

async function waitSubmit(): Promise<void> {
  if (waitAction.busy.value || waitSubmitDisabled.value) {
    return
  }
  if (await waitAction.run(actions.setResetWait(waitChosen.value))) {
    waitOpen.value = false
  }
}

// ---- The delayed removal. ----
const resetWindow = createHilosSecondFactorResetRequestWindow(
  props.context,
  store,
)
const resetOpenState = useSignal(resetWindow.openState)
const resetTarget = useSignal(resetWindow.target)
const resetSaving = useSignal(resetWindow.saving)
const resetSubmitAvailable = useSignal(resetWindow.submitAvailable)
const resetNotice = useSignal(resetWindow.notice)
const resetAction = shallowRef(useTrackedAction())
const resetCancelAction = useTrackedAction()
const resetOpen = computed({
  get: () => resetOpenState.value,
  set: (open: boolean) => {
    if (!open) resetWindow.close()
  },
})
const resetDate = computed(() => {
  const target = resetTarget.value
  return target === null ? '' : day(target.openedAt + target.waitDays * DAY_MS)
})

onMounted(resetWindow.start)
onUnmounted(resetWindow.dispose)

function openReset(): void {
  if (!resetWindow.open()) return
  const runner: TrackedAction = useTrackedAction({
    isCurrent: () =>
      resetAction.value === runner && resetWindow.openState.get(),
  })
  resetAction.value = runner
}

function resetSubmit(): Promise<void> {
  return resetWindow.submit(resetAction.value.run)
}

function cancelReset(): void {
  void resetCancelAction.run(actions.cancelReset())
}

// Turn-off dismisses enroll, codes and wait. The removal confirmations
// explain the change inside the window.
watch(view, (current) => {
  if (current !== 'turnedOff') {
    return
  }
  if (enrollStep.value === 'opening') enrollStep.value = 'name'
  enrollOpen.value = false
  codesOpen.value = false
  waitOpen.value = false
})
</script>

<template>
  <section data-id="profile-security">
    <HilosProfileHead :context="context" />

    <div v-if="state === null" class="text-body-secondary" role="status">
      Loading…
    </div>
    <template v-else>
      <div
        v-if="view === 'turnedOff'"
        class="alert alert-secondary"
        data-id="hilos-2fa-turned-off"
      >
        Your administrator turned two-step verification off.<template
          v-if="factorOn"
        >
          Your apps and backup codes are kept and will work again when it is
          turned back on.</template
        >
      </div>
      <template v-else>
        <h2 class="h6 text-uppercase text-body-secondary mb-2">
          Two-step verification
        </h2>
        <p
          v-if="state.required"
          class="small mb-2"
          data-id="profile-2fa-required"
        >
          Your administrator requires two-step verification.
        </p>
        <ul v-if="factorOn" class="list-group mb-3" data-id="profile-2fa-apps">
          <li
            v-for="app in apps"
            :key="app.id"
            class="list-group-item d-flex align-items-center gap-3"
            :data-id="`profile-2fa-app-${app.id}`"
          >
            <i class="bi bi-phone-vibrate fs-5" aria-hidden="true" />
            <div class="flex-grow-1">
              <div class="fw-semibold">{{ app.label }}</div>
              <div class="small text-body-secondary">
                Connected {{ day(app.createdAt) }}
              </div>
              <div
                v-if="removalLocked"
                class="small text-body-secondary"
                data-id="profile-2fa-remove-locked"
              >
                Your administrator requires two-step verification, so the last
                app stays.
              </div>
            </div>
            <button
              type="button"
              class="btn btn-sm btn-outline-danger"
              :disabled="removalLocked"
              :data-id="`profile-2fa-remove-${app.id}`"
              @click="openRemove(app.id)"
            >
              Remove
            </button>
          </li>
          <li class="list-group-item d-flex align-items-center gap-3">
            <i class="bi bi-key fs-5" aria-hidden="true" />
            <div class="flex-grow-1">
              <div class="fw-semibold">Backup codes</div>
              <div
                class="small text-body-secondary"
                data-id="profile-2fa-codes-left"
              >
                {{ state.backupCodesLeft }} of {{ state.backupCodesTotal }} left
              </div>
            </div>
            <button
              type="button"
              class="btn btn-sm btn-outline-secondary"
              data-id="profile-2fa-codes-show"
              @click="openCodes()"
            >
              Show
            </button>
          </li>
        </ul>
        <p
          v-else
          class="small text-body-secondary mb-3"
          data-id="profile-2fa-off"
        >
          Two-step verification is off. Connect an authenticator app to turn it
          on.
        </p>
        <LoadingButton
          class="btn-sm btn-outline-primary mb-4"
          :loading="enrollStep === 'opening'"
          data-id="profile-2fa-add"
          @click="openEnroll()"
        >
          <i class="bi bi-plus-lg me-1" aria-hidden="true" />
          Add an authenticator app
        </LoadingButton>

        <h2 class="h6 text-uppercase text-body-secondary mb-2">
          If you lose access
        </h2>
        <ul class="list-group mb-3">
          <li class="list-group-item d-flex align-items-center gap-3">
            <i class="bi bi-hourglass-split fs-5" aria-hidden="true" />
            <div class="flex-grow-1">
              <div class="fw-semibold">Wait before removal</div>
              <div class="small text-body-secondary" data-id="profile-2fa-wait">
                {{ state.resetWait.days }} days
                <template v-if="state.resetWait.pendingDays !== null">
                  · {{ state.resetWait.pendingDays }} days from
                  {{ day(state.resetWait.pendingFrom ?? Date.now()) }}
                </template>
              </div>
            </div>
            <button
              type="button"
              class="btn btn-sm btn-outline-secondary"
              data-id="profile-2fa-wait-edit"
              @click="openWait()"
            >
              Change
            </button>
          </li>
        </ul>
      </template>
      <div
        v-if="state.reset !== null"
        class="alert alert-warning d-flex align-items-center gap-3"
        data-id="profile-2fa-reset-pending"
      >
        <span class="flex-grow-1">
          Two-step verification will be removed on
          <strong>{{ day(state.reset.effectiveAt) }}</strong
          >.
        </span>
        <LoadingButton
          class="btn-sm btn-outline-secondary"
          :loading="resetCancelAction.busy.value"
          data-id="profile-2fa-reset-cancel"
          @click="cancelReset()"
        >
          Cancel
        </LoadingButton>
      </div>
      <button
        v-else-if="factorOn && view === 'full'"
        type="button"
        class="btn btn-sm btn-outline-danger mb-3"
        data-id="profile-2fa-reset-request"
        @click="openReset()"
      >
        Request removal
      </button>
      <HilosActionError
        :action="resetCancelAction"
        details-title="Couldn't cancel the removal"
      />
      <p v-if="view === 'full'" class="small text-body-secondary mb-0">
        While a removal waits, every channel you have is told about it, and any
        of those messages stops it. A longer wait makes the account harder to
        take — and makes you wait longer if your phone is really gone. A shorter
        wait takes effect only after the wait in force.
      </p>
    </template>

    <!-- Connect an app. -->
    <HilosModal
      v-model="enrollOpen"
      :title="enrollTitle"
      :busy="enrollInFlight"
      :confirm-on-close="enrollCodesUnsaved"
      confirm-title="Close before saving the codes?"
      confirm-message="You have not marked these codes as saved. You can still show them later with a code from your app."
      confirm-ok-text="Close"
      confirm-cancel-text="Back to the codes"
    >
      <div
        class="visually-hidden"
        role="alert"
        aria-live="assertive"
        aria-atomic="true"
        data-id="profile-2fa-enroll-live"
      >
        {{ enrollStepUpRefusal }}
      </div>
      <div
        class="visually-hidden"
        role="status"
        aria-live="polite"
        data-id="profile-2fa-enroll-live-polite"
      >
        {{ enrollSendVoice }}
      </div>
      <HilosActionError
        :action="enrollAction"
        details-title="Couldn't add the authenticator app"
      />
      <form
        ref="enrollForm"
        data-id="profile-2fa-enroll"
        @submit.prevent="enrollSubmit()"
      >
        <HilosStepUpStep
          v-if="enrollStep === 'step-up' || enrollStep === 'refused'"
          :controller="enrollStepUp"
        />
        <template v-else-if="enrollStep === 'name'">
          <label class="form-label" for="profile-2fa-enroll-label"
            >Name of this app</label
          >
          <input
            id="profile-2fa-enroll-label"
            v-model="enrollLabel"
            type="text"
            class="form-control"
            maxlength="64"
            placeholder="Authenticator app"
            data-id="profile-2fa-enroll-label"
            data-autofocus
          />
        </template>
        <template v-else-if="enrollStep === 'proof'">
          <p class="small">
            Enter a code from an app you already connected, or a backup code.
          </p>
          <input
            v-model="proofCode"
            type="text"
            class="form-control mb-2"
            autocomplete="one-time-code"
            aria-label="Code"
            data-id="profile-2fa-proof"
            data-autofocus
          />
          <div class="form-check">
            <input
              id="profile-2fa-enroll-backup"
              v-model="proofBackup"
              class="form-check-input"
              type="checkbox"
            />
            <label
              class="form-check-label small"
              for="profile-2fa-enroll-backup"
              >This is a backup code</label
            >
          </div>
        </template>
        <template v-else-if="enrollStep === 'scan' && enrollment !== null">
          <p class="small">
            Scan this code with your authenticator app, then enter the code the
            app shows.
          </p>
          <HilosQrCode
            :text="enrollment.otpauthUri"
            label="QR code for your authenticator app"
            class="mb-2"
          />
          <p
            class="font-monospace small text-center text-break"
            data-id="profile-2fa-enroll-secret"
          >
            {{ enrollment.secret }}
          </p>
          <input
            v-model="enrollCode"
            type="text"
            inputmode="numeric"
            class="form-control"
            autocomplete="one-time-code"
            aria-label="Code"
            data-id="profile-2fa-enroll-code"
            data-autofocus
          />
        </template>
        <template v-else-if="enrollStep === 'codes'">
          <p class="small">
            Keep these codes somewhere safe. Each one signs you in once if you
            lose your authenticator app.
          </p>
          <HilosBackupCodes
            :codes="issuedCodes"
            :saved="issuedSaved"
            @update:saved="issuedSaved = $event"
          />
        </template>
        <p
          v-else-if="enrollStep === 'more'"
          class="small mb-0"
          data-id="profile-2fa-enroll-more"
        >
          The app is connected. A second app is the quickest way back in if you
          lose this one — connect another now?
        </p>
      </form>
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="enrollInFlight"
          @click="requestClose"
        >
          {{ enrollStep === 'more' ? 'Not now' : 'Cancel' }}
        </button>
        <LoadingButton
          v-if="enrollStep !== 'refused'"
          class="btn-primary"
          :loading="enrollAction.busy.value || enrollStepUpBusy"
          :disabled="enrollSubmitDisabled"
          data-id="profile-2fa-enroll-submit"
          @click="enrollSubmit()"
        >
          {{ enrollSubmitLabel }}
        </LoadingButton>
      </template>
    </HilosModal>

    <!-- Show the backup codes. -->
    <HilosModal
      v-model="codesOpen"
      title="Backup codes"
      :busy="codesAction.busy.value"
      :confirm-on-close="renewedUnsaved"
      confirm-title="Close before saving the codes?"
      confirm-message="You have not marked the new codes as saved, and the old ones no longer work. You can still show them later with a code from your app."
      confirm-ok-text="Close"
      confirm-cancel-text="Back to the codes"
    >
      <HilosActionError
        :action="codesAction"
        :details-title="codesRefusalTitle"
      />
      <form
        ref="codesForm"
        data-id="profile-2fa-codes"
        @submit.prevent="codesSubmit()"
      >
        <template v-if="codesStep === 'proof' || codesStep === 'renew'">
          <p class="small">
            {{
              codesStep === 'renew'
                ? 'Enter the next code from your app, or a backup code. The old codes stop working.'
                : 'Enter a code from your app, or a backup code.'
            }}
          </p>
          <input
            v-model="proofCode"
            type="text"
            class="form-control mb-2"
            autocomplete="one-time-code"
            aria-label="Code"
            data-id="profile-2fa-proof"
            data-autofocus
          />
          <div class="form-check">
            <input
              id="profile-2fa-codes-backup"
              v-model="proofBackup"
              class="form-check-input"
              type="checkbox"
            />
            <label class="form-check-label small" for="profile-2fa-codes-backup"
              >This is a backup code</label
            >
          </div>
        </template>
        <ul
          v-else-if="codesStep === 'list'"
          class="list-unstyled row row-cols-2 g-2 font-monospace mb-0"
          data-id="profile-2fa-codes-list"
        >
          <li
            v-for="entry in listedCodes"
            :key="entry.code"
            class="col text-center"
          >
            <span
              class="d-block border rounded py-1"
              :class="{
                'text-decoration-line-through text-body-secondary': entry.used,
              }"
              >{{ entry.code
              }}<span v-if="entry.used" class="visually-hidden">
                (used)</span
              ></span
            >
          </li>
        </ul>
        <HilosBackupCodes
          v-else
          :codes="renewedCodes"
          :saved="renewedSaved"
          @update:saved="renewedSaved = $event"
        />
      </form>
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="codesAction.busy.value"
          @click="requestClose"
        >
          Close
        </button>
        <LoadingButton
          class="btn-primary"
          :loading="codesAction.busy.value"
          :disabled="codesSubmitDisabled"
          data-id="profile-2fa-codes-submit"
          @click="codesSubmit()"
        >
          {{ codesSubmitLabel }}
        </LoadingButton>
      </template>
    </HilosModal>

    <!-- Remove an app. -->
    <HilosModal
      v-model="removeOpen"
      :title="removeTarget ? `Remove ${removeTarget.label}` : 'Remove app'"
      :busy="removeSaving"
    >
      <HilosActionError
        :action="removeAction"
        details-title="Couldn't remove the app"
      />
      <HilosEditNotice
        :kind="removeNotice?.kind ?? null"
        :text="removeNotice?.text ?? ''"
        data-id="profile-2fa-remove-notice"
      />
      <form data-id="profile-2fa-remove" @submit.prevent="removeSubmit()">
        <p
          v-if="removeTarget?.removingLast"
          class="small"
          data-id="profile-2fa-remove-last"
        >
          This is your last app: two-step verification turns off, your backup
          codes and trusted devices stop working, and a removal that waits is
          dropped.
        </p>
        <p class="small">Enter a code from your app, or a backup code.</p>
        <input
          v-model="proofCode"
          type="text"
          class="form-control mb-2"
          autocomplete="one-time-code"
          aria-label="Code"
          data-id="profile-2fa-proof"
          data-autofocus
        />
        <div class="form-check">
          <input
            id="profile-2fa-remove-backup"
            v-model="proofBackup"
            class="form-check-input"
            type="checkbox"
          />
          <label class="form-check-label small" for="profile-2fa-remove-backup"
            >This is a backup code</label
          >
        </div>
      </form>
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="removeSaving"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-danger"
          :loading="removeSaving"
          :disabled="removeSubmitDisabled"
          data-id="profile-2fa-remove-submit"
          @click="removeSubmit()"
        >
          Remove
        </LoadingButton>
      </template>
    </HilosModal>

    <!-- The removal wait. -->
    <HilosModal
      v-model="waitOpen"
      title="Wait before removal"
      :busy="waitAction.busy.value"
    >
      <HilosActionError
        :action="waitAction"
        details-title="Couldn't change the wait"
      />
      <form data-id="profile-2fa-wait-form" @submit.prevent="waitSubmit()">
        <label class="form-label" for="profile-2fa-wait-days">Days</label>
        <input
          id="profile-2fa-wait-days"
          v-model="waitDays"
          type="number"
          inputmode="numeric"
          class="form-control"
          :min="state?.resetWait.minDays"
          :max="state?.resetWait.maxDays"
          data-id="profile-2fa-wait-days"
          data-autofocus
        />
        <p class="form-text mb-0">
          From {{ state?.resetWait.minDays }} to
          {{ state?.resetWait.maxDays }} days.
          <template v-if="waitTakesEffect !== null">
            A shorter wait takes effect on {{ day(waitTakesEffect) }}.
          </template>
        </p>
      </form>
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="waitAction.busy.value"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-primary"
          :loading="waitAction.busy.value"
          :disabled="waitSubmitDisabled"
          data-id="profile-2fa-wait-save"
          @click="waitSubmit()"
        >
          Save
        </LoadingButton>
      </template>
    </HilosModal>

    <!-- Ask the delayed removal. -->
    <HilosModal
      v-model="resetOpen"
      title="Request removal"
      :busy="resetSaving"
      initial-focus="dialog"
    >
      <HilosActionError
        :action="resetAction"
        details-title="Couldn't request the removal"
      />
      <HilosEditNotice
        :kind="resetNotice?.kind ?? null"
        :text="resetNotice?.text ?? ''"
        data-id="profile-2fa-reset-notice"
      />
      <p class="small" data-id="profile-2fa-reset-date">
        Two-step verification will be removed on <strong>{{ resetDate }}</strong
        >.
      </p>
      <p class="small mb-0">
        We tell you at once and then every day, on every channel you have —
        email, text message, push and the bell in the app — and each message
        lets you cancel.
      </p>
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="resetSaving"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-danger"
          :loading="resetSaving"
          :disabled="!resetSubmitAvailable"
          data-id="profile-2fa-reset-submit"
          @click="resetSubmit()"
        >
          Request removal
        </LoadingButton>
      </template>
    </HilosModal>
  </section>
</template>
