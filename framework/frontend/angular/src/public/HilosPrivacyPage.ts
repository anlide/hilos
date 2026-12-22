// The public Privacy page reads the policy and the reader's standing from one
// page answer. The project supplies an optional introduction. The browser erase
// stays available without a policy or a socket; its result belongs to the erase,
// independently of legal refreshes and of the new guest session.
// The browser values are erased synchronously before forgetting the in-memory
// protected-mode pass and dispatching the server erase. Nothing starts on render.
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  input,
  effect,
  inject,
  PLATFORM_ID,
  signal,
} from '@angular/core'
import { isPlatformBrowser } from '@angular/common'
import {
  createHilosBrowserEraseWindow,
  createSignal,
  HILOS_BROWSER_VALUES,
  createHilosLegalPrivacyStore,
  describeHilosLegalPrivacyReader,
  formatHilosLegalDate,
  hilosLegalReconsentPerson,
  hilosReaderDisplay,
  LEGAL_PRIVACY_COPY,
  LEGAL_RECONSENT_COPY,
  sessionAccountStanding,
  subscribeSignal,
  type HilosLegalContext,
  type HilosLegalPrivacy,
  type HilosLegalPrivacyStore,
  type HilosLegalAgreement,
  type HilosAccountStanding,
  type HilosBrowserEraseTarget,
  type HilosBrowserEraseWindow,
  type HilosBrowserValue,
  type HilosStaticPageNavigation,
} from '@hilos/core/base'

import { HilosStaticPage } from '../HilosStaticPage.js'
import { HilosFormError } from '../HilosFormError.js'
import { HilosModal } from '../HilosModal.js'
import { LoadingButton } from '../LoadingButton.js'
import { HilosLegalChanges } from '../legal/HilosLegalChanges.js'
import { HilosLegalDocumentReader } from '../legal/HilosLegalDocumentReader.js'
import { HilosLegalRevisionText } from '../legal/HilosLegalRevisionText.js'
import { hilosSignal, mirrorHilosSignal } from '../hilosSignal.js'
import { createHilosTrackedAction } from '../hilosTrackedAction.js'
import { HilosPrivacyEraseModal } from './HilosPrivacyEraseModal.js'

/**
 * The public policy reader, its text and the browser erase with its outcome.
 */
