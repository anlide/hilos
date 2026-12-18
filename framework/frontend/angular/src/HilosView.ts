// HilosView — the routed outlet (the `<router-outlet>` of the SDK). It mirrors
// the core navigator's current route and renders the component the project
// mapped to that page key, swapping it in place as navigation changes the
// route. A page subscription error (subscription_page_error) takes precedence
// over the mapped component: the full-page ErrorPage shows instead. An unmapped
// page renders nothing. The router must be provided at the app root
// (HILOS_ROUTER).
//
// A page is held back until its code and subscription answer are ready: showing
// it earlier means showing a page the server may be about to deny, and taking
// it away again one round trip later. Core composes both waits. The marker names
// the outcome — loading, error or ready — so the state is readable from the DOM
// rather than guessed from whichever element happened to render first.
//
// What stands in the page's place while it waits is a skeleton, not white
// (HIL-983): the one the project declared for that page key in `pageSkeletons`,
// or the default HilosSkeleton. It rises only once the wait has outlasted
// DEFAULT_SKELETON_DELAY_MS, so a page that answers quickly never flashes gray
// bars, and the outlet announces it once for the whole page — the bars inside are
// decorative. The frame takes the page's full height, so a project skeleton can
// lay out the way its page does. Only the FIRST answer is waited for: a
// resubscription after a reconnect keeps the page on screen and raises no
// skeleton.
//
// Navigation leaves an inert copy of the old page in place until the new
// answer, error, or skeleton arrives (HIL-1146). The router announces departure
// before Angular replaces the live view; the core binding owns the copy and
// dims it with the Bootstrap classes it sets over the template's fade show.
//
// It also hosts the auth gate (HIL-165): when the project registers an
// `authSurface`, an anonymous 401 mounts that surface IN PLACE of ErrorPage, and
// the `authGate`'s modal shows the same surface over the live page for a gated
// action. Both dismiss and resume through the core gate — no navigation. Omit
// the pair and behavior is unchanged: a 401 renders ErrorPage like any status.
//
// A page shell may take over the refusal of its own deleted resource (HIL-1603):
// the outlet provides its retainForResourceDeletion to the page it mounts
// (HILOS_PAGE_ERROR_BOUNDARY), and while the core state holds the page on such a
// refusal (retainedOnError) the outlet draws no ErrorPage of its own and leaves
// the mounted page where it is — the same branch and the same outlet, so the
// same instance, and the windows it keeps open with their drafts — for the shell
// to draw the error in place of its content. Every other refusal still replaces
// the page here.
import { NgComponentOutlet } from '@angular/common'
import {
  afterRenderEffect,
  afterNextRender,
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  ElementRef,
  effect,
  inject,
  Injector,
  input,
  signal,
  viewChild,
} from '@angular/core'
import type { Type } from '@angular/core'
import {
  ACCESS_LOSS_COPY,
  AUTH_SURFACE_HEADING_ID,
  authGateClosesOnPageTurn,
  bindPageDeparture,
  computedSignal,
  createDeferredFlagState,
  createPageViewState,
  DEFAULT_SKELETON_DELAY_MS,
  focusInitial,
  hilosAccessLossReason,
  HilosPages,
  isEndedSessionReason,
  subscribeSignal,
} from '@hilos/core/base'
import type { AuthGate, PageView } from '@hilos/core/base'

import { ErrorPage } from './ErrorPage.js'
import { HilosModal } from './HilosModal.js'
import { HilosSkeleton } from './HilosSkeleton.js'
import { HILOS_PAGE_ERROR_BOUNDARY } from './hilosPageErrorBoundaryToken.js'
import { hilosSignal } from './hilosSignal.js'
import { HILOS_ROUTER } from './hilosRouterToken.js'

/** The shared latch that closes and clears an old page after access is lost. */
const ACCESS_LOST = computedSignal(() => hilosAccessLossReason.get() !== null)

/**
 * Renders the component mapped to the navigator's current page, the sign-in
 * surface when the page is gated by an anonymous 401, or the full-page error
 * surface for any other subscription error.
 */
