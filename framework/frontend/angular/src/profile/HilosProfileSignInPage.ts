import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  afterRenderEffect,
  computed,
  effect,
  input,
  signal,
  viewChild,
} from '@angular/core'
import {
  computedSignal,
  createHilosProfileAddSignInFlow,
  createHilosProfilePasswordChangeFlow,
  createHilosProfileSignInUnlink,
  createHilosProfileSignInMethods,
  focusInitial,
  hilosProfileAddableWays,
  hilosProfileSignInSubtitle,
  hilosProfileSignInTitle,
  HILOS_PROFILE_SIGN_IN_COPY,
  HILOS_STEP_UP_COPY,
  hilosToasts,
  isHilosProfilePasskeyOnly,
  isPasskeySupported,
  PROFILE_PASSWORD_MODE_ADDED,
  SEND_AGAIN_LABEL,
  SEND_PROGRESS_DETAILS_CLASS,
  SEND_PROGRESS_ROW_CLASS,
  sendProgressLine,
  sessionAuthMethods,
  subscribeSignal,
  watchHilosProfilePasswordUpdated,
  type AuthMethodEntry,
  type HilosAuthContext,
  type HilosProfileAddSignInStep,
  type HilosProfileAddableWay,
  type HilosProfilePasswordChangeStep,
  type HilosProfileSignInUnlink,
  type HilosProfileSignInUnlinkTarget,
  type HilosProfileSignInMethod,
  type HilosStepUpOpening,
  type CodeSendProgress,
} from '@hilos/core/base'
import { HilosProfilePasswordChange } from './HilosProfilePasswordChange.js'
import { HilosStepUpStep } from '../auth/HilosStepUpStep.js'
import {
  hilosAuthMethodIcon,
  hilosProfileSignInIcon,
} from '../auth/authMethodIcons.js'
import { HilosActionError } from '../HilosActionError.js'
import { HilosEditNotice } from '../HilosEditNotice.js'
import { HilosFormError } from '../HilosFormError.js'
import { HilosModal } from '../HilosModal.js'
import { HilosSendProgress } from '../HilosSendProgress.js'
import { HilosProfileHead } from './HilosProfileHead.js'
import { LoadingButton } from '../LoadingButton.js'
import { createHilosTrackedAction } from '../hilosTrackedAction.js'
import { mirrorHilosSignal } from '../hilosSignal.js'

const PASSWORD_MIN = 8
const emptyDraft = () => ({
  email: '',
  phone: '',
  code: '',
  newPassword: '',
})
let signInSequence = 0