@Component({
  selector: 'hilos-privacy-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosPrivacyEraseModal,
    HilosStaticPage,
    HilosFormError,
    HilosModal,
    LoadingButton,
    HilosLegalChanges,
    HilosLegalDocumentReader,
    HilosLegalRevisionText,
  ],
  template: `
    <hilos-static-page
      title="Privacy"
      icon="bi-shield-lock"
      subtitle="What this project keeps about you: the revision in force, every one before it, and wiping this browser."
      [navigation]="navigation()"
    >
      @if (line().state !== 'unpublished') {
        <div
          class="mb-4"
          data-id="privacy-reader"
          [attr.data-state]="line().state"
        >
          <hilos-legal-document-reader
            [line]="line()"
            [copy]="copy"
            [accepting]="accepting()"
            [refusal]="comparing() ? null : refusal()"
            (accept)="onAccept()"
            (compare)="comparing.set(true)"
          />
        </div>
      }

      <ng-content />

      @if (privacy() === undefined) {
        <p class="text-body-secondary" data-id="privacy-loading">
          {{ copy.loading }}
        </p>
      } @else if (privacy() === null) {
        <p class="text-body-secondary" data-id="privacy-none">
          {{ copy.nonePublished }}
        </p>
      } @else if (privacy(); as section) {
        <div data-id="privacy-text">
          <hilos-legal-revision-text [clauses]="section.clauses" />
        </div>
      }

      <section class="border rounded p-3 mt-4 mb-3">
        <h2 class="h6 text-uppercase text-body-secondary mb-2">
          Erase everything stored on this device
        </h2>

        @if (swept() === null) {
          <p class="small text-body-secondary">
            Signs you out and clears every cookie and local value this site has
            kept &mdash; as if you had never opened it.
          </p>
          <!-- Never disabled, in any state, including with the socket down: a
        control that is off and cannot say why is the defect HIL-661 exists to
        fix, and the browser half runs offline just as well. -->
          <button
            type="button"
            class="btn btn-outline-danger btn-sm"
            data-id="privacy-erase"
            (click)="openErase()"
          >
            <i class="bi bi-eraser me-1" aria-hidden="true"></i>
            Erase and sign out
          </button>
        }
        <div role="status" aria-live="polite">
          @if (swept(); as done) {
            <div
              data-id="privacy-erase-done"
              class="alert mb-0"
              [class.alert-success]="eraseRefusal() === null"
              [class.alert-warning]="eraseRefusal() !== null"
            >
              <p class="small mb-2">
                {{ done.length }} of the things this browser kept were erased.
              </p>
              <ul class="small mb-2 ps-3">
                @for (label of done; track label) {
                  <li>{{ label }}</li>
                }
              </ul>
              @if (eraseRefusal() !== null) {
                <p class="small mb-2" data-id="privacy-erase-partial">
                  The values above are gone, but this browser's session could
                  not be ended: {{ eraseRefusal() }}
                </p>
              } @else {
                <p class="small mb-2">
                  This browser's session was ended and a new one begun, so the
                  sign-in cookie is not the one it arrived with. Other tabs come
                  back on the new one, signed out.
                </p>
              }
              <p class="small mb-0">
                Nothing about your account changed. This is not account
                deletion.
              </p>
            </div>
          }
        </div>
      </section>

      <hilos-privacy-erase-modal
        [open]="confirming()"
        (openChange)="closeErase($event)"
        [labels]="eraseTarget()?.labels ?? []"
        [busy]="eraseSaving()"
        [action]="eraseAction()"
        (confirm)="onConfirm()"
      />
      <hilos-modal
        [open]="changes() !== null"
        [busy]="accepting()"
        [title]="changesTitle()"
        initialFocus="dialog"
        size="wide"
        (openChange)="closeChanges($event)"
      >
        @if (changes(); as shown) {
          <div data-id="privacy-changes-modal">
            <hilos-legal-changes
              [changes]="shown.changes"
              [fromLabel]="publishedOf(shown.fromRevisionId)"
              [toLabel]="publishedOf(shown.toRevisionId)"
            />
            @if (line().canAccept) {
              <div class="mt-3">
                <hilos-form-error
                  [message]="refusal()"
                  dataId="privacy-changes-refusal"
                  [announce]="true"
                />
              </div>
            }
          </div>
        }
        <ng-template #modalActions let-requestClose="requestClose"
          ><button
            type="button"
            class="btn btn-secondary"
            data-id="privacy-changes-close"
            [disabled]="accepting()"
            (click)="requestClose()"
          >
            {{ reconsentCopy.close }}
          </button>
          @if (line().canAccept) {
            <button
              hilosLoadingButton
              class="btn-primary"
              data-id="privacy-changes-accept"
              [loading]="accepting()"
              (click)="onAccept()"
            >
              {{ reconsentCopy.accept }}
            </button>
          }
        </ng-template>
      </hilos-modal>
    </hilos-static-page>
  `,
})
export class HilosPrivacyPage {
  /** Optional navigation across sibling public pages. */
  readonly navigation = input<HilosStaticPageNavigation>()

  /** The connection, scopes and action lifecycle for public reading and browser erase. */
  readonly context = input.required<HilosLegalContext>()

  private readonly platformId = inject(PLATFORM_ID)
  protected readonly copy = LEGAL_PRIVACY_COPY
  protected readonly reconsentCopy = LEGAL_RECONSENT_COPY
  protected readonly store = computed<HilosLegalPrivacyStore>(() =>
    createHilosLegalPrivacyStore(this.context()),
  )
  protected readonly privacy = signal<HilosLegalPrivacy | null | undefined>(
    undefined,
  )
  protected readonly agreement = signal<HilosLegalAgreement | null | undefined>(
    undefined,
  )
  protected readonly accepting = signal(false)
  protected readonly refusal = signal<string | null>(null)
  protected readonly standing = signal<HilosAccountStanding | null>(null)
  protected readonly person = hilosSignal(hilosLegalReconsentPerson)
  private readonly readerDisplay = hilosSignal(hilosReaderDisplay)
  /** Whether the comparison of the held revision with the one in force is open. */
  protected readonly comparing = signal(false)

