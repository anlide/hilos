import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  computed,
  effect,
  inject,
  input,
  signal,
} from '@angular/core'
import {
  createHilosProfileSessionEndWindows,
  createSignal,
  formatProfileDateTime,
  hilosReaderDisplay,
  type HilosProfileSession as ProfileSession,
  type HilosProfileSessionActions,
} from '@hilos/core/base'

import { injectLookOnly } from '../hilosLookOnly.js'
import { hilosSignal } from '../hilosSignal.js'
import { HilosEditNotice } from '../HilosEditNotice.js'
import { HilosFormError } from '../HilosFormError.js'
import { HilosModal } from '../HilosModal.js'
import { LoadingButton } from '../LoadingButton.js'
import {
  createHilosTrackedAction,
  type HilosTrackedAction,
} from '../hilosTrackedAction.js'

/** The shared session list, tab disclosure, and end-session controls. */
@Component({
  selector: 'hilos-profile-sessions',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosEditNotice, HilosFormError, HilosModal, LoadingButton],
  template: `
    <section aria-label="Sessions" data-id="profile-sessions">
      <p class="small text-body-secondary">
        A session is a browser that signed in. Its open tabs are listed inside
        it. Ending a session takes effect at once.
      </p>
      @if (sessions().length === 0) {
        <div class="text-body-secondary">No sessions.</div>
      } @else {
        <div>
          @for (session of sessions(); track session.id) {
            <article class="border-bottom" data-id="profile-session-row">
              <div class="d-flex flex-wrap align-items-center gap-2 py-3">
                @if (session.impersonated) {
                  <i
                    class="bi bi-people-fill fs-5 text-warning-emphasis"
                    aria-hidden="true"
                  ></i>
                } @else {
                  <i
                    class="bi bi-window fs-5 text-body-secondary"
                    aria-hidden="true"
                  ></i>
                }
                <div class="flex-grow-1 text-break">
                  <h3 class="h6 mb-1">
                    Session #{{ session.id }}
                    @if (session.current) {
                      <span
                        class="badge text-bg-success ms-1"
                        data-id="profile-session-this"
                        >this one</span
                      >
                    }
                    @if (session.impersonated) {
                      <span
                        class="badge bg-warning-subtle text-warning-emphasis ms-1"
                        data-id="profile-session-impersonated"
                        >an administrator is working as you</span
                      >
                    }
                  </h3>
                  <div data-id="profile-session-device">
                    {{ session.deviceName ?? 'Unknown device' }}
                    @if (session.browserTimeZone !== null) {
                      <span class="text-body-secondary"
                        >· {{ session.browserTimeZone }}</span
                      >
                    }
                  </div>
                  <div class="small text-body-secondary">
                    created {{ date(session.createdAt) }} · last seen
                    {{
                      session.tabs.length > 0 ? 'now' : date(session.lastSeenAt)
                    }}
                    · expires {{ date(session.expiresAt) }}
                  </div>
                </div>
                <button
                  type="button"
                  class="btn btn-link btn-sm p-0 text-decoration-none"
                  [attr.aria-expanded]="expanded().has(session.id)"
                  data-id="profile-session-tabs"
                  (click)="toggleTabs(session.id)"
                >
                  <i
                    class="bi"
                    [class.bi-caret-down-fill]="expanded().has(session.id)"
                    [class.bi-caret-right-fill]="!expanded().has(session.id)"
                    aria-hidden="true"
                  ></i>
                  tabs: {{ session.tabs.length }}
                </button>
                @if (!session.current && !session.impersonated) {
                  <button
                    type="button"
                    class="btn btn-outline-danger btn-sm"
                    data-id="profile-session-revoke"
                    (click)="openEnd(session.id)"
                  >
                    Revoke
                  </button>
                }
              </div>
              @if (expanded().has(session.id)) {
                <div class="bg-body-tertiary rounded-2 mb-2 px-2 py-1">
                  @if (session.tabs.length === 0) {
                    <p class="text-body-secondary small mb-0">
                      No open tabs: the sign-in stays valid, but the browser is
                      closed right now.
                    </p>
                  } @else {
                    <ul class="list-unstyled mb-0">
                      @for (tab of session.tabs; track tab.acceptKey) {
                        <li
                          class="d-flex flex-wrap align-items-center gap-2 py-1"
                          data-id="profile-session-tab"
                        >
                          <i
                            class="bi bi-plug text-body-secondary"
                            aria-hidden="true"
                          ></i>
                          <code>{{ shortKey(tab.acceptKey) }}</code>
                          <span class="small text-body-secondary"
                            >opened {{ tabDate(tab.connectedAt) }}</span
                          >
                          @if (tab.current) {
                            <!-- A newline between the tags is dropped, so the
                                 boundary is its own text node, and only while
                                 this tab is shown. -->
                            {{ ' ' }}
                            <span
                              class="small text-body-secondary"
                              data-id="profile-session-tab-this"
                              >this tab</span
                            >
                          }
                        </li>
                      }
                    </ul>
                  }
                </div>
              }
            </article>
          }
        </div>
      }
      <button
        type="button"
        class="btn btn-outline-danger btn-sm mt-3"
        [disabled]="endableCount() === 0"
        data-id="profile-sessions-end-others"
        (click)="openEndOthers()"
      >
        Sign out everywhere else
      </button>

      <hilos-modal
        #endModal
        [open]="endOpen()"
        (openChange)="onConfirmationOpenChange($event, endModal, endSession)"
        [title]="endTitle()"
        initialFocus="dialog"
        [busy]="endBusy()"
      >
        <p>
          Tabs of this session lose the account at once: where an account is
          needed, the sign-in form takes the place of the content.
        </p>
        <p>Your other sessions are not touched.</p>
        <hilos-form-error
          [message]="endAction()?.error() ?? null"
          dataId="profile-session-end-error"
          [announce]="true"
        />
        <hilos-edit-notice
          [kind]="endNotice()?.kind ?? null"
          [text]="endNotice()?.text ?? ''"
          dataId="profile-session-end-notice"
        />
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="endBusy()"
            (click)="requestClose()"
          >
            Cancel
          </button>
          <button
            hilosLoadingButton
            class="btn-danger"
            [loading]="endBusy()"
            [disabled]="!endAvailable()"
            data-id="profile-session-end-confirm"
            (click)="confirmEnd()"
          >
            End
          </button>
        </ng-template>
      </hilos-modal>

      <hilos-modal
        #endOthersModal
        [open]="endOthersOpen()"
        (openChange)="
          onConfirmationOpenChange($event, endOthersModal, endOtherSessions)
        "
        title="Sign out everywhere else"
        initialFocus="dialog"
        [busy]="endOthersBusy()"
      >
        <p>
          Other sessions that will end:
          <strong data-id="profile-sessions-end-others-count">{{
            endableCount()
          }}</strong
          >.
        </p>
        <p>
          Their tabs lose the account at once: where an account is needed, the
          sign-in form takes the place of the content.
        </p>
        <p>This session stays signed in.</p>
        <hilos-form-error
          [message]="endOthersAction()?.error() ?? null"
          dataId="profile-sessions-end-others-error"
          [announce]="true"
        />
        <hilos-edit-notice
          [kind]="endOthersNotice()?.kind ?? null"
          [text]="endOthersNotice()?.text ?? ''"
          dataId="profile-sessions-end-others-notice"
        />
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="endOthersBusy()"
            (click)="requestClose()"
          >
            Cancel
          </button>
          <button
            hilosLoadingButton
            class="btn-danger"
            [loading]="endOthersBusy()"
            [disabled]="!endOthersAvailable()"
            data-id="profile-sessions-end-others-confirm"
            (click)="confirmEndOthers()"
          >
            Sign out
          </button>
        </ng-template>
      </hilos-modal>
    </section>
  `,
})
export class HilosProfileSessions {
  readonly sessions = input.required<readonly ProfileSession[]>()
  readonly actions = input.required<HilosProfileSessionActions>()

