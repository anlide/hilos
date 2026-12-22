<!-- HilosUserPage — the framework Hilos user-detail page (HilosPages.USER): one
user's profile, presence, and rename, inside the admin shell. Editing happens in
a modal — inline forms are forbidden (rules-and-violations.md section E,
conflict-resolution.md); the modal hosts the rename form. The detail selector and
the rename action are the core headless's (createHilosUserDetail /
createHilosUserRename); this view owns only the markup, so a project mounts it by
passing its HilosUsersContext. The modal merges against the live row through the
shared row-edit helper (rowEdit.ts, conflict-resolution.md) and says what
happened elsewhere on one line of room held in advance (HilosEditNotice). Success
is state-driven (the committed name reaches the name it sent over the live
table, closing the modal); a failure surfaces from the backend fail ack inside the
modal. The person's standing is one verdict (createHilosUserStanding, HIL-945):
the badge beside the presence in the header shows the standing shown, and the
access section draws the block, the freeze — a fact with no control — and the
deletion from the same verdict. The presence badge says the word the people list
says (HIL-1566) and holds the room of the widest one, so a live change of it moves
nothing beside it. A window whose action takes something away —
the merge, rights, the block, the deletion — first asks the server whether the
administrator must confirm it is them, and opens on that step when it must
(createHilosUserCardStepUp, HIL-1275). The takeover lives here too (HIL-1170,
on the users list before): a section drawn while the installation allows
impersonation, its button switched off with a reason on the person's own card
and on whom the settings exclude, and a window — after the same confirmation
step, operation `impersonate` — whose words follow the settings
(hilosUserImpersonationSection). A success needs no word: the session rebinds
and the strip rises. A viewer of the admin view mode opens every window at once,
without the confirmation step, and the confirmation in the window stands
disabled by the mode (HIL-1263). Beside the header a link opens the person's
browser sessions in Analytics when the project serves that page (HIL-1420).
The first tile counts the person's sessions — one per sign-in, whatever its
tabs — and links the number to the Sessions tab when the page reads the list;
a page that does not keeps the open connections it always showed, and a hidden
count stays the hidden mark, never a zero (HIL-1662).
An account whose erasure has begun (HIL-1957) is offered no action at all, as a
merged one is not (hilosUserOffersActions): the card shows the erasure's progress
instead — its parts, the owners it waits for and the refused finals — and when
the erasure ends, the card ends in the common 404 of a deleted page.
A merge in progress is its own section (hilosUserMergeSection): the status,
the unfinished duties, the waits and the refusal, read from the standing the
card already holds. The section stays up while no merge stands.
Bootstrap classes only (styling-rules.md). -->
<script setup lang="ts">
import {
  computed,
  inject,
  nextTick,
  onMounted,
  onUnmounted,
  ref,
  shallowRef,
  watch,
  type Ref,
} from 'vue'

import {
  ACCOUNT_DELETION_TICK_MS,
  computedSignal,
  focusInitial,
  hilosAdminAccess,
  HILOS_STEP_UP_COPY,
  type HilosStepUpOpenOutcome,
  HilosPages,
  hilosPageTurn,
  hiddenAsWord,
  hilosReaderDisplay,
  isHiddenValue,
  sessionUserId,
  subscribeSignal,
} from '@hilos/core/base'
import {
  createHilosImpersonate,
  createHilosUserCardStepUp,
  createHilosUserLifecycle,
  createHilosUserLifecycleWindow,
  createHilosUserStanding,
  HILOS_USER_IMPERSONATION_COPY,
  HILOS_USER_LIFECYCLE_COPY,
  HILOS_USER_OVERVIEW_COPY,
  hilosUserImpersonationSection,
  hilosUserFrozenRow,
  hilosUserOffersActions,
  HILOS_USER_ERASURE_COPY,
  hilosUserErasureSection,
  hilosUserLifecycleSections,
  type HilosUserImpersonationSection,
  type HilosUserLifecycleChoice,
  createHilosUserDetail,
  createHilosUserSessions,
  createHilosAccountMerge,
  createHilosAccountMergeWindow,
  createHilosAccountMergeCancel,
  HILOS_ACCOUNT_MERGE_CANCEL_COPY,
  HILOS_ACCOUNT_MERGE_WINDOW_COPY,
  HILOS_USER_MERGE_COPY,
  createHilosMergeCandidates,
  createHilosUserRename,
  HILOS_ACCOUNT_MERGE_PASSWORD_COPY,
  HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY,
  hilosSecondFactorFateChoices,
  type HilosSecondFactorFate,
  hilosPasswordFateChoices,
  createHilosUserRenameEdit,
  HILOS_USER_NAME_MAX,
  HILOS_USER_NAME_MIN,
  type HilosMergeCandidateIdentity,
  type HilosMergeCandidateRow,
  type HilosPasswordFate,
  type HilosUsersContext,
  type HilosUserDetailRow,
} from '@hilos/core/admin/users'

import HilosStepUpStep from '../../auth/HilosStepUpStep.vue'
import ConflictActions from '../../ConflictActions.vue'
import ConflictHeader from '../../ConflictHeader.vue'
import HilosActionError from '../../HilosActionError.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosFormError from '../../HilosFormError.vue'
import HilosHiddenMark from '../../HilosHiddenMark.vue'
import HilosHideable from '../../HilosHideable.vue'
import HilosLink from '../../HilosLink.vue'
import HilosModal from '../../HilosModal.vue'
import HilosViewportTable from '../../HilosViewportTable.vue'
import LoadingButton from '../../LoadingButton.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction, type TrackedAction } from '../../useTrackedAction.js'
import HilosUserMergeObservation from './HilosUserMergeObservation.vue'
import HilosUserPageShell from './HilosUserPageShell.vue'

const props = defineProps<{
  /** The project context: scope stores, connection, and the user collection. */
  context: HilosUsersContext
}>()

defineSlots<{
  /** Project content receives the current permitted, readonly user-detail row. */
  'project-overview'?({ detail }: { detail: HilosUserDetailRow }): unknown
}>()

const userDetail = createHilosUserDetail(props.context)
const rename = createHilosUserRename(props.context)

const detail = useSignal(userDetail)
const error = useSignal(rename.renameError)
const overviewCopy = HILOS_USER_OVERVIEW_COPY

// The sessions tile (HIL-1662): the count is the list the page reads, never the
// connection count; undefined while the page reads no list.
const sessionCount = useSignal(createHilosUserSessions(props.context).count)
const router = inject(hilosRouterKey, undefined)
const sessionsPath = computed(() =>
  detail.value === undefined
    ? undefined
    : router?.resolvePath(HilosPages.USER_SESSIONS, {
        userId: String(detail.value.id),
      }),
)

/** Move the focus into a window whose step changed under it. */
function focusWindow(body: Ref<HTMLElement | null>): void {
  void nextTick(() => {
    const dialog = body.value?.closest<HTMLElement>('[role="dialog"]')
    if (dialog) {
      focusInitial(dialog)
    }
  })
}

