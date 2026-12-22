// HilosUserPage — the framework Hilos user-detail page (HilosPages.USER): one
// user's profile, presence, and rename, inside the admin shell. Editing happens
// in a modal — inline forms are forbidden (rules-and-violations.md section E,
// conflict-resolution.md); the modal hosts the rename form. The detail selector
// and the rename action are the core headless's (createHilosUserDetail /
// createHilosUserRename); this view owns only the markup, so a project mounts it
// by passing its HilosUsersContext. The modal merges against the live row
// through the shared row-edit helper (rowEdit.ts, conflict-resolution.md) and
// says what happened elsewhere on one line of room held in advance
// (HilosEditNotice). Success is state-driven (the committed name reaches the
// name it sent over the live table, closing the modal); a failure surfaces from
// the backend fail ack inside the modal. The person's standing is one verdict
// (createHilosUserStanding, HIL-945): the badge beside the presence in the
// header shows the standing shown, and the access section draws the block, the
// freeze — a fact with no control — and the deletion from the same verdict. The
// presence badge says the word the people list says (HIL-1566) and holds the room
// of the widest one, so a live change of it moves nothing beside it. A
// window whose action takes something away — the merge, rights, the block, the
// deletion — first asks the server whether the administrator must confirm it is
// them, and opens on that step when it must (createHilosUserCardStepUp,
// HIL-1275). The takeover lives here too (HIL-1170, on the users list before):
// a section drawn while the installation allows impersonation, its button
// switched off with a reason on the person's own card and on whom the settings
// exclude, and a window — after the same confirmation step, operation
// `impersonate` — whose words follow the settings
// (hilosUserImpersonationSection). A success needs no word: the session rebinds
// and the strip rises. The buttons that only open a window stay live in a
// takeover that only looks; the confirmation in the window does not.
// An account whose erasure has begun (HIL-1961) is offered no action at all, as
// a merged one is not: the card wears the "Being deleted" badge, the "This
// account is being deleted." notice, and the progress section instead — its
// parts, the owners it waits for and the refused finals; when the erasure ends,
// the card ends in the common 404 of a deleted page.
// The merge strip reads the current stage from standing, including while a
// merged account still waits for its owners. View merge opens the existing
// observation without opening a draft or asking for proof. An accepted start
// moves the draft into that observation; cancellation follows its live outcome
// through the core, while Close only releases the local window.
// Bootstrap classes only (styling-rules.md).
import {
  Fragment,
  forwardRef,
  useImperativeHandle,
  useContext,
  useEffect,
  useLayoutEffect,
  useMemo,
  useRef,
  useState,
} from 'react'
import {
  ACCOUNT_DELETION_TICK_MS,
  computedSignal,
  createSignal,
  focusInitial,
  HILOS_STEP_UP_COPY,
  hilosReaderDisplay,
  type HilosStepUpOpenOutcome,
  HILOS_TABLE_ACTIONS_KEY,
  HilosPages,
  hilosPageTurn,
  hiddenAsWord,
  hilosAdminAccess,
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
  HILOS_USER_ANALYTICS_LINK_LABEL,
  HILOS_USER_ERASURE_COPY,
  HILOS_USER_IMPERSONATION_COPY,
  HILOS_USER_MERGED_COPY,
  HILOS_USER_OVERVIEW_COPY,
  HILOS_USER_LIFECYCLE_COPY,
  HILOS_PRESENCE_WIDEST_LABEL,
  hilosPresenceBadge,
  hilosStandingBadge,
  hilosUserAnalyticsEnabled,
  hilosUserAnalyticsPath,
  hilosUserErasingNotice,
  hilosUserErasureSection,
  hilosUserImpersonationSection,
  hilosUserFrozenRow,
  hilosUserMergedNotice,
  hilosUserMergeSection,
  hilosUserOffersActions,
  hilosUserLifecycleSections,
  type HilosUserCardStepUp,
  type HilosUserImpersonationSection,
  type HilosUserLifecycleChoice,
  type HilosUserLifecycleWindow,
  type HilosUserLifecycleWindowTarget,
  HILOS_USER_NAME_MAX,
  HILOS_USER_NAME_MIN,
  USER_IDENTITIES_FIELD,
  createHilosAccountMerge,
  createHilosAccountMergeWindow,
  createHilosAccountMergeCancel,
  HILOS_ACCOUNT_MERGE_WINDOW_COPY,
  HILOS_ACCOUNT_MERGE_CANCEL_COPY,
  HILOS_USER_MERGE_COPY,
  createHilosMergeCandidates,
  createHilosUserDetail,
  createHilosUserPhoto,
  createHilosUserRename,
  createHilosUserRenameEdit,
  HILOS_ACCOUNT_MERGE_PASSWORD_COPY,
  HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY,
  hilosSecondFactorFateChoices,
  type HilosSecondFactorFate,
  hilosPasswordFateChoices,
} from '@hilos/core/admin/users'
import type {
  HilosAccountMergeCancel,
  HilosAccountMergeWindow,
  HilosMergeCandidateIdentity,
  HilosMergeCandidateRow,
  HilosPasswordFate,
  HilosUserStanding,
  HilosUsersContext,
} from '@hilos/core/admin/users'

import { HilosStepUpStep } from '../../auth/HilosStepUpStep.js'
import { ConflictActions } from '../../ConflictActions.js'
import { ConflictHeader } from '../../ConflictHeader.js'
import { HilosActionError } from '../../HilosActionError.js'
import { HilosAdminPage } from '../../HilosAdminPage.js'
import { HilosAvatar } from '../../HilosAvatar.js'
import { HilosEditNotice } from '../../HilosEditNotice.js'
import { HilosFormError } from '../../HilosFormError.js'
import { HilosHiddenMark } from '../../HilosHiddenMark.js'
import { HilosHideable } from '../../HilosHideable.js'
import { HilosLink } from '../../HilosLink.js'
import { HilosModal } from '../../HilosModal.js'
import { HilosViewportTable } from '../../HilosViewportTable.js'
import { HilosRouterContext } from '../../hilosRouterContext.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction, type TrackedAction } from '../../useTrackedAction.js'
import { HilosUserMergeSection } from './HilosUserMergeSection.js'

/** Props for {@link HilosUserPage}. */
export interface HilosUserPageProps {
  /** The project context: scope stores, connection, and the user collection. */
  context: HilosUsersContext
}

/**
 * Move the focus into a window whose step changed under it; the modal itself
 * places focus only when it opens.
 *
 * @param body An element inside the window, drawn at the new step.
 */
function focusWindow(body: HTMLElement | null): void {
  const dialog = body?.closest<HTMLElement>('[role="dialog"]')
  if (dialog) {
    focusInitial(dialog)
  }
}

// A runner belongs to one observation and access verdict. Remounting only this
// feedback leaves the dialog and its focus intact while a detached request may
// still settle; its late refusal cannot enter the next observation.
const MergeCancelRefusal = forwardRef<TrackedAction>(
  function MergeCancelRefusal(_props, ref) {
    const mounted = useRef(false)
    useLayoutEffect(() => {
      mounted.current = true
      return () => {
        mounted.current = false
      }
    }, [])
    // A refusal of an observation that closed is toasted instead of drawn.
    const cancelAction = useTrackedAction({
      toast: false,
      isCurrent: () => mounted.current,
    })
    useImperativeHandle(ref, () => cancelAction, [cancelAction])

    return (
      <HilosActionError
        action={cancelAction}
        detailsTitle="Couldn't cancel the merge"
      />
    )
  },
)

/** One effect setup's standing reader, observation window and cancellation. */
interface HilosUserMergeGeneration {
  readonly context: HilosUsersContext
  readonly userStanding: HilosUserStanding
  readonly mergeWindow: HilosAccountMergeWindow
  readonly mergeCancel: HilosAccountMergeCancel
}

// Empty signals the card reads before a generation's setup has committed.
const ABSENT_STANDING: HilosUserStanding['standing'] = createSignal(null)
const ABSENT_ERASURE: HilosUserStanding['erasure'] = createSignal(null)
const ABSENT_MERGE: HilosUserStanding['merge'] = createSignal(null)
const ABSENT_MERGE_AVAILABILITY: HilosUserStanding['mergeAvailability'] =
  createSignal(null)
const ABSENT_MERGE_OPENED: HilosAccountMergeWindow['opened'] =
  createSignal(false)
const ABSENT_MERGE_VIEW: HilosAccountMergeWindow['view'] = createSignal(null)
const ABSENT_MERGE_START_NOTICE: HilosAccountMergeWindow['startNotice'] =
  createSignal(null)
const ABSENT_CANCEL_AVAILABLE: HilosAccountMergeCancel['available'] =
  createSignal(false)
const ABSENT_CANCEL_PENDING: HilosAccountMergeCancel['pending'] =
  createSignal(false)

/**
 * The framework user-detail admin page: profile, presence, and a modal rename.
 *
 * @param props The project context (scopes, connection, user collection).
 */
