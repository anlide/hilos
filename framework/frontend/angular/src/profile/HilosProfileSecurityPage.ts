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
// date and Cancel; it turns back and forth live with the policy, and a window
// open when it turns off closes.
// The section, its live copy and the actions are the core's; this view owns only
// the markup. The page is drawn from text — the mockup's node is a debt (D-113).
// Bootstrap classes only (styling-rules.md).
import { NgTemplateOutlet } from '@angular/common'
import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  afterRenderEffect,
  computed,
  effect,
  input,
  signal,
  untracked,
  viewChild,
} from '@angular/core'
import {
  ADD_AUTHENTICATOR_APP_OPERATION,
  createHilosSecondFactorRemoveWindow,
  createHilosSecondFactorResetRequestWindow,
  createHilosSecondFactorActions,
  createHilosSecondFactorStore,
  createHilosStepUpActions,
  createHilosStepUpStep,
  focusInitial,
  formatCalendarDate,
  hilosReaderDisplay,
  HILOS_STEP_UP_COPY,
  sendProgressLine,
  subscribeSignal,
} from '@hilos/core/base'
import type {
  CodeSendProgress,
  HilosBackupCodeEntry,
  HilosSecondFactorAuthenticator,
  HilosSecondFactorContext,
  HilosSecondFactorEnrollment,
  HilosSecondFactorProof,
  HilosSecondFactorRemoveTarget,
  HilosSecondFactorRemoveWindow,
  HilosSecondFactorResetRequestTarget,
  HilosSecondFactorResetRequestWindow,
  HilosSecondFactorState,
  HilosSecondFactorView,
  HilosStepUpOpening,
} from '@hilos/core/base'

import { HilosStepUpStep } from '../auth/HilosStepUpStep.js'
import { HilosActionError } from '../HilosActionError.js'
import { HilosEditNotice } from '../HilosEditNotice.js'
import { HilosBackupCodes } from '../HilosBackupCodes.js'
import { HilosModal } from '../HilosModal.js'
import { HilosProfileHead } from './HilosProfileHead.js'
import { HilosQrCode } from '../HilosQrCode.js'
import { LoadingButton } from '../LoadingButton.js'
import { createHilosTrackedAction } from '../hilosTrackedAction.js'
import { hilosSignal, mirrorHilosSignal } from '../hilosSignal.js'

/** One day in ms — the unit of the removal wait. */
const DAY_MS = 86_400_000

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
function focusStep(form: HTMLFormElement | undefined): void {
  const dialog = form?.closest<HTMLElement>('[role="dialog"]')
  if (dialog) {
    focusInitial(dialog)
  }
}