@Component({
  selector: 'hilos-view',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [NgComponentOutlet, ErrorPage, HilosModal, HilosSkeleton],
  template: `
    <div
      data-id="hilos-page-state"
      [attr.data-state]="pageState()"
      hidden
    ></div>
    <div #pageSlot class="hilos-shell-slot" data-id="hilos-page-slot">
      <div #accessLossSurface tabindex="-1">
        <div role="status" aria-live="polite">
          @if (sessionEnded()) {
            <p class="alert alert-warning" data-id="access-loss-notice">
              {{ sessionEndedCopy() }}
            </p>
          }
        </div>
        @if (showAuthInPlace() && authSurfaceType()) {
          <ng-container [ngComponentOutlet]="authSurfaceType()" />
        }
      </div>
      @if (!showAuthInPlace()) {
        @if (ownError(); as error) {
          <hilos-error-page [error]="error" />
        } @else if (!pageLoading()) {
          <!-- A held page skips the branch above and stays in this one: the
          branch and the outlet are what keep its instance, so no wrapper may move
          the page out of them. -->
          <ng-container
            [ngComponentOutlet]="view() ?? null"
            [ngComponentOutletInjector]="pageInjector"
          />
        } @else if (showSkeleton()) {
          <div class="h-100" data-id="hilos-page-skeleton">
            <span class="visually-hidden" role="status">Loading…</span>
            @if (skeleton(); as declared) {
              <ng-container [ngComponentOutlet]="declared" />
            } @else {
              <hilos-skeleton />
            }
          </div>
        }
      }
    </div>
    <div
      #pageDeparture
      class="fade show position-absolute top-0 start-0 w-100 h-100 z-0 pe-none d-none"
      data-id="hilos-page-departure"
      aria-hidden="true"
      inert
    ></div>
    <!-- No title of its own: the sign-in surface is identifier-first (HIL-423),
    so what the screen is called changes with the step the person is on, and only
    the surface knows that. It renders its own heading in the body. The dialog is
    still NAMED — the mandated rule (docs/agents/frontend/accessibility.md) has
    every modal expose role=dialog + aria-modal + an accessible name — and it
    takes that name from the very heading the surface draws (HIL-832), so the
    name a screen reader announces is the text a sighted person reads, on every
    step. The fixed aria-label stays behind it as the fallback: authSurface is a
    public extension point, and a project surface that carries no such heading
    has to degrade to a dialog named "Sign in", not to a dialog named nothing.

    Never while the same surface is already shown IN PLACE: the gate opens the
    modal for an ack as well as for a gated action (HIL-422), and on a 401'd page
    that would draw a second copy of the surface over the first — two machines,
    two subscriptions, and every control on screen twice. The gate's resume closes
    both states in one move, so nothing is left holding a modal nobody can see.

    Leaving the page closes it as a dismiss; a sign-in, a sign-out and a new
    session leave it to the gate (authGateClosesOnPageTurn). -->
    @if (authSurfaceType() && authGate() && !showAuthInPlace()) {
      <hilos-modal
        [open]="modalOpen()"
        [aria-label]="'Sign in'"
        [aria-labelledby]="headingId"
        initialFocus="inner"
        [closeOnPageTurn]="closesOnPageTurn"
        (cancel)="onModalDismiss()"
      >
        <!-- Gated HERE and not by the modal's own @if around <ng-content/>:
        Angular creates projected content in the view that DECLARES it, so an
        outlet written as modal content would be built the moment this block
        renders and would then live for the life of the page — one surface,
        mounted at boot, with its countdown ticking and its auth_converge
        subscription open, showing whatever screen the last sign-in left behind.
        The Vue peer gets this from a slot behind v-if and the React one from a
        modal that returns null while closed; on this side the open state has to
        be read where the outlet is written. -->
        @if (modalOpen()) {
          <ng-container [ngComponentOutlet]="authSurfaceType()" />
        }
      </hilos-modal>
    }
  `,
})
export class HilosView {
  /** Maps a page key to the component rendered while that page is current. */
  readonly pages = input.required<Record<string, PageView<Type<unknown>>>>()
  /**
   * Maps a page key to the skeleton that page shows while it waits for its first
   * answer; a page not in the map shows HilosSkeleton.
   */
  readonly pageSkeletons = input<Record<string, Type<unknown>>>({})
  /**
   * The project's sign-in surface (HIL-364), mounted in place of ErrorPage on an
   * anonymous 401 and inside the auth modal for a gated action. Omit it and a
   * 401 renders ErrorPage.
   */
  readonly authSurface = input<Type<unknown>>()
  /** The auth gate driving the sign-in modal and the resume-on-auth. */
  readonly authGate = input<AuthGate>()

  // A module constant is invisible to an Angular template, so the id the auth
  // surface names this modal by reaches the markup through a field.
  protected readonly headingId = AUTH_SURFACE_HEADING_ID

  // Which page turns close the sign-in modal, for the same reason a field.
  protected readonly closesOnPageTurn = authGateClosesOnPageTurn