const lifecycleContext = props.context
const lifecycle = createHilosUserLifecycle(lifecycleContext)
const userStanding = createHilosUserStanding(lifecycleContext)
const lifecycleWindow = createHilosUserLifecycleWindow(
  lifecycleContext,
  userDetail,
  lifecycle,
  userStanding.standing,
  Date.now,
)
const lifecyclePage = computedSignal(() => ({
  scope: lifecycleContext.scopes.page(),
  turn: hilosPageTurn.get().count,
}))
const lifecycleTarget = useSignal(lifecycleWindow.target)
const lifecyclePrompt = computed(() => lifecycleTarget.value?.prompt)
const lifecycleOpenState = useSignal(lifecycleWindow.openState)
const lifecycleSaving = useSignal(lifecycleWindow.saving)
const lifecycleAvailable = useSignal(lifecycleWindow.submitAvailable)
const lifecycleNotice = useSignal(lifecycleWindow.notice)
const lifecycleAction = shallowRef(useTrackedAction())
// The confirmation step the window opens with (HIL-1275): `ask` draws it,
// `refused` draws its refusal, `skip` the window's own content.
const lifecycleStepUp = createHilosUserCardStepUp(
  lifecycleContext,
  advanceLifecycleProof,
)
const lifecycleStepUpBusy = useSignal(lifecycleStepUp.step.busy)
const lifecycleStepUpRefusal = useSignal(lifecycleStepUp.step.refusal)
const lifecycleProof = ref<HilosStepUpOpenOutcome>('skip')
// The window whose button waits for the server's word; a second press sends nothing.
const lifecycleOpening = ref<HilosUserLifecycleChoice | null>(null)
let lifecycleAttempt = 0
let lifecycleMounted = false
const lifecycleBody = ref<HTMLElement | null>(null)
watch(lifecycleProof, () => focusWindow(lifecycleBody))
let lifecycleFocus: Element | null = null
watch(
  lifecycleBody,
  (body, _, onCleanup) => {
    const dialog = body?.closest('[role="dialog"]')
    if (!dialog) return
    const document = dialog.ownerDocument
    lifecycleFocus = document.activeElement
    const remember = (event: FocusEvent) => {
      // Disabling a focused control can move focus to body during rendering.
      if (
        event.target === document.body &&
        lifecycleFocus?.matches(':disabled')
      )
        return
      lifecycleFocus = event.target instanceof Element ? event.target : null
    }
    document.addEventListener('focusin', remember, true)
    onCleanup(() => {
      document.removeEventListener('focusin', remember, true)
      lifecycleFocus = null
    })
  },
  { flush: 'post' },
)
watch(
  [lifecycleProof, lifecycleAvailable],
  ([proof, available], [previousProof, wasAvailable]) => {
    if (
      proof !== 'ask' ||
      previousProof !== 'ask' ||
      available ||
      !wasAvailable
    )
      return
    const dialog = lifecycleBody.value?.closest<HTMLElement>('[role="dialog"]')
    const target = lifecycleFocus
    if (
      !dialog ||
      !target?.matches(':disabled') ||
      target.closest('dialog, [role="dialog"], [role="alertdialog"]') !== dialog
    )
      return
    const document = dialog.ownerDocument
    if (
      document.activeElement === target ||
      document.activeElement === document.body
    )
      dialog.focus({ preventScroll: true })
  },
  { flush: 'post' },
)
const graceDays = useSignal(lifecycle.graceDays)
const lifecycleUserId = useSignal(lifecycle.currentUserId)
const standing = useSignal(userStanding.standing)
const readerDisplay = useSignal(hilosReaderDisplay)
const frozenRow = computed(() => {
  void readerDisplay.value
  return hilosUserFrozenRow(standing.value)
})
// A merged account (HIL-1292) or one being erased (HIL-1957): the line under
// the header stands in for every action, and the core leaves the action
// sections empty for it.
const offersActions = computed(() => hilosUserOffersActions(standing.value))
// The progress of a begun erasure (HIL-1957); its start reads the reader's zone.
const erasure = useSignal(
  computedSignal(() =>
    hilosUserErasureSection(userStanding.erasure.get(), userDetail.get()?.id),
  ),
)
const erasureCopy = HILOS_USER_ERASURE_COPY
const mergeProgress = useSignal(userStanding.merge)
const mergeAvailability = useSignal(userStanding.mergeAvailability)
const accountMerge = createHilosAccountMerge(props.context)
const mergeWindow = createHilosAccountMergeWindow(
  userStanding.merge,
  computedSignal(() => userDetail.get()?.id),
)
const mergeCancel = createHilosAccountMergeCancel(
  props.context,
  mergeWindow,
  accountMerge,
)
const mergeCancelAvailable = useSignal(mergeCancel.available)
const mergeCancelPending = useSignal(mergeCancel.pending)
const mergeAccess = useSignal(hilosAdminAccess)
function createCancelAction(): TrackedAction {
  // A refusal of an observation that closed is toasted instead of drawn.
  const runner: TrackedAction = useTrackedAction({
    toast: false,
    isCurrent: () => cancelAction.value === runner && mergeWindow.opened.get(),
  })
  return runner
}
const cancelAction = shallowRef(createCancelAction())
const cancelError = computed(() => cancelAction.value.error.value)
const mergeObserved = useSignal(mergeWindow.opened)
const mergeView = useSignal(mergeWindow.view)
const mergeStartNotice = useSignal(mergeWindow.startNotice)
const mergeObservation = computed(() =>
  mergeView.value?.kind === 'progress' ? mergeView.value : null,
)
// A detached request may still settle; only this observation's runner is drawn.
watch(
  () =>
    mergeAccess.value === 'full'
      ? (mergeObservation.value?.progress.operationId ?? null)
      : null,
  () => {
    cancelAction.value = createCancelAction()
  },
  { flush: 'sync' },
)
const mergeObservationStatus = computed(() =>
  mergeView.value?.kind === 'progress' || mergeView.value?.kind === 'pending'
    ? mergeView.value.status
    : (mergeView.value?.message ?? ''),
)
const mergeWindowCopy = HILOS_ACCOUNT_MERGE_WINDOW_COPY
const mergeCopy = HILOS_USER_MERGE_COPY
const mergeDraftBlocked = computed(
  () =>
    mergeAvailability.value?.available !== true ||
    (mergeProgress.value !== null &&
      mergeProgress.value.state !== 'end' &&
      mergeProgress.value.outcome !== 'not_started'),
)
const lifecycleNow = ref(Date.now())
watch(
  [
    () => detail.value?.deletionEffectiveAt,
    () => standing.value?.deletionEffectiveAt,
  ],
  () => {
    lifecycleNow.value = Date.now()
  },
)
const lifecycleCopy = HILOS_USER_LIFECYCLE_COPY
const lifecycleSections = computed(() => {
  void readerDisplay.value
  return hilosUserLifecycleSections(
    detail.value,
    lifecycleUserId.value,
    graceDays.value,
    lifecycleNow.value,
    standing.value,
  )
})
watch(
  lifecycleTarget,
  (target) => {
    if (target === null) {
      resetLifecycle()
      return
    }
    lifecycleAction.value = useTrackedAction({
      isCurrent: () => lifecycleWindow.target.get() === target,
    })
  },
  { flush: 'sync' },
)
const stopLifecyclePage = subscribeSignal(lifecyclePage, () => {
  // The row window handles page changes once it has captured a target.
  if (!lifecycleWindow.openState.get()) resetLifecycle()
})
watch(
  () => props.context,
  () => {
    lifecycleWindow.dispose()
    resetLifecycle()
  },
  { flush: 'sync' },
)
const lifecycleOpen = computed({
  get: () => lifecycleOpenState.value || lifecycleProof.value === 'refused',
  set: (open: boolean) => {
    if (!open) closeLifecycle()
  },
})
let lifecycleTick: ReturnType<typeof setInterval> | undefined
onMounted(() => {
  userStanding.start()
  editor.start()
  lifecycleWindow.start()
  lifecycleMounted = true
  lifecycleTick = setInterval(() => {
    lifecycleNow.value = Date.now()
  }, ACCOUNT_DELETION_TICK_MS)
})
onUnmounted(() => {
  lifecycleMounted = false
  stopLifecyclePage()
  lifecycleWindow.dispose()
  resetLifecycle()
  editor.dispose()
  mergeCancel.dispose()
  mergeWindow.dispose()
  userStanding.dispose()
  clearInterval(lifecycleTick)
})