  private readonly lookOnly = injectLookOnly()
  private readonly sessionsSource = createSignal<readonly ProfileSession[]>([])
  private readonly windows = createHilosProfileSessionEndWindows(
    {
      endSession: (id) => this.actions().endSession(id),
      endOtherSessions: () => this.actions().endOtherSessions(),
    },
    { sessions: this.sessionsSource },
  )

  protected readonly expanded = signal<ReadonlySet<number>>(new Set())
  protected readonly endSession = this.windows.endSession
  protected readonly endOpen = hilosSignal(this.endSession.openState)
  protected readonly endBusy = hilosSignal(this.endSession.saving)
  protected readonly endAvailable = hilosSignal(this.endSession.submitAvailable)
  protected readonly endNotice = hilosSignal(this.endSession.notice)
  protected readonly endAction = signal<HilosTrackedAction | null>(null)
  private readonly endingSessionId = hilosSignal(this.endSession.target)
  protected readonly endTitle = computed(
    () => `End session #${this.endingSessionId() ?? ''}`,
  )

  protected readonly endOtherSessions = this.windows.endOtherSessions
  protected readonly endOthersOpen = hilosSignal(
    this.endOtherSessions.openState,
  )
  protected readonly endOthersBusy = hilosSignal(this.endOtherSessions.saving)
  protected readonly endOthersAvailable = hilosSignal(
    this.endOtherSessions.submitAvailable,
  )
  protected readonly endOthersNotice = hilosSignal(this.endOtherSessions.notice)
  protected readonly endOthersAction = signal<HilosTrackedAction | null>(null)
  protected readonly endableCount = hilosSignal(this.windows.endableCount)
  private readonly readerDisplay = hilosSignal(hilosReaderDisplay)