/** The profile's security page. */
@Component({
  selector: 'hilos-profile-security-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosActionError,
    HilosEditNotice,
    HilosBackupCodes,
    HilosModal,
    HilosProfileHead,
    HilosQrCode,
    HilosStepUpStep,
    LoadingButton,
    NgTemplateOutlet,
  ],
  template: `
    <ng-template #proofField let-checkboxId="checkboxId">
      <input
        type="text"
        class="form-control mb-2"
        autocomplete="one-time-code"
        aria-label="Code"
        data-id="profile-2fa-proof"
        data-autofocus
        [value]="proofCode()"
        (input)="proofCode.set(valueOf($event))"
      />
      <div class="form-check">
        <input
          [id]="checkboxId"
          class="form-check-input"
          type="checkbox"
          [checked]="proofBackup()"
          (change)="proofBackup.set(checkedOf($event))"
        />
        <label class="form-check-label small" [attr.for]="checkboxId">
          This is a backup code
        </label>
      </div>
    </ng-template>

    <section data-id="profile-security">
      <hilos-profile-head [context]="context()" />

      @if (state(); as section) {
        @if (view() === 'turnedOff') {
          <div class="alert alert-secondary" data-id="hilos-2fa-turned-off">
            Your administrator turned two-step verification off.{{
              factorOn()
                ? ' Your apps and backup codes are kept and will work again when it is turned back on.'
                : ''
            }}
          </div>
        } @else {
          <h2 class="h6 text-uppercase text-body-secondary mb-2">
            Two-step verification
          </h2>
          @if (section.required) {
            <p class="small mb-2" data-id="profile-2fa-required">
              Your administrator requires two-step verification.
            </p>
          }
          @if (factorOn()) {
            <ul class="list-group mb-3" data-id="profile-2fa-apps">
              @for (app of section.authenticators; track app.id) {
                <li
                  class="list-group-item d-flex align-items-center gap-3"
                  [attr.data-id]="'profile-2fa-app-' + app.id"
                >
                  <i class="bi bi-phone-vibrate fs-5" aria-hidden="true"></i>
                  <div class="flex-grow-1">
                    <div class="fw-semibold">{{ app.label }}</div>
                    <div class="small text-body-secondary">
                      Connected {{ day(app.createdAt) }}
                    </div>
                    @if (removalLocked()) {
                      <div
                        class="small text-body-secondary"
                        data-id="profile-2fa-remove-locked"
                      >
                        Your administrator requires two-step verification, so
                        the last app stays.
                      </div>
                    }
                  </div>
                  <button
                    type="button"
                    class="btn btn-sm btn-outline-danger"
                    [disabled]="removalLocked()"
                    [attr.data-id]="'profile-2fa-remove-' + app.id"
                    (click)="openRemove(app)"
                  >
                    Remove
                  </button>
                </li>
              }
              <li class="list-group-item d-flex align-items-center gap-3">
                <i class="bi bi-key fs-5" aria-hidden="true"></i>
                <div class="flex-grow-1">
                  <div class="fw-semibold">Backup codes</div>
                  <div
                    class="small text-body-secondary"
                    data-id="profile-2fa-codes-left"
                  >
                    {{ section.backupCodesLeft }} of
                    {{ section.backupCodesTotal }} left
                  </div>
                </div>
                <button
                  type="button"
                  class="btn btn-sm btn-outline-secondary"
                  data-id="profile-2fa-codes-show"
                  (click)="openCodes()"
                >
                  Show
                </button>
              </li>
            </ul>
          } @else {
            <p class="small text-body-secondary mb-3" data-id="profile-2fa-off">
              Two-step verification is off. Connect an authenticator app to turn
              it on.
            </p>
          }
          <button
            hilosLoadingButton
            type="button"
            class="btn btn-sm btn-outline-primary mb-4"
            [loading]="enrollStep() === 'opening'"
            data-id="profile-2fa-add"
            (click)="openEnroll()"
          >
            <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>
            Add an authenticator app
          </button>

          <h2 class="h6 text-uppercase text-body-secondary mb-2">
            If you lose access
          </h2>
          <ul class="list-group mb-3">
            <li class="list-group-item d-flex align-items-center gap-3">
              <i class="bi bi-hourglass-split fs-5" aria-hidden="true"></i>
              <div class="flex-grow-1">
                <div class="fw-semibold">Wait before removal</div>
                <div
                  class="small text-body-secondary"
                  data-id="profile-2fa-wait"
                >
                  {{ section.resetWait.days }} days
                  @if (section.resetWait.pendingDays !== null) {
                    · {{ section.resetWait.pendingDays }} days from
                    {{ day(section.resetWait.pendingFrom ?? now()) }}
                  }
                </div>
              </div>
              <button
                type="button"
                class="btn btn-sm btn-outline-secondary"
                data-id="profile-2fa-wait-edit"
                (click)="openWait()"
              >
                Change
              </button>
            </li>
          </ul>
        }
        @if (section.reset; as reset) {
          <div
            class="alert alert-warning d-flex align-items-center gap-3"
            data-id="profile-2fa-reset-pending"
          >
            <span class="flex-grow-1">
              Two-step verification will be removed on
              <strong>{{ day(reset.effectiveAt) }}</strong
              >.
            </span>
            <button
              hilosLoadingButton
              class="btn-sm btn-outline-secondary"
              [loading]="resetCancelAction.busy()"
              data-id="profile-2fa-reset-cancel"
              (click)="cancelReset()"
            >
              Cancel
            </button>
          </div>
        } @else if (factorOn() && view() === 'full') {
          <button
            type="button"
            class="btn btn-sm btn-outline-danger mb-3"
            data-id="profile-2fa-reset-request"
            (click)="openReset()"
          >
            Request removal
          </button>
        }
        <hilos-action-error
          [action]="resetCancelAction"
          detailsTitle="Couldn't cancel the removal"
        />
        @if (view() === 'full') {
          <p class="small text-body-secondary mb-0">
            While a removal waits, every channel you have is told about it, and
            any of those messages stops it. A longer wait makes the account
            harder to take — and makes you wait longer if your phone is really
            gone. A shorter wait takes effect only after the wait in force.
          </p>
        }
      } @else {
        <div class="text-body-secondary" role="status">Loading…</div>
      }

      <hilos-modal
        [open]="enrollOpen()"
        (openChange)="closeEnroll($event)"
        [title]="enrollTitle()"
        [busy]="enrollAction.busy() || enrollStepUpBusy()"
        [confirmOnClose]="enrollStep() === 'codes' && !issuedSaved()"
        confirmTitle="Close before saving the codes?"
        confirmMessage="You have not marked these codes as saved. You can still show them later with a code from your app."
        confirmOkText="Close"
        confirmCancelText="Back to the codes"
      >
        <div
          class="visually-hidden"
          role="alert"
          aria-live="assertive"
          aria-atomic="true"
          data-id="profile-2fa-enroll-live"
        >
          {{ enrollStepUpRefusal() }}
        </div>
        <div
          class="visually-hidden"
          role="status"
          aria-live="polite"
          data-id="profile-2fa-enroll-live-polite"
        >
          {{ enrollSendVoice() }}
        </div>
        <hilos-action-error
          [action]="enrollAction"
          detailsTitle="Couldn't add the authenticator app"
        />
        <form
          #enrollForm
          data-id="profile-2fa-enroll"
          (submit)="enrollSubmit($event)"
        >
          @switch (enrollStep()) {
            @case ('step-up') {
              <hilos-step-up-step [controller]="enrollStepUp()" />
            }
            @case ('refused') {
              <hilos-step-up-step [controller]="enrollStepUp()" />
            }
            @case ('name') {
              <label class="form-label" for="profile-2fa-enroll-label"
                >Name of this app</label
              >
              <input
                id="profile-2fa-enroll-label"
                type="text"
                class="form-control"
                maxlength="64"
                placeholder="Authenticator app"
                data-id="profile-2fa-enroll-label"
                data-autofocus
                [value]="enrollLabel()"
                (input)="enrollLabel.set(valueOf($event))"
              />
            }
            @case ('proof') {
              <p class="small">
                Enter a code from an app you already connected, or a backup
                code.
              </p>
              <ng-container
                [ngTemplateOutlet]="proofField"
                [ngTemplateOutletContext]="{
                  checkboxId: 'profile-2fa-enroll-backup',
                }"
              />
            }
            @case ('scan') {
              @if (enrollment(); as started) {
                <p class="small">
                  Scan this code with your authenticator app, then enter the
                  code the app shows.
                </p>
                <hilos-qr-code
                  [text]="started.otpauthUri"
                  label="QR code for your authenticator app"
                  class="mb-2"
                />
                <p
                  class="font-monospace small text-center text-break"
                  data-id="profile-2fa-enroll-secret"
                >
                  {{ started.secret }}
                </p>
                <input
                  type="text"
                  inputmode="numeric"
                  class="form-control"
                  autocomplete="one-time-code"
                  aria-label="Code"
                  data-id="profile-2fa-enroll-code"
                  data-autofocus
                  [value]="enrollCode()"
                  (input)="enrollCode.set(valueOf($event))"
                />
              }
            }
            @case ('codes') {
              <p class="small">
                Keep these codes somewhere safe. Each one signs you in once if
                you lose your authenticator app.
              </p>
              <hilos-backup-codes
                [codes]="issuedCodes()"
                [saved]="issuedSaved()"
                (savedChange)="issuedSaved.set($event)"
              />
            }
            @case ('more') {
              <p class="small mb-0" data-id="profile-2fa-enroll-more">
                The app is connected. A second app is the quickest way back in
                if you lose this one — connect another now?
              </p>
            }
          }
        </form>
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="enrollAction.busy() || enrollStepUpBusy()"
            (click)="requestClose()"
          >
            {{ enrollStep() === 'more' ? 'Not now' : 'Cancel' }}
          </button>
          @if (enrollStep() !== 'refused') {
            <button
              hilosLoadingButton
              class="btn-primary"
              [loading]="enrollAction.busy() || enrollStepUpBusy()"
              [disabled]="enrollDisabled()"
              data-id="profile-2fa-enroll-submit"
              (click)="enrollSubmit()"
            >
              {{ enrollSubmitLabel() }}
            </button>
          }
        </ng-template>
      </hilos-modal>

      <hilos-modal
        [open]="codesOpen()"
        (openChange)="codesOpen.set($event)"
        title="Backup codes"
        initialFocus="inner"
        [busy]="codesAction.busy()"
        [confirmOnClose]="codesStep() === 'new' && !renewedSaved()"
        confirmTitle="Close before saving the codes?"
        confirmMessage="You have not marked the new codes as saved, and the old ones no longer work. You can still show them later with a code from your app."
        confirmOkText="Close"
        confirmCancelText="Back to the codes"
      >
        <hilos-action-error
          [action]="codesAction"
          [detailsTitle]="codesRefusalTitle()"
        />
        <form
          #codesForm
          data-id="profile-2fa-codes"
          (submit)="codesSubmit($event)"
        >
          @if (codesStep() === 'proof' || codesStep() === 'renew') {
            <p class="small">
              {{
                codesStep() === 'renew'
                  ? 'Enter the next code from your app, or a backup code. The old codes stop working.'
                  : 'Enter a code from your app, or a backup code.'
              }}
            </p>
            <ng-container
              [ngTemplateOutlet]="proofField"
              [ngTemplateOutletContext]="{
                checkboxId: 'profile-2fa-codes-backup',
              }"
            />
          } @else if (codesStep() === 'list') {
            <ul
              class="list-unstyled row row-cols-2 g-2 font-monospace mb-0"
              data-id="profile-2fa-codes-list"
            >
              @for (entry of listedCodes(); track entry.code) {
                <li class="col text-center">
                  <span
                    class="d-block border rounded py-1"
                    [class.text-decoration-line-through]="entry.used"
                    [class.text-body-secondary]="entry.used"
                    >{{ entry.code }}
                    @if (entry.used) {
                      <span class="visually-hidden"> (used)</span>
                    }
                  </span>
                </li>
              }
            </ul>
          } @else {
            <hilos-backup-codes
              [codes]="renewedCodes()"
              [saved]="renewedSaved()"
              (savedChange)="renewedSaved.set($event)"
            />
          }
        </form>
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="codesAction.busy()"
            (click)="requestClose()"
          >
            Close
          </button>
          <button
            hilosLoadingButton
            class="btn-primary"
            [loading]="codesAction.busy()"
            [disabled]="codesDisabled()"
            data-id="profile-2fa-codes-submit"
            (click)="codesSubmit()"
          >
            {{ codesSubmitLabel() }}
          </button>
        </ng-template>
      </hilos-modal>

      <hilos-modal
        [open]="removeOpen()"
        (openChange)="closeRemove($event)"
        [title]="removeTitle()"
        initialFocus="inner"
        [busy]="removeSaving()"
      >
        @if (removeTarget(); as target) {
          <hilos-action-error
            [action]="removeAction()"
            detailsTitle="Couldn't remove the app"
          />
          <hilos-edit-notice
            [kind]="removeNotice()?.kind ?? null"
            [text]="removeNotice()?.text ?? ''"
            dataId="profile-2fa-remove-notice"
          />
          <form data-id="profile-2fa-remove" (submit)="removeSubmit($event)">
            @if (target.removingLast) {
              <p class="small" data-id="profile-2fa-remove-last">
                This is your last app: two-step verification turns off, your
                backup codes and trusted devices stop working, and a removal
                that waits is dropped.
              </p>
            }
            <p class="small">Enter a code from your app, or a backup code.</p>
            <ng-container
              [ngTemplateOutlet]="proofField"
              [ngTemplateOutletContext]="{
                checkboxId: 'profile-2fa-remove-backup',
              }"
            />
          </form>
        }
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="removeSaving()"
            (click)="requestClose()"
          >
            Cancel
          </button>
          <button
            hilosLoadingButton
            class="btn-danger"
            [loading]="removeSaving()"
            [disabled]="removeDisabled()"
            data-id="profile-2fa-remove-submit"
            (click)="removeSubmit()"
          >
            Remove
          </button>
        </ng-template>
      </hilos-modal>

      <hilos-modal
        [open]="waitOpen()"
        (openChange)="waitOpen.set($event)"
        title="Wait before removal"
        [busy]="waitAction.busy()"
      >
        <hilos-action-error
          [action]="waitAction"
          detailsTitle="Couldn't change the wait"
        />
        <form data-id="profile-2fa-wait-form" (submit)="waitSubmit($event)">
          <label class="form-label" for="profile-2fa-wait-days">Days</label>
          <input
            id="profile-2fa-wait-days"
            type="number"
            inputmode="numeric"
            class="form-control"
            [attr.min]="state()?.resetWait?.minDays"
            [attr.max]="state()?.resetWait?.maxDays"
            data-id="profile-2fa-wait-days"
            data-autofocus
            [value]="waitDays()"
            (input)="waitDays.set(valueOf($event))"
          />
          <p class="form-text mb-0">
            From {{ state()?.resetWait?.minDays }} to
            {{ state()?.resetWait?.maxDays }} days.
            @if (waitTakesEffect(); as moment) {
              A shorter wait takes effect on {{ day(moment) }}.
            }
          </p>
        </form>
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="waitAction.busy()"
            (click)="requestClose()"
          >
            Cancel
          </button>
          <button
            hilosLoadingButton
            class="btn-primary"
            [loading]="waitAction.busy()"
            [disabled]="!waitChanged()"
            data-id="profile-2fa-wait-save"
            (click)="waitSubmit()"
          >
            Save
          </button>
        </ng-template>
      </hilos-modal>

      <hilos-modal
        [open]="resetOpen()"
        (openChange)="closeReset($event)"
        title="Request removal"
        initialFocus="dialog"
        [busy]="resetSaving()"
      >
        @if (resetTarget() !== null) {
          <hilos-action-error
            [action]="resetAction()"
            detailsTitle="Couldn't request the removal"
          />
          <hilos-edit-notice
            [kind]="resetNotice()?.kind ?? null"
            [text]="resetNotice()?.text ?? ''"
            dataId="profile-2fa-reset-notice"
          />
          <p class="small" data-id="profile-2fa-reset-date">
            Two-step verification will be removed on
            <strong>{{ resetDate() }}</strong
            >.
          </p>
          <p class="small mb-0">
            We tell you at once and then every day, on every channel you have —
            email, text message, push and the bell in the app — and each message
            lets you cancel.
          </p>
        }
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="resetSaving()"
            (click)="requestClose()"
          >
            Cancel
          </button>
          <button
            hilosLoadingButton
            class="btn-danger"
            [loading]="resetSaving()"
            [disabled]="!resetSubmitAvailable()"
            data-id="profile-2fa-reset-submit"
            (click)="resetSubmit()"
          >
            Request removal
          </button>
        </ng-template>
      </hilos-modal>
    </section>
  `,
})
export class HilosProfileSecurityPage {
  /** The project context: connection, scope stores, and the action lifecycle. */
  readonly context = input.required<HilosSecondFactorContext>()