async function openLifecycle(choice: HilosUserLifecycleChoice): Promise<void> {
  const userId = userDetail.get()?.id
  if (
    !lifecycleMounted ||
    props.context !== lifecycleContext ||
    userId === undefined ||
    lifecycleOpening.value !== null ||
    lifecycleOpen.value
  )
    return

  const page = lifecyclePage.get()
  const attempt = ++lifecycleAttempt
  lifecycleOpening.value = choice
  const proof = await lifecycleStepUp.open(choice)
  if (attempt !== lifecycleAttempt) return
  lifecycleOpening.value = null
  if (
    !lifecycleMounted ||
    props.context !== lifecycleContext ||
    lifecyclePage.get() !== page ||
    (proof !== 'refused' &&
      (userDetail.get()?.id !== userId || !lifecycleWindow.open(choice)))
  ) {
    resetLifecycle()
    return
  }
  lifecycleProof.value = proof
}

function advanceLifecycleProof(): void {
  if (lifecycleProof.value === 'ask' && lifecycleWindow.canSubmit.get()) {
    lifecycleProof.value = 'skip'
  }
}

/** Send proof only for the open confirmation and apply it to that opening. */
async function confirmLifecycleStep(): Promise<void> {
  if (
    lifecycleProof.value !== 'ask' ||
    !lifecycleWindow.canSubmit.get() ||
    hilosAdminAccess.get() === 'view'
  )
    return
  const attempt = lifecycleAttempt
  if ((await lifecycleStepUp.step.confirm()) && attempt === lifecycleAttempt) {
    advanceLifecycleProof()
  }
}

function resetLifecycle(): void {
  lifecycleAttempt += 1
  lifecycleStepUp.step.dispose()
  lifecycleOpening.value = null
  lifecycleProof.value = 'skip'
}

function closeLifecycle(): void {
  if (lifecycleWindow.openState.get()) lifecycleWindow.close()
  else resetLifecycle()
}

function submitLifecycle(): void {
  if (lifecycleProof.value === 'skip') {
    void lifecycleWindow.submit(lifecycleAction.value.run)
  }
}

// The takeover (HIL-1170): the section reads the installation's settings the
// page's first answer carried, the person's live standing and admin flag, and
// who stands behind this session. The window keeps the words it opened with.
const impersonate = createHilosImpersonate(props.context)
const impersonateAction = useTrackedAction()
const impersonateStepUp = createHilosUserCardStepUp(props.context, () => {
  if (impersonateProof.value === 'ask' && impersonateTarget.value !== null)
    impersonateProof.value = 'skip'
})
const impersonateStepUpBusy = useSignal(impersonateStepUp.step.busy)
const impersonateStepUpRefusal = useSignal(impersonateStepUp.step.refusal)
const impersonateProof = ref<HilosStepUpOpenOutcome>('skip')
const impersonateOpening = ref(false)
const impersonateBody = ref<HTMLElement | null>(null)
watch(impersonateProof, () => focusWindow(impersonateBody))
const impersonationSettings = useSignal(lifecycle.impersonation)
const impersonation = computed(() =>
  hilosUserImpersonationSection(
    detail.value,
    lifecycleUserId.value,
    impersonationSettings.value,
    standing.value,
  ),
)
const impersonateTarget = ref<{
  userId: number
  section: HilosUserImpersonationSection
} | null>(null)
const impersonateOpen = computed({
  get: () => impersonateTarget.value !== null,
  set: (open: boolean) => {
    if (!open) closeImpersonate()
  },
})

async function openImpersonate(): Promise<void> {
  const section = impersonation.value
  if (
    !detail.value ||
    section === null ||
    impersonateAction.busy.value ||
    impersonateOpening.value
  )
    return
  const userId = detail.value.id
  impersonateAction.clearError()
  impersonateOpening.value = true
  impersonateProof.value = await impersonateStepUp.open('impersonate')
  impersonateOpening.value = false
  impersonateTarget.value = { userId, section }
}

/** Send the step's proof; the window's own content follows a success. */
async function confirmImpersonateStep(): Promise<void> {
  if (
    impersonateProof.value === 'ask' &&
    (await impersonateStepUp.step.confirm()) &&
    impersonateTarget.value !== null
  ) {
    impersonateProof.value = 'skip'
  }
}

// An action in flight does not hold the window: a page change closes it, and
// the opener waits for the reply before the window opens again.
function closeImpersonate(): void {
  impersonateTarget.value = null
}

watch(impersonation, (section) => {
  if (impersonateTarget.value === null) {
    return
  }
  if ((section === null || section.disabled) && !impersonateAction.busy.value) {
    impersonateTarget.value = null
    return
  }
  if (section !== null) {
    impersonateTarget.value = {
      userId: impersonateTarget.value.userId,
      section,
    }
  }
})

// Authoritative-backend: what the takeover changes — the strip, and this
// session becoming the person — arrives with the rebound session, so a success
// only closes the window; a refusal stays in it, and the driver toasts it.
async function submitImpersonate(): Promise<void> {
  const target = impersonateTarget.value
  const section = impersonation.value
  if (
    target === null ||
    section === null ||
    section.disabled ||
    impersonateAction.busy.value ||
    detail.value?.id !== target.userId
  )
    return
  if (await impersonateAction.run(impersonate.start(target.userId)))
    closeImpersonate()
}

const mergeCandidates = createHilosMergeCandidates(props.context)
const mergeRows = useSignal(mergeCandidates.controller.rows)
const mergeSelectableIds = useSignal(mergeCandidates.selectableIds)
const mergeAction = useTrackedAction()
const mergeStepUp = createHilosUserCardStepUp(props.context, () => {
  const survivor = detail.value
  if (
    survivor &&
    mergeProof.value === 'ask' &&
    mergeDraftOpen.value &&
    !mergeDraftBlocked.value
  ) {
    mergeProof.value = 'skip'
    mergeCandidates.start(survivor.id)
  }
})
const mergeStepUpBusy = useSignal(mergeStepUp.step.busy)
const mergeStepUpRefusal = useSignal(mergeStepUp.step.refusal)
const mergeProof = ref<HilosStepUpOpenOutcome>('skip')
const mergeOpening = ref(false)
const mergeBody = ref<HTMLElement | null>(null)
watch(mergeProof, () => focusWindow(mergeBody))
const currentUserId = useSignal(sessionUserId(props.context.scopes))
// Cancel may disappear while observation stays open; recover only its focus.
watch(
  () => mergeCancelAvailable.value || mergeCancelPending.value,
  (visible) => {
    if (visible || !mergeObserved.value) return
    const dialog = mergeBody.value?.closest<HTMLElement>('[role="dialog"]')
    if (
      !dialog ||
      dialog.querySelector('[data-id="hilos-user-merge-operation-cancel"]') !==
        document.activeElement
    )
      return
    const userId = detail.value?.id
    void nextTick(() => {
      const active = document.activeElement
      if (
        mergeObserved.value &&
        detail.value?.id === userId &&
        mergeBody.value?.closest('[role="dialog"]') === dialog &&
        dialog.isConnected &&
        (!active || active === document.body)
      ) {
        focusInitial(dialog)
      }
    })
  },
)
const mergeDraftOpen = ref(false)
const mergeOpen = computed({
  get: () => mergeDraftOpen.value || mergeObserved.value,
  set: (open: boolean) => {
    if (!open) closeMerge()
  },
})
watch(
  mergeObserved,
  (observed) => {
    if (!observed || !mergeDraftOpen.value) return
    mergeDraftOpen.value = false
    void nextTick(() => {
      const dialog = mergeBody.value?.closest<HTMLElement>('[role="dialog"]')
      const active = document.activeElement
      if (dialog && (!active || active === document.body)) {
        focusInitial(dialog)
      }
    })
  },
  { flush: 'sync' },
)
const mergeStep = ref<1 | 2>(1)
const selectedCandidateId = ref<number | null>(null)
const selectedSnapshot = ref<HilosMergeCandidateRow | null>(null)
const passwordFate = ref<HilosPasswordFate | null>(null)
const secondFactorFate = ref<HilosSecondFactorFate | null>(null)

