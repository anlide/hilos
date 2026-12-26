<!-- HilosUserSessionsPage — the framework Sessions tab of a person's card
(HilosPages.USER_SESSIONS, HIL-1662): the browsers the person signed in with,
the live tabs open in each, and the two ways an administrator ends them — one
session, or all of them. The list is the core's (createHilosUserSessions): it
arrives with the page's one answer and follows the server's own updates, so
this view fetches nothing, polls nothing and removes no row by itself; a row is
the profile's (HilosSessionRow), whose tabs open here by session id. A session
in which an administrator acts as the person is marked with that administrator's
name; one in which the person acts as somebody else names that other person.
Both names follow a rename without a reload.
Each ending stands in its own window, after the confirmation step the card's
windows open with (createHilosUserCardStepUp, operation `end_user_sessions`).
Both windows use the core's session confirmations to hold what was named,
watch the live lists, and wait for the outcome of an ending. A change or loss
of the target also blocks the identity step. A success closes the window and
the server's sentence comes as a toast; a refusal stays in the window. An ending takes its row's End with it, and an emptied list turns End all
sessions off; in either order the focus lands on End all sessions, or on the tab
itself when that is off too. On the administrator's
own card the windows say this tab may lose the account too: ending reaches every
session of the person, theirs included, and losing the account is the session's
and the page gate's business, not this page's.
A merged account keeps the reading and loses both endings. A viewer of the admin
view mode is shown the list hidden as a whole and the window for all of them
without the confirmation step, its Confirm disabled by the mode. While the
connection serves a frozen copy of the runtime, a strip over the list says the
tabs may lag, one line long with the whole of it behind a button; the sessions
themselves are read from the database and stay live, and so do the endings.
Bootstrap classes only (styling-rules.md). -->
<script setup lang="ts">
import {
  computed,
  nextTick,
  onBeforeUnmount,
  onMounted,
  onUnmounted,
  ref,
  shallowRef,
  watch,
} from 'vue'
import {
  focusableElements,
  focusInitial,
  HIDDEN_VALUE,
  HILOS_STEP_UP_COPY,
  HilosPages,
  hiddenAsWord,
  hilosAdminAccess,
  hilosTakeoverViewOnly,
  isHiddenValue,
  registerFocusReturnFallback,
  sessionUserId,
  type HilosActionRun,
  type HilosRowDelete,
  type HilosStepUpOpenOutcome,
} from '@hilos/core/base'
import {
  createHilosUserCardStepUp,
  createHilosUserDetail,
  createHilosUserSessionEndWindows,
  createHilosUserSessions,
  createHilosUserStanding,
  hilosUserMergedNotice,
  type HilosUserCardWindow,
  type HilosUsersContext,
} from '@hilos/core/admin/users'

import HilosStepUpStep from '../../auth/HilosStepUpStep.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosFormError from '../../HilosFormError.vue'
import HilosHiddenMark from '../../HilosHiddenMark.vue'
import HilosHideable from '../../HilosHideable.vue'
import HilosLongText from '../../HilosLongText.vue'
import HilosModal from '../../HilosModal.vue'
import LoadingButton from '../../LoadingButton.vue'
import HilosSessionRow from '../../profile/HilosSessionRow.vue'
import { useConnectionState } from '../../useConnectionState.js'
import { useRtStaleness } from '../../useRtStaleness.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction, type TrackedAction } from '../../useTrackedAction.js'
import HilosUserPageShell from './HilosUserPageShell.vue'

const props = defineProps<{
  /** The project context: scope stores, connection, and the user collection. */
  context: HilosUsersContext
}>()

/** The strip over the list while a frozen copy may hold the tabs back. */
const TABS_MAY_LAG =
  'The tab lists may lag behind right now; the sessions themselves are current.'