  private readonly connection = computed(() => this.context().connection)
  private readonly scopes = computed(() => this.context().scopes)
  private readonly actionLifecycle = computed(() => this.context().actions)
  private readonly store = computed(() =>
    createHilosSecondFactorStore({
      connection: this.connection(),
      scopes: this.scopes(),
      actions: this.actionLifecycle(),
    }),
  )
  private readonly actions = computed(() =>
    createHilosSecondFactorActions({ actions: this.actionLifecycle() }),
  )
  private readonly removeWindow = computed<HilosSecondFactorRemoveWindow>(() =>
    createHilosSecondFactorRemoveWindow(
      { actions: this.actionLifecycle(), scopes: this.scopes() },
      this.store(),
    ),
  )
  private readonly resetWindow = computed<HilosSecondFactorResetRequestWindow>(
    () =>
      createHilosSecondFactorResetRequestWindow(
        { actions: this.actionLifecycle(), scopes: this.scopes() },
        this.store(),
      ),
  )

  protected readonly state = signal<HilosSecondFactorState | null>(null)
  protected readonly view = signal<HilosSecondFactorView | null>(null)
  protected readonly apps = computed(() => this.state()?.authenticators ?? [])
  protected readonly factorOn = computed(() => this.apps().length > 0)
  protected readonly removalLocked = computed(
    () => (this.state()?.required ?? false) && this.apps().length === 1,
  )