const selectedCandidateRow = computed(() => {
  const selected = mergeRows.value.find(
    (entry) => entry.row?.id === selectedCandidateId.value,
  )

  return selected?.row ?? null
})
const selectedCandidate = computed(() =>
  selectedCandidateId.value !== null &&
  canChooseCandidate(selectedCandidateId.value)
    ? selectedCandidateRow.value
    : null,
)
const mergeSummaryCandidate = computed(
  () => selectedCandidateRow.value ?? selectedSnapshot.value,
)
const passwordChoiceRequired = computed(
  () =>
    detail.value?.hasPassword === true &&
    mergeSummaryCandidate.value?.hasPassword === true,
)
const passwordChoices = computed(() =>
  hilosPasswordFateChoices(detail.value, mergeSummaryCandidate.value),
)
const secondFactorChoices = computed(() =>
  hilosSecondFactorFateChoices(detail.value, mergeSummaryCandidate.value),
)
watch(
  [
    () => detail.value?.hasPassword,
    () => mergeSummaryCandidate.value?.hasPassword,
    () => detail.value?.unverifiedPasswordAddress,
    () => mergeSummaryCandidate.value?.unverifiedPasswordAddress,
  ],
  () => {
    passwordFate.value = null
  },
  { flush: 'sync' },
)
watch(
  [
    () => detail.value?.hasSecondFactor,
    () => mergeSummaryCandidate.value?.hasSecondFactor,
  ],
  () => {
    secondFactorFate.value = null
  },
  { flush: 'sync' },
)
const mergeGone = computed(
  () => mergeStep.value === 2 && selectedCandidate.value === null,
)
const mergeDisabled = computed(
  () =>
    mergeGone.value ||
    selectedCandidate.value === null ||
    (passwordChoiceRequired.value && passwordFate.value === null) ||
    typeof detail.value?.hasSecondFactor !== 'boolean' ||
    typeof selectedCandidate.value?.hasSecondFactor !== 'boolean' ||
    (secondFactorChoices.value.length > 0 && secondFactorFate.value === null),
)

watch(
  [selectedCandidateRow, selectedCandidate],
  ([candidate, selectable]) => {
    if (candidate !== null && mergeStep.value === 2) {
      selectedSnapshot.value = candidate
    } else if (selectable === null && mergeStep.value === 1) {
      selectedCandidateId.value = null
    }
  },
  { flush: 'sync' },
)
watch(
  mergeAccess,
  (access, previous) => {
    if (previous === 'full' && access !== 'full') {
      clearMergeDraft()
      mergeDraftOpen.value = false
      mergeCandidates.dispose()
    }
  },
  { flush: 'sync' },
)

function clearMergeDraft(): void {
  selectedCandidateId.value = null
  selectedSnapshot.value = null
  passwordFate.value = null
  secondFactorFate.value = null
}

function canChooseCandidate(id: number): boolean {
  return (
    !mergeDraftBlocked.value &&
    id !== currentUserId.value &&
    mergeSelectableIds.value.has(id)
  )
}

function identityTitle(identity: HilosMergeCandidateIdentity): string {
  return identity.provider ?? identity.type
}

async function openMerge(): Promise<void> {
  const survivor = detail.value
  const access = mergeAccess.value
  if (!survivor || mergeOpening.value || mergeDraftBlocked.value) {
    return
  }
  mergeCandidates.dispose()
  mergeAction.clearError()
  mergeStep.value = 1
  clearMergeDraft()
  mergeOpening.value = true
  mergeProof.value = await mergeStepUp.open('merge')
  mergeOpening.value = false
  if (
    detail.value?.id !== survivor.id ||
    mergeAccess.value !== access ||
    mergeDraftBlocked.value ||
    mergeObserved.value
  )
    return
  mergeDraftOpen.value = true
  // Other accounts are shown only once the administrator stands confirmed.
  if (mergeProof.value === 'skip') {
    mergeCandidates.start(survivor.id)
  }
}

/** Send the step's proof; the choice of an account follows a success. */
async function confirmMergeStep(): Promise<void> {
  const survivor = detail.value
  if (
    survivor &&
    !mergeDraftBlocked.value &&
    mergeProof.value === 'ask' &&
    (await mergeStepUp.step.confirm()) &&
    mergeDraftOpen.value &&
    !mergeDraftBlocked.value
  ) {
    mergeProof.value = 'skip'
    mergeCandidates.start(survivor.id)
  }
}

function closeMerge(): void {
  mergeDraftOpen.value = false
  mergeWindow.close()
  mergeCandidates.dispose()
  clearMergeDraft()
}

/** Track the request; the core closes observation only on the live outcome. */
function cancelMerge(): void {
  const handle = mergeCancel.cancel()
  if (handle) void cancelAction.value.run(handle)
}

function chooseCandidate(row: HilosMergeCandidateRow): void {
  if (!canChooseCandidate(row.id) || row.id === selectedCandidateId.value) {
    return
  }
  selectedCandidateId.value = row.id
  passwordFate.value = null
  secondFactorFate.value = null
  mergeAction.clearError()
}

function nextMergeStep(): void {
  if (!selectedCandidate.value) {
    return
  }
  selectedSnapshot.value = selectedCandidate.value
  mergeStep.value = 2
}

function previousMergeStep(): void {
  mergeStep.value = 1
  if (selectedCandidate.value === null) {
    selectedCandidateId.value = null
    selectedSnapshot.value = null
  }
  mergeAction.clearError()
}

async function submitMerge(): Promise<void> {
  const survivor = detail.value
  const loser = selectedCandidate.value
  if (
    !survivor ||
    !loser ||
    mergeAction.busy.value ||
    mergeDisabled.value ||
    typeof survivor.hasSecondFactor !== 'boolean' ||
    typeof loser.hasSecondFactor !== 'boolean'
  ) {
    return
  }
  const fate = passwordChoiceRequired.value
    ? (passwordFate.value ?? undefined)
    : undefined
  const handle = accountMerge.merge(
    survivor.id,
    loser.id,
    fate,
    secondFactorFate.value ?? undefined,
    survivor.hasSecondFactor,
    loser.hasSecondFactor,
  )
  await Promise.all([
    mergeWindow.track(handle, {
      survivorUserId: survivor.id,
      loserUserId: loser.id,
      passwordFate: fate ?? null,
      secondFactorFate: secondFactorFate.value ?? null,
      expectedSurvivorHasSecondFactor: survivor.hasSecondFactor,
      expectedLoserHasSecondFactor: loser.hasSecondFactor,
    }),
    mergeAction.run(handle),
  ])
}

