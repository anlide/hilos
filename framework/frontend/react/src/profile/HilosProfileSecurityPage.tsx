// HilosProfileSecurityPage — the profile's security page
// (HilosPages.PROFILE_SECURITY, /profile/security, HIL-494): two-step
// verification for the person signed in. The connected authenticator apps, each
// with Remove; the backup codes left of the set, with Show; Add an app; and "If
// you lose access" — the removal wait and the delayed removal itself. Every
// mutation is a modal (the modal-only editing rule), and every one but the first
// connection, the wait and the removal starts with a code from an app or a
// backup code: a stolen live session must not strip or copy the factor. The
// first connection is the protected operation "Add an authenticator app"
// (HIL-1138): its modal opens on the server's word, at the confirmation step or
// straight at the name.
// While the administrator has turned the factor off for everyone (HIL-1303) the
// page is one plate saying so — and, beside it, a removal that stands with its
// date and Cancel; it turns back and forth live with the policy. Enroll, codes
// and wait close when the section turns off; Remove app and Request removal stay.
// The section, its live copy and the actions are the core's; this view owns only
// the markup. The page is drawn from text — the mockup's node is a debt (D-113).
// Bootstrap classes only (styling-rules.md).
import { useEffect, useMemo, useRef, useState } from 'react'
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
  HILOS_STEP_UP_COPY,
  hilosReaderDisplay,
  sendProgressLine,
} from '@hilos/core/base'
import type {
  HilosBackupCodeEntry,
  HilosSecondFactorAuthenticator,
  HilosSecondFactorContext,
  HilosSecondFactorEnrollment,
  HilosSecondFactorProof,
  HilosSecondFactorRemoveTarget,
  HilosSecondFactorRemoveWindow,
  HilosSecondFactorResetRequestTarget,
  HilosSecondFactorResetRequestWindow,
} from '@hilos/core/base'

import { HilosStepUpStep } from '../auth/HilosStepUpStep.js'
import { HilosActionError } from '../HilosActionError.js'
import { HilosBackupCodes } from '../HilosBackupCodes.js'
import { HilosEditNotice } from '../HilosEditNotice.js'
import { HilosModal } from '../HilosModal.js'
import { HilosProfileHead } from './HilosProfileHead.js'
import { HilosQrCode } from '../HilosQrCode.js'
import { LoadingButton } from '../LoadingButton.js'
import { useSignal } from '../useSignal.js'
import { useTrackedAction } from '../useTrackedAction.js'

/** One day in ms — the unit of the removal wait. */
const DAY_MS = 86_400_000

/** Props for {@link HilosProfileSecurityPage}. */
export interface HilosProfileSecurityPageProps {
  /** The project context: connection, scope stores, and the action lifecycle. */
  context: HilosSecondFactorContext
}

type EnrollStep =
  | 'opening'
  | 'step-up'
  | 'refused'
  | 'name'
  | 'proof'
  | 'scan'
  | 'codes'
  | 'more'
type CodesStep = 'proof' | 'list' | 'renew' | 'new'

const ENROLL_SUBMIT: Record<EnrollStep, string> = {
  opening: 'Next',
  'step-up': HILOS_STEP_UP_COPY.confirm,
  refused: HILOS_STEP_UP_COPY.confirm,
  name: 'Next',
  proof: 'Next',
  scan: 'Connect',
  codes: 'Done',
  more: 'Connect another',
}

const CODES_SUBMIT: Record<CodesStep, string> = {
  proof: 'Show',
  list: 'Issue new codes',
  renew: 'Issue',
  new: 'Done',
}

/**
 * Put focus on the field of the step a modal has just moved to, or on the
 * dialog when the step has none: the field that held it is gone, and the modal
 * places focus only when it opens.
 *
 * @param form The modal's form, drawn at the new step.
 */
function focusStep(form: HTMLFormElement | null): void {
  const dialog = form?.closest<HTMLElement>('[role="dialog"]')
  if (dialog) {
    focusInitial(dialog)
  }
}

/** Props for {@link ProofField}. */
interface ProofFieldProps {
  code: string
  backup: boolean
  checkboxId: string
  onCode: (code: string) => void
  onBackup: (backup: boolean) => void
}