  // The proof a modal starts with.
  protected readonly proofCode = signal('')
  protected readonly proofBackup = signal(false)

  // Connect an app.
  protected readonly enrollStepUp = computed(() =>
    createHilosStepUpStep(
      createHilosStepUpActions(this.context().actions),
      () => {
        if (this.enrollStep() === 'step-up') this.enrollStep.set('name')
      },
    ),
  )
  protected readonly enrollStepUpOpening = signal<HilosStepUpOpening | null>(
    null,
  )
  protected readonly enrollStepUpRefusal = signal<string | null>(null)
  protected readonly enrollStepUpSendProgress = signal<CodeSendProgress | null>(
    null,
  )
  protected readonly enrollStepUpBusy = signal(false)
  protected readonly enrollOpen = signal(false)
  protected readonly enrollStep = signal<EnrollStep>('name')
  protected readonly enrollTitle = computed(() =>
    this.enrollStep() === 'step-up' || this.enrollStep() === 'refused'
      ? HILOS_STEP_UP_COPY.title
      : 'Add an authenticator app',
  )
  /**
   * What the window's calm region says: the confirmation's send line, to the
   * address its block names, while it stands in front of the steps and only
   * when it sent a code. The app's own code is typed, not sent: every other
   * step says nothing. The block only shows it (accessibility.md, "Live
   * regions").
   */
  protected readonly enrollSendVoice = computed(() => {
    const opening = this.enrollStepUpOpening()
    return this.enrollOpen() &&
      this.enrollStep() === 'step-up' &&
      (opening?.method === 'email_code' || opening?.method === 'sms_code')
      ? (sendProgressLine(
          this.enrollStepUpSendProgress(),
          opening.destination ?? '',
        )?.text ?? '')
      : ''
  })
  protected readonly enrollLabel = signal('')
  protected readonly enrollCode = signal('')
  protected readonly enrollment = signal<HilosSecondFactorEnrollment | null>(
    null,
  )
  protected readonly issuedCodes = signal<readonly string[]>([])
  protected readonly issuedSaved = signal(false)
  protected readonly enrollAction = createHilosTrackedAction()
  private readonly enrollForm =
    viewChild<ElementRef<HTMLFormElement>>('enrollForm')
  protected readonly enrollSubmitLabel = computed(
    () => ENROLL_SUBMIT[this.enrollStep()],
  )
  // The step's own verdict. The submit's own flight — the step's action, the
  // confirmation, or the opening after Connect another — is no reason here: it
  // blocks the button at once and keeps its look until the spinner comes.
  protected readonly enrollDisabled = computed(() => {
    switch (this.enrollStep()) {
      case 'refused':
        return true
      case 'proof':
        return this.proofCode().trim() === ''
      case 'scan':
        return this.enrollCode().trim() === ''
      case 'codes':
        return !this.issuedSaved()
      default:
        return false
    }
  })