const detailSource = createHilosUserDetail(props.context)
const detail = useSignal(detailSource)
const controller = createHilosUserSessions(props.context)
const sessions = useSignal(controller.sessions)
const count = useSignal(controller.count)
const { endSession, endAllSessions } = createHilosUserSessionEndWindows(
  props.context,
  detailSource,
  controller,
)
const userStanding = createHilosUserStanding(props.context)
const standing = useSignal(userStanding.standing)
onMounted(userStanding.start)
onUnmounted(userStanding.dispose)
// A merged account (HIL-1292): the shell's notice stands, the list stays to
// read, and nothing on this tab ends anything.
const merged = computed(() => hilosUserMergedNotice(standing.value) !== null)
const currentUserId = useSignal(sessionUserId(props.context.scopes))
const ownCard = computed(
  () => detail.value !== undefined && detail.value.id === currentUserId.value,
)

// The tabs are a live picture of the nodes, which a frozen copy may hold back;
// the sessions come from the database and do not lag (HIL-711).
const connectionState = useConnectionState(() => props.context.connection)
const staleness = useRtStaleness(() => props.context.connection)
const tabsMayLag = computed(
  () => connectionState.value === 'connected' && staleness.value.stale,
)
// The strip is one line at any width; its whole text opens behind a button, and
// a strip that went takes the open text with it.
const lagDetailOpen = ref(false)
watch(tabsMayLag, (mayLag) => {
  if (!mayLag) {
    lagDetailOpen.value = false
  }
})

// An ending takes its row out of the list, and the row's End with it; an
// emptied list turns End all sessions off. The server's answer and its update
// of the list come in either order. When the update comes first, the window has
// nowhere to give the focus back; when the answer comes first, the window gives
// it back to the End that the update takes away next. Either way the focus goes
// to End all sessions while it can be pressed, and to the tab's own section
// when it cannot.
const sessionsRoot = ref<HTMLElement | null>(null)
watch(
  sessionsRoot,
  (root, _previous, onCleanup) => {
    if (root !== null) {
      onCleanup(
        registerFocusReturnFallback(root, () => sessionsFocusFallback(root)),
      )
    }
  },
  { flush: 'post' },
)
// Read before the redraw, while what holds the focus is still drawn.
watch([sessions, merged], keepFocusInTab)

/**
 * Keep the focus in the tab across a redraw that takes away what holds it:
 * a row gone from the list, End all sessions turned off or gone. A focus moved
 * elsewhere meanwhile stays where it was put.
 */
function keepFocusInTab(): void {
  const root = sessionsRoot.value
  const held = root?.ownerDocument.activeElement
  if (
    !root ||
    !(held instanceof HTMLElement) ||
    held === root ||
    !root.contains(held)
  ) {
    return
  }
  void nextTick(() => {
    if (sessionsRoot.value !== root || !root.isConnected) {
      return
    }
    const active = root.ownerDocument.activeElement
    const lost =
      active === null ||
      active === root.ownerDocument.body ||
      (active === held && !focusableElements(root).includes(held))
    if (lost) {
      sessionsFocusFallback(root).focus({ preventScroll: true })
    }
  })
}

/**
 * Where the focus goes once what held it in the tab is gone — the opener of a
 * window, or the control the focus stood on.
 *
 * @param root The tab's section.
 */
function sessionsFocusFallback(root: HTMLElement): HTMLElement {
  const endAll = root.querySelector<HTMLButtonElement>(
    '[data-id="user-sessions-end-all"]',
  )

  return endAll !== null &&
    !endAll.disabled &&
    endAll.getAttribute('aria-disabled') !== 'true'
    ? endAll
    : root
}

const expanded = ref<ReadonlySet<number>>(new Set())

/**
 * Open or close the tabs of one session, kept by its id across server updates.
 *
 * @param sessionId The session whose tabs are toggled.
 */
function toggleTabs(sessionId: number): void {
  const next = new Set(expanded.value)
  if (next.has(sessionId)) {
    next.delete(sessionId)
  } else {
    next.add(sessionId)
  }
  expanded.value = next
}

/**
 * Move the focus into a window whose step changed under it.
 *
 * @param body The element inside the window's body.
 */
function focusWindow(body: HTMLElement | null): void {
  void nextTick(() => {
    const dialog = body?.closest<HTMLElement>('[role="dialog"]')
    if (dialog) {
      focusInitial(dialog)
    }
  })
}