// The name window, as the core has it over the card's own row — there is no
// table to take it into focus from (createHilosUserRenameEdit,
// rowEditSession.ts); this view binds the input and draws the refusal.
const editor = createHilosUserRenameEdit(userDetail, rename)
const renameOpened = useSignal(editor.opened)
const editing = computed({
  get: () => renameOpened.value,
  set: (next: boolean) => {
    if (!next) editor.close()
  },
})
const renameForm = useSignal(editor.form)
// The draft holds the name as the card has it: a hidden one stays the one hidden
// value, so the session sees it unchanged and the modal is never dirty.
const draft = computed(() => renameForm.value.name)
// The input edits the draft only while it is a name; a hidden one has no input.
const draftText = computed({
  get: () => (isHiddenValue(draft.value) ? '' : draft.value),
  set: (next: string) => editor.setForm({ name: next }),
})
const loading = useSignal(editor.saving)
const live = useSignal(editor.state)
const dirty = computed(() => live.value.dirty)
const saveAvailable = useSignal(editor.saveAvailable)
const editTitle = computed(() =>
  detail.value ? `Rename · ${hiddenAsWord(detail.value.name)}` : 'Rename user',
)
const editNotice = computed(() => live.value.notice?.kind ?? null)
const editNoticeText = useSignal(editor.noticeText)
const saveLabel = useSignal(editor.saveLabel)

function openEdit(): void {
  editor.open()
}

function acceptMine(): void {
  editor.keepMine()
}

function acceptTheirs(): void {
  editor.takeTheirs()
}

// The modal's close path (Cancel / Esc / backdrop, through the discard guard).
function closeEdit(): void {
  editor.close()
}

// A merge (HIL-1292) or a begun erasure (HIL-1957) closes the idle
// rename, merge draft, and impersonation windows.
watch(offersActions, (offers) => {
  if (offers) {
    return
  }
  if (!loading.value) closeEdit()
  if (!mergeObserved.value && !mergeAction.busy.value) closeMerge()
  if (!impersonateAction.busy.value) closeImpersonate()
})

// Save and Enter go through the window's one door: it refuses, closes an
// unchanged name without a round-trip, or sends the trimmed name and waits for
// the live name to reach it; a refusal releases the button with the modal open.
function submit(): void {
  editor.save()
}
</script>