  // Show the backup codes, and issue a new set.
  protected readonly codesOpen = signal(false)
  protected readonly codesStep = signal<CodesStep>('proof')
  protected readonly listedCodes = signal<readonly HilosBackupCodeEntry[]>([])
  protected readonly renewedCodes = signal<readonly string[]>([])
  protected readonly renewedSaved = signal(false)
  protected readonly codesAction = createHilosTrackedAction()
  /**
   * One tracked action runs both steps that can be refused, so the refusal
   * details name the one that was: showing the codes, or issuing new ones.
   */
  protected readonly codesRefusalTitle = computed(() =>
    this.codesStep() === 'renew'
      ? "Couldn't create new backup codes"
      : "Couldn't show the backup codes",
  )
  private readonly codesForm =
    viewChild<ElementRef<HTMLFormElement>>('codesForm')
  protected readonly codesSubmitLabel = computed(
    () => CODES_SUBMIT[this.codesStep()],
  )
  protected readonly codesDisabled = computed(() =>
    this.codesStep() === 'new'
      ? !this.renewedSaved()
      : this.codesStep() !== 'list' && this.proofCode().trim() === '',
  )

  // Remove an app.
  protected readonly removeOpen = signal(false)
  protected readonly removeTarget =
    signal<HilosSecondFactorRemoveTarget | null>(null)
  protected readonly removeSaving = signal(false)
  protected readonly removeSubmitAvailable = signal(false)
  protected readonly removeNotice =
    signal<ReturnType<HilosSecondFactorRemoveWindow['notice']['get']>>(null)
  protected readonly removeAction = signal(createHilosTrackedAction())
  protected readonly removeDisabled = computed(
    () => !this.removeSubmitAvailable() || this.proofCode().trim() === '',
  )
  protected readonly removeTitle = computed(() => {
    const target = this.removeTarget()

    return target ? `Remove ${target.label}` : ''
  })