/** The account's methods and the dialogs that add, change and remove them. */
@Component({
  selector: 'hilos-profile-sign-in-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosProfilePasswordChange,
    HilosActionError,
    HilosEditNotice,
    HilosFormError,
    HilosModal,
    HilosSendProgress,
    HilosProfileHead,
    HilosStepUpStep,
    LoadingButton,
  ],
  template: `
    <section data-id="profile-sign-in-view">
      <hilos-profile-head [context]="context()" />
      @if (passkeyOnly()) {
        <div
          class="alert alert-warning d-flex gap-2"
          data-id="profile-sign-in-passkey-only"
        >
          <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
          <div>
            <div class="fw-semibold">{{ copy.passkeyOnlyTitle }}</div>
            <p class="mb-2">{{ copy.passkeyOnlyReason }}</p>
            @if (passkeyOnlyWays().length > 0) {
              <p class="mb-2">{{ copy.passkeyOnlyAdd }}</p>
              <div class="d-flex flex-wrap gap-2">
                @for (way of passkeyOnlyWays(); track wayKey(way)) {
                  <button
                    hilosLoadingButton
                    class="btn btn-sm btn-outline-secondary"
                    type="button"
                    [loading]="
                      step() === 'opening' && addPressed() === wayKey(way)
                    "
                    [disabled]="
                      step() === 'opening' && addPressed() !== wayKey(way)
                    "
                    [attr.data-id]="passkeyOnlyWayId(way)"
                    (click)="openAdd(way)"
                  >
                    {{ passkeyOnlyWayLabel(way) }}
                  </button>
                }
              </div>
            } @else {
              <p class="mb-0" data-id="profile-sign-in-passkey-only-none">
                {{ copy.passkeyOnlyNone }}
              </p>
            }
          </div>
        </div>
      }
      @if (methods().length === 0) {
        <p class="text-body-secondary">No ways to sign in.</p>
      }
      <div data-id="profile-identities-list">
        @for (method of methods(); track method.key) {
          <div
            class="d-flex flex-wrap align-items-center gap-3 py-3 border-bottom"
            data-id="profile-identity-item"
            [attr.data-identity-key]="method.key"
          >
            <i
              [class]="profileSignInIcon(method)"
              class="fs-5 text-body-secondary flex-shrink-0"
              aria-hidden="true"
            ></i>
            <div class="flex-grow-1 text-break">
              <div class="fw-semibold" data-id="identity-type">
                {{ title(method) }}
              </div>
              <div
                class="small text-body-secondary"
                [attr.data-id]="
                  method.type === 'passkey'
                    ? 'identity-passkey-added'
                    : 'identity-identifier'
                "
              >
                {{ subtitles().get(method.key) }}
              </div>
              @if (!method.canUnlink) {
                <div
                  class="small text-warning-emphasis"
                  data-id="identity-unlink-blocked"
                >
                  <i
                    class="bi bi-exclamation-triangle me-1"
                    aria-hidden="true"
                  ></i>
                  {{ copy.onlyMethod }}
                </div>
              }
            </div>
            <div class="d-flex gap-2">
              @if (method.type === 'password') {
                <button
                  class="btn btn-sm btn-outline-secondary"
                  type="button"
                  hilosLoadingButton
                  [loading]="passwordStep() === 'opening'"
                  data-id="profile-password-change"
                  (click)="passwordFlow().open()"
                >
                  Change
                </button>
              }
              <button
                class="btn btn-sm btn-outline-secondary"
                type="button"
                [disabled]="!method.canUnlink"
                data-id="identity-unlink"
                (click)="askUnlink(method)"
              >
                {{ method.type === 'oauth' ? 'Unlink' : 'Remove' }}
              </button>
            </div>
          </div>
        }
      </div>
      <button
        hilosLoadingButton
        class="btn btn-sm btn-outline-primary mt-3"
        type="button"
        [loading]="step() === 'opening' && addPressed() === 'add'"
        [disabled]="step() === 'opening' && addPressed() !== 'add'"
        data-id="profile-sign-in-add"
        (click)="openAdd()"
      >
        <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>
        Add a way to sign in
      </button>
      <hilos-modal
        [open]="unlinkOpen()"
        (openChange)="closeUnlink($event)"
        [title]="unlinkTitle()"
        initialFocus="dialog"
        [busy]="unlinkSaving()"
      >
        @if (unlinkTarget(); as target) {
          <div data-id="profile-unlink-modal">
            <p>
              You will no longer be able to sign in with {{ target.title }}. You
              can still use: {{ target.remaining }}.
            </p>
            <hilos-edit-notice
              [kind]="unlinkNotice()?.kind ?? null"
              [text]="unlinkNotice()?.text ?? ''"
              dataId="profile-unlink-notice"
            />
            <div data-id="profile-unlink-error">
              <hilos-action-error
                [action]="unlinkAction()"
                detailsTitle="Couldn't remove the sign-in method"
              />
            </div>
          </div>
        }
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="unlinkSaving()"
            data-id="identity-unlink-cancel"
            (click)="requestClose()"
          >
            Cancel
          </button>
          <button
            hilosLoadingButton
            class="btn btn-danger"
            [loading]="unlinkSaving()"
            [disabled]="!unlinkSubmitAvailable()"
            data-id="identity-unlink-yes"
            (click)="remove()"
          >
            Remove
          </button>
        </ng-template>
      </hilos-modal>
      <hilos-profile-password-change [flow]="passwordFlow()" />

      <hilos-modal
        [open]="step() !== 'closed' && step() !== 'opening'"
        (openChange)="closeAdd($event)"
        [title]="addTitle()"
        initialFocus="dialog"
        [confirmOnClose]="addDirty()"
        [busy]="busy() || stepUpBusy()"
      >
        <ng-template #modalBody let-modalBusy="busy">
          <div #addBody data-id="profile-sign-in-add-modal">
            <div
              class="visually-hidden"
              role="alert"
              aria-live="assertive"
              aria-atomic="true"
              data-id="profile-sign-in-add-live"
            >
              {{ step() === 'step-up' ? stepUpRefusal() : refusal() }}
            </div>
            <div
              class="visually-hidden"
              role="status"
              aria-live="polite"
              data-id="profile-sign-in-add-live-polite"
            >
              {{ addSendVoice() }}
            </div>
            <div class="hilos-stack">
              <div class="invisible" aria-hidden="true" inert>
                <div [class]="sendProgressRowClass">
                  <i
                    class="bi bi-hourglass-split flex-shrink-0"
                    aria-hidden="true"
                  ></i>
                  <span class="flex-grow-1 text-truncate">&nbsp;</span>
                  <span [class]="sendProgressDetailsClass"
                    ><i class="bi bi-info-circle" aria-hidden="true"></i
                  ></span>
                </div>
                <div class="mb-3">
                  <span class="btn btn-link btn-sm p-0">{{
                    sendAgainLabel
                  }}</span>
                </div>
                @for (label of ['Code', 'New password']; track label) {
                  <div class="mb-3">
                    <div class="form-label">{{ label }}</div>
                    <div class="form-control">&nbsp;</div>
                  </div>
                }
                <div class="form-text">{{ copy.passwordHint }}</div>
              </div>
              <div
                class="invisible d-flex flex-column gap-2"
                aria-hidden="true"
                inert
              >
                @for (way of ways(); track wayKey(way)) {
                  @if (way.kind === 'password') {
                    <span class="btn btn-outline-secondary"
                      ><span class="d-flex align-items-center gap-3 text-start"
                        ><i class="bi bi-lock fs-5" aria-hidden="true"></i
                        ><span
                          ><span class="d-block fw-semibold small"
                            >Password</span
                          ><span class="d-block small text-body-secondary">{{
                            copy.passwordDescription
                          }}</span></span
                        ></span
                      ></span
                    >
                  } @else if (way.kind === 'phone') {
                    <span class="btn btn-outline-secondary"
                      ><span class="d-flex align-items-center gap-3 text-start"
                        ><i class="bi bi-phone fs-5" aria-hidden="true"></i
                        ><span
                          ><span class="d-block fw-semibold small">Phone</span
                          ><span class="d-block small text-body-secondary">{{
                            copy.phoneDescription
                          }}</span></span
                        ></span
                      ></span
                    >
                  } @else if (way.kind === 'provider') {
                    <span class="btn btn-outline-secondary"
                      ><span class="d-flex align-items-center gap-3 text-start"
                        ><i
                          [class]="authMethodIcon(way.key)"
                          class="fs-5"
                          aria-hidden="true"
                        ></i
                        ><span
                          ><span class="d-block fw-semibold small">{{
                            way.label
                          }}</span
                          ><span class="d-block small text-body-secondary">{{
                            copy.providerDescription
                          }}</span></span
                        ></span
                      ></span
                    >
                  } @else {
                    <span class="btn btn-outline-secondary"
                      ><span class="d-flex align-items-center gap-3 text-start"
                        ><i
                          class="bi bi-fingerprint fs-5"
                          aria-hidden="true"
                        ></i
                        ><span
                          ><span class="d-block fw-semibold small">Passkey</span
                          ><span class="d-block small text-body-secondary">{{
                            copy.passkeyDescription
                          }}</span></span
                        ></span
                      ></span
                    >
                  }
                }
              </div>
              @if (step() === 'step-up') {
                <form
                  [id]="baseId + '-step-up'"
                  class="align-self-start"
                  data-id="profile-sign-in-add-step-up"
                  (submit)="$event.preventDefault(); flow().confirmStepUp()"
                >
                  <fieldset class="m-0 p-0 border-0" [disabled]="modalBusy">
                    <hilos-step-up-step [controller]="flow().stepUp" />
                  </fieldset>
                </form>
              } @else if (step() === 'refused') {
                <div class="align-self-start"></div>
              } @else if (step() === 'choose') {
                <div class="d-flex flex-column gap-2 align-self-start">
                  @for (way of ways(); track wayKey(way)) {
                    @if (way.kind === 'password') {
                      <fieldset
                        class="m-0 p-0 border-0 d-grid"
                        [disabled]="modalBusy"
                      >
                        <button
                          type="button"
                          class="btn btn-outline-secondary"
                          data-id="profile-sign-in-choose-password"
                          (click)="flow().choosePassword()"
                        >
                          <span
                            class="d-flex align-items-center gap-3 text-start"
                            ><i class="bi bi-lock fs-5" aria-hidden="true"></i
                            ><span
                              ><span class="d-block fw-semibold small"
                                >Password</span
                              ><span
                                class="d-block small text-body-secondary"
                                >{{ copy.passwordDescription }}</span
                              ></span
                            ></span
                          >
                        </button>
                      </fieldset>
                    } @else if (way.kind === 'phone') {
                      <fieldset
                        class="m-0 p-0 border-0 d-grid"
                        [disabled]="modalBusy"
                      >
                        <button
                          type="button"
                          class="btn btn-outline-secondary"
                          data-id="profile-sign-in-choose-phone"
                          (click)="flow().choosePhone()"
                        >
                          <span
                            class="d-flex align-items-center gap-3 text-start"
                            ><i class="bi bi-phone fs-5" aria-hidden="true"></i
                            ><span
                              ><span class="d-block fw-semibold small"
                                >Phone</span
                              ><span
                                class="d-block small text-body-secondary"
                                >{{ copy.phoneDescription }}</span
                              ></span
                            ></span
                          >
                        </button>
                      </fieldset>
                    } @else if (way.kind === 'provider') {
                      <button
                        hilosLoadingButton
                        class="btn btn-outline-secondary"
                        [loading]="busy() && pendingProvider() === way.key"
                        [disabled]="busy() && pendingProvider() !== way.key"
                        [attr.data-id]="'profile-oauth-link-' + way.key"
                        (click)="flow().chooseProvider(way.key)"
                      >
                        <span class="d-flex align-items-center gap-3 text-start"
                          ><i
                            [class]="authMethodIcon(way.key)"
                            class="fs-5"
                            aria-hidden="true"
                          ></i
                          ><span
                            ><span class="d-block fw-semibold small">{{
                              way.label
                            }}</span
                            ><span class="d-block small text-body-secondary">{{
                              copy.providerDescription
                            }}</span></span
                          ></span
                        >
                      </button>
                    } @else {
                      <button
                        hilosLoadingButton
                        class="btn btn-outline-secondary"
                        [loading]="busy() && pendingProvider() === null"
                        [disabled]="busy() && pendingProvider() !== null"
                        data-id="profile-passkey-add"
                        (click)="flow().choosePasskey()"
                      >
                        <span class="d-flex align-items-center gap-3 text-start"
                          ><i
                            class="bi bi-fingerprint fs-5"
                            aria-hidden="true"
                          ></i
                          ><span
                            ><span class="d-block fw-semibold small"
                              >Passkey</span
                            ><span class="d-block small text-body-secondary">{{
                              copy.passkeyDescription
                            }}</span></span
                          ></span
                        >
                      </button>
                    }
                  }
                </div>
              } @else {
                <form
                  [id]="baseId + '-add'"
                  class="align-self-start"
                  (submit)="$event.preventDefault(); submitAdd()"
                >
                  <fieldset class="m-0 p-0 border-0" [disabled]="modalBusy">
                    @for (
                      field of fields();
                      track field.key;
                      let first = $first
                    ) {
                      <div class="mb-3">
                        @if (field.key === 'code') {
                          <hilos-send-progress
                            [progress]="sendProgress()"
                            [to]="
                              step() === 'phone-code'
                                ? sentPhone()
                                : sentEmail()
                            "
                            [resendAt]="resendAt()"
                            [busy]="busy()"
                            [dataId]="
                              step() === 'phone-code'
                                ? 'profile-add-sms-send'
                                : 'profile-add-password-send'
                            "
                            (sendAgain)="sendAgainAdd()"
                          />
                        }
                        <label
                          [attr.for]="baseId + '-add-' + field.key"
                          class="form-label"
                          >{{ field.label }}</label
                        >
                        <input
                          [id]="baseId + '-add-' + field.key"
                          [value]="draft()[field.key]"
                          (input)="setDraftField(field.key, valueOf($event))"
                          [type]="field.type"
                          [attr.autocomplete]="field.autocomplete"
                          class="form-control"
                          [attr.data-id]="field.dataId"
                          [attr.aria-describedby]="
                            field.type === 'password'
                              ? baseId + '-add-password-hint'
                              : null
                          "
                          [attr.data-autofocus]="first ? '' : null"
                        />
                      </div>
                    }
                    @if (
                      step() === 'password-new' || step() === 'password-code'
                    ) {
                      <div
                        [id]="baseId + '-add-password-hint'"
                        class="form-text"
                        data-id="profile-add-password-hint"
                      >
                        {{ copy.passwordHint }}
                      </div>
                    }
                  </fieldset>
                </form>
              }
            </div>
            <hilos-form-error [message]="refusal()" [dataId]="errorId()" />
          </div>
        </ng-template>
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="busy() || stepUpBusy()"
            data-id="profile-sign-in-add-cancel"
            (click)="requestClose()"
          >
            Cancel
          </button>
          @if (step() === 'step-up') {
            <button
              hilosLoadingButton
              type="submit"
              [attr.form]="baseId + '-step-up'"
              class="btn btn-primary"
              [loading]="stepUpBusy()"
              data-id="profile-sign-in-add-step-up-confirm"
            >
              {{ stepUpCopy.confirm }}
            </button>
          } @else if (step() !== 'choose' && step() !== 'refused') {
            <button
              type="button"
              class="btn btn-outline-secondary"
              [disabled]="busy() || stepUpBusy()"
              data-id="profile-sign-in-add-back"
              (click)="flow().back()"
            >
              Back
            </button>
            <button
              hilosLoadingButton
              type="submit"
              [attr.form]="baseId + '-add'"
              class="btn btn-primary"
              [loading]="busy()"
              [disabled]="!addValid()"
              [attr.data-id]="submitId()"
            >
              {{
                step() === 'password-email' || step() === 'phone-number'
                  ? 'Send code'
                  : 'Save'
              }}
            </button>
          }
        </ng-template>
      </hilos-modal>
    </section>
  `,
})
export class HilosProfileSignInPage {
  readonly context = input.required<HilosAuthContext>()
  private readonly scopes = computed(() => this.context().scopes)
  private readonly actionLifecycle = computed(() => this.context().actions)
  protected readonly methods = signal<readonly HilosProfileSignInMethod[]>([])
  private readonly methodsSignal = computed(() =>
    createHilosProfileSignInMethods(this.scopes()),
  )
  private readonly subtitlesSignal = computed(() => {
    const methods = this.methodsSignal()
    return computedSignal(
      () =>
        new Map(
          methods
            .get()
            .map(
              (method) =>
                [method.key, hilosProfileSignInSubtitle(method)] as const,
            ),
        ),
    )
  })
  protected readonly subtitles = signal<ReadonlyMap<string, string>>(new Map())
  private readonly offered = signal<readonly AuthMethodEntry[]>([])
  protected readonly passkeySupported = isPasskeySupported()
  /** What the account can still add: the chooser's buttons and the warning's. */
  protected readonly ways = computed(() =>
    hilosProfileAddableWays(
      this.methods(),
      this.offered(),
      this.passkeySupported,
    ),
  )
  protected readonly passkeyOnly = computed(() =>
    isHilosProfilePasskeyOnly(this.methods()),
  )
  protected readonly passkeyOnlyWays = computed(() =>
    this.ways().filter((way) => way.kind !== 'passkey'),
  )
  /** The button that asked for the dialog; it alone spins while it opens. */
  protected readonly addPressed = signal<string | null>(null)
  protected readonly baseId = `hilos-profile-sign-in-${signInSequence++}`
  protected readonly copy = HILOS_PROFILE_SIGN_IN_COPY
  protected readonly stepUpCopy = HILOS_STEP_UP_COPY
  protected readonly sendProgressRowClass = SEND_PROGRESS_ROW_CLASS
  protected readonly sendProgressDetailsClass = SEND_PROGRESS_DETAILS_CLASS
  protected readonly sendAgainLabel = SEND_AGAIN_LABEL
  protected readonly authMethodIcon = hilosAuthMethodIcon
  protected readonly profileSignInIcon = hilosProfileSignInIcon
  private readonly offeredSignal = computed(() =>
    sessionAuthMethods(this.scopes()),
  )
  protected readonly unlink = computed<HilosProfileSignInUnlink>(() =>
    createHilosProfileSignInUnlink(
      { actions: this.actionLifecycle(), scopes: this.scopes() },
      { methods: this.methodsSignal(), offered: this.offeredSignal() },
    ),
  )
  protected readonly unlinkOpen = signal(false)
  protected readonly unlinkTarget =
    signal<HilosProfileSignInUnlinkTarget | null>(null)
  protected readonly unlinkSaving = signal(false)
  protected readonly unlinkSubmitAvailable = signal(false)
  protected readonly unlinkNotice =
    signal<ReturnType<HilosProfileSignInUnlink['notice']['get']>>(null)
  protected readonly unlinkTitle = computed(() => {
    const target = this.unlinkTarget()
    return target ? `Remove ${target.title}?` : ''
  })
  protected readonly unlinkAction = signal(createHilosTrackedAction())
  protected readonly passwordFlow = computed(() =>
    createHilosProfilePasswordChangeFlow(this.context()),
  )
  protected readonly passwordStep =
    signal<HilosProfilePasswordChangeStep>('closed')
  protected readonly flow = computed(() =>
    createHilosProfileAddSignInFlow(this.context(), this.methodsSignal()),
  )
  protected readonly step = signal<HilosProfileAddSignInStep>('closed')
  protected readonly busy = signal(false)
  protected readonly refusal = signal<string | null>(null)
  protected readonly sendProgress = signal<CodeSendProgress | null>(null)
  protected readonly resendAt = signal<number | null>(null)
  protected readonly sentEmail = signal('')
  protected readonly sentPhone = signal('')
  protected readonly addAsksBeforeClosing = signal(false)
  protected readonly stepUpOpening = signal<HilosStepUpOpening | null>(null)
  protected readonly stepUpRefusal = signal<string | null>(null)
  protected readonly stepUpSendProgress = signal<CodeSendProgress | null>(null)
  protected readonly stepUpBusy = signal(false)
  protected readonly pendingProvider = signal<string | null>(null)
  /** The dialog's title: the confirmation step names itself. */
  protected readonly addTitle = computed(() =>
    this.step() === 'step-up' || this.step() === 'refused'
      ? this.stepUpCopy.title
      : 'Add a way to sign in',
  )
  /**
   * What the add dialog's calm region says: the send line of the code step on
   * screen, to the address or number its block names - the confirmation's own
   * while it stands in front of the steps. The blocks only show it
   * (accessibility.md, "Live regions").
   */
  protected readonly addSendVoice = computed(() => {
    const step = this.step()
    if (step === 'step-up') {
      const opening = this.stepUpOpening()
      return opening?.method === 'email_code' || opening?.method === 'sms_code'
        ? (sendProgressLine(
            this.stepUpSendProgress(),
            opening.destination ?? '',
          )?.text ?? '')
        : ''
    }
    if (step === 'password-code') {
      return sendProgressLine(this.sendProgress(), this.sentEmail())?.text ?? ''
    }
    if (step === 'phone-code') {
      return sendProgressLine(this.sendProgress(), this.sentPhone())?.text ?? ''
    }
    return ''
  })
  protected readonly draft = signal(emptyDraft())
  private readonly addBody = viewChild<ElementRef<HTMLElement>>('addBody')
  protected readonly addDirty = computed(
    () =>
      Object.values(this.draft()).some((value) => value !== '') ||
      this.addAsksBeforeClosing(),
  )
  protected readonly fields = computed(() => {
    const step = this.step()
    const passwordFields = [
      {
        key: 'newPassword' as const,
        label: 'New password',
        type: 'password',
        autocomplete: 'new-password',
        dataId: 'profile-add-password-new',
      },
    ]
    const codeField = {
      key: 'code' as const,
      label: 'Code',
      type: 'text',
      autocomplete: 'one-time-code',
      dataId:
        step === 'phone-code'
          ? 'profile-add-sms-code'
          : 'profile-add-password-code',
    }
    return step === 'password-email'
      ? [
          {
            key: 'email' as const,
            label: 'Email',
            type: 'email',
            autocomplete: 'email',
            dataId: 'profile-add-password-email',
          },
        ]
      : step === 'phone-number'
        ? [
            {
              key: 'phone' as const,
              label: 'Phone number',
              type: 'tel',
              autocomplete: 'tel',
              dataId: 'profile-add-sms-phone',
            },
          ]
        : step === 'phone-code'
          ? [codeField]
          : step === 'password-new'
            ? passwordFields
            : step === 'password-code'
              ? [codeField, ...passwordFields]
              : []
  })
  protected readonly addValid = computed(
    () =>
      this.fields().every(
        (field) =>
          (field.type === 'password'
            ? this.draft()[field.key]
            : this.draft()[field.key].trim()) !== '',
      ) &&
      (!this.step().startsWith('password-') ||
        this.step() === 'password-email' ||
        this.draft().newPassword.length >= PASSWORD_MIN),
  )
  protected readonly submitId = computed(() =>
    this.step() === 'phone-number'
      ? 'profile-add-sms-request'
      : this.step() === 'phone-code'
        ? 'profile-add-sms-confirm'
        : this.step() === 'password-email'
          ? 'profile-add-password-request'
          : 'profile-add-password-save',
  )
  protected readonly errorId = computed(() =>
    this.step().startsWith('phone-')
      ? 'profile-add-sms-error'
      : this.step().startsWith('password-')
        ? 'profile-add-password-error'
        : 'profile-sign-in-add-error',
  )