/**
 * The code a modal starts with, and whether it is a backup code.
 *
 * @param props The field's value and its setters.
 * @param props.code The code as typed.
 * @param props.backup Whether it is a backup code.
 * @param props.checkboxId The id of the checkbox, unique per modal.
 * @param props.onCode Called with the code as typed.
 * @param props.onBackup Called with the checkbox.
 */
function ProofField({
  code,
  backup,
  checkboxId,
  onCode,
  onBackup,
}: ProofFieldProps) {
  return (
    <>
      <input
        type="text"
        className="form-control mb-2"
        autoComplete="one-time-code"
        aria-label="Code"
        data-id="profile-2fa-proof"
        data-autofocus
        value={code}
        onChange={(event) => onCode(event.target.value)}
      />
      <div className="form-check">
        <input
          id={checkboxId}
          className="form-check-input"
          type="checkbox"
          checked={backup}
          onChange={(event) => onBackup(event.target.checked)}
        />
        <label className="form-check-label small" htmlFor={checkboxId}>
          This is a backup code
        </label>
      </div>
    </>
  )
}

/**
 * The profile's security page.
 *
 * @param props The project's second-factor context.
 */
export function HilosProfileSecurityPage({
  context,
}: HilosProfileSecurityPageProps) {
  useSignal(hilosReaderDisplay)
  const { connection, scopes, actions: lifecycle } = context
  const store = useMemo(
    () =>
      createHilosSecondFactorStore({ connection, scopes, actions: lifecycle }),
    [connection, scopes, lifecycle],
  )
  const actions = useMemo(
    () => createHilosSecondFactorActions({ actions: lifecycle }),
    [lifecycle],
  )
  const removeWindow = useMemo(
    () =>
      createHilosSecondFactorRemoveWindow(
        { actions: lifecycle, scopes },
        store,
      ),
    [lifecycle, scopes, store],
  )
  const resetWindow = useMemo(
    () =>
      createHilosSecondFactorResetRequestWindow(
        { actions: lifecycle, scopes },
        store,
      ),
    [lifecycle, scopes, store],
  )
  useEffect(() => {
    store.start()

    return () => store.dispose()
  }, [store])
  useEffect(() => {
    removeWindow.start()
    return () => removeWindow.dispose()
  }, [removeWindow])
  useEffect(() => {
    resetWindow.start()
    return () => resetWindow.dispose()
  }, [resetWindow])

  const state = useSignal(store.state)
  const view = useSignal(store.view)
  const removeOpen = useSignal(removeWindow.openState)
  const removeTarget = useSignal(removeWindow.target)
  const resetOpen = useSignal(resetWindow.openState)
  const resetTarget = useSignal(resetWindow.target)
  const apps = state?.authenticators ?? []
  const factorOn = apps.length > 0
  const removalLocked = (state?.required ?? false) && apps.length === 1

  // The proof a modal starts with.
  const [proofCode, setProofCode] = useState('')
  const [proofBackup, setProofBackup] = useState(false)
  const resetProof = (): void => {
    setProofCode('')
    setProofBackup(false)
  }
  const proof = (): HilosSecondFactorProof => ({
    code: proofCode.trim(),
    backupCode: proofBackup,
  })

  // Connect an app.
  const enrollStepUp = useMemo(
    () =>
      createHilosStepUpStep(createHilosStepUpActions(context.actions), () => {
        if (enrollStepRef.current === 'step-up') {
          enrollStepRef.current = 'name'
          setEnrollStep('name')
        }
      }),
    [context],
  )
  const enrollStepUpOpening = useSignal(enrollStepUp.opening)
  const enrollStepUpRefusal = useSignal(enrollStepUp.refusal)
  const enrollStepUpSendProgress = useSignal(enrollStepUp.sendProgress)
  const enrollStepUpBusy = useSignal(enrollStepUp.busy)
  const [enrollOpen, setEnrollOpen] = useState(false)
  const [enrollStep, setEnrollStep] = useState<EnrollStep>('name')
  // What the window's calm region says: the confirmation's send line, to the
  // address its block names, while it stands in front of the steps and only
  // when it sent a code. The app's own code is typed, not sent: every other step
  // says nothing. The block only shows it (accessibility.md, "Live regions").
  const enrollSendVoice =
    enrollOpen &&
    enrollStep === 'step-up' &&
    (enrollStepUpOpening?.method === 'email_code' ||
      enrollStepUpOpening?.method === 'sms_code')
      ? (sendProgressLine(
          enrollStepUpSendProgress,
          enrollStepUpOpening.destination ?? '',
        )?.text ?? '')
      : ''
  // The step as the async opening sees it, past the render it was set in.
  const enrollStepRef = useRef<EnrollStep>('name')
  function moveEnroll(next: EnrollStep): void {
    enrollStepRef.current = next
    setEnrollStep(next)
  }
  const [enrollLabel, setEnrollLabel] = useState('')
  const [enrollCode, setEnrollCode] = useState('')
  const [enrollment, setEnrollment] =
    useState<HilosSecondFactorEnrollment | null>(null)
  const [issuedCodes, setIssuedCodes] = useState<readonly string[]>([])
  const [issuedSaved, setIssuedSaved] = useState(false)
  const enrollAction = useTrackedAction()
  const enrollForm = useRef<HTMLFormElement>(null)
  useEffect(() => focusStep(enrollForm.current), [enrollStep])

  /**
   * Ask the server whether connecting an app needs a confirmation, and open the
   * modal on its answer: at the confirmation step, at the name, or on a
   * refusal. A second click while the answer is out sends nothing.
   */
  async function openEnroll(): Promise<void> {
    if (enrollStepRef.current === 'opening') {
      return
    }
    enrollAction.clearError()
    resetProof()
    setEnrollLabel('')
    setEnrollCode('')
    setEnrollment(null)
    setIssuedCodes([])
    setIssuedSaved(false)
    // Assigned here rather than through moveEnroll: the early return above
    // narrowed the ref for the compiler, and only an assignment it can see
    // widens it back for the check after the await.
    enrollStepRef.current = 'opening'
    setEnrollStep('opening')
    const verdict = await enrollStepUp.open(ADD_AUTHENTICATOR_APP_OPERATION)
    if (enrollStepRef.current !== 'opening') {
      return
    }
    moveEnroll(
      verdict === 'skip' ? 'name' : verdict === 'ask' ? 'step-up' : 'refused',
    )
    setEnrollOpen(true)
  }

  /** A modal closed while its opening is out drops the answer when it comes. */
  function closeEnroll(): void {
    setEnrollOpen(false)
    if (enrollStepRef.current === 'opening') {
      moveEnroll('name')
    }
  }

  /** Send the confirmation step's proof; the name follows a success. */
  async function confirmEnrollStepUp(): Promise<void> {
    if ((await enrollStepUp.confirm()) && enrollStepRef.current === 'step-up') {
      moveEnroll('name')
    }
  }

  async function enrollSubmit(): Promise<void> {
    // Enter submits the form past the button, so what holds the button holds
    // here too: a flight in progress, which only blocks it, and the step's own
    // verdict, which disables it.
    if (enrollSubmitBusy || enrollSubmitDisabled) {
      return
    }
    if (enrollStep === 'step-up') {
      await confirmEnrollStepUp()

      return
    }
    if (enrollStep === 'name' && factorOn) {
      setEnrollStep('proof')

      return
    }
    if (enrollStep === 'name' || enrollStep === 'proof') {
      const handle = actions.enrollStart(factorOn ? proof() : null)
      if (await enrollAction.run(handle)) {
        setEnrollment((await handle.done).reply ?? null)
        setEnrollStep('scan')
      }

      return
    }
    if (enrollStep === 'scan' && enrollment !== null) {
      const handle = actions.enrollConfirm(
        enrollment.authenticatorId,
        enrollCode.trim(),
        enrollLabel.trim(),
      )
      if (await enrollAction.run(handle)) {
        const codes = (await handle.done).reply?.backupCodes
        if (codes !== undefined) {
          setIssuedCodes(codes)
          setEnrollStep('codes')
        } else {
          setEnrollStep('more')
        }
      }

      return
    }
    if (enrollStep === 'codes') {
      setEnrollStep('more')

      return
    }
    await openEnroll()
  }

  // The submit's own flight: the step's action, the confirmation, or the
  // opening after Connect another. It blocks the button at once and keeps its
  // look until the spinner comes; it is no reason to disable it.
  const enrollSubmitBusy =
    enrollAction.busy || enrollStepUpBusy || enrollStep === 'opening'
  const enrollSubmitDisabled =
    enrollStep === 'refused' ||
    (enrollStep === 'proof' && proofCode.trim() === '') ||
    (enrollStep === 'scan' && enrollCode.trim() === '') ||
    (enrollStep === 'codes' && !issuedSaved)

  // Show the backup codes, and issue a new set.
  const [codesOpen, setCodesOpen] = useState(false)
  const [codesStep, setCodesStep] = useState<CodesStep>('proof')
  const [listedCodes, setListedCodes] = useState<
    readonly HilosBackupCodeEntry[]
  >([])
  const [renewedCodes, setRenewedCodes] = useState<readonly string[]>([])
  const [renewedSaved, setRenewedSaved] = useState(false)
  const codesAction = useTrackedAction()
  const codesForm = useRef<HTMLFormElement>(null)
  useEffect(() => focusStep(codesForm.current), [codesStep])

  function openCodes(): void {
    codesAction.clearError()
    resetProof()
    setListedCodes([])
    setRenewedCodes([])
    setRenewedSaved(false)
    setCodesStep('proof')
    setCodesOpen(true)
  }

  async function codesSubmit(): Promise<void> {
    if (codesAction.busy || codesDisabled) {
      return
    }
    if (codesStep === 'list') {
      // A new set asks for the NEXT code: the one that opened the list is spent.
      resetProof()
      codesAction.clearError()
      setCodesStep('renew')

      return
    }
    if (codesStep === 'new') {
      setCodesOpen(false)

      return
    }
    if (codesStep === 'proof') {
      const handle = actions.showCodes(proof())
      if (await codesAction.run(handle)) {
        setListedCodes((await handle.done).reply?.codes ?? [])
        setCodesStep('list')
      }

      return
    }
    const handle = actions.renewCodes(proof())
    if (await codesAction.run(handle)) {
      setRenewedCodes((await handle.done).reply?.backupCodes ?? [])
      setCodesStep('new')
    }
  }

  const codesDisabled =
    codesStep === 'new'
      ? !renewedSaved
      : codesStep !== 'list' && proofCode.trim() === ''

  // Remove an app.
  function openRemove(app: HilosSecondFactorAuthenticator): void {
    if (!removeWindow.open(app.id)) return
    resetProof()
  }

  // The removal wait.
  const [waitOpen, setWaitOpen] = useState(false)
  const [waitDays, setWaitDays] = useState('')
  const waitAction = useTrackedAction()
  const currentWait = state?.resetWait.pendingDays ?? state?.resetWait.days ?? 0
  const waitChosen = Number.parseInt(waitDays, 10)
  // A shorter wait waits out the wait in force first; the modal names that day.
  const waitTakesEffect =
    state !== null &&
    !Number.isNaN(waitChosen) &&
    waitChosen < state.resetWait.days
      ? Date.now() + state.resetWait.days * DAY_MS
      : null

  function openWait(): void {
    waitAction.clearError()
    setWaitDays(String(currentWait))
    setWaitOpen(true)
  }

  const waitDisabled = Number.isNaN(waitChosen) || waitChosen === currentWait

  async function waitSubmit(): Promise<void> {
    if (waitAction.busy || waitDisabled) {
      return
    }
    if (await waitAction.run(actions.setResetWait(waitChosen))) {
      setWaitOpen(false)
    }
  }

  // The delayed removal.
  const resetCancelAction = useTrackedAction()

  // Turn-off closes enrollment, backup codes and the wait editor.
  useEffect(() => {
    if (view !== 'turnedOff') {
      return
    }
    if (enrollStepRef.current === 'opening') {
      enrollStepRef.current = 'name'
      setEnrollStep('name')
    }
    setEnrollOpen(false)
    setCodesOpen(false)
    setWaitOpen(false)
  }, [view])

  return (
    <section data-id="profile-security">
      <HilosProfileHead context={context} />

      {state === null ? (
        <div className="text-body-secondary" role="status">
          Loading…
        </div>
      ) : (
        <>
          {view === 'turnedOff' ? (
            <div
              className="alert alert-secondary"
              data-id="hilos-2fa-turned-off"
            >
              Your administrator turned two-step verification off.
              {factorOn
                ? ' Your apps and backup codes are kept and will work again when it is turned back on.'
                : null}
            </div>
          ) : (
            <>
              <h2 className="h6 text-uppercase text-body-secondary mb-2">
                Two-step verification
              </h2>
              {state.required ? (
                <p className="small mb-2" data-id="profile-2fa-required">
                  Your administrator requires two-step verification.
                </p>
              ) : null}
              {factorOn ? (
                <ul className="list-group mb-3" data-id="profile-2fa-apps">
                  {apps.map((app) => (
                    <li
                      key={app.id}
                      className="list-group-item d-flex align-items-center gap-3"
                      data-id={`profile-2fa-app-${app.id}`}
                    >
                      <i
                        className="bi bi-phone-vibrate fs-5"
                        aria-hidden="true"
                      />
                      <div className="flex-grow-1">
                        <div className="fw-semibold">{app.label}</div>
                        <div className="small text-body-secondary">
                          Connected {formatCalendarDate(app.createdAt)}
                        </div>
                        {removalLocked ? (
                          <div
                            className="small text-body-secondary"
                            data-id="profile-2fa-remove-locked"
                          >
                            Your administrator requires two-step verification,
                            so the last app stays.
                          </div>
                        ) : null}
                      </div>
                      <button
                        type="button"
                        className="btn btn-sm btn-outline-danger"
                        disabled={removalLocked}
                        data-id={`profile-2fa-remove-${app.id}`}
                        onClick={() => openRemove(app)}
                      >
                        Remove
                      </button>
                    </li>
                  ))}
                  <li className="list-group-item d-flex align-items-center gap-3">
                    <i className="bi bi-key fs-5" aria-hidden="true" />
                    <div className="flex-grow-1">
                      <div className="fw-semibold">Backup codes</div>
                      <div
                        className="small text-body-secondary"
                        data-id="profile-2fa-codes-left"
                      >
                        {state.backupCodesLeft} of {state.backupCodesTotal} left
                      </div>
                    </div>
                    <button
                      type="button"
                      className="btn btn-sm btn-outline-secondary"
                      data-id="profile-2fa-codes-show"
                      onClick={openCodes}
                    >
                      Show
                    </button>
                  </li>
                </ul>
              ) : (
                <p
                  className="small text-body-secondary mb-3"
                  data-id="profile-2fa-off"
                >
                  Two-step verification is off. Connect an authenticator app to
                  turn it on.
                </p>
              )}
              <LoadingButton
                className="btn-sm btn-outline-primary mb-4"
                loading={enrollStep === 'opening'}
                data-id="profile-2fa-add"
                onClick={() => void openEnroll()}
              >
                <i className="bi bi-plus-lg me-1" aria-hidden="true" />
                Add an authenticator app
              </LoadingButton>

              <h2 className="h6 text-uppercase text-body-secondary mb-2">
                If you lose access
              </h2>
              <ul className="list-group mb-3">
                <li className="list-group-item d-flex align-items-center gap-3">
                  <i
                    className="bi bi-hourglass-split fs-5"
                    aria-hidden="true"
                  />
                  <div className="flex-grow-1">
                    <div className="fw-semibold">Wait before removal</div>
                    <div
                      className="small text-body-secondary"
                      data-id="profile-2fa-wait"
                    >
                      {state.resetWait.days} days
                      {state.resetWait.pendingDays !== null
                        ? ` · ${state.resetWait.pendingDays} days from ${formatCalendarDate(state.resetWait.pendingFrom ?? Date.now())}`
                        : null}
                    </div>
                  </div>
                  <button
                    type="button"
                    className="btn btn-sm btn-outline-secondary"
                    data-id="profile-2fa-wait-edit"
                    onClick={openWait}
                  >
                    Change
                  </button>
                </li>
              </ul>
            </>
          )}
          {state.reset !== null ? (
            <div
              className="alert alert-warning d-flex align-items-center gap-3"
              data-id="profile-2fa-reset-pending"
            >
              <span className="flex-grow-1">
                Two-step verification will be removed on{' '}
                <strong>{formatCalendarDate(state.reset.effectiveAt)}</strong>.
              </span>
              <LoadingButton
                className="btn-sm btn-outline-secondary"
                loading={resetCancelAction.busy}
                data-id="profile-2fa-reset-cancel"
                onClick={() =>
                  void resetCancelAction.run(actions.cancelReset())
                }
              >
                Cancel
              </LoadingButton>
            </div>
          ) : factorOn && view === 'full' ? (
            <button
              type="button"
              className="btn btn-sm btn-outline-danger mb-3"
              data-id="profile-2fa-reset-request"
              onClick={() => resetWindow.open()}
            >
              Request removal
            </button>
          ) : null}
          <HilosActionError
            action={resetCancelAction}
            detailsTitle="Couldn't cancel the removal"
          />
          {view === 'full' ? (
            <p className="small text-body-secondary mb-0">
              While a removal waits, every channel you have is told about it,
              and any of those messages stops it. A longer wait makes the
              account harder to take — and makes you wait longer if your phone
              is really gone. A shorter wait takes effect only after the wait in
              force.
            </p>
          ) : null}
        </>
      )}

      <HilosModal
        open={enrollOpen}
        busy={enrollSubmitBusy}
        title={
          enrollStep === 'step-up' || enrollStep === 'refused'
            ? HILOS_STEP_UP_COPY.title
            : 'Add an authenticator app'
        }
        confirmOnClose={enrollStep === 'codes' && !issuedSaved}
        confirmTitle="Close before saving the codes?"
        confirmMessage="You have not marked these codes as saved. You can still show them later with a code from your app."
        confirmOkText="Close"
        confirmCancelText="Back to the codes"
        onClose={closeEnroll}
        actions={({ requestClose }) => (
          <>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={enrollSubmitBusy}
              onClick={requestClose}
            >
              {enrollStep === 'more' ? 'Not now' : 'Cancel'}
            </button>
            {enrollStep !== 'refused' ? (
              <LoadingButton
                className="btn-primary"
                loading={enrollSubmitBusy}
                disabled={enrollSubmitDisabled}
                data-id="profile-2fa-enroll-submit"
                onClick={() => void enrollSubmit()}
              >
                {ENROLL_SUBMIT[enrollStep]}
              </LoadingButton>
            ) : null}
          </>
        )}
      >
        <div
          className="visually-hidden"
          role="alert"
          aria-live="assertive"
          aria-atomic="true"
          data-id="profile-2fa-enroll-live"
        >
          {enrollStepUpRefusal}
        </div>
        <div
          className="visually-hidden"
          role="status"
          aria-live="polite"
          data-id="profile-2fa-enroll-live-polite"
        >
          {enrollSendVoice}
        </div>
        <HilosActionError
          action={enrollAction}
          detailsTitle="Couldn't add the authenticator app"
        />
        <form
          ref={enrollForm}
          data-id="profile-2fa-enroll"
          onSubmit={(event) => {
            event.preventDefault()
            void enrollSubmit()
          }}
        >
          {enrollStep === 'step-up' || enrollStep === 'refused' ? (
            <HilosStepUpStep controller={enrollStepUp} />
          ) : enrollStep === 'name' ? (
            <>
              <label className="form-label" htmlFor="profile-2fa-enroll-label">
                Name of this app
              </label>
              <input
                id="profile-2fa-enroll-label"
                type="text"
                className="form-control"
                maxLength={64}
                placeholder="Authenticator app"
                data-id="profile-2fa-enroll-label"
                data-autofocus
                value={enrollLabel}
                onChange={(event) => setEnrollLabel(event.target.value)}
              />
            </>
          ) : enrollStep === 'proof' ? (
            <>
              <p className="small">
                Enter a code from an app you already connected, or a backup
                code.
              </p>
              <ProofField
                code={proofCode}
                backup={proofBackup}
                checkboxId="profile-2fa-enroll-backup"
                onCode={setProofCode}
                onBackup={setProofBackup}
              />
            </>
          ) : enrollStep === 'scan' && enrollment !== null ? (
            <>
              <p className="small">
                Scan this code with your authenticator app, then enter the code
                the app shows.
              </p>
              <HilosQrCode
                text={enrollment.otpauthUri}
                label="QR code for your authenticator app"
                className="mb-2"
              />
              <p
                className="font-monospace small text-center text-break"
                data-id="profile-2fa-enroll-secret"
              >
                {enrollment.secret}
              </p>
              <input
                type="text"
                inputMode="numeric"
                className="form-control"
                autoComplete="one-time-code"
                aria-label="Code"
                data-id="profile-2fa-enroll-code"
                data-autofocus
                value={enrollCode}
                onChange={(event) => setEnrollCode(event.target.value)}
              />
            </>
          ) : enrollStep === 'codes' ? (
            <>
              <p className="small">
                Keep these codes somewhere safe. Each one signs you in once if
                you lose your authenticator app.
              </p>
              <HilosBackupCodes
                codes={issuedCodes}
                saved={issuedSaved}
                onSavedChange={setIssuedSaved}
              />
            </>
          ) : enrollStep === 'more' ? (
            <p className="small mb-0" data-id="profile-2fa-enroll-more">
              The app is connected. A second app is the quickest way back in if
              you lose this one — connect another now?
            </p>
          ) : null}
        </form>
      </HilosModal>

      <HilosModal
        open={codesOpen}
        busy={codesAction.busy}
        title="Backup codes"
        confirmOnClose={codesStep === 'new' && !renewedSaved}
        confirmTitle="Close before saving the codes?"
        confirmMessage="You have not marked the new codes as saved, and the old ones no longer work. You can still show them later with a code from your app."
        confirmOkText="Close"
        confirmCancelText="Back to the codes"
        initialFocus="inner"
        onClose={() => setCodesOpen(false)}
        actions={({ requestClose }) => (
          <>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={codesAction.busy}
              onClick={requestClose}
            >
              Close
            </button>
            <LoadingButton
              className="btn-primary"
              loading={codesAction.busy}
              disabled={codesDisabled}
              data-id="profile-2fa-codes-submit"
              onClick={() => void codesSubmit()}
            >
              {CODES_SUBMIT[codesStep]}
            </LoadingButton>
          </>
        )}
      >
        <HilosActionError
          action={codesAction}
          detailsTitle={
            codesStep === 'renew'
              ? "Couldn't create new backup codes"
              : "Couldn't show the backup codes"
          }
        />
        <form
          ref={codesForm}
          data-id="profile-2fa-codes"
          onSubmit={(event) => {
            event.preventDefault()
            void codesSubmit()
          }}
        >
          {codesStep === 'proof' || codesStep === 'renew' ? (
            <>
              <p className="small">
                {codesStep === 'renew'
                  ? 'Enter the next code from your app, or a backup code. The old codes stop working.'
                  : 'Enter a code from your app, or a backup code.'}
              </p>
              <ProofField
                code={proofCode}
                backup={proofBackup}
                checkboxId="profile-2fa-codes-backup"
                onCode={setProofCode}
                onBackup={setProofBackup}
              />
            </>
          ) : codesStep === 'list' ? (
            <ul
              className="list-unstyled row row-cols-2 g-2 font-monospace mb-0"
              data-id="profile-2fa-codes-list"
            >
              {listedCodes.map((entry) => (
                <li key={entry.code} className="col text-center">
                  <span
                    className={`d-block border rounded py-1${entry.used ? ' text-decoration-line-through text-body-secondary' : ''}`}
                  >
                    {entry.code}
                    {entry.used ? (
                      <span className="visually-hidden"> (used)</span>
                    ) : null}
                  </span>
                </li>
              ))}
            </ul>
          ) : (
            <HilosBackupCodes
              codes={renewedCodes}
              saved={renewedSaved}
              onSavedChange={setRenewedSaved}
            />
          )}
        </form>
      </HilosModal>

      {removeOpen && removeTarget !== null ? (
        <SecondFactorRemoveDialog
          key={removeTarget.id}
          window={removeWindow}
          target={removeTarget}
          proofCode={proofCode}
          proofBackup={proofBackup}
          onCode={setProofCode}
          onBackup={setProofBackup}
          proof={proof}
        />
      ) : null}

      <HilosModal
        open={waitOpen}
        busy={waitAction.busy}
        title="Wait before removal"
        onClose={() => setWaitOpen(false)}
        actions={({ requestClose }) => (
          <>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={waitAction.busy}
              onClick={requestClose}
            >
              Cancel
            </button>
            <LoadingButton
              className="btn-primary"
              loading={waitAction.busy}
              disabled={waitDisabled}
              data-id="profile-2fa-wait-save"
              onClick={() => void waitSubmit()}
            >
              Save
            </LoadingButton>
          </>
        )}
      >
        <HilosActionError
          action={waitAction}
          detailsTitle="Couldn't change the wait"
        />
        <form
          data-id="profile-2fa-wait-form"
          onSubmit={(event) => {
            event.preventDefault()
            void waitSubmit()
          }}
        >
          <label className="form-label" htmlFor="profile-2fa-wait-days">
            Days
          </label>
          <input
            id="profile-2fa-wait-days"
            type="number"
            inputMode="numeric"
            className="form-control"
            min={state?.resetWait.minDays}
            max={state?.resetWait.maxDays}
            data-id="profile-2fa-wait-days"
            data-autofocus
            value={waitDays}
            onChange={(event) => setWaitDays(event.target.value)}
          />
          <p className="form-text mb-0">
            From {state?.resetWait.minDays} to {state?.resetWait.maxDays} days.
            {waitTakesEffect !== null
              ? ` A shorter wait takes effect on ${formatCalendarDate(waitTakesEffect)}.`
              : null}
          </p>
        </form>
      </HilosModal>

      {resetOpen && resetTarget !== null ? (
        <SecondFactorResetRequestDialog
          key={resetTarget.openedAt}
          window={resetWindow}
          target={resetTarget}
        />
      ) : null}
    </section>
  )
}