  // The removal wait.
  protected readonly waitOpen = signal(false)
  protected readonly waitDays = signal('')
  protected readonly waitAction = createHilosTrackedAction()
  private readonly currentWait = computed(
    () =>
      this.state()?.resetWait.pendingDays ?? this.state()?.resetWait.days ?? 0,
  )
  private readonly waitChosen = computed(() =>
    Number.parseInt(this.waitDays(), 10),
  )
  protected readonly waitChanged = computed(
    () =>
      !Number.isNaN(this.waitChosen()) &&
      this.waitChosen() !== this.currentWait(),
  )
  /** A shorter wait waits out the wait in force first; the modal names that day. */
  protected readonly waitTakesEffect = computed(() => {
    const wait = this.state()?.resetWait
    const chosen = this.waitChosen()
    if (wait === undefined || Number.isNaN(chosen) || chosen >= wait.days) {
      return null
    }

    return Date.now() + wait.days * DAY_MS
  })

  // The delayed removal.
  protected readonly resetOpen = signal(false)
  protected readonly resetTarget =
    signal<HilosSecondFactorResetRequestTarget | null>(null)
  protected readonly resetSaving = signal(false)
  protected readonly resetSubmitAvailable = signal(false)
  protected readonly resetNotice =
    signal<ReturnType<HilosSecondFactorResetRequestWindow['notice']['get']>>(
      null,
    )
  protected readonly resetAction = signal(createHilosTrackedAction())
  protected readonly resetCancelAction = createHilosTrackedAction()
  private readonly readerDisplay = hilosSignal(hilosReaderDisplay)
  protected readonly resetDate = computed(() => {
    this.readerDisplay()
    const target = this.resetTarget()
    if (target === null) return ''
    return formatCalendarDate(target.openedAt + target.waitDays * DAY_MS)
  })