<template>
  <HilosUserPageShell
    :context="context"
    :page="HilosPages.USER"
    :tab-merge-window="{ open: mergeWindow.open, opened: mergeObserved }"
  >
    <div v-if="detail" data-id="hilos-user-detail">
      <div class="row g-3 mb-4">
        <div class="col-sm-6 col-lg-4">
          <div class="card h-100">
            <div class="card-body">
              <p class="small text-body-secondary mb-1">
                {{
                  sessionCount === undefined
                    ? overviewCopy.openConnections
                    : 'Sessions'
                }}
              </p>
              <div class="h3 mb-0" data-id="hilos-user-sessions">
                <template v-if="sessionCount === undefined">{{
                  detail.onlineSessionCount
                }}</template>
                <HilosHideable v-else :value="sessionCount">
                  <template #default="{ value }">
                    <HilosLink
                      v-if="sessionsPath !== undefined"
                      :to="sessionsPath"
                      >{{ value }}</HilosLink
                    >
                    <template v-else>{{ value }}</template>
                  </template>
                </HilosHideable>
              </div>
              <p
                v-if="
                  sessionCount !== undefined && detail.openSessionCount !== null
                "
                class="small text-body-secondary mb-0"
              >
                {{ overviewCopy.openNow(detail.openSessionCount) }}
              </p>
            </div>
          </div>
        </div>
      </div>
      <section class="mb-4">
        <h2 class="h5">{{ overviewCopy.profile }}</h2>
        <div class="card">
          <div class="card-body d-flex flex-wrap align-items-start gap-3">
            <div class="flex-grow-1">
              <p class="fw-medium mb-1">{{ overviewCopy.displayName }}</p>
              <HilosHideable :value="detail.name" />
              <div class="mt-3" data-id="hilos-user-time-zone">
                <p class="fw-medium mb-1">{{ overviewCopy.timeZone }}</p>
                <HilosHideable :value="detail.timeZone">
                  <template #default="{ value }">
                    <p class="mb-0">
                      {{ value ?? overviewCopy.automaticTimeZone }}
                    </p>
                  </template>
                </HilosHideable>
              </div>
            </div>
            <button
              v-if="offersActions"
              type="button"
              class="btn btn-outline-primary btn-sm"
              data-id="hilos-user-edit"
              @click="openEdit"
            >
              {{ overviewCopy.changeName }}
            </button>
          </div>
        </div>
      </section>
      <section
        v-for="section in lifecycleSections"
        :key="section.key"
        class="mb-4"
        :data-id="`hilos-user-${section.key}`"
      >
        <h2 class="h5">{{ section.title }}</h2>
        <div class="card">
          <div class="card-body">
            <h3 v-if="section.key === 'access'" class="h6">
              {{ overviewCopy.accountState }}
            </h3>
            <template v-for="row in section.rows" :key="row.key">
              <div class="d-flex flex-wrap align-items-start gap-3 py-2">
                <div
                  class="flex-grow-1"
                  :data-id="`hilos-user-${row.key}-state`"
                >
                  <p class="fw-medium mb-1">
                    {{
                      overviewCopy.states[row.key][
                        row.state ? 'active' : 'inactive'
                      ]
                    }}
                  </p>
                  <p
                    v-if="
                      row.hint !==
                      overviewCopy.states[row.key][
                        row.state ? 'active' : 'inactive'
                      ]
                    "
                    class="small text-body-secondary mb-0"
                  >
                    {{ row.hint }}
                  </p>
                </div>
                <div class="ms-auto text-end">
                  <LoadingButton
                    class="btn-sm"
                    :class="
                      lifecycleCopy.confirmations[row.choice].danger
                        ? 'btn-outline-danger'
                        : 'btn-primary'
                    "
                    opens-window
                    :loading="lifecycleOpening === row.choice"
                    :disabled="row.disabled"
                    :aria-describedby="`hilos-user-${row.key}-reason`"
                    :data-id="`hilos-user-${row.key}-open`"
                    @click="openLifecycle(row.choice)"
                  >
                    {{ lifecycleCopy[row.choice] }}
                  </LoadingButton>
                  <div class="hilos-stack small text-body-secondary mt-1">
                    <span class="invisible" aria-hidden="true">{{
                      row.reasonSpace
                    }}</span>
                    <span
                      :id="`hilos-user-${row.key}-reason`"
                      :data-id="`hilos-user-${row.key}-reason`"
                      >{{ row.reason }}</span
                    >
                  </div>
                </div>
              </div>
              <!-- The freeze stands between the block and the deletion, and offers
          nothing to press: only the person's own acceptance lifts it. -->
              <div
                v-if="row.key === 'block' && frozenRow !== null"
                class="d-flex flex-wrap align-items-start gap-3 py-2"
              >
                <div class="flex-grow-1" data-id="hilos-user-frozen-state">
                  <p class="fw-medium mb-1">
                    {{
                      overviewCopy.states.frozen[
                        frozenRow.state ? 'active' : 'inactive'
                      ]
                    }}
                  </p>
                  <p
                    v-if="
                      frozenRow.hint !== null &&
                      frozenRow.hint !== overviewCopy.states.frozen.inactive
                    "
                    class="small text-body-secondary mb-0"
                  >
                    {{ frozenRow.hint }}
                  </p>
                  <ul
                    v-if="frozenRow.lapsed.length > 0"
                    class="list-unstyled small text-body-secondary mb-0"
                    data-id="hilos-user-frozen-lapsed"
                  >
                    <li v-for="line in frozenRow.lapsed" :key="line">
                      {{ line }}
                    </li>
                  </ul>
                </div>
              </div>
            </template>
          </div>
        </div>
      </section>
      <section
        v-if="erasure !== null"
        class="mb-4"
        data-id="hilos-user-erasure"
      >
        <h2 class="h5">{{ erasureCopy.title }}</h2>
        <div class="card">
          <div class="card-body">
            <p class="fw-medium mb-1">{{ erasureCopy.inProgress }}</p>
            <p
              class="small text-body-secondary"
              data-id="hilos-user-erasure-started"
            >
              {{ erasure.started }}
            </p>
            <template v-if="erasure.parts.length > 0">
              <h3 class="h6">{{ erasureCopy.parts }}</h3>
              <ul class="list-unstyled">
                <li
                  v-for="part in erasure.parts"
                  :key="part.key"
                  data-id="hilos-user-erasure-part"
                >
                  <code>{{ part.participant }}</code
                  ><template v-if="part.account !== null">
                    · #{{ part.account }}</template
                  >
                  — {{ part.state }}
                </li>
              </ul>
            </template>
            <template v-if="erasure.waits.length > 0">
              <h3 class="h6">{{ erasureCopy.waits }}</h3>
              <ul class="list-unstyled">
                <li
                  v-for="wait in erasure.waits"
                  :key="wait.key"
                  data-id="hilos-user-erasure-wait"
                >
                  <code>{{ wait.participant }}</code
                  ><template v-if="wait.account !== null">
                    · #{{ wait.account }}</template
                  >
                </li>
              </ul>
            </template>
            <template v-if="erasure.refusals.length > 0">
              <h3 class="h6">{{ erasureCopy.refusals }}</h3>
              <ul class="list-unstyled mb-0">
                <li
                  v-for="refusal in erasure.refusals"
                  :key="refusal.key"
                  data-id="hilos-user-erasure-refusal"
                >
                  <template v-if="refusal.account !== null"
                    >#{{ refusal.account }} · </template
                  >{{ refusal.text }}
                </li>
              </ul>
            </template>
          </div>
        </div>
      </section>
      <section v-if="impersonation !== null" class="mb-4">
        <h2 class="h5">{{ overviewCopy.actingAs }}</h2>
        <div class="card">
          <div class="card-body">
            <h3 class="h6">{{ impersonation.title }}</h3>
            <div class="d-flex flex-wrap align-items-start gap-3 py-2">
              <div class="flex-grow-1">
                <p class="fw-medium mb-1">{{ impersonation.rowTitle }}</p>
                <p class="small text-body-secondary mb-0">
                  {{ impersonation.hint }}
                </p>
              </div>
              <div class="ms-auto text-end">
                <LoadingButton
                  class="btn-sm btn-primary"
                  opens-window
                  :loading="impersonateOpening"
                  :disabled="impersonation.disabled"
                  aria-describedby="hilos-user-impersonate-reason"
                  data-id="hilos-user-impersonate-open"
                  @click="openImpersonate"
                >
                  {{ HILOS_USER_IMPERSONATION_COPY.open }}
                </LoadingButton>
                <div class="hilos-stack small text-body-secondary mt-1">
                  <span class="invisible" aria-hidden="true">{{
                    impersonation.reasonSpace
                  }}</span>
                  <span
                    id="hilos-user-impersonate-reason"
                    data-id="hilos-user-impersonate-reason"
                    >{{ impersonation.reason }}</span
                  >
                </div>
              </div>
            </div>
          </div>
        </div>
      </section>
      <slot
        v-if="$slots['project-overview']"
        name="project-overview"
        :detail="detail"
      />
      <section
        v-if="context.accountMerge && offersActions"
        class="mb-4"
        data-id="hilos-user-merge-zone"
      >
        <h2 class="h5">{{ overviewCopy.dangerZone }}</h2>
        <div class="card border-danger">
          <div class="card-body">
            <h3 class="h6">Merge another account into this one</h3>
            <p class="mb-3">
              Its sign-in methods and messages move here; the other account is
              closed for good.
            </p>
            <LoadingButton
              class="btn-outline-danger"
              opens-window
              :loading="mergeOpening"
              :disabled="mergeDraftBlocked"
              data-id="hilos-user-merge-open"
              @click="openMerge"
            >
              Merge an account into this…
            </LoadingButton>
          </div>
        </div>
      </section>
    </div>
    <p v-else class="text-body-secondary" data-id="hilos-user-empty">
      Loading user…
    </p>

    <template #modals>
      <HilosModal
        v-model="lifecycleOpen"
        :title="
          lifecycleProof === 'skip'
            ? lifecyclePrompt?.title
            : HILOS_STEP_UP_COPY.title
        "
        initial-focus="inner"
        :busy="lifecycleSaving"
        @cancel="closeLifecycle"
      >
        <div ref="lifecycleBody">
          <div class="visually-hidden" role="alert" aria-live="assertive">
            {{
              lifecycleProof === 'skip'
                ? lifecycleAction.error.value
                : lifecycleStepUpRefusal
            }}
          </div>
          <form
            v-if="lifecycleProof !== 'skip'"
            id="hilos-user-lifecycle-proof"
            data-id="hilos-user-lifecycle-step-up"
            @submit.prevent="confirmLifecycleStep()"
          >
            <HilosStepUpStep
              :controller="lifecycleStepUp.step"
              :actions-disabled="!lifecycleAvailable"
            />
          </form>
          <template v-else>
            <p
              v-for="paragraph in lifecyclePrompt?.paragraphs"
              :key="paragraph"
            >
              {{ paragraph }}
            </p>
            <div data-id="hilos-user-lifecycle-error">
              <HilosActionError
                :action="lifecycleAction"
                details-title="Account change refused"
              />
            </div>
          </template>
          <HilosEditNotice
            :kind="lifecycleNotice?.kind ?? null"
            :text="lifecycleNotice?.text ?? ''"
            data-id="hilos-user-lifecycle-notice"
          />
        </div>
        <template #actions="{ requestClose }">
          <button
            type="button"
            class="btn btn-secondary"
            :disabled="lifecycleSaving"
            data-id="hilos-user-lifecycle-cancel"
            @click="requestClose"
          >
            {{ lifecycleCopy.cancel }}
          </button>
          <LoadingButton
            v-if="lifecycleProof === 'ask'"
            class="btn-primary"
            type="submit"
            form="hilos-user-lifecycle-proof"
            :loading="lifecycleStepUpBusy"
            :disabled="!lifecycleAvailable"
            data-id="hilos-user-lifecycle-step-up-confirm"
            >{{ HILOS_STEP_UP_COPY.confirm }}</LoadingButton
          >
          <LoadingButton
            v-else-if="lifecycleProof === 'skip'"
            :class="lifecyclePrompt?.danger ? 'btn-danger' : 'btn-primary'"
            :loading="lifecycleSaving"
            :disabled="!lifecycleAvailable"
            data-id="hilos-user-lifecycle-confirm"
            @click="submitLifecycle"
            >{{ lifecyclePrompt?.confirm }}</LoadingButton
          >
        </template>
      </HilosModal>

      <HilosModal
        v-model="impersonateOpen"
        :title="
          impersonateProof === 'skip'
            ? impersonateTarget?.section.windowTitle
            : HILOS_STEP_UP_COPY.title
        "
        initial-focus="inner"
        :busy="impersonateAction.busy.value"
        @cancel="closeImpersonate"
      >
        <div ref="impersonateBody">
          <div class="visually-hidden" role="alert" aria-live="assertive">
            {{
              impersonateProof === 'skip'
                ? impersonateAction.error.value
                : impersonateStepUpRefusal
            }}
          </div>
          <form
            v-if="impersonateProof !== 'skip'"
            id="hilos-user-impersonate-proof"
            data-id="hilos-user-impersonate-step-up"
            @submit.prevent="confirmImpersonateStep()"
          >
            <HilosStepUpStep :controller="impersonateStepUp.step" />
          </form>
          <template v-else-if="impersonateTarget !== null">
            <p
              v-for="paragraph in impersonateTarget.section.paragraphs"
              :key="paragraph"
            >
              {{ paragraph }}
            </p>
            <div class="alert alert-secondary small py-2">
              {{ impersonateTarget.section.note }}
            </div>
            <div data-id="hilos-user-impersonate-error">
              <HilosActionError
                :action="impersonateAction"
                details-title="Couldn't impersonate this person"
              />
            </div>
          </template>
        </div>
        <template #actions="{ requestClose }">
          <button
            type="button"
            class="btn btn-secondary"
            :disabled="impersonateAction.busy.value"
            data-id="hilos-user-impersonate-cancel"
            @click="requestClose"
          >
            {{ HILOS_USER_IMPERSONATION_COPY.cancel }}
          </button>
          <LoadingButton
            v-if="impersonateProof === 'ask'"
            class="btn-primary"
            type="submit"
            form="hilos-user-impersonate-proof"
            :loading="impersonateStepUpBusy"
            data-id="hilos-user-impersonate-step-up-confirm"
            >{{ HILOS_STEP_UP_COPY.confirm }}</LoadingButton
          >
          <LoadingButton
            v-else-if="impersonateProof === 'skip'"
            class="btn-primary"
            :loading="impersonateAction.busy.value"
            :disabled="
              impersonation === null ||
              impersonation.disabled ||
              detail?.id !== impersonateTarget?.userId
            "
            data-id="hilos-user-impersonate-confirm"
            @click="submitImpersonate"
            >{{ HILOS_USER_IMPERSONATION_COPY.confirm }}</LoadingButton
          >
        </template>
      </HilosModal>

      <HilosModal
        v-model="editing"
        :confirm-on-close="dirty"
        :busy="loading"
        @cancel="closeEdit"
      >
        <template #header>
          <ConflictHeader :title="editTitle" :conflict="live.conflict" />
        </template>
        <!-- The refusal is announced from here and not from the row that shows
      it: a role arriving together with its text is not announced at all
      (accessibility.md). The region lives inside the dialog because the dialog
      is aria-modal, which hides the page under it from a screen reader. -->
        <div
          class="visually-hidden"
          role="alert"
          aria-live="assertive"
          data-id="hilos-user-live-assertive"
        >
          {{ error }}
        </div>
        <HilosFormError :message="error" data-id="hilos-user-rename-error" />
        <form @submit.prevent="submit">
          <template v-if="isHiddenValue(draft)">
            <div class="form-label">Display name</div>
            <HilosHiddenMark />
          </template>
          <template v-else>
            <label class="form-label" for="hilos-user-name-field">
              Display name
            </label>
            <input
              id="hilos-user-name-field"
              v-model="draftText"
              type="text"
              class="form-control"
              :minlength="HILOS_USER_NAME_MIN"
              :maxlength="HILOS_USER_NAME_MAX"
              data-id="hilos-user-name-input"
              data-autofocus
            />
            <div class="form-text">
              Between {{ HILOS_USER_NAME_MIN }} and
              {{ HILOS_USER_NAME_MAX }} characters.
            </div>
          </template>
          <HilosEditNotice
            :kind="editNotice"
            :text="editNoticeText"
            data-id="hilos-user-edit-notice"
          />
        </form>
        <template #actions="{ requestClose }">
          <ConflictActions
            :conflict="live.conflict"
            :disable-save="!saveAvailable"
            :save-label="saveLabel"
            @save="submit"
            @accept-mine="acceptMine"
            @accept-theirs="acceptTheirs"
          >
            <template #cancel-button>
              <button
                type="button"
                class="btn btn-secondary"
                :disabled="loading"
                data-id="hilos-user-cancel"
                @click="requestClose"
              >
                Cancel
              </button>
            </template>
            <template #save-button="{ disabled, onSave }">
              <LoadingButton
                class="btn-primary"
                :loading="loading"
                :disabled="disabled"
                data-id="hilos-user-save"
                @click="onSave"
              >
                {{ saveLabel }}
              </LoadingButton>
            </template>
          </ConflictActions>
        </template>
      </HilosModal>

      <!-- The draft's child marks its first field. Observation has no marked
      field, so the same inner placement falls back to the dialog itself. -->
      <HilosModal
        v-model="mergeOpen"
        :title="
          mergeObserved
            ? mergeCopy.title
            : mergeProof !== 'skip'
              ? HILOS_STEP_UP_COPY.title
              : detail
                ? `Merge an account into ${hiddenAsWord(detail.name)}`
                : 'Merge an account'
        "
        :confirm-on-close="!mergeObserved && selectedCandidateId !== null"
        :busy="!mergeObserved && mergeAction.busy.value"
        initial-focus="inner"
        size="wide"
        @cancel="closeMerge"
      >
        <div
          ref="mergeBody"
          class="visually-hidden"
          role="alert"
          aria-live="assertive"
        >
          {{
            mergeObserved
              ? [mergeObservation?.reason, cancelError]
                  .filter(Boolean)
                  .join('\n')
              : mergeProof === 'skip'
                ? mergeStartNotice === null
                  ? mergeAction.error.value
                  : null
                : mergeStepUpRefusal
          }}
        </div>
        <div class="visually-hidden" role="status" aria-live="polite">
          {{ mergeObservationStatus || mergeStartNotice }}
        </div>
        <p
          class="text-truncate"
          :title="mergeObservationStatus || mergeStartNotice || ''"
        >
          <span v-if="mergeObservationStatus || mergeStartNotice">{{
            mergeObservationStatus || mergeStartNotice
          }}</span>
          <span v-else class="invisible" aria-hidden="true">{{
            mergeCopy.preparing
          }}</span>
        </p>
        <HilosUserMergeObservation
          v-if="mergeObserved"
          :observation="mergeObservation"
        >
          <HilosFormError
            :message="cancelError"
            data-id="hilos-user-merge-cancel-refusal"
          />
        </HilosUserMergeObservation>
        <template v-else>
          <HilosActionError
            :action="mergeAction"
            :suppressed="mergeStartNotice !== null"
            details-title="Couldn't merge the accounts"
          />
          <form
            v-if="mergeProof !== 'skip'"
            id="hilos-user-merge-proof"
            data-id="hilos-user-merge-step-up"
            @submit.prevent="confirmMergeStep()"
          >
            <HilosStepUpStep :controller="mergeStepUp.step" />
          </form>
          <template v-else-if="mergeStep === 1">
            <div role="radiogroup" aria-label="Account to merge">
              <HilosViewportTable
                :controller="mergeCandidates.controller"
                :autofocus-search="true"
              >
                <template #cell-actions="{ row }">
                  <input
                    type="radio"
                    class="form-check-input"
                    :aria-label="
                      isHiddenValue(row.name)
                        ? `Merge #${row.id}`
                        : `Merge ${row.name}`
                    "
                    :data-id="`hilos-user-merge-row-${row.id}`"
                    :checked="selectedCandidateId === row.id"
                    :disabled="!canChooseCandidate(row.id)"
                    @change="chooseCandidate(row)"
                  />
                </template>
                <template #cell-name="{ row }">
                  <!-- The space before the id lives in its span: a
                   whitespace-only node between two elements is dropped. -->
                  <HilosHideable :value="row.name" />
                  <span class="text-body-secondary"> #{{ row.id }}</span>
                  <span
                    v-if="row.id === currentUserId"
                    class="badge text-bg-secondary ms-2"
                    >you</span
                  >
                </template>
                <template #cell-identities="{ row }">
                  <HilosHideable :value="row.identities">
                    <template #default="{ value: identities }">
                      <ul class="list-unstyled mb-0">
                        <li
                          v-for="identity in identities"
                          :key="`${identity.type}:${identity.identifier}`"
                        >
                          <span class="fw-medium">{{
                            identityTitle(identity)
                          }}</span>
                          <template v-if="identity.type !== 'passkey'">
                            · {{ identity.identifier }}
                          </template>
                          <template v-if="identity.verified">
                            <span aria-hidden="true"> ✓</span
                            ><span class="visually-hidden"> Verified</span>
                          </template>
                        </li>
                      </ul>
                    </template>
                  </HilosHideable>
                </template>
                <template #cell-lastActivity="{ row }">{{
                  row.lastActivity ?? '—'
                }}</template>
              </HilosViewportTable>
            </div>
          </template>
          <template v-else-if="mergeSummaryCandidate">
            <p data-id="hilos-user-merge-summary">
              <strong
                ><HilosHideable :value="mergeSummaryCandidate.name" /> (#{{
                  mergeSummaryCandidate.id
                }})</strong
              >
              will be merged into
              <strong
                ><HilosHideable v-if="detail" :value="detail.name" /> (#{{
                  detail?.id
                }})</strong
              >.
            </p>
            <ul>
              <li>
                Its sign-in methods and everything it wrote move to the
                survivor.
              </li>
              <li>
                The other account is closed for good; it cannot sign in and its
                open tabs sign out.
              </li>
              <li>This cannot be undone.</li>
            </ul>
            <p
              v-if="mergeGone"
              class="text-danger"
              data-id="hilos-user-merge-gone"
            >
              No longer available
            </p>
            <p
              data-id="hilos-user-merge-second-factor-summary"
              role="status"
              aria-live="polite"
            >
              {{ HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY.survivor }}
              {{
                detail?.hasSecondFactor === true
                  ? 'Yes'
                  : detail?.hasSecondFactor === false
                    ? 'No'
                    : 'Hidden'
              }}. {{ HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY.loser }}
              {{
                mergeSummaryCandidate?.hasSecondFactor === true
                  ? 'Yes'
                  : mergeSummaryCandidate?.hasSecondFactor === false
                    ? 'No'
                    : 'Hidden'
              }}.
            </p>
            <fieldset v-if="secondFactorChoices.length > 0" class="mb-3">
              <legend class="h6">
                {{ HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY.legend }}
              </legend>
              <p class="form-text">
                {{ HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY.trusts }}
              </p>
              <div
                v-for="choice in secondFactorChoices"
                :key="choice.value"
                class="form-check"
              >
                <input
                  :id="`hilos-user-merge-second-factor-${choice.value}-field`"
                  v-model="secondFactorFate"
                  class="form-check-input"
                  type="radio"
                  name="hilos-user-merge-second-factor"
                  :value="choice.value"
                  :data-id="`hilos-user-merge-second-factor-${choice.value}`"
                  :aria-describedby="`hilos-user-merge-second-factor-${choice.value}-consequence`"
                />
                <label
                  class="form-check-label"
                  :for="`hilos-user-merge-second-factor-${choice.value}-field`"
                  >{{ choice.label }}</label
                >
                <p
                  :id="`hilos-user-merge-second-factor-${choice.value}-consequence`"
                  class="form-text"
                >
                  {{ choice.consequence }}
                </p>
              </div>
            </fieldset>
            <fieldset v-if="passwordChoiceRequired" class="mb-3">
              <legend class="h6">
                {{ HILOS_ACCOUNT_MERGE_PASSWORD_COPY.legend }}
              </legend>
              <div
                v-for="choice in passwordChoices"
                :key="choice.value"
                class="form-check"
              >
                <input
                  :id="`hilos-user-merge-fate-${choice.value}-field`"
                  v-model="passwordFate"
                  class="form-check-input"
                  type="radio"
                  name="hilos-user-merge-password-fate"
                  :value="choice.value"
                  :data-id="`hilos-user-merge-fate-${choice.value}`"
                  :aria-describedby="
                    choice.removes.length > 0
                      ? `hilos-user-merge-fate-${choice.value}-removes`
                      : undefined
                  "
                />
                <label
                  class="form-check-label"
                  :for="`hilos-user-merge-fate-${choice.value}-field`"
                  >{{ choice.label }}</label
                >
                <div
                  v-if="choice.removes.length > 0"
                  :id="`hilos-user-merge-fate-${choice.value}-removes`"
                  :data-id="`hilos-user-merge-fate-${choice.value}-removes`"
                  class="form-text text-danger"
                >
                  <div v-for="removal in choice.removes" :key="removal">
                    {{ removal }}
                  </div>
                </div>
              </div>
            </fieldset>
          </template>
        </template>
        <template #actions="{ requestClose }">
          <template v-if="mergeObserved">
            <button
              type="button"
              class="btn btn-secondary"
              data-id="hilos-user-merge-close"
              @click="requestClose"
            >
              {{ mergeWindowCopy.close }}
            </button>
            <LoadingButton
              v-if="mergeCancelAvailable || mergeCancelPending"
              type="button"
              class="btn-sm btn-outline-danger"
              :loading="mergeCancelPending"
              data-id="hilos-user-merge-operation-cancel"
              @click="cancelMerge"
            >
              {{ HILOS_ACCOUNT_MERGE_CANCEL_COPY.cancel }}
            </LoadingButton>
          </template>
          <template v-else>
            <button
              type="button"
              class="btn btn-secondary"
              :disabled="mergeAction.busy.value"
              data-id="hilos-user-merge-cancel"
              @click="requestClose"
            >
              Cancel
            </button>
            <LoadingButton
              v-if="mergeProof === 'ask'"
              class="btn-primary"
              type="submit"
              form="hilos-user-merge-proof"
              :loading="mergeStepUpBusy"
              data-id="hilos-user-merge-step-up-confirm"
              >{{ HILOS_STEP_UP_COPY.confirm }}</LoadingButton
            >
            <button
              v-else-if="mergeProof === 'skip' && mergeStep === 1"
              type="button"
              class="btn btn-primary"
              :disabled="selectedCandidate === null"
              data-id="hilos-user-merge-next"
              @click="nextMergeStep"
            >
              Next
            </button>
            <template v-else-if="mergeProof === 'skip'">
              <button
                type="button"
                class="btn btn-secondary"
                :disabled="mergeAction.busy.value"
                data-id="hilos-user-merge-back"
                @click="previousMergeStep"
              >
                Back
              </button>
              <LoadingButton
                class="btn-danger"
                :loading="mergeAction.busy.value"
                :disabled="mergeDisabled"
                data-id="hilos-user-merge-confirm"
                @click="submitMerge"
              >
                Merge
              </LoadingButton>
            </template>
          </template>
        </template>
      </HilosModal>
    </template>
  </HilosUserPageShell>
</template>