function SecondFactorRemoveDialog({
  window,
  target,
  proofCode,
  proofBackup,
  onCode,
  onBackup,
  proof,
}: {
  window: HilosSecondFactorRemoveWindow
  target: HilosSecondFactorRemoveTarget
  proofCode: string
  proofBackup: boolean
  onCode: (code: string) => void
  onBackup: (backup: boolean) => void
  proof: () => HilosSecondFactorProof
}) {
  const saving = useSignal(window.saving)
  const submitAvailable = useSignal(window.submitAvailable)
  const notice = useSignal(window.notice)
  const action = useTrackedAction({
    isCurrent: () => window.target.get() === target,
  })

  function submit(): void {
    const sentProof = proof()
    if (!submitAvailable || sentProof.code === '') return
    void window.submit(sentProof, action.run)
  }

  return (
    <HilosModal
      open
      busy={saving}
      title={`Remove ${target.label}`}
      initialFocus="inner"
      onClose={window.close}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            className="btn-danger"
            loading={saving}
            disabled={!submitAvailable || proofCode.trim() === ''}
            data-id="profile-2fa-remove-submit"
            onClick={submit}
          >
            Remove
          </LoadingButton>
        </>
      )}
    >
      <HilosActionError
        action={action}
        detailsTitle="Couldn't remove the app"
      />
      <HilosEditNotice
        kind={notice?.kind ?? null}
        text={notice?.text ?? ''}
        dataId="profile-2fa-remove-notice"
      />
      <form
        data-id="profile-2fa-remove"
        onSubmit={(event) => {
          event.preventDefault()
          submit()
        }}
      >
        {target.removingLast ? (
          <p className="small" data-id="profile-2fa-remove-last">
            This is your last app: two-step verification turns off, your backup
            codes and trusted devices stop working, and a removal that waits is
            dropped.
          </p>
        ) : null}
        <p className="small">Enter a code from your app, or a backup code.</p>
        <ProofField
          code={proofCode}
          backup={proofBackup}
          checkboxId="profile-2fa-remove-backup"
          onCode={onCode}
          onBackup={onBackup}
        />
      </form>
    </HilosModal>
  )
}