  constructor() {
    // Take the section once the context input is bound; let it go on destroy.
    effect((onCleanup) => {
      const store = this.store()
      store.start()
      this.state.set(store.state.get())
      this.view.set(store.view.get())
      const off = [
        subscribeSignal(store.state, (next) => this.state.set(next)),
        subscribeSignal(store.view, (next) => this.view.set(next)),
      ]
      onCleanup(() => {
        off.forEach((stop) => stop())
        store.dispose()
      })
    })
    effect((onCleanup) => {
      const remove = this.removeWindow()
      remove.start()
      const stop = [
        mirrorHilosSignal(remove.openState, this.removeOpen),
        mirrorHilosSignal(remove.target, this.removeTarget),
        mirrorHilosSignal(remove.saving, this.removeSaving),
        mirrorHilosSignal(remove.submitAvailable, this.removeSubmitAvailable),
        mirrorHilosSignal(remove.notice, this.removeNotice),
      ]
      onCleanup(() => {
        stop.forEach((release) => release())
        remove.dispose()
      })
    })
    effect((onCleanup) => {
      const reset = this.resetWindow()
      reset.start()
      const stop = [
        mirrorHilosSignal(reset.openState, this.resetOpen),
        mirrorHilosSignal(reset.target, this.resetTarget),
        mirrorHilosSignal(reset.saving, this.resetSaving),
        mirrorHilosSignal(reset.submitAvailable, this.resetSubmitAvailable),
        mirrorHilosSignal(reset.notice, this.resetNotice),
      ]
      onCleanup(() => {
        stop.forEach((release) => release())
        reset.dispose()
      })
    })
    // Turn-off closes enrollment, backup codes and the wait editor.
    effect(() => {
      if (this.view() !== 'turnedOff') {
        return
      }
      untracked(() => {
        if (this.enrollStep() === 'opening') this.enrollStep.set('name')
        this.enrollOpen.set(false)
        this.codesOpen.set(false)
        this.waitOpen.set(false)
      })
    })
    effect((onCleanup) => {
      const stepUp = this.enrollStepUp()
      this.enrollStepUpOpening.set(stepUp.opening.get())
      this.enrollStepUpRefusal.set(stepUp.refusal.get())
      this.enrollStepUpSendProgress.set(stepUp.sendProgress.get())
      this.enrollStepUpBusy.set(stepUp.busy.get())
      onCleanup(
        subscribeSignal(stepUp.opening, (value) =>
          this.enrollStepUpOpening.set(value),
        ),
      )
      onCleanup(
        subscribeSignal(stepUp.sendProgress, (value) =>
          this.enrollStepUpSendProgress.set(value),
        ),
      )
      onCleanup(
        subscribeSignal(stepUp.refusal, (value) =>
          this.enrollStepUpRefusal.set(value),
        ),
      )
      onCleanup(
        subscribeSignal(stepUp.busy, (value) =>
          this.enrollStepUpBusy.set(value),
        ),
      )
    })
    // The step a modal moves to takes the focus once it is drawn.
    afterRenderEffect(() => {
      this.enrollStep()
      focusStep(this.enrollForm()?.nativeElement)
    })
    afterRenderEffect(() => {
      this.codesStep()
      focusStep(this.codesForm()?.nativeElement)
    })
  }

  /**
   * A moment as the day it falls on.
   *
   * @param moment The absolute epoch-ms moment.
   */
  protected day(moment: number): string {
    this.readerDisplay()
    return formatCalendarDate(moment)
  }

  /** This moment, for a pending wait that names no day of its own. */
  protected now(): number {
    return Date.now()
  }

  /**
   * The text an input event carries.
   *
   * @param event The input event.
   */
  protected valueOf(event: Event): string {
    return (event.target as HTMLInputElement).value
  }

  /**
   * The state a checkbox event carries.
   *
   * @param event The change event.
   */
  protected checkedOf(event: Event): boolean {
    return (event.target as HTMLInputElement).checked
  }

  private resetProof(): void {
    this.proofCode.set('')
    this.proofBackup.set(false)
  }

  private proof(): HilosSecondFactorProof {
    return { code: this.proofCode().trim(), backupCode: this.proofBackup() }
  }

  /**
   * Ask the server whether connecting an app needs a confirmation, and open the
   * modal on its answer: at the confirmation step, at the name, or on a
   * refusal. A second click while the answer is out sends nothing.
   */
  protected async openEnroll(): Promise<void> {
    if (this.enrollStep() === 'opening') {
      return
    }
    this.enrollAction.clearError()
    this.resetProof()
    this.enrollLabel.set('')
    this.enrollCode.set('')
    this.enrollment.set(null)
    this.issuedCodes.set([])
    this.issuedSaved.set(false)
    this.enrollStep.set('opening')
    const verdict = await this.enrollStepUp().open(
      ADD_AUTHENTICATOR_APP_OPERATION,
    )
    if (this.enrollStep() !== 'opening') {
      return
    }
    this.enrollStep.set(
      verdict === 'skip' ? 'name' : verdict === 'ask' ? 'step-up' : 'refused',
    )
    this.enrollOpen.set(true)
  }

  /**
   * A modal closed while its opening is out drops the answer when it comes.
   *
   * @param open Whether the modal asked to be open.
   */
  protected closeEnroll(open: boolean): void {
    this.enrollOpen.set(open)
    if (!open && this.enrollStep() === 'opening') {
      this.enrollStep.set('name')
    }
  }

  /** Send the confirmation step's proof; the name follows a success. */
  private async confirmEnrollStepUp(): Promise<void> {
    if (
      (await this.enrollStepUp().confirm()) &&
      this.enrollStep() === 'step-up'
    ) {
      this.enrollStep.set('name')
    }
  }