  constructor() {
    effect((onCleanup) => {
      const flow = this.passwordFlow()
      this.passwordStep.set(flow.step.get())
      const off = subscribeSignal(flow.step, (value) =>
        this.passwordStep.set(value),
      )
      onCleanup(() => {
        off()
        flow.dispose()
      })
    })
    effect((onCleanup) => {
      const methods = this.methodsSignal()
      this.methods.set(methods.get())
      onCleanup(subscribeSignal(methods, (value) => this.methods.set(value)))
    })
    effect((onCleanup) => {
      const subtitles = this.subtitlesSignal()
      this.subtitles.set(subtitles.get())
      onCleanup(
        subscribeSignal(subtitles, (value) => this.subtitles.set(value)),
      )
    })
    effect((onCleanup) => {
      const offered = this.offeredSignal()
      this.offered.set(offered.get())
      onCleanup(subscribeSignal(offered, (value) => this.offered.set(value)))
    })
    effect((onCleanup) => {
      const unlink = this.unlink()
      unlink.start()
      const stop = [
        mirrorHilosSignal(unlink.openState, this.unlinkOpen),
        mirrorHilosSignal(unlink.target, this.unlinkTarget),
        mirrorHilosSignal(unlink.saving, this.unlinkSaving),
        mirrorHilosSignal(unlink.submitAvailable, this.unlinkSubmitAvailable),
        mirrorHilosSignal(unlink.notice, this.unlinkNotice),
      ]
      onCleanup(() => {
        stop.forEach((release) => release())
        unlink.dispose()
      })
    })
    effect((onCleanup) => {
      const flow = this.flow()
      this.step.set(flow.step.get())
      this.busy.set(flow.busy.get())
      this.refusal.set(flow.refusal.get())
      this.sendProgress.set(flow.sendProgress.get())
      this.resendAt.set(flow.resendAt.get())
      this.sentEmail.set(flow.email.get())
      this.sentPhone.set(flow.phone.get())
      this.addAsksBeforeClosing.set(flow.asksBeforeClosing.get())
      this.stepUpOpening.set(flow.stepUp.opening.get())
      this.stepUpRefusal.set(flow.stepUp.refusal.get())
      this.stepUpSendProgress.set(flow.stepUp.sendProgress.get())
      this.stepUpBusy.set(flow.stepUp.busy.get())
      this.pendingProvider.set(flow.provider.get())
      const stops = [
        subscribeSignal(flow.step, (value) => {
          this.step.set(value)
          this.draft.update((draft) => ({ ...draft, code: '' }))
        }),
        subscribeSignal(flow.busy, (value) => this.busy.set(value)),
        subscribeSignal(flow.refusal, (value) => this.refusal.set(value)),
        subscribeSignal(flow.sendProgress, (value) =>
          this.sendProgress.set(value),
        ),
        subscribeSignal(flow.resendAt, (value) => this.resendAt.set(value)),
        subscribeSignal(flow.email, (value) => {
          this.sentEmail.set(value)
          this.draft.update((draft) => ({ ...draft, code: '' }))
        }),
        subscribeSignal(flow.phone, (value) => {
          this.sentPhone.set(value)
          this.draft.update((draft) => ({ ...draft, code: '' }))
        }),
        subscribeSignal(flow.asksBeforeClosing, (value) =>
          this.addAsksBeforeClosing.set(value),
        ),
        subscribeSignal(flow.stepUp.opening, (value) =>
          this.stepUpOpening.set(value),
        ),
        subscribeSignal(flow.stepUp.refusal, (value) =>
          this.stepUpRefusal.set(value),
        ),
        subscribeSignal(flow.stepUp.sendProgress, (value) =>
          this.stepUpSendProgress.set(value),
        ),
        subscribeSignal(flow.stepUp.busy, (value) =>
          this.stepUpBusy.set(value),
        ),
        subscribeSignal(flow.provider, (value) =>
          this.pendingProvider.set(value),
        ),
      ]
      onCleanup(() => {
        for (const stop of stops) stop()
        flow.dispose()
      })
    })
    effect((onCleanup) => {
      onCleanup(
        watchHilosProfilePasswordUpdated(this.context().connection, (data) => {
          if (this.passwordFlow().step.get() !== 'closed') return
          hilosToasts.push(
            data.mode === PROFILE_PASSWORD_MODE_ADDED
              ? this.copy.passwordAdded
              : this.copy.passwordChanged,
            { severity: 'success' },
          )
        }),
      )
    })
    afterRenderEffect(() => {
      this.step()
      const dialog =
        this.addBody()?.nativeElement.closest<HTMLElement>('[role="dialog"]')
      if (dialog) focusInitial(dialog)
    })
  }
  protected title(method: HilosProfileSignInMethod): string {
    return hilosProfileSignInTitle(method, this.offered())
  }
  protected valueOf(event: Event): string {
    return (event.target as HTMLInputElement).value
  }
  protected setDraftField(
    key: keyof ReturnType<typeof emptyDraft>,
    value: string,
  ): void {
    this.draft.update((draft) => ({ ...draft, [key]: value }))
  }
  protected askUnlink(method: HilosProfileSignInMethod): void {
    if (!method.canUnlink || this.unlinkSaving()) return
    const unlink = this.unlink()
    if (!unlink.open(method.key)) return
    const target = unlink.target.get()
    if (target === null) return
    const action = createHilosTrackedAction({
      isCurrent: () =>
        unlink.target.get() === target && this.unlinkAction() === action,
    })
    this.unlinkAction.set(action)
  }
  protected closeUnlink(open: boolean): void {
    if (!open) this.unlink().close()
  }
  protected remove(): void {
    const unlink = this.unlink()
    if (unlink.saving.get() || !unlink.submitAvailable.get()) return
    void unlink.submit(this.unlinkAction().run)
  }
  protected openAdd(way?: HilosProfileAddableWay): void {
    this.addPressed.set(way === undefined ? 'add' : this.wayKey(way))
    this.draft.set(emptyDraft())
    void this.flow().open(way)
  }
  protected wayKey(way: HilosProfileAddableWay): string {
    return way.kind === 'provider' ? way.key : way.kind
  }
  protected passkeyOnlyWayId(way: HilosProfileAddableWay): string {
    return way.kind === 'provider'
      ? `profile-sign-in-passkey-only-link-${way.key}`
      : `profile-sign-in-passkey-only-${way.kind}`
  }
  protected passkeyOnlyWayLabel(way: HilosProfileAddableWay): string {
    switch (way.kind) {
      case 'password':
        return this.copy.addPassword
      case 'phone':
        return this.copy.addPhone
      case 'provider':
        return this.copy.linkProvider.replace('{name}', way.name)
      case 'passkey':
        return 'Passkey'
    }
  }
  protected closeAdd(open: boolean): void {
    if (!open) this.flow().close()
  }
  protected async submitAdd(): Promise<void> {
    if (!this.addValid() || this.busy()) return
    const draft = this.draft()
    switch (this.step()) {
      case 'password-new':
        await this.flow().submitPasswordNew(draft.newPassword)
        break
      case 'password-email':
        await this.flow().submitPasswordEmail(draft.email.trim())
        break
      case 'password-code':
        await this.flow().submitPasswordCode(
          draft.code.trim(),
          draft.newPassword,
        )
        break
      case 'phone-number':
        await this.flow().submitPhone(draft.phone.trim())
        break
      case 'phone-code':
        await this.flow().submitPhoneCode(draft.code.trim())
        break
    }
  }
  protected sendAgainAdd(): void {
    this.draft.update((draft) => ({ ...draft, code: '' }))
    void this.flow().sendAgain()
  }
}