function SecondFactorResetRequestDialog({
  window,
  target,
}: {
  window: HilosSecondFactorResetRequestWindow
  target: HilosSecondFactorResetRequestTarget
}) {
  const saving = useSignal(window.saving)
  const submitAvailable = useSignal(window.submitAvailable)
  const notice = useSignal(window.notice)
  const action = useTrackedAction({
    isCurrent: () => window.target.get() === target,
  })

  return (
    <HilosModal
      open
      busy={saving}
      title="Request removal"
      initialFocus="dialog"
      onClose={window.close}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            className="btn-danger"
            loading={saving}
            disabled={!submitAvailable}
            data-id="profile-2fa-reset-submit"
            onClick={() => void window.submit(action.run)}
          >
            Request removal
          </LoadingButton>
        </>
      )}
    >
      <HilosActionError
        action={action}
        detailsTitle="Couldn't request the removal"
      />
      <HilosEditNotice
        kind={notice?.kind ?? null}
        text={notice?.text ?? ''}
        dataId="profile-2fa-reset-notice"
      />
      <p className="small" data-id="profile-2fa-reset-date">
        Two-step verification will be removed on{' '}
        <strong>
          {formatCalendarDate(target.openedAt + target.waitDays * DAY_MS)}
        </strong>
        .
      </p>
      <p className="small mb-0">
        We tell you at once and then every day, on every channel you have —
        email, text message, push and the bell in the app — and each message
        lets you cancel.
      </p>
    </HilosModal>
  )
}