  protected async enrollSubmit(event?: Event): Promise<void> {
    event?.preventDefault()
    // Enter submits the form past the button, so what holds the button holds
    // here too: a flight in progress, which only blocks it, and the step's own
    // verdict, which disables it.
    if (
      this.enrollAction.busy() ||
      this.enrollStepUpBusy() ||
      this.enrollDisabled()
    ) {
      return
    }
    const step = this.enrollStep()
    if (step === 'step-up') {
      await this.confirmEnrollStepUp()

      return
    }
    if (step === 'name' && this.factorOn()) {
      this.enrollStep.set('proof')

      return
    }
    if (step === 'name' || step === 'proof') {
      const handle = this.actions().enrollStart(
        this.factorOn() ? this.proof() : null,
      )
      if (await this.enrollAction.run(handle)) {
        this.enrollment.set((await handle.done).reply ?? null)
        this.enrollStep.set('scan')
      }

      return
    }
    const started = this.enrollment()
    if (step === 'scan' && started !== null) {
      const handle = this.actions().enrollConfirm(
        started.authenticatorId,
        this.enrollCode().trim(),
        this.enrollLabel().trim(),
      )
      if (await this.enrollAction.run(handle)) {
        const codes = (await handle.done).reply?.backupCodes
        if (codes !== undefined) {
          this.issuedCodes.set(codes)
          this.enrollStep.set('codes')
        } else {
          this.enrollStep.set('more')
        }
      }

      return
    }
    if (step === 'codes') {
      this.enrollStep.set('more')

      return
    }
    await this.openEnroll()
  }

  protected openCodes(): void {
    this.codesAction.clearError()
    this.resetProof()
    this.listedCodes.set([])
    this.renewedCodes.set([])
    this.renewedSaved.set(false)
    this.codesStep.set('proof')
    this.codesOpen.set(true)
  }

  protected async codesSubmit(event?: Event): Promise<void> {
    event?.preventDefault()
    if (this.codesAction.busy() || this.codesDisabled()) {
      return
    }
    const step = this.codesStep()
    if (step === 'list') {
      // A new set asks for the NEXT code: the one that opened the list is spent.
      this.resetProof()
      this.codesAction.clearError()
      this.codesStep.set('renew')

      return
    }
    if (step === 'new') {
      this.codesOpen.set(false)

      return
    }
    if (step === 'proof') {
      const handle = this.actions().showCodes(this.proof())
      if (await this.codesAction.run(handle)) {
        this.listedCodes.set((await handle.done).reply?.codes ?? [])
        this.codesStep.set('list')
      }

      return
    }
    const handle = this.actions().renewCodes(this.proof())
    if (await this.codesAction.run(handle)) {
      this.renewedCodes.set((await handle.done).reply?.backupCodes ?? [])
      this.codesStep.set('new')
    }
  }

  protected openRemove(app: HilosSecondFactorAuthenticator): void {
    this.resetProof()
    const remove = this.removeWindow()
    if (!remove.open(app.id)) return
    const target = remove.target.get()
    if (target === null) return
    const action = createHilosTrackedAction({
      isCurrent: () =>
        remove.target.get() === target && this.removeAction() === action,
    })
    this.removeAction.set(action)
  }

  protected closeRemove(open: boolean): void {
    if (!open) this.removeWindow().close()
  }

  protected removeSubmit(event?: Event): void {
    event?.preventDefault()
    if (this.removeDisabled()) return
    void this.removeWindow().submit(this.proof(), this.removeAction().run)
  }

  protected openWait(): void {
    this.waitAction.clearError()
    this.waitDays.set(String(this.currentWait()))
    this.waitOpen.set(true)
  }

  protected async waitSubmit(event?: Event): Promise<void> {
    event?.preventDefault()
    const chosen = this.waitChosen()
    if (this.waitAction.busy() || !this.waitChanged()) {
      return
    }
    if (await this.waitAction.run(this.actions().setResetWait(chosen))) {
      this.waitOpen.set(false)
    }
  }

  protected openReset(): void {
    const reset = this.resetWindow()
    if (!reset.open()) return
    const target = reset.target.get()
    if (target === null) return
    const action = createHilosTrackedAction({
      isCurrent: () =>
        reset.target.get() === target && this.resetAction() === action,
    })
    this.resetAction.set(action)
  }

  protected closeReset(open: boolean): void {
    if (!open) this.resetWindow().close()
  }

  protected resetSubmit(): void {
    if (!this.resetSubmitAvailable() || this.resetSaving()) return
    void this.resetWindow().submit(this.resetAction().run)
  }

  protected cancelReset(): void {
    void this.resetCancelAction.run(this.actions().cancelReset())
  }
}