  constructor() {
    this.endSession.start()
    this.endOtherSessions.start()
    inject(DestroyRef).onDestroy(() => {
      this.endSession.dispose()
      this.endOtherSessions.dispose()
    })
    effect(() => this.sessionsSource.set(this.sessions()))
  }

  protected date(value: number | null): string {
    this.readerDisplay()
    return formatProfileDateTime(value)
  }

  protected tabDate(connectedAt: number): string {
    this.readerDisplay()
    return formatProfileDateTime(connectedAt)
  }

  /**
   * Display form of a tab key.
   *
   * Eight characters or fewer stay whole. A longer key keeps four characters
   * at each end. The list identity stays the full accept key.
   */
  protected shortKey(acceptKey: string): string {
    if (acceptKey.length <= 8) {
      return acceptKey
    }
    return `${acceptKey.slice(0, 4)}…${acceptKey.slice(-4)}`
  }

  protected toggleTabs(sessionId: number): void {
    const next = new Set(this.expanded())
    if (next.has(sessionId)) {
      next.delete(sessionId)
    } else {
      next.add(sessionId)
    }
    this.expanded.set(next)
  }

  protected onConfirmationOpenChange(
    open: boolean,
    modal: HilosModal,
    confirmation: typeof this.endSession | typeof this.endOtherSessions,
  ): void {
    if (open) return
    // The modal wrote its model before emitting. The confirmation can already
    // be saving before Angular renders busy, so restore any close it refuses.
    confirmation.close()
    modal.open.set(confirmation.openState.get())
  }

  protected openEnd(sessionId: number): void {
    if (!this.endSession.open(sessionId)) return
    const action = createHilosTrackedAction({
      isCurrent: () =>
        this.endAction() === action && this.endSession.openState.get(),
    })
    this.endAction.set(action)
  }

  protected confirmEnd(): void {
    const action = this.endAction()
    if (
      action === null ||
      this.lookOnly.locked() ||
      !this.endSession.canSubmit.get()
    )
      return
    void this.endSession.submit(action.run)
  }

  protected openEndOthers(): void {
    if (!this.endOtherSessions.open()) return
    const action = createHilosTrackedAction({
      isCurrent: () =>
        this.endOthersAction() === action &&
        this.endOtherSessions.openState.get(),
    })
    this.endOthersAction.set(action)
  }

  protected confirmEndOthers(): void {
    const action = this.endOthersAction()
    if (
      action === null ||
      this.lookOnly.locked() ||
      !this.endOtherSessions.canSubmit.get()
    )
      return
    void this.endOtherSessions.submit(action.run)
  }
}