const adminAccess = useSignal(hilosAdminAccess)
const takeoverViewOnly = useSignal(hilosTakeoverViewOnly)
const mayAct = computed(
  () =>
    adminAccess.value === 'full' && !takeoverViewOnly.value && !merged.value,
)

/**
 * Bind a session confirmation to its modal and optional identity step.
 *
 * @param window The core confirmation for the target.
 * @param operation The account-card window asking the server for proof.
 */
function useSessionEndWindow<T>(
  window: Omit<HilosRowDelete<T>, 'open' | 'submit'> & {
    submit(run: HilosActionRun): Promise<void>
  },
  operation: Extract<HilosUserCardWindow, 'endSession' | 'endAllSessions'>,
) {
  const active = useSignal(window.openState)
  const target = useSignal(window.target)
  const notice = useSignal(window.notice)
  const saving = useSignal(window.saving)
  const available = useSignal(window.submitAvailable)
  const action = shallowRef<TrackedAction | null>(null)
  const proof = ref<HilosStepUpOpenOutcome | null>(null)
  const opening = computed(() => active.value && proof.value === null)
  const visible = computed(() => active.value && proof.value !== null)
  const body = ref<HTMLElement | null>(null)
  const disabled = computed(
    () => !available.value || (!saving.value && !mayAct.value),
  )

  function canConfirmStep(): boolean {
    return proof.value === 'ask' && mayAct.value && window.canSubmit.get()
  }

  const stepUp = createHilosUserCardStepUp(
    props.context,
    () => {
      if (canConfirmStep()) proof.value = 'skip'
    },
    canConfirmStep,
  )
  const step = {
    ...stepUp.step,
    async sendAgain() {
      if (canConfirmStep()) await stepUp.step.sendAgain()
    },
  }
  const stepBusy = useSignal(step.busy)
  const stepRefusal = useSignal(step.refusal)

  onMounted(window.start)
  onBeforeUnmount(window.dispose)
  watch(
    active,
    (open) => {
      if (!open) {
        proof.value = null
        stepUp.step.dispose()
      }
    },
    { flush: 'sync' },
  )
  watch([proof, disabled], ([outcome, blocked], [before]) => {
    if (outcome !== before || (outcome === 'ask' && blocked)) {
      focusWindow(body.value)
    }
  })

  async function open(openTarget: () => boolean): Promise<void> {
    if (
      window.openState.get() ||
      action.value?.busy.value ||
      merged.value ||
      adminAccess.value === 'none' ||
      !openTarget()
    ) {
      return
    }

    const captured = window.target.get()
    const tracked = useTrackedAction({
      isCurrent: () =>
        action.value === tracked && window.target.get() === captured,
    })
    action.value = tracked
    const readOnly = !mayAct.value
    const outcome = takeoverViewOnly.value
      ? 'skip'
      : await stepUp.open(operation)
    if (window.target.get() !== captured) return
    if (readOnly !== !mayAct.value || !window.canSubmit.get()) {
      window.close()
      return
    }
    proof.value = outcome
  }

  async function confirmStep(): Promise<void> {
    if (!canConfirmStep()) return
    const captured = window.target.get()
    if (
      (await stepUp.step.confirm()) &&
      window.target.get() === captured &&
      canConfirmStep()
    ) {
      proof.value = 'skip'
    }
  }

  function submit(): void {
    const tracked = action.value
    if (
      tracked === null ||
      proof.value !== 'skip' ||
      !mayAct.value ||
      !window.canSubmit.get()
    ) {
      return
    }
    void window.submit(tracked.run)
  }

  return {
    target,
    notice,
    saving,
    disabled,
    error: computed(() => action.value?.error.value ?? null),
    proof,
    step,
    stepBusy,
    stepRefusal,
    opening,
    visible,
    body,
    open,
    close: window.close,
    confirmStep,
    submit,
  }
}

const {
  target: endTarget,
  notice: endNotice,
  saving: endSaving,
  disabled: endDisabled,
  error: endError,
  proof: endProof,
  step: endStep,
  stepBusy: endStepBusy,
  stepRefusal: endStepRefusal,
  opening: endOpening,
  visible: endOpen,
  body: endBody,
  open: openEndWindow,
  close: closeEnd,
  confirmStep: confirmEndStep,
  submit: submitEnd,
} = useSessionEndWindow(endSession, 'endSession')