  protected readonly line = computed(() => {
    this.readerDisplay()
    return describeHilosLegalPrivacyReader(this.privacy(), this.agreement(), {
      person: this.person(),
      frozen: this.standing()?.frozen === true,
      now: Date.now(),
    })
  })
  protected readonly changes = computed(() =>
    this.comparing() && this.line().canCompare
      ? (this.privacy()?.changes ?? null)
      : null,
  )
  protected readonly changesTitle = computed(() => {
    const changes = this.changes()
    return changes === null
      ? ''
      : this.copy.changesTitle
          .replace('{from}', this.publishedOf(changes.fromRevisionId))
          .replace('{to}', this.publishedOf(changes.toRevisionId))
  })
  constructor() {
    const context = this.context
    this.eraseWindow = createHilosBrowserEraseWindow({
      actions: { dispatch: (...args) => context().actions.dispatch(...args) },
      connection: {
        get sessionCookieName() {
          return context().connection.sessionCookieName
        },
        get sessionCookieDomain() {
          return context().connection.sessionCookieDomain
        },
        forgetProtectedModePass: () =>
          context().connection.forgetProtectedModePass(),
      },
      values: this.eraseValues,
    })

    effect((onCleanup) => {
      if (!isPlatformBrowser(this.platformId)) return
      this.comparing.set(false)
      const store = this.store()
      const standing = sessionAccountStanding(this.context().scopes)
      const stop = store.start()
      this.privacy.set(store.privacy.get())
      this.agreement.set(store.agreement.get())
      this.accepting.set(store.accepting.get())
      this.refusal.set(store.refusal.get())
      this.standing.set(standing.get())
      const off = [
        subscribeSignal(store.privacy, (value) => this.privacy.set(value)),
        subscribeSignal(store.agreement, (value) => this.agreement.set(value)),
        subscribeSignal(store.accepting, (value) => this.accepting.set(value)),
        subscribeSignal(store.refusal, (value) => this.refusal.set(value)),
        subscribeSignal(standing, (value) => this.standing.set(value)),
      ]
      onCleanup(() => {
        for (const unsubscribe of off) unsubscribe()
        stop()
      })
    })
    effect((onCleanup) => {
      if (!isPlatformBrowser(this.platformId)) return
      const erase = this.eraseWindow
      erase.start()
      const off = [
        mirrorHilosSignal(erase.openState, this.confirming),
        mirrorHilosSignal(erase.target, this.eraseTarget),
        mirrorHilosSignal(erase.saving, this.eraseSaving),
        mirrorHilosSignal(erase.swept, this.swept),
        mirrorHilosSignal(erase.refusal, this.eraseRefusal),
      ]
      onCleanup(() => {
        off.forEach((release) => release())
        erase.dispose()
      })
    })
    // A comparison that has nothing left to show - accepted, or the revision moved - is closed, not parked.
    effect(() => {
      if (this.changes() === null) this.comparing.set(false)
    })
  }

  /**
   * The publication day of a revision the page lists, or its id when it lists none.
   *
   * @param revisionId The revision.
   */
  protected publishedOf(revisionId: string): string {
    this.readerDisplay()
    const revision = this.privacy()?.revisions.find(
      (item) => item.revisionId === revisionId,
    )

    return revision ? formatHilosLegalDate(revision.publishedOn) : revisionId
  }

  protected async onAccept(): Promise<void> {
    if (this.line().canAccept && (await this.store().accept()))
      this.comparing.set(false)
  }

  protected closeChanges(open: boolean): void {
    if (!open) this.comparing.set(false)
  }

  /** The project's own declarations, swept beside the framework's. */
  readonly values = input<readonly HilosBrowserValue[]>([])

  /** Everything this browser is declared to hold: the framework's list plus the project's. */
  protected readonly registry = computed(() => [
    ...HILOS_BROWSER_VALUES,
    ...this.values(),
  ])
  private readonly eraseValues = createSignal<readonly HilosBrowserValue[]>([])
  private readonly eraseWindow: HilosBrowserEraseWindow

  /** Whether the confirmation is open. */
  protected readonly confirming = signal(false)
  protected readonly eraseTarget = signal<HilosBrowserEraseTarget | null>(null)
  protected readonly eraseSaving = signal(false)

  /** What the erase did, once it has run; null while the block is still an offer. */
  protected readonly swept = signal<readonly string[] | null>(null)
  protected readonly eraseRefusal = signal<string | null>(null)

  protected readonly eraseAction = signal(createHilosTrackedAction())

  protected openErase(): void {
    this.eraseValues.set(this.registry())
    const erase = this.eraseWindow
    if (!erase.open()) return
    const target = erase.target.get()
    if (target === null) return
    const action = createHilosTrackedAction({
      isCurrent: () =>
        erase.target.get() === target && this.eraseAction() === action,
    })
    this.eraseAction.set(action)
  }

  protected closeErase(open: boolean): void {
    if (!open) this.eraseWindow.close()
  }

  protected onConfirm(): Promise<void> {
    const erase = this.eraseWindow
    if (erase.saving.get()) return Promise.resolve()
    return erase.submit(this.eraseAction().run)
  }
}