export function HilosUserPage({ context }: HilosUserPageProps) {
  const userDetail = useMemo(() => createHilosUserDetail(context), [context])
  const userPhoto = useMemo(() => createHilosUserPhoto(context), [context])
  const rename = useMemo(() => createHilosUserRename(context), [context])
  // The name window, as the core has it over the card's own row — there is no
  // table to take it into focus from (createHilosUserRenameEdit,
  // rowEditSession.ts); this view binds the input and draws the refusal.
  const editor = useMemo(
    () => createHilosUserRenameEdit(userDetail, rename),
    [userDetail, rename],
  )
  const accountMerge = useMemo(
    () => createHilosAccountMerge(context),
    [context],
  )

  const detail = useSignal(userDetail)
  useSignal(hilosReaderDisplay)
  const detailRef = useRef(detail)
  useEffect(() => {
    detailRef.current = detail
  }, [detail])
  const photo = useSignal(userPhoto)
  const error = useSignal(rename.renameError)

  const router = useContext(HilosRouterContext)
  if (!router) {
    throw new Error('HilosUserPage requires a provided Hilos router.')
  }
  // The way to the person's browser sessions in Analytics (HIL-1420): navigation,
  // not an action, so a merged card keeps it.
  const analyticsEnabled = useSignal(
    useMemo(() => hilosUserAnalyticsEnabled(context.scopes), [context.scopes]),
  )
  const analyticsPath = hilosUserAnalyticsPath(
    analyticsEnabled,
    detail?.id,
    router.resolvePath,
  )
  const lifecycle = useMemo(() => createHilosUserLifecycle(context), [context])
  const graceDays = useSignal(lifecycle.graceDays)
  const lifecycleUserId = useSignal(lifecycle.currentUserId)
  const [mergeGeneration, setMergeGeneration] =
    useState<HilosUserMergeGeneration | null>(null)
  // Standing, the observation window and cancellation dispose for good, so
  // every effect setup, including a StrictMode replay, creates its own.
  useLayoutEffect(() => {
    const userStanding = createHilosUserStanding(context)
    const mergeWindow = createHilosAccountMergeWindow(
      userStanding.merge,
      computedSignal(() => userDetail.get()?.id),
    )
    const mergeCancel = createHilosAccountMergeCancel(
      context,
      mergeWindow,
      accountMerge,
    )
    userStanding.start()
    setMergeGeneration({ context, userStanding, mergeWindow, mergeCancel })
    return () => {
      mergeCancel.dispose()
      mergeWindow.dispose()
      userStanding.dispose()
      setMergeGeneration((current) =>
        current?.userStanding === userStanding ? null : current,
      )
    }
  }, [context, userDetail, accountMerge])
  const generation =
    mergeGeneration?.context === context ? mergeGeneration : null
  const standingSignal = generation?.userStanding.standing ?? ABSENT_STANDING
  const standing = useSignal(standingSignal)
  useEffect(() => {
    editor.start()

    return () => {
      editor.dispose()
    }
  }, [editor])
  const standingBadge =
    standing === null ? null : hilosStandingBadge(standing.shown)
  // The header draws it only under a row, so the absent row's word is never seen.
  const presenceBadge = hilosPresenceBadge(detail?.presence ?? 'offline')
  const frozenRow = hilosUserFrozenRow(standing)
  // A merged account (HIL-1292) or one being erased (HIL-1957): the line under
  // the header stands in for every action, and the core leaves the action
  // sections empty for it.
  const offersActions = hilosUserOffersActions(standing)
  // The progress of a begun erasure (HIL-1957); its start reads the reader's zone.
  const erasure = useSignal(
    useMemo(
      () =>
        computedSignal(() =>
          hilosUserErasureSection(
            (generation?.userStanding.erasure ?? ABSENT_ERASURE).get(),
            userDetail.get()?.id,
          ),
        ),
      [generation, userDetail],
    ),
  )
  const erasureCopy = HILOS_USER_ERASURE_COPY
  const mergeSection = useSignal(
    useMemo(
      () =>
        computedSignal(() =>
          hilosUserMergeSection(
            (generation?.userStanding.merge ?? ABSENT_MERGE).get(),
            userDetail.get()?.id,
          ),
        ),
      [generation, userDetail],
    ),
  )
  const noticeStanding = detail === undefined ? null : standing
  const mergedNotice = hilosUserMergedNotice(noticeStanding)
  const erasingNotice = hilosUserErasingNotice(noticeStanding)
  const mergedCopy = HILOS_USER_MERGED_COPY
  const mergedName =
    mergedNotice === null ? null : hiddenAsWord(mergedNotice.name)
  const standingStatus =
    mergedNotice === null
      ? erasingNotice
      : mergedNotice.userId === null
        ? mergedCopy.gone
        : `${mergedCopy.into}${mergedName === null ? '' : ` ${mergedName}`} (#${mergedNotice.userId}).`
  const mergeStatus = mergeSection?.status ?? null
  const standingRowClass =
    'alert alert-secondary mb-0 d-flex align-items-center gap-2'
  const standingActionClass =
    'btn btn-sm btn-secondary flex-shrink-0 text-nowrap'
  const overviewCopy = HILOS_USER_OVERVIEW_COPY
  const [lifecycleNow, setLifecycleNow] = useState(() => Date.now())
  useEffect(() => {
    setLifecycleNow(Date.now())
  }, [detail?.deletionEffectiveAt, standing?.deletionEffectiveAt])
  const lifecycleCopy = HILOS_USER_LIFECYCLE_COPY
  const lifecycleSections = hilosUserLifecycleSections(
    detail,
    lifecycleUserId,
    graceDays,
    lifecycleNow,
    standing,
  )
  useEffect(() => {
    const tick = setInterval(
      () => setLifecycleNow(Date.now()),
      ACCOUNT_DELETION_TICK_MS,
    )
    return () => clearInterval(tick)
  }, [])

  const lifecycleWindow = useMemo(
    () =>
      createHilosUserLifecycleWindow(
        context,
        userDetail,
        lifecycle,
        standingSignal,
        Date.now,
      ),
    [context, userDetail, lifecycle, standingSignal],
  )
  const lifecycleTarget = useSignal(lifecycleWindow.target)
  const lifecyclePage = useMemo(
    () =>
      computedSignal(() => ({
        scope: context.scopes.page(),
        turn: hilosPageTurn.get().count,
      })),
    [context],
  )
  const [lifecycleProof, setLifecycleProof] =
    useState<HilosStepUpOpenOutcome>('skip')
  const lifecycleProofRef = useRef<HilosStepUpOpenOutcome>('skip')
  const [lifecycleOpening, setLifecycleOpening] =
    useState<HilosUserLifecycleChoice | null>(null)
  const lifecycleOpeningRef = useRef(false)
  const lifecycleAttempt = useRef(0)
  const activeLifecycleWindow = useRef<HilosUserLifecycleWindow | null>(null)
  const lifecycleStepUp = useMemo(
    () =>
      createHilosUserCardStepUp(context, () => {
        if (
          lifecycleProofRef.current === 'ask' &&
          lifecycleWindow.canSubmit.get()
        ) {
          moveLifecycleProof('skip')
        }
      }),
    [context, lifecycleWindow],
  )
  useLayoutEffect(() => {
    activeLifecycleWindow.current = lifecycleWindow
    lifecycleWindow.start()
    const stopTarget = subscribeSignal(lifecycleWindow.target, (target) => {
      if (target === null) resetLifecycle()
    })
    const stopPage = subscribeSignal(lifecyclePage, () => {
      // The row window handles page changes once it has captured a target.
      if (!lifecycleWindow.openState.get()) resetLifecycle()
    })
    return () => {
      activeLifecycleWindow.current = null
      stopPage()
      stopTarget()
      lifecycleWindow.dispose()
      resetLifecycle()
    }
  }, [lifecycleWindow, lifecyclePage, lifecycleStepUp])

  function moveLifecycleProof(proof: HilosStepUpOpenOutcome): void {
    lifecycleProofRef.current = proof
    setLifecycleProof(proof)
  }

  function resetLifecycle(): void {
    lifecycleAttempt.current += 1
    lifecycleStepUp.step.dispose()
    lifecycleOpeningRef.current = false
    setLifecycleOpening(null)
    moveLifecycleProof('skip')
  }

  async function openLifecycle(
    choice: HilosUserLifecycleChoice,
  ): Promise<void> {
    const userId = userDetail.get()?.id
    if (
      activeLifecycleWindow.current !== lifecycleWindow ||
      userId === undefined ||
      lifecycleOpeningRef.current ||
      lifecycleWindow.openState.get() ||
      lifecycleProofRef.current === 'refused'
    )
      return

    const page = lifecyclePage.get()
    const attempt = ++lifecycleAttempt.current
    lifecycleOpeningRef.current = true
    setLifecycleOpening(choice)
    const proof = await lifecycleStepUp.open(choice)
    if (attempt !== lifecycleAttempt.current) return
    lifecycleOpeningRef.current = false
    setLifecycleOpening(null)
    if (
      activeLifecycleWindow.current !== lifecycleWindow ||
      lifecyclePage.get() !== page ||
      (proof !== 'refused' &&
        (userDetail.get()?.id !== userId || !lifecycleWindow.open(choice)))
    ) {
      resetLifecycle()
      return
    }
    moveLifecycleProof(proof)
  }

  function closeLifecycle(): void {
    if (lifecycleWindow.openState.get()) lifecycleWindow.close()
    else resetLifecycle()
  }

  async function confirmLifecycleStep(): Promise<void> {
    if (
      activeLifecycleWindow.current !== lifecycleWindow ||
      lifecycleProofRef.current !== 'ask' ||
      !lifecycleWindow.canSubmit.get() ||
      hilosAdminAccess.get() === 'view'
    )
      return

    const attempt = lifecycleAttempt.current
    if (
      (await lifecycleStepUp.step.confirm()) &&
      attempt === lifecycleAttempt.current &&
      lifecycleWindow.canSubmit.get()
    ) {
      moveLifecycleProof('skip')
    }
  }

  // The takeover (HIL-1170): the section reads the installation's settings the
  // page's first answer carried, the person's live standing and admin flag, and
  // who stands behind this session. The window keeps the words it opened with.
  const impersonate = useMemo(() => createHilosImpersonate(context), [context])
  const impersonateAction = useTrackedAction()
  const impersonateStepUp = useMemo(
    () =>
      createHilosUserCardStepUp(context, () => {
        if (
          impersonateProofRef.current === 'ask' &&
          impersonateTargetRef.current !== null
        ) {
          impersonateProofRef.current = 'skip'
          setImpersonateProof('skip')
        }
      }),
    [context],
  )
  const impersonateStepUpBusy = useSignal(impersonateStepUp.step.busy)
  const impersonateStepUpRefusal = useSignal(impersonateStepUp.step.refusal)
  const [impersonateProof, setImpersonateProof] =
    useState<HilosStepUpOpenOutcome>('skip')
  // The proof and the target as the async confirmation sees them, past the
  // render they were set in.
  const impersonateProofRef = useRef<HilosStepUpOpenOutcome>('skip')
  function moveImpersonateProof(next: HilosStepUpOpenOutcome): void {
    impersonateProofRef.current = next
    setImpersonateProof(next)
  }
  const [impersonateOpening, setImpersonateOpening] = useState(false)
  const impersonateOpeningRef = useRef(false)
  const impersonateBody = useRef<HTMLDivElement>(null)
  useEffect(() => focusWindow(impersonateBody.current), [impersonateProof])
  const impersonationSettings = useSignal(lifecycle.impersonation)
  const impersonation = useMemo(
    () =>
      hilosUserImpersonationSection(
        detail,
        lifecycleUserId,
        impersonationSettings,
        standing,
      ),
    [detail, lifecycleUserId, impersonationSettings, standing],
  )
  const [impersonateTarget, setImpersonateTarget] = useState<{
    userId: number
    section: HilosUserImpersonationSection
  } | null>(null)
  const impersonateTargetRef = useRef<typeof impersonateTarget>(null)
  function showImpersonateTarget(next: typeof impersonateTarget): void {
    impersonateTargetRef.current = next
    setImpersonateTarget(next)
  }

  async function openImpersonate(): Promise<void> {
    const section = impersonation
    if (
      !detail ||
      section === null ||
      impersonateAction.busy ||
      impersonateOpeningRef.current
    )
      return
    const userId = detail.id
    impersonateAction.clearError()
    impersonateOpeningRef.current = true
    setImpersonateOpening(true)
    const proof = await impersonateStepUp.open('impersonate')
    impersonateOpeningRef.current = false
    setImpersonateOpening(false)
    moveImpersonateProof(proof)
    showImpersonateTarget({ userId, section })
  }

  /** Send the step's proof; the window's own content follows a success. */
  async function confirmImpersonateStep(): Promise<void> {
    if (
      impersonateProofRef.current === 'ask' &&
      (await impersonateStepUp.step.confirm()) &&
      impersonateTargetRef.current !== null
    ) {
      moveImpersonateProof('skip')
    }
  }

  // An action in flight does not hold the window: a page change closes it, and
  // the opener waits for the reply before the window opens again.
  function closeImpersonate(): void {
    showImpersonateTarget(null)
  }

  useEffect(() => {
    if (impersonateTargetRef.current === null) {
      return
    }
    if (
      (impersonation === null || impersonation.disabled) &&
      !impersonateAction.busy
    ) {
      showImpersonateTarget(null)
      return
    }
    if (impersonation !== null) {
      showImpersonateTarget({
        userId: impersonateTargetRef.current.userId,
        section: impersonation,
      })
    }
  }, [impersonation, impersonateAction.busy])

  // Authoritative-backend: what the takeover changes — the strip, and this
  // session becoming the person — arrives with the rebound session, so a success
  // only closes the window; a refusal stays in it, and the driver toasts it.
  async function submitImpersonate(): Promise<void> {
    const target = impersonateTarget
    if (
      target === null ||
      impersonation === null ||
      impersonation.disabled ||
      impersonateAction.busy ||
      detail?.id !== target.userId
    )
      return
    if (await impersonateAction.run(impersonate.start(target.userId)))
      showImpersonateTarget(null)
  }

  const mergeCandidates = useMemo(
    () => createHilosMergeCandidates(context),
    [context],
  )
  const candidateRows = useSignal(mergeCandidates.controller.rows)
  const selectableIds = useSignal(mergeCandidates.selectableIds)
  const mergeDraftBlockedSignal = useMemo(
    () =>
      computedSignal(() => {
        const progress = (generation?.userStanding.merge ?? ABSENT_MERGE).get()
        return (
          (
            generation?.userStanding.mergeAvailability ??
            ABSENT_MERGE_AVAILABILITY
          ).get()?.available !== true ||
          (progress !== null &&
            progress.state !== 'end' &&
            progress.outcome !== 'not_started')
        )
      }),
    [generation],
  )
  const mergeDraftBlocked = useSignal(mergeDraftBlockedSignal)
  const mergeDraftBlockedRef = useRef(mergeDraftBlockedSignal)
  useEffect(() => {
    mergeDraftBlockedRef.current = mergeDraftBlockedSignal
  }, [mergeDraftBlockedSignal])
  const mergeObserved = useSignal(
    generation?.mergeWindow.opened ?? ABSENT_MERGE_OPENED,
  )
  const mergeView = useSignal(generation?.mergeWindow.view ?? ABSENT_MERGE_VIEW)
  const mergeStartNotice = useSignal(
    generation?.mergeWindow.startNotice ?? ABSENT_MERGE_START_NOTICE,
  )
  const mergeCancelAvailable = useSignal(
    generation?.mergeCancel.available ?? ABSENT_CANCEL_AVAILABLE,
  )
  const mergeCancelPending = useSignal(
    generation?.mergeCancel.pending ?? ABSENT_CANCEL_PENDING,
  )
  const cancelAction = useRef<TrackedAction>(null)
  const mergeAccess = useSignal(hilosAdminAccess)
  const mergeObservation = mergeView?.kind === 'progress' ? mergeView : null
  const mergeObservationStatus =
    mergeView?.kind === 'progress' || mergeView?.kind === 'pending'
      ? mergeView.status
      : (mergeView?.message ?? '')
  const mergeWindowCopy = HILOS_ACCOUNT_MERGE_WINDOW_COPY
  const mergeCopy = HILOS_USER_MERGE_COPY
  const observedChoice = mergeObservation?.progress.choice
  const observedProtectionChoices =
    typeof observedChoice?.expectedSurvivorHasSecondFactor === 'boolean' &&
    typeof observedChoice.expectedLoserHasSecondFactor === 'boolean'
      ? hilosSecondFactorFateChoices(
          { hasSecondFactor: observedChoice.expectedSurvivorHasSecondFactor },
          { hasSecondFactor: observedChoice.expectedLoserHasSecondFactor },
        ).filter((choice) => choice.value === observedChoice.secondFactorFate)
      : []
  const currentUserIdSignal = useMemo(
    () => sessionUserId(context.scopes),
    [context],
  )
  const currentUserId = useSignal(currentUserIdSignal)
  const mergeAction = useTrackedAction()
  const [mergeOpen, setMergeOpen] = useState(false)
  // Whether the window stands open, as the async confirmation sees it.
  const mergeOpenRef = useRef(false)
  function showMerge(open: boolean): void {
    mergeOpenRef.current = open
    setMergeOpen(open)
  }
  const mergeStepUp = useMemo(
    () =>
      createHilosUserCardStepUp(context, () => {
        const survivor = detailRef.current
        if (
          survivor &&
          mergeProofRef.current === 'ask' &&
          mergeOpenRef.current &&
          !mergeDraftBlockedRef.current.get()
        ) {
          mergeProofRef.current = 'skip'
          setMergeProof('skip')
          mergeCandidates.start(survivor.id)
        }
      }),
    [context],
  )
  const mergeStepUpBusy = useSignal(mergeStepUp.step.busy)
  const mergeStepUpRefusal = useSignal(mergeStepUp.step.refusal)
  const [mergeProof, setMergeProof] = useState<HilosStepUpOpenOutcome>('skip')
  const mergeProofRef = useRef<HilosStepUpOpenOutcome>('skip')
  function moveMergeProof(next: HilosStepUpOpenOutcome): void {
    mergeProofRef.current = next
    setMergeProof(next)
  }
  const [mergeOpening, setMergeOpening] = useState(false)
  const mergeOpeningRef = useRef(false)
  const mergeBody = useRef<HTMLDivElement>(null)
  useEffect(() => focusWindow(mergeBody.current), [mergeProof, mergeObserved])
  useEffect(() => {
    if (mergeObserved) showMerge(false)
  }, [mergeObserved])
  // If the live verdict removes the focused cancellation button, keep the
  // keyboard inside the same observation without moving any surviving focus.
  useEffect(() => {
    if (mergeCancelAvailable || mergeCancelPending || !mergeObserved) return
    const dialog = mergeBody.current?.closest<HTMLElement>('[role="dialog"]')
    if (dialog && document.activeElement === document.body) focusInitial(dialog)
  }, [mergeCancelAvailable, mergeCancelPending, mergeObserved])
  const previousCardId = useRef(detail?.id)
  useEffect(() => {
    if (previousCardId.current !== detail?.id) closeMerge()
    previousCardId.current = detail?.id
  }, [detail?.id])
  useEffect(() => {
    if (mergeAccess !== 'full') {
      showMerge(false)
      mergeCandidates.dispose()
      setSelectedCandidateId(null)
      setSelectedSnapshot(null)
      setPasswordFate(null)
      setSecondFactorFate(null)
    }
  }, [mergeAccess, mergeCandidates])
  const [mergeStep, setMergeStep] = useState<1 | 2>(1)
  const [selectedCandidateId, setSelectedCandidateId] = useState<number | null>(
    null,
  )
  const [selectedSnapshot, setSelectedSnapshot] =
    useState<HilosMergeCandidateRow | null>(null)
  const [passwordFate, setPasswordFate] = useState<HilosPasswordFate | null>(
    null,
  )
  const [secondFactorFate, setSecondFactorFate] =
    useState<HilosSecondFactorFate | null>(null)
  const selectedEntry = candidateRows.find(
    (entry) => entry.row?.id === selectedCandidateId,
  )
  const selectedCandidate =
    mergeDraftBlocked ||
    selectedEntry?.pending === 'remove' ||
    selectedEntry?.placeholder ||
    selectedCandidateId === null ||
    !selectableIds.has(selectedCandidateId)
      ? null
      : (selectedEntry?.row ?? null)
  const summaryCandidate = selectedEntry?.row ?? selectedSnapshot
  const passwordChoiceRequired =
    detail?.hasPassword === true && summaryCandidate?.hasPassword === true
  const passwordChoices = hilosPasswordFateChoices(detail, summaryCandidate)
  const secondFactorChoices = hilosSecondFactorFateChoices(
    detail,
    summaryCandidate,
  )
  useEffect(() => {
    setPasswordFate(null)
  }, [
    detail?.hasPassword,
    summaryCandidate?.hasPassword,
    detail?.unverifiedPasswordAddress,
    summaryCandidate?.unverifiedPasswordAddress,
  ])
  useEffect(() => {
    setSecondFactorFate(null)
  }, [detail?.hasSecondFactor, summaryCandidate?.hasSecondFactor])
  const mergeGone = mergeStep === 2 && selectedCandidate === null
  const mergeDisabled =
    mergeGone ||
    selectedCandidate === null ||
    (passwordChoiceRequired && passwordFate === null) ||
    typeof detail?.hasSecondFactor !== 'boolean' ||
    typeof selectedCandidate?.hasSecondFactor !== 'boolean' ||
    (secondFactorChoices.length > 0 && secondFactorFate === null)

  useEffect(
    () => () => {
      mergeCandidates.dispose()
    },
    [mergeCandidates],
  )

  useEffect(() => {
    if (
      mergeStep === 1 &&
      selectedCandidateId !== null &&
      selectedCandidate === null
    ) {
      setSelectedCandidateId(null)
    }
  }, [candidateRows, mergeStep, selectedCandidateId, selectedCandidate])

  const editing = useSignal(editor.opened)
  const editForm = useSignal(editor.form)
  // A hidden name stays the one hidden value, so the session sees it unchanged
  // and the modal is never dirty.
  const draft = editForm.name
  const draftHidden = isHiddenValue(draft)
  const setDraft = (name: string) => editor.setForm({ name })
  const loading = useSignal(editor.saving)
  const live = useSignal(editor.state)
  const saveAvailable = useSignal(editor.saveAvailable)
  const dirty = live.dirty
  const editTitle = detail
    ? `Rename · ${hiddenAsWord(detail.name)}`
    : 'Rename user'
  const editNotice = live.notice?.kind ?? null
  const editNoticeText = useSignal(editor.noticeText)
  const saveLabel = useSignal(editor.saveLabel)

  function identityTitle(identity: HilosMergeCandidateIdentity): string {
    return identity.provider ?? identity.type
  }

  async function openMerge(): Promise<void> {
    if (!detail || mergeOpeningRef.current || mergeDraftBlockedSignal.get()) {
      return
    }
    const survivorId = detail.id
    const access = hilosAdminAccess.get()
    mergeCandidates.dispose()
    mergeAction.clearError()
    setMergeStep(1)
    setSelectedCandidateId(null)
    setSelectedSnapshot(null)
    setPasswordFate(null)
    setSecondFactorFate(null)
    mergeOpeningRef.current = true
    setMergeOpening(true)
    const proof = await mergeStepUp.open('merge')
    mergeOpeningRef.current = false
    setMergeOpening(false)
    if (
      userDetail.get()?.id !== survivorId ||
      hilosAdminAccess.get() !== access ||
      mergeDraftBlockedSignal.get() ||
      (generation?.mergeWindow.opened ?? ABSENT_MERGE_OPENED).get()
    )
      return
    moveMergeProof(proof)
    showMerge(true)
    // Other accounts are shown only once the administrator stands confirmed.
    if (proof === 'skip') {
      mergeCandidates.start(survivorId)
    }
  }

  /** Send the step's proof; the choice of an account follows a success. */
  async function confirmMergeStep(): Promise<void> {
    if (
      !detail ||
      mergeDraftBlockedSignal.get() ||
      mergeProofRef.current !== 'ask'
    ) {
      return
    }
    const survivorId = detail.id
    if (
      (await mergeStepUp.step.confirm()) &&
      mergeOpenRef.current &&
      mergeProofRef.current === 'ask' &&
      !mergeDraftBlockedSignal.get()
    ) {
      moveMergeProof('skip')
      mergeCandidates.start(survivorId)
    }
  }

  function closeMerge(): void {
    showMerge(false)
    generation?.mergeWindow.close()
    mergeCandidates.dispose()
  }

  function chooseCandidate(row: HilosMergeCandidateRow): void {
    if (
      mergeDraftBlockedSignal.get() ||
      row.id === currentUserId ||
      !mergeCandidates.selectableIds.get().has(row.id) ||
      row.id === selectedCandidateId
    ) {
      return
    }
    setSelectedCandidateId(row.id)
    setPasswordFate(null)
    setSecondFactorFate(null)
    mergeAction.clearError()
  }

  function nextMergeStep(): void {
    if (
      !selectedCandidate ||
      mergeDraftBlockedSignal.get() ||
      !mergeCandidates.selectableIds.get().has(selectedCandidate.id)
    ) {
      return
    }
    setSelectedSnapshot(selectedCandidate)
    setMergeStep(2)
  }

  function previousMergeStep(): void {
    setMergeStep(1)
    if (!selectedCandidate) {
      setSelectedCandidateId(null)
      setSelectedSnapshot(null)
    }
    mergeAction.clearError()
  }

  async function submitMerge(): Promise<void> {
    if (
      generation === null ||
      !detail ||
      !selectedCandidate ||
      mergeDraftBlockedSignal.get() ||
      !mergeCandidates.selectableIds.get().has(selectedCandidate.id) ||
      mergeAction.busy ||
      mergeDisabled ||
      typeof detail.hasSecondFactor !== 'boolean' ||
      typeof selectedCandidate.hasSecondFactor !== 'boolean'
    ) {
      return
    }
    const fate = passwordChoiceRequired
      ? (passwordFate ?? undefined)
      : undefined
    const handle = accountMerge.merge(
      detail.id,
      selectedCandidate.id,
      fate,
      secondFactorFate ?? undefined,
      detail.hasSecondFactor,
      selectedCandidate.hasSecondFactor,
    )
    await Promise.all([
      generation.mergeWindow.track(handle, {
        survivorUserId: detail.id,
        loserUserId: selectedCandidate.id,
        passwordFate: fate ?? null,
        secondFactorFate: secondFactorFate ?? null,
        expectedSurvivorHasSecondFactor: detail.hasSecondFactor,
        expectedLoserHasSecondFactor: selectedCandidate.hasSecondFactor,
      }),
      mergeAction.run(handle),
    ])
  }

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

  // A merge or a begun erasure closes the idle rename, merge draft, and
  // impersonation windows.
  const closed = !offersActions
  useEffect(() => {
    if (!closed) {
      return
    }
    if (!loading) closeEdit()
    if (!mergeAction.busy) {
      showMerge(false)
      mergeCandidates.dispose()
    }
    if (!impersonateAction.busy) closeImpersonate()
    // Only the merge landing closes the windows; the flags it reads are the
    // ones the windows themselves move, so they are not what this effect follows.
  }, [closed])

  // Save and Enter go through the window's one door: it refuses, closes an
  // unchanged name without a round-trip, or sends the trimmed name and waits for
  // the live name to reach it; a refusal releases the button with the modal open.
  function submit(): void {
    editor.save()
  }

  return (
    <HilosAdminPage page={HilosPages.USER}>
      <div
        className="visually-hidden"
        role="status"
        aria-live="polite"
        data-id="hilos-user-standing-live"
      >
        {standingStatus}
      </div>
      <div
        className="visually-hidden"
        role="status"
        aria-live={mergeObserved ? 'off' : 'polite'}
        data-id="hilos-user-merge-status-live"
      >
        {mergeStatus}
      </div>
      <div
        className={`hilos-stack mb-2${standingStatus === null ? ' bg-body-tertiary rounded' : ''}`}
      >
        <div
          className={`${standingRowClass} invisible`}
          aria-hidden="true"
          inert
        >
          <span className="flex-grow-1 text-truncate">{mergedCopy.gone}</span>
          <span className={standingActionClass}>{mergedCopy.open}</span>
        </div>
        {mergedNotice !== null ? (
          <div className={standingRowClass} data-id="hilos-user-merged">
            <span className="flex-grow-1 text-truncate">
              {mergedNotice.userId !== null ? (
                <>
                  {mergedCopy.into} <HilosHideable value={mergedNotice.name} />{' '}
                  (#{mergedNotice.userId}).
                </>
              ) : (
                mergedCopy.gone
              )}
            </span>
            {mergedNotice.path !== null ? (
              <HilosLink
                className={standingActionClass}
                data-id="hilos-user-merged-link"
                to={mergedNotice.path}
              >
                {mergedCopy.open}
              </HilosLink>
            ) : null}
          </div>
        ) : erasingNotice !== null ? (
          <div className={standingRowClass} data-id="hilos-user-erasing">
            <span className="flex-grow-1 text-truncate">{erasingNotice}</span>
          </div>
        ) : null}
      </div>
      <HilosUserMergeSection
        status={mergeStatus}
        onView={
          generation === null ? null : () => generation.mergeWindow.open()
        }
      />
      {detail ? (
        <>
          <div className="card" data-id="hilos-user-detail">
            <div className="card-header d-flex flex-wrap align-items-center gap-2">
              <HilosAvatar
                name={isHiddenValue(detail.name) ? '' : detail.name}
                photo={photo}
                size="md"
              />
              <span className="h5 mb-0" data-id="hilos-user-name">
                <HilosHideable value={detail.name} />
              </span>
              <span className="hilos-stack d-inline-grid">
                <span className="badge invisible" aria-hidden="true">
                  {HILOS_PRESENCE_WIDEST_LABEL}
                </span>
                <span className={`badge text-bg-${presenceBadge.tone}`}>
                  {presenceBadge.label}
                </span>
              </span>
              {standingBadge !== null && (
                <span
                  className={`badge text-bg-${standingBadge.tone}`}
                  data-id="user-standing-badge"
                >
                  <i
                    className={`bi ${standingBadge.icon} me-1`}
                    aria-hidden="true"
                  />
                  {standingBadge.label}
                </span>
              )}
              <div className="d-flex flex-wrap align-items-center gap-2 ms-auto">
                {analyticsPath !== null ? (
                  <HilosLink
                    to={analyticsPath}
                    className="btn btn-outline-secondary btn-sm"
                    data-id="hilos-user-analytics-link"
                  >
                    {HILOS_USER_ANALYTICS_LINK_LABEL}
                  </HilosLink>
                ) : null}
                {offersActions ? (
                  <button
                    type="button"
                    className="btn btn-outline-primary btn-sm"
                    data-id="hilos-user-edit"
                    onClick={openEdit}
                  >
                    Edit
                  </button>
                ) : null}
              </div>
            </div>
            <div className="card-body">
              <dl className="row mb-0">
                <dt className="col-sm-3">User ID</dt>
                <dd className="col-sm-9" data-id="hilos-user-id">
                  {detail.id}
                </dd>
                <dt className="col-sm-3">{overviewCopy.timeZone}</dt>
                <dd className="col-sm-9" data-id="hilos-user-time-zone">
                  <HilosHideable value={detail.timeZone}>
                    {(value) => value ?? overviewCopy.automaticTimeZone}
                  </HilosHideable>
                </dd>
                <dt className="col-sm-3">Online sessions</dt>
                <dd className="col-sm-9" data-id="hilos-user-sessions">
                  {detail.onlineSessionCount}
                </dd>
                {detail.lastActivity ? (
                  <>
                    <dt className="col-sm-3">Last activity</dt>
                    <dd className="col-sm-9" data-id="hilos-user-last-activity">
                      {detail.lastActivity}
                    </dd>
                  </>
                ) : null}
              </dl>
            </div>
          </div>
          {lifecycleSections.map((section) => (
            <section
              key={section.key}
              className="card mt-4"
              data-id={`hilos-user-${section.key}`}
            >
              <div className="card-body">
                <h2 className="h5">{section.title}</h2>
                {section.rows.map((row) => (
                  <Fragment key={row.key}>
                    <div className="d-flex flex-wrap align-items-start gap-3 py-2">
                      <div
                        className="flex-grow-1"
                        data-id={`hilos-user-${row.key}-state`}
                      >
                        <h3 className="h6 mb-1">
                          {row.title}{' '}
                          <span className="badge text-bg-secondary">
                            {row.state ? lifecycleCopy.yes : lifecycleCopy.no}
                          </span>
                        </h3>
                        <p className="small text-body-secondary mb-0">
                          {row.hint}
                        </p>
                      </div>
                      <div className="ms-auto text-end">
                        <LoadingButton
                          className={`btn-sm ${lifecycleCopy.confirmations[row.choice].danger ? 'btn-outline-danger' : 'btn-primary'}`}
                          opensWindow
                          loading={lifecycleOpening === row.choice}
                          disabled={row.disabled}
                          aria-describedby={`hilos-user-${row.key}-reason`}
                          data-id={`hilos-user-${row.key}-open`}
                          onClick={() => void openLifecycle(row.choice)}
                        >
                          {lifecycleCopy[row.choice]}
                        </LoadingButton>
                        <div className="hilos-stack small text-body-secondary mt-1">
                          <span className="invisible" aria-hidden="true">
                            {row.reasonSpace}
                          </span>
                          <span
                            id={`hilos-user-${row.key}-reason`}
                            data-id={`hilos-user-${row.key}-reason`}
                          >
                            {row.reason}
                          </span>
                        </div>
                      </div>
                    </div>
                    {/* The freeze stands between the block and the deletion,
                    and offers nothing to press: only the person's own
                    acceptance lifts it. */}
                    {row.key === 'block' && frozenRow !== null && (
                      <div className="d-flex flex-wrap align-items-start gap-3 py-2">
                        <div
                          className="flex-grow-1"
                          data-id="hilos-user-frozen-state"
                        >
                          <h3 className="h6 mb-1">
                            {frozenRow.title}{' '}
                            <span className="badge text-bg-secondary">
                              {frozenRow.state
                                ? lifecycleCopy.yes
                                : lifecycleCopy.no}
                            </span>
                          </h3>
                          {frozenRow.hint !== null && (
                            <p className="small text-body-secondary mb-0">
                              {frozenRow.hint}
                            </p>
                          )}
                          {frozenRow.lapsed.length > 0 && (
                            <ul
                              className="list-unstyled small text-body-secondary mb-0"
                              data-id="hilos-user-frozen-lapsed"
                            >
                              {frozenRow.lapsed.map((line) => (
                                <li key={line}>{line}</li>
                              ))}
                            </ul>
                          )}
                        </div>
                      </div>
                    )}
                  </Fragment>
                ))}
              </div>
            </section>
          ))}
          {erasure !== null ? (
            <section className="card mt-4" data-id="hilos-user-erasure">
              <div className="card-body">
                <h2 className="h5">{erasureCopy.title}</h2>
                <p className="fw-medium mb-1">{erasureCopy.inProgress}</p>
                <p
                  className="small text-body-secondary"
                  data-id="hilos-user-erasure-started"
                >
                  {erasure.started}
                </p>
                {erasure.parts.length > 0 ? (
                  <>
                    <h3 className="h6">{erasureCopy.parts}</h3>
                    <ul className="list-unstyled">
                      {erasure.parts.map((part) => (
                        <li key={part.key} data-id="hilos-user-erasure-part">
                          <code>{part.participant}</code>
                          {part.account !== null ? ` · #${part.account}` : ''}
                          {' — '}
                          {part.state}
                        </li>
                      ))}
                    </ul>
                  </>
                ) : null}
                {erasure.waits.length > 0 ? (
                  <>
                    <h3 className="h6">{erasureCopy.waits}</h3>
                    <ul className="list-unstyled">
                      {erasure.waits.map((wait) => (
                        <li key={wait.key} data-id="hilos-user-erasure-wait">
                          <code>{wait.participant}</code>
                          {wait.account !== null ? ` · #${wait.account}` : ''}
                        </li>
                      ))}
                    </ul>
                  </>
                ) : null}
                {erasure.refusals.length > 0 ? (
                  <>
                    <h3 className="h6">{erasureCopy.refusals}</h3>
                    <ul className="list-unstyled mb-0">
                      {erasure.refusals.map((refusal) => (
                        <li
                          key={refusal.key}
                          data-id="hilos-user-erasure-refusal"
                        >
                          {refusal.account !== null
                            ? `#${refusal.account} · `
                            : ''}
                          {refusal.text}
                        </li>
                      ))}
                    </ul>
                  </>
                ) : null}
              </div>
            </section>
          ) : null}
          {context.accountMerge && offersActions ? (
            <section
              className="card border-danger mt-4"
              data-id="hilos-user-merge-zone"
            >
              <div className="card-body">
                <h2 className="h5">Merge another account into this one</h2>
                <p className="mb-3">
                  Its sign-in methods and messages move here; the other account
                  is closed for good.
                </p>
                <LoadingButton
                  className="btn-outline-danger"
                  opensWindow
                  loading={mergeOpening}
                  disabled={mergeDraftBlocked}
                  data-id="hilos-user-merge-open"
                  onClick={() => void openMerge()}
                >
                  Merge an account into this…
                </LoadingButton>
              </div>
            </section>
          ) : null}
          {impersonation !== null ? (
            <section className="card mt-4">
              <div className="card-body">
                <h2 className="h5">{impersonation.title}</h2>
                <div className="d-flex flex-wrap align-items-start gap-3 py-2">
                  <div className="flex-grow-1">
                    <h3 className="h6 mb-1">{impersonation.rowTitle}</h3>
                    <p className="small text-body-secondary mb-0">
                      {impersonation.hint}
                    </p>
                  </div>
                  <div className="ms-auto text-end">
                    <LoadingButton
                      className="btn-sm btn-primary"
                      opensWindow
                      loading={impersonateOpening}
                      disabled={impersonation.disabled}
                      aria-describedby="hilos-user-impersonate-reason"
                      data-id="hilos-user-impersonate-open"
                      onClick={() => void openImpersonate()}
                    >
                      {HILOS_USER_IMPERSONATION_COPY.open}
                    </LoadingButton>
                    <div className="hilos-stack small text-body-secondary mt-1">
                      <span className="invisible" aria-hidden="true">
                        {impersonation.reasonSpace}
                      </span>
                      <span
                        id="hilos-user-impersonate-reason"
                        data-id="hilos-user-impersonate-reason"
                      >
                        {impersonation.reason}
                      </span>
                    </div>
                  </div>
                </div>
              </div>
            </section>
          ) : null}
        </>
      ) : (
        <p className="text-body-secondary" data-id="hilos-user-empty">
          Loading user…
        </p>
      )}

      {lifecycleTarget !== null || lifecycleProof === 'refused' ? (
        <LifecycleDialog
          key={lifecycleAttempt.current}
          window={lifecycleWindow}
          target={lifecycleTarget}
          proof={lifecycleProof}
          stepUp={lifecycleStepUp}
          onClose={closeLifecycle}
          onConfirmStep={confirmLifecycleStep}
        />
      ) : null}

      <HilosModal
        open={impersonateTarget !== null}
        onClose={closeImpersonate}
        title={
          impersonateProof === 'skip'
            ? impersonateTarget?.section.windowTitle
            : HILOS_STEP_UP_COPY.title
        }
        initialFocus="inner"
        busy={impersonateAction.busy}
        actions={({ requestClose }) => (
          <>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={impersonateAction.busy}
              data-id="hilos-user-impersonate-cancel"
              onClick={requestClose}
            >
              {HILOS_USER_IMPERSONATION_COPY.cancel}
            </button>
            {impersonateProof === 'ask' ? (
              <LoadingButton
                className="btn-primary"
                type="submit"
                form="hilos-user-impersonate-proof"
                loading={impersonateStepUpBusy}
                data-id="hilos-user-impersonate-step-up-confirm"
              >
                {HILOS_STEP_UP_COPY.confirm}
              </LoadingButton>
            ) : impersonateProof === 'skip' ? (
              <LoadingButton
                className="btn-primary"
                loading={impersonateAction.busy}
                disabled={
                  impersonation === null ||
                  impersonation.disabled ||
                  detail?.id !== impersonateTarget?.userId
                }
                data-id="hilos-user-impersonate-confirm"
                onClick={() => void submitImpersonate()}
              >
                {HILOS_USER_IMPERSONATION_COPY.confirm}
              </LoadingButton>
            ) : null}
          </>
        )}
      >
        <div ref={impersonateBody}>
          <div className="visually-hidden" role="alert" aria-live="assertive">
            {impersonateProof === 'skip'
              ? impersonateAction.error
              : impersonateStepUpRefusal}
          </div>
          {impersonateProof !== 'skip' ? (
            <form
              id="hilos-user-impersonate-proof"
              data-id="hilos-user-impersonate-step-up"
              onSubmit={(event) => {
                event.preventDefault()
                void confirmImpersonateStep()
              }}
            >
              <HilosStepUpStep controller={impersonateStepUp.step} />
            </form>
          ) : impersonateTarget !== null ? (
            <>
              {impersonateTarget.section.paragraphs.map((paragraph) => (
                <p key={paragraph}>{paragraph}</p>
              ))}
              <div className="alert alert-secondary small py-2">
                {impersonateTarget.section.note}
              </div>
              <div data-id="hilos-user-impersonate-error">
                <HilosActionError
                  action={impersonateAction}
                  detailsTitle="Couldn't impersonate this person"
                />
              </div>
            </>
          ) : null}
        </div>
      </HilosModal>

      <HilosModal
        open={editing}
        busy={loading}
        confirmOnClose={dirty}
        onClose={closeEdit}
        header={<ConflictHeader title={editTitle} conflict={live.conflict} />}
        actions={({ requestClose }) => (
          <ConflictActions
            conflict={live.conflict}
            disableSave={!saveAvailable}
            saveLabel={saveLabel}
            onSave={submit}
            onAcceptMine={acceptMine}
            onAcceptTheirs={acceptTheirs}
            cancelButton={
              <button
                type="button"
                className="btn btn-secondary"
                disabled={loading}
                data-id="hilos-user-cancel"
                onClick={requestClose}
              >
                Cancel
              </button>
            }
            saveButton={({ disabled, onSave }) => (
              <LoadingButton
                className="btn-primary"
                loading={loading}
                disabled={disabled}
                data-id="hilos-user-save"
                onClick={onSave}
              >
                {saveLabel}
              </LoadingButton>
            )}
          />
        )}
      >
        {/* The refusal is announced from here and not from the row that shows
            it: a role arriving together with its text is not announced at all
            (accessibility.md). The region lives inside the dialog because the
            dialog is aria-modal, which hides the page under it from a screen
            reader. */}
        <div
          className="visually-hidden"
          role="alert"
          aria-live="assertive"
          data-id="hilos-user-live-assertive"
        >
          {error}
        </div>
        <HilosFormError message={error} dataId="hilos-user-rename-error" />
        <form
          onSubmit={(event) => {
            event.preventDefault()
            submit()
          }}
        >
          {draftHidden ? (
            <>
              <div className="form-label">Display name</div>
              <HilosHiddenMark />
            </>
          ) : (
            <>
              <label className="form-label" htmlFor="hilos-user-name-field">
                Display name
              </label>
              <input
                id="hilos-user-name-field"
                type="text"
                className="form-control"
                minLength={HILOS_USER_NAME_MIN}
                maxLength={HILOS_USER_NAME_MAX}
                data-id="hilos-user-name-input"
                data-autofocus
                value={draft}
                onChange={(event) => setDraft(event.target.value)}
              />
              <div className="form-text">
                Between {HILOS_USER_NAME_MIN} and {HILOS_USER_NAME_MAX}{' '}
                characters.
              </div>
            </>
          )}
          <HilosEditNotice
            kind={editNotice}
            text={editNoticeText}
            dataId="hilos-user-edit-notice"
          />
        </form>
      </HilosModal>

      <HilosModal
        open={mergeOpen || mergeObserved}
        title={
          mergeObserved
            ? mergeCopy.title
            : mergeProof !== 'skip'
              ? HILOS_STEP_UP_COPY.title
              : detail
                ? `Merge an account into ${hiddenAsWord(detail.name)}`
                : 'Merge an account'
        }
        confirmOnClose={!mergeObserved && selectedCandidateId !== null}
        busy={!mergeObserved && mergeAction.busy}
        initialFocus="inner"
        size="wide"
        onClose={closeMerge}
        actions={({ requestClose }) =>
          mergeObserved ? (
            <>
              <button
                type="button"
                className="btn btn-secondary"
                data-id="hilos-user-merge-close"
                onClick={requestClose}
              >
                {mergeWindowCopy.close}
              </button>
              {generation !== null &&
              (mergeCancelAvailable || mergeCancelPending) ? (
                <LoadingButton
                  className="btn btn-sm btn-outline-danger"
                  data-id="hilos-user-merge-operation-cancel"
                  loading={mergeCancelPending}
                  onClick={() => {
                    const handle = generation.mergeCancel.cancel()
                    if (handle) void cancelAction.current?.run(handle)
                  }}
                >
                  {HILOS_ACCOUNT_MERGE_CANCEL_COPY.cancel}
                </LoadingButton>
              ) : null}
            </>
          ) : (
            <>
              <button
                type="button"
                className="btn btn-secondary"
                disabled={mergeAction.busy}
                data-id="hilos-user-merge-cancel"
                onClick={requestClose}
              >
                Cancel
              </button>
              {mergeProof === 'ask' ? (
                <LoadingButton
                  className="btn-primary"
                  type="submit"
                  form="hilos-user-merge-proof"
                  loading={mergeStepUpBusy}
                  data-id="hilos-user-merge-step-up-confirm"
                >
                  {HILOS_STEP_UP_COPY.confirm}
                </LoadingButton>
              ) : mergeProof === 'refused' ? null : mergeStep === 1 ? (
                <button
                  type="button"
                  className="btn btn-primary"
                  disabled={selectedCandidate === null}
                  data-id="hilos-user-merge-next"
                  onClick={nextMergeStep}
                >
                  Next
                </button>
              ) : (
                <>
                  <button
                    type="button"
                    className="btn btn-secondary"
                    disabled={mergeAction.busy}
                    data-id="hilos-user-merge-back"
                    onClick={previousMergeStep}
                  >
                    Back
                  </button>
                  <LoadingButton
                    className="btn-danger"
                    loading={mergeAction.busy}
                    disabled={mergeDisabled}
                    data-id="hilos-user-merge-confirm"
                    onClick={() => void submitMerge()}
                  >
                    Merge
                  </LoadingButton>
                </>
              )}
            </>
          )
        }
      >
        <div
          ref={mergeBody}
          className="visually-hidden"
          role="alert"
          aria-live="assertive"
        >
          {mergeObserved
            ? mergeObservation?.reason
            : mergeProof === 'skip'
              ? mergeStartNotice === null
                ? mergeAction.error
                : null
              : mergeStepUpRefusal}
        </div>
        <div className="visually-hidden" role="status" aria-live="polite">
          {mergeObservationStatus || mergeStartNotice}
        </div>
        <p
          className="text-truncate"
          title={mergeObservationStatus || mergeStartNotice || ''}
        >
          {mergeObservationStatus || mergeStartNotice || (
            <span className="invisible" aria-hidden="true">
              {mergeCopy.preparing}
            </span>
          )}
        </p>
        {mergeObserved ? (
          <>
            <HilosFormError
              key={mergeObservation?.reason ?? ''}
              message={mergeObservation?.reason ?? null}
              dataId="hilos-user-merge-operation-refusal"
              detailsTitle={mergeCopy.refusalDetails}
            />
            <div data-id="hilos-user-merge-cancel-refusal">
              <MergeCancelRefusal
                key={
                  mergeAccess === 'full'
                    ? mergeObservation?.progress.operationId
                    : 'view'
                }
                ref={cancelAction}
              />
            </div>
            {mergeObservation ? (
              <>
                <dl>
                  <dt>{mergeWindowCopy.survivor}</dt>
                  <dd>
                    {mergeObservation.progress.survivorUserId !== null ? (
                      `#${mergeObservation.progress.survivorUserId}`
                    ) : (
                      <HilosHiddenMark />
                    )}
                  </dd>
                  <dt>{mergeWindowCopy.loser}</dt>
                  <dd>
                    {mergeObservation.progress.loserUserId !== null ? (
                      `#${mergeObservation.progress.loserUserId}`
                    ) : (
                      <HilosHiddenMark />
                    )}
                  </dd>
                </dl>
                {observedChoice?.passwordFate != null ? (
                  <p>
                    {
                      HILOS_ACCOUNT_MERGE_PASSWORD_COPY[
                        observedChoice.passwordFate
                      ]
                    }
                  </p>
                ) : null}
                <section>
                  <h3 className="h6">
                    {HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY.legend}
                  </h3>
                  <p>
                    {HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY.survivor}{' '}
                    {typeof observedChoice?.expectedSurvivorHasSecondFactor ===
                    'boolean' ? (
                      observedChoice.expectedSurvivorHasSecondFactor ? (
                        'Yes'
                      ) : (
                        'No'
                      )
                    ) : (
                      <HilosHiddenMark />
                    )}
                    . {HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY.loser}{' '}
                    {typeof observedChoice?.expectedLoserHasSecondFactor ===
                    'boolean' ? (
                      observedChoice.expectedLoserHasSecondFactor ? (
                        'Yes'
                      ) : (
                        'No'
                      )
                    ) : (
                      <HilosHiddenMark />
                    )}
                    .
                  </p>
                  {observedProtectionChoices.map((choice) => (
                    <div key={choice.value}>
                      <p className="mb-1">{choice.label}</p>
                      <p>{choice.consequence}</p>
                    </div>
                  ))}
                </section>
                {mergeObservation.pendingParts.length > 0 ? (
                  <section>
                    <h3 className="h6">{mergeCopy.parts}</h3>
                    <ul>
                      {mergeObservation.pendingParts.map((part) => (
                        <li key={part.key} data-id="hilos-user-merge-part">
                          {part.participant}
                          {part.account !== null ? ` · #${part.account}` : ''}
                        </li>
                      ))}
                    </ul>
                  </section>
                ) : null}
                {mergeObservation.waits.length > 0 ? (
                  <section>
                    <h3 className="h6">{mergeCopy.waits}</h3>
                    <ul>
                      {mergeObservation.waits.map((wait) => (
                        <li key={wait.key} data-id="hilos-user-merge-wait">
                          {wait.participant}
                          {wait.account !== null ? ` · #${wait.account}` : ''}
                        </li>
                      ))}
                    </ul>
                  </section>
                ) : null}
              </>
            ) : null}
          </>
        ) : (
          <>
            <HilosActionError
              action={mergeAction}
              suppressed={mergeStartNotice !== null}
              detailsTitle="Couldn't merge the accounts"
            />
            {mergeProof !== 'skip' ? (
              <form
                id="hilos-user-merge-proof"
                data-id="hilos-user-merge-step-up"
                onSubmit={(event) => {
                  event.preventDefault()
                  void confirmMergeStep()
                }}
              >
                <HilosStepUpStep controller={mergeStepUp.step} />
              </form>
            ) : mergeStep === 1 ? (
              <div role="radiogroup" aria-label="Account to merge">
                <HilosViewportTable
                  controller={mergeCandidates.controller}
                  autofocusSearch
                  cells={{
                    [HILOS_TABLE_ACTIONS_KEY]: (row) => (
                      <input
                        type="radio"
                        className="form-check-input"
                        aria-label={
                          isHiddenValue(row.name)
                            ? `Merge #${row.id}`
                            : `Merge ${row.name}`
                        }
                        data-id={`hilos-user-merge-row-${row.id}`}
                        checked={selectedCandidateId === row.id}
                        disabled={
                          row.id === currentUserId || !selectableIds.has(row.id)
                        }
                        onChange={() => chooseCandidate(row)}
                      />
                    ),
                    name: (row) => (
                      <>
                        <HilosHideable value={row.name} />{' '}
                        <span className="text-body-secondary">#{row.id}</span>
                        {row.id === currentUserId ? (
                          <span className="badge text-bg-secondary ms-2">
                            you
                          </span>
                        ) : null}
                      </>
                    ),
                    [USER_IDENTITIES_FIELD]: (row) => (
                      <HilosHideable value={row.identities}>
                        {(identities) => (
                          <ul className="list-unstyled mb-0">
                            {identities.map((identity) => (
                              <li
                                key={`${identity.type}:${identity.identifier}`}
                              >
                                <span className="fw-medium">
                                  {identityTitle(identity)}
                                </span>
                                {identity.type === 'passkey'
                                  ? null
                                  : ` · ${identity.identifier}`}
                                {identity.verified ? (
                                  <>
                                    <span aria-hidden="true"> ✓</span>
                                    <span className="visually-hidden">
                                      {' '}
                                      Verified
                                    </span>
                                  </>
                                ) : null}
                              </li>
                            ))}
                          </ul>
                        )}
                      </HilosHideable>
                    ),
                    lastActivity: (row) => row.lastActivity ?? '—',
                  }}
                />
              </div>
            ) : summaryCandidate ? (
              <>
                <p data-id="hilos-user-merge-summary">
                  <strong>
                    <HilosHideable value={summaryCandidate.name} /> (#
                    {summaryCandidate.id})
                  </strong>{' '}
                  will be merged into{' '}
                  <strong>
                    {detail ? <HilosHideable value={detail.name} /> : ''} (#
                    {detail?.id})
                  </strong>
                  .
                </p>
                <ul>
                  <li>
                    Its sign-in methods and everything it wrote move to the
                    survivor.
                  </li>
                  <li>
                    The other account is closed for good; it cannot sign in and
                    its open tabs sign out.
                  </li>
                  <li>This cannot be undone.</li>
                </ul>
                {mergeGone ? (
                  <p className="text-danger" data-id="hilos-user-merge-gone">
                    No longer available
                  </p>
                ) : null}
                <p
                  data-id="hilos-user-merge-second-factor-summary"
                  role="status"
                  aria-live="polite"
                >
                  {HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY.survivor}{' '}
                  {detail?.hasSecondFactor === true
                    ? 'Yes'
                    : detail?.hasSecondFactor === false
                      ? 'No'
                      : 'Hidden'}
                  . {HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY.loser}{' '}
                  {summaryCandidate?.hasSecondFactor === true
                    ? 'Yes'
                    : summaryCandidate?.hasSecondFactor === false
                      ? 'No'
                      : 'Hidden'}
                  .
                </p>
                {secondFactorChoices.length > 0 ? (
                  <fieldset className="mb-3">
                    <legend className="h6">
                      {HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY.legend}
                    </legend>
                    <p className="form-text">
                      {HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY.trusts}
                    </p>
                    {secondFactorChoices.map((choice) => (
                      <div className="form-check" key={choice.value}>
                        <input
                          id={`hilos-user-merge-second-factor-${choice.value}-field`}
                          className="form-check-input"
                          type="radio"
                          name="hilos-user-merge-second-factor"
                          value={choice.value}
                          checked={secondFactorFate === choice.value}
                          data-id={`hilos-user-merge-second-factor-${choice.value}`}
                          onChange={() => setSecondFactorFate(choice.value)}
                          aria-describedby={`hilos-user-merge-second-factor-${choice.value}-consequence`}
                        />
                        <label
                          className="form-check-label"
                          htmlFor={`hilos-user-merge-second-factor-${choice.value}-field`}
                        >
                          {choice.label}
                        </label>
                        <p
                          className="form-text"
                          id={`hilos-user-merge-second-factor-${choice.value}-consequence`}
                        >
                          {choice.consequence}
                        </p>
                      </div>
                    ))}
                  </fieldset>
                ) : null}
                {passwordChoiceRequired ? (
                  <fieldset className="mb-3">
                    <legend className="h6">
                      {HILOS_ACCOUNT_MERGE_PASSWORD_COPY.legend}
                    </legend>
                    {passwordChoices.map((choice) => (
                      <div className="form-check" key={choice.value}>
                        <input
                          id={`hilos-user-merge-fate-${choice.value}-field`}
                          className="form-check-input"
                          type="radio"
                          name="hilos-user-merge-password-fate"
                          value={choice.value}
                          checked={passwordFate === choice.value}
                          data-id={`hilos-user-merge-fate-${choice.value}`}
                          aria-describedby={
                            choice.removes.length > 0
                              ? `hilos-user-merge-fate-${choice.value}-removes`
                              : undefined
                          }
                          onChange={() => setPasswordFate(choice.value)}
                        />
                        <label
                          className="form-check-label"
                          htmlFor={`hilos-user-merge-fate-${choice.value}-field`}
                        >
                          {choice.label}
                        </label>
                        {choice.removes.length > 0 ? (
                          <div
                            id={`hilos-user-merge-fate-${choice.value}-removes`}
                            data-id={`hilos-user-merge-fate-${choice.value}-removes`}
                            className="form-text text-danger"
                          >
                            {choice.removes.map((removal) => (
                              <div key={removal}>{removal}</div>
                            ))}
                          </div>
                        ) : null}
                      </div>
                    ))}
                  </fieldset>
                ) : null}
              </>
            ) : null}
          </>
        )}
      </HilosModal>
    </HilosAdminPage>
  )
}

function LifecycleDialog({
  window,
  target,
  proof,
  stepUp,
  onClose,
  onConfirmStep,
}: {
  window: HilosUserLifecycleWindow
  target: HilosUserLifecycleWindowTarget | null
  proof: HilosStepUpOpenOutcome
  stepUp: HilosUserCardStepUp
  onClose: () => void
  onConfirmStep: () => Promise<void>
}) {
  const prompt = target?.prompt
  const saving = useSignal(window.saving)
  const submitAvailable = useSignal(window.submitAvailable)
  const notice = useSignal(window.notice)
  const proofBusy = useSignal(stepUp.step.busy)
  const proofRefusal = useSignal(stepUp.step.refusal)
  const action = useTrackedAction({
    isCurrent: () => target !== null && window.target.get() === target,
  })
  const body = useRef<HTMLDivElement>(null)
  useEffect(() => focusWindow(body.current), [proof])
  const lastFocused = useRef<Element | null>(null)
  useLayoutEffect(() => {
    const document = body.current?.ownerDocument
    if (!document) return
    lastFocused.current = document.activeElement
    const remember = (event: FocusEvent) => {
      // Disabling a focused control can move focus to body during rendering.
      if (
        event.target === document.body &&
        lastFocused.current?.matches(':disabled')
      )
        return
      lastFocused.current =
        event.target instanceof Element ? event.target : null
    }
    document.addEventListener('focusin', remember, true)
    return () => document.removeEventListener('focusin', remember, true)
  }, [])
  const proofAvailable = proof === 'ask' && submitAvailable
  const previousProofAvailable = useRef(proofAvailable)
  useLayoutEffect(() => {
    const wasAvailable = previousProofAvailable.current
    previousProofAvailable.current = proofAvailable
    if (proof !== 'ask' || !wasAvailable || proofAvailable) return
    const dialog = body.current?.closest<HTMLElement>('[role="dialog"]')
    const target = lastFocused.current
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
  }, [proof, proofAvailable])

  return (
    <HilosModal
      open
      onClose={onClose}
      title={proof === 'skip' ? prompt?.title : HILOS_STEP_UP_COPY.title}
      initialFocus="inner"
      busy={saving}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            data-id="hilos-user-lifecycle-cancel"
            onClick={requestClose}
          >
            {HILOS_USER_LIFECYCLE_COPY.cancel}
          </button>
          {proof === 'ask' ? (
            <LoadingButton
              className="btn-primary"
              type="submit"
              form="hilos-user-lifecycle-proof"
              loading={proofBusy}
              disabled={!submitAvailable}
              data-id="hilos-user-lifecycle-step-up-confirm"
            >
              {HILOS_STEP_UP_COPY.confirm}
            </LoadingButton>
          ) : proof === 'skip' ? (
            <LoadingButton
              className={prompt?.danger ? 'btn-danger' : 'btn-primary'}
              loading={saving}
              disabled={!submitAvailable}
              data-id="hilos-user-lifecycle-confirm"
              onClick={() => {
                if (window.target.get() === target)
                  void window.submit(action.run)
              }}
            >
              {prompt?.confirm}
            </LoadingButton>
          ) : null}
        </>
      )}
    >
      <div ref={body}>
        <div className="visually-hidden" role="alert" aria-live="assertive">
          {proof === 'skip' ? action.error : proofRefusal}
        </div>
        {proof === 'skip' ? (
          <>
            {prompt?.paragraphs.map((paragraph) => (
              <p key={paragraph}>{paragraph}</p>
            ))}
            <div data-id="hilos-user-lifecycle-error">
              <HilosActionError
                action={action}
                detailsTitle="Account change refused"
              />
            </div>
          </>
        ) : (
          <form
            id="hilos-user-lifecycle-proof"
            data-id="hilos-user-lifecycle-step-up"
            onSubmit={(event) => {
              event.preventDefault()
              void onConfirmStep()
            }}
          >
            <HilosStepUpStep
              controller={stepUp.step}
              actionsDisabled={!submitAvailable}
            />
          </form>
        )}
        <HilosEditNotice
          kind={notice?.kind ?? null}
          text={notice?.text ?? ''}
          dataId="hilos-user-lifecycle-notice"
        />
      </div>
    </HilosModal>
  )
}