const {
  target: allTarget,
  notice: allNotice,
  saving: allSaving,
  disabled: allDisabled,
  error: allError,
  proof: allProof,
  step: allStep,
  stepBusy: allStepBusy,
  stepRefusal: allStepRefusal,
  opening: allOpening,
  visible: allOpen,
  body: allBody,
  open: openAllWindow,
  close: closeAll,
  confirmStep: confirmAllStep,
  submit: submitAll,
} = useSessionEndWindow(endAllSessions, 'endAllSessions')

const endShown = useSignal(endSession.shownNames)
const allName = computed(() =>
  detail.value === undefined || isHiddenValue(detail.value.name)
    ? HIDDEN_VALUE
    : (allTarget.value?.name ?? HIDDEN_VALUE),
)
const allCount = computed(() => count.value ?? HIDDEN_VALUE)
const allActedAs = computed(
  () =>
    !isHiddenValue(sessions.value) &&
    sessions.value.some((session) => session.impersonatorName !== null),
)
const allActingElsewhere = computed(
  () =>
    !isHiddenValue(sessions.value) &&
    sessions.value.some((session) => session.actingAsName !== null),
)

function openEnd(sessionId: number): void {
  void openEndWindow(() => endSession.open(sessionId))
}

function openAll(): void {
  void openAllWindow(endAllSessions.open)
}

// A merge closes an idle window; the core holds a submitted one for its answer.
watch([merged, endSaving, allSaving], ([isMerged]) => {
  if (isMerged) {
    closeEnd()
    closeAll()
  }
})
</script>