  private readonly router = inject(HILOS_ROUTER)
  private readonly destroyRef = inject(DestroyRef)
  private readonly pageSlot =
    viewChild.required<ElementRef<HTMLElement>>('pageSlot')
  private readonly pageDeparture =
    viewChild.required<ElementRef<HTMLElement>>('pageDeparture')
  private readonly accessLossSurface =
    viewChild.required<ElementRef<HTMLElement>>('accessLossSurface')
  private readonly accessLossReason = hilosSignal(hilosAccessLossReason)
  private readonly sessionEnded = computed(
    () =>
      this.route().page !== HilosPages.PUBLIC_STATUS &&
      isEndedSessionReason(this.accessLossReason()),
  )
  protected readonly sessionEndedCopy = computed(() => {
    const reason = this.accessLossReason()
    if (reason === null || !isEndedSessionReason(reason)) return ''
    return ACCESS_LOSS_COPY[reason]
  })
  private readonly route = hilosSignal(this.router.currentRoute)
  private readonly pageViewState = createPageViewState<Type<unknown>>(
    this.router,
  )
  protected readonly view = hilosSignal(this.pageViewState.view)
  protected readonly pageError = hilosSignal(this.pageViewState.error)
  protected readonly pageLoading = hilosSignal(this.pageViewState.loading)
  private readonly retainedOnError = hilosSignal(
    this.pageViewState.retainedOnError,
  )
  // What the mounted page resolves its dependencies through: the outlet's own
  // injector with the offer to its page shell on top. One for the outlet's life,
  // so handing it over never rebuilds the page.
  protected readonly pageInjector = Injector.create({
    providers: [
      {
        provide: HILOS_PAGE_ERROR_BOUNDARY,
        useValue: this.pageViewState.retainForResourceDeletion,
      },
    ],
    parent: inject(Injector),
  })
  private readonly skeletonFlag = createDeferredFlagState(
    DEFAULT_SKELETON_DELAY_MS,
  )
  protected readonly showSkeleton = hilosSignal(this.skeletonFlag.shown)

  // The one place the three outcomes of a navigation are named. The marker
  // element carries it so a test waits for the page to be settled instead of
  // polling for an element that renders before the answer and disappears when
  // it lands.
  protected readonly pageState = computed<string>(() =>
    this.pageError() ? 'error' : this.pageLoading() ? 'loading' : 'ready',
  )

  // The refusal this outlet draws itself: every one but the one a held page's
  // shell draws in place of its content.
  protected readonly ownError = computed(() =>
    this.retainedOnError() ? null : this.pageError(),
  )

  // The project's own skeleton for the page, or null for the default one.
  protected readonly skeleton = computed<Type<unknown> | null>(() => {
    const page = this.route().page
    return page === null ? null : (this.pageSkeletons()[page] ?? null)
  })
  protected readonly authSurfaceType = computed<Type<unknown> | null>(
    () => this.authSurface() ?? null,
  )
  // An anonymous 401 with a surface registered replaces the page with it, and
  // then the modal must stand down: the same surface twice is two machines and
  // two subscriptions racing over one sign-in.
  protected readonly showAuthInPlace = computed<boolean>(
    () =>
      this.sessionEnded() ||
      (this.pageError()?.httpCode === 401 && !!this.authSurfaceType()),
  )
  // The core modal-open signal mirrored into an Angular signal: the effect
  // (re)subscribes when the gate input arrives or changes and cleans up on
  // destroy, so a duplicated reactivity engine stays harmless (multiframework).
  protected readonly modalOpen = signal(false)

  constructor() {
    afterNextRender(() => {
      const unbind = bindPageDeparture({
        router: this.router,
        slot: this.pageSlot().nativeElement,
        departure: this.pageDeparture().nativeElement,
        skeletonShown: this.skeletonFlag.shown,
        loading: this.pageViewState.loading,
        error: this.pageViewState.error,
        accessLost: ACCESS_LOST,
      })
      this.destroyRef.onDestroy(unbind)
    })
    afterRenderEffect(() => {
      if (!this.sessionEnded()) {
        return
      }
      const root = this.accessLossSurface().nativeElement
      if (
        root.isConnected &&
        root.ownerDocument.activeElement === root.ownerDocument.body
      ) {
        focusInitial(root)
      }
    })
    effect(() => {
      this.pageViewState.setPages(this.pages())
    })
    effect(() => {
      this.skeletonFlag.set(this.pageLoading())
    })
    this.destroyRef.onDestroy(() => {
      this.pageViewState.dispose()
      this.skeletonFlag.dispose()
    })
    effect((onCleanup) => {
      const gate = this.authGate()
      if (!gate) {
        this.modalOpen.set(false)

        return
      }
      this.modalOpen.set(gate.modalOpen.get())
      onCleanup(
        subscribeSignal(gate.modalOpen, (open) => this.modalOpen.set(open)),
      )
    })
  }

  // The modal only ever closes from within (Esc/backdrop/close button); route
  // that back through the gate so its state stays the single source of truth.
  protected onModalDismiss(): void {
    this.authGate()?.dismiss()
  }
}