<template>
  <HilosUserPageShell :context="context" :page="HilosPages.USER_SESSIONS">
    <section
      v-if="detail"
      ref="sessionsRoot"
      tabindex="-1"
      aria-labelledby="hilos-user-sessions-heading"
      data-id="hilos-user-sessions-page"
    >
      <h2 id="hilos-user-sessions-heading" class="visually-hidden">Sessions</h2>
      <p class="small text-body-secondary">
        A session is a browser that signed in. Its open tabs are listed inside
        it.
      </p>
      <!-- The strip keeps its room whether or not it is shown, so the list
      under it does not move when the copy freezes or thaws: one line at any
      width, the whole text behind the button beside it (styling-rules.md, "The
      room a live message takes"). -->
      <div class="hilos-stack mb-3" role="status" aria-live="polite">
        <div
          class="alert alert-info small py-2 mb-0 invisible d-flex align-items-center gap-2"
          aria-hidden="true"
          inert
        >
          <i class="bi bi-info-circle flex-shrink-0" aria-hidden="true"></i>
          <span class="flex-grow-1 text-truncate">&nbsp;</span>
          <!-- A span, not a button: the twin holds room, it does not take focus. -->
          <span
            class="btn btn-link btn-sm p-0 lh-1 flex-shrink-0 text-decoration-none text-nowrap"
          >
            <i class="bi bi-info-circle" aria-hidden="true"></i>
          </span>
        </div>
        <div
          v-if="tabsMayLag"
          class="alert alert-info small py-2 mb-0 d-flex align-items-center gap-2"
          data-id="user-sessions-lag"
        >
          <i class="bi bi-info-circle flex-shrink-0" aria-hidden="true"></i>
          <span class="flex-grow-1 text-truncate">{{ TABS_MAY_LAG }}</span>
          <button
            type="button"
            class="btn btn-link btn-sm p-0 lh-1 flex-shrink-0 text-decoration-none text-nowrap"
            aria-label="Show details"
            title="Show details"
            data-id="user-sessions-lag-details"
            @click="lagDetailOpen = true"
          >
            <i class="bi bi-info-circle" aria-hidden="true"></i>
          </button>
        </div>
      </div>
      <div class="border rounded-3 px-3 pt-2 pb-3 mb-3">
        <div v-if="isHiddenValue(sessions)" class="py-2">
          <HilosHiddenMark />
        </div>
        <p
          v-else-if="sessions.length === 0"
          class="text-body-secondary py-2 mb-0"
        >
          No sessions.
        </p>
        <div v-else>
          <HilosSessionRow
            v-for="session in sessions"
            :key="session.id"
            :session="session"
            :expanded="expanded.has(session.id)"
            id-prefix="user-session"
            :data-record="session.id"
            @toggle="toggleTabs(session.id)"
          >
            <template #badge>
              <span
                v-if="session.impersonatorName !== null"
                class="badge bg-warning-subtle text-warning-emphasis ms-1"
                >Acting as · <HilosHideable :value="session.impersonatorName"
              /></span>
              <span
                v-if="session.actingAsName !== null"
                class="badge bg-warning-subtle text-warning-emphasis ms-1"
                data-id="user-session-acting-as"
                >Acting on behalf of ·
                <HilosHideable :value="session.actingAsName"
              /></span>
            </template>
            <template v-if="!merged" #actions>
              <LoadingButton
                class="btn-sm btn-outline-danger"
                opens-window
                :loading="endOpening && endTarget?.sessionId === session.id"
                :aria-label="`End session #${session.id}`"
                data-id="user-session-end"
                @click="openEnd(session.id)"
              >
                End
              </LoadingButton>
            </template>
          </HilosSessionRow>
        </div>
        <div v-if="!merged" class="d-flex flex-wrap gap-2 mt-3">
          <LoadingButton
            class="btn-sm btn-outline-danger"
            opens-window
            :loading="allOpening"
            :disabled="allCount === 0"
            data-id="user-sessions-end-all"
            @click="openAll"
          >
            End all sessions
          </LoadingButton>
        </div>
      </div>
    </section>
    <p v-else class="text-body-secondary">Loading sessions…</p>

    <template #modals>
      <HilosModal
        :model-value="endOpen"
        :title="
          endProof === 'skip'
            ? `End session #${endTarget?.sessionId ?? ''}`
            : HILOS_STEP_UP_COPY.title
        "
        initial-focus="inner"
        :busy="endSaving"
        @cancel="closeEnd"
      >
        <div ref="endBody">
          <div class="visually-hidden" role="alert" aria-live="assertive">
            {{ endProof === 'skip' ? endError : endStepRefusal }}
          </div>
          <form
            v-if="endProof !== 'skip'"
            id="hilos-user-session-end-proof"
            data-id="user-session-end-step-up"
            @submit.prevent="confirmEndStep()"
          >
            <HilosStepUpStep
              :controller="endStep"
              :actions-disabled="endDisabled"
            />
          </form>
          <template v-else>
            <template v-if="endShown && endShown.actingAsName !== null">
              <p>
                In this session the person is acting as
                <HilosHideable :value="endShown.actingAsName" />. Ending it
                signs this browser out completely: it does not go back to the
                person.
              </p>
              <div class="alert alert-secondary small py-2">
                The person's other sessions are not touched: their other
                browsers keep working.
              </div>
            </template>
            <template
              v-else-if="endShown && endShown.impersonatorName !== null"
            >
              <p>
                In this session
                <HilosHideable :value="endShown.impersonatorName" /> is acting
                as the person. Ending it takes this browser back to that
                administrator instead of the sign-in form.
              </p>
              <div class="alert alert-secondary small py-2">
                The person's own sessions are not touched.
              </div>
            </template>
            <template v-else>
              <p>
                Tabs of this session lose the account at once: where an account
                is needed, the sign-in form takes the place of the content.
              </p>
              <div class="alert alert-secondary small py-2">
                The person's other sessions are not touched: their other
                browsers keep working.
              </div>
            </template>
            <p v-if="ownCard">
              This is your own account: if you are using this session now, this
              tab loses the account too.
            </p>
            <HilosFormError
              :message="endError"
              data-id="user-session-end-error"
            />
          </template>
          <HilosEditNotice
            :kind="endNotice?.kind ?? null"
            :text="endNotice?.text ?? ''"
            data-id="user-session-end-notice"
          />
        </div>
        <template #actions="{ requestClose }">
          <button
            type="button"
            class="btn btn-secondary"
            :disabled="endSaving"
            data-id="user-session-end-cancel"
            @click="requestClose"
          >
            Cancel
          </button>
          <LoadingButton
            v-if="endProof === 'ask'"
            class="btn-primary"
            type="submit"
            form="hilos-user-session-end-proof"
            :loading="endStepBusy"
            :disabled="endDisabled"
            data-id="user-session-end-step-up-confirm"
            >{{ HILOS_STEP_UP_COPY.confirm }}</LoadingButton
          >
          <LoadingButton
            v-else-if="endProof === 'skip'"
            class="btn-danger"
            :loading="endSaving"
            :disabled="endDisabled"
            data-id="user-session-end-confirm"
            @click="submitEnd"
            >End</LoadingButton
          >
        </template>
      </HilosModal>

      <HilosModal
        :model-value="allOpen"
        :title="
          allProof !== 'skip'
            ? HILOS_STEP_UP_COPY.title
            : `End all sessions · ${hiddenAsWord(allName)}`
        "
        initial-focus="inner"
        :busy="allSaving"
        @cancel="closeAll"
      >
        <div ref="allBody">
          <div class="visually-hidden" role="alert" aria-live="assertive">
            {{ allProof === 'skip' ? allError : allStepRefusal }}
          </div>
          <form
            v-if="allProof !== 'skip'"
            id="hilos-user-sessions-end-all-proof"
            data-id="user-sessions-end-all-step-up"
            @submit.prevent="confirmAllStep()"
          >
            <HilosStepUpStep
              :controller="allStep"
              :actions-disabled="allDisabled"
            />
          </form>
          <template v-else>
            <p>
              Sessions that will end:
              <strong><HilosHideable :value="allCount" /></strong>. The tabs of
              each lose the account at once: where an account is needed, the
              sign-in form takes the place of the content.
            </p>
            <p v-if="allActingElsewhere">
              A session in which the person is acting as someone else signs that
              browser out completely: it does not go back to the person.
            </p>
            <p v-if="allActedAs">
              A session in which an administrator acts as the person takes that
              browser back to the administrator instead.
            </p>
            <div class="alert alert-secondary small py-2">
              The account itself is not touched: the person can sign in again at
              once. To close sign-in for longer, block the account.
            </div>
            <p v-if="ownCard">
              This is your own account: your current session ends too, and this
              tab loses the account.
            </p>
            <HilosFormError
              :message="allError"
              data-id="user-sessions-end-all-error"
            />
          </template>
          <HilosEditNotice
            :kind="allNotice?.kind ?? null"
            :text="allNotice?.text ?? ''"
            data-id="user-sessions-end-all-notice"
          />
        </div>
        <template #actions="{ requestClose }">
          <button
            type="button"
            class="btn btn-secondary"
            :disabled="allSaving"
            data-id="user-sessions-end-all-cancel"
            @click="requestClose"
          >
            Cancel
          </button>
          <LoadingButton
            v-if="allProof === 'ask'"
            class="btn-primary"
            type="submit"
            form="hilos-user-sessions-end-all-proof"
            :loading="allStepBusy"
            :disabled="allDisabled"
            data-id="user-sessions-end-all-step-up-confirm"
            >{{ HILOS_STEP_UP_COPY.confirm }}</LoadingButton
          >
          <LoadingButton
            v-else-if="allProof === 'skip'"
            class="btn-danger"
            :loading="allSaving"
            :disabled="allDisabled"
            data-id="user-sessions-end-all-confirm"
            @click="submitAll"
            >End all</LoadingButton
          >
        </template>
      </HilosModal>

      <HilosModal
        v-model="lagDetailOpen"
        title="Details"
        initial-focus="dialog"
      >
        <HilosLongText
          kind="prose"
          :text="TABS_MAY_LAG"
          data-id="user-sessions-lag-full"
        />
        <template #actions="{ requestClose }">
          <button
            type="button"
            class="btn btn-secondary"
            data-id="user-sessions-lag-close"
            @click="requestClose"
          >
            Close
          </button>
        </template>
      </HilosModal>
    </template>
  </HilosUserPageShell>
</template>
