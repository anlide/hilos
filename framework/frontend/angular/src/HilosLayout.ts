// HilosLayout — the tier-1 application shell (sdk-packaging.md): a slot-first
// app frame a project fills rather than re-implements. The brand and nav
// regions are projected content and the routed page content is an
// ng-template marked hilosPage. It renders the top navigation bar carrying
// the brand and nav, the project's own header icons first in the right-hand
// group (a projected [actions] node: drawn with no wrapper of its own, outside
// the collapsible nav panel so it stays in the row on a narrow screen, and not
// drawn under maintenance), the shell's language icon (drawn while the tab
// knows its language) and theme icon after them, the framework admin entry (the
// gear linking to the Hilos dashboard, drawn for an admin and, in the admin
// view mode, for a viewer), the live connection indicator the SDK owns
// (core-and-connection.md), after its tracked sign-out control while a
// person stands behind the session;
// a full-width banner region below the nav carrying, in this order, the
// framework's own protected-mode strip, its impersonation strip (drawn from the
// session, with a Stop that waits for the server's answer, colored by the
// standing of the person taken over, and marked "view only" when the
// administrator may only look, HIL-1170), its account deletion strip (the
// session's own scheduled deletion, with a "Keep my account" that waits the
// same way, HIL-945), its view-mode strip (a viewer of the admin view mode on an
// admin route, HIL-1260), and the app-wide status strip a project fills (e.g. a
// trial notice) through a projected [banner] node — one live region for all,
// empty and zero-height while none is up — the content, and a footer with the
// current page's copyright mark and About this page window, Privacy, the Site
// map window for mounted public pages, and the build badge.
// The shell is a viewport column (hilos-viewport): its height is the dynamic
// viewport, with the classic viewport as the fallback, and the document does
// not scroll. Below the md breakpoint the navbar expands at, the nav and the
// banners stay in the frame and one region scrolls main with the footer after
// the content — a short page leaves the footer at the bottom of that region, a
// long page scrolls until the footer follows the content. From md up, main
// keeps the scroll and the footer stays at the bottom of the shell. A page
// either scrolls inside main or — like the chat page — fills it and scrolls an
// inner region. The brand, the gear, and the
// footer links are HilosLinks — no-refresh navigation that leaves the socket
// alive — so the shell alone moves between the project home, the admin section,
// and the public pages. While the connection reports protected mode the shell
// becomes the maintenance surface (HilosMaintenance) and keeps only the
// connection indicator — every other region of the shell links to a page the
// freeze has shut. On the very first frame there is nothing to report yet, and
// on a browser that has met maintenance here the core holds that frame back
// (HIL-613): the shell then renders only the hidden hilos-boot-state marker, so
// a reload into a frozen node never flashes the ordinary layout. While the
// session holds a blocked account the routed content gives way to the "Access
// closed" card (HilosAccountBlocked, HIL-289) — the header and footer stay,
// maintenance still comes first. The language and OAuth wait windows belong
// to the shell and can open over the current page. The "the terms have changed"
// screen is the shell's too (HIL-500): a yellow document icon right after the user region
// while a document waits for a decision, the window it opens (raised by itself
// on a sign-in in this tab), and, once the deadline has passed and the account
// is frozen, the same screen in the content's place on every page the freeze
// does not leave open — after the "Access closed" card, before the content. An
// OAuth return page that is all the content stays through it.
// Styling is Bootstrap classes only and the
// shell carries no CSS of its own (styling-rules.md); the status and admin
// icons are Bootstrap Icons (`bi-*`). In a takeover that only looks the
// controls of what is projected into the shell stand disabled and the shell's
// own do not (HILOS_TAKEOVER_VIEW_ONLY): the token reaches projected content
// through `providers`, and the shell's view meets `false` first through
// `viewProviders`. Angular cannot tell the page template from the named slots by
// injector, so a control a project projects into [brand], [nav], [actions],
// [user] or [banner] reads the takeover too — in Vue and React only the page's
// area does.
import { NgTemplateOutlet } from '@angular/common'
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  afterEveryRender,
  afterRenderEffect,
  viewChild,
  contentChild,
  computed,
  effect,
  inject,
  input,
  signal,
  untracked,
} from '@angular/core'
import type {
  ConnectionState,
  ConnectionInteractionState,
  HilosConnection,
  PageRouteMatch,
  ProtectedModeStatus,
  ReadonlySignal,
  RtStalenessStatus,
} from '@hilos/core/base'
import {
  ACCOUNT_DELETION_TICK_MS,
  ACCOUNT_STANDING_STRIP_COPY,
  bindInteractionBlock,
  createConnectionInteractionState,
  HILOS_CONNECTION_STATUS_TEXT_ID,
  closeLanguageWindow,
  closeLegalReconsent,
  createSignal,
  computedSignal,
  formatHilosDeletionStrip,
  formatHilosLegalReconsentBadge,
  hilosBuildBadge,
  hilosCopyrightMark,
  HILOS_FOOTER_PAGES,
  HILOS_FROZEN_OPEN_PAGES,
  HILOS_IMPERSONATION_STRIP_TEXT_ID,
  HILOS_PAGE_ROUTES,
  HILOS_LAYOUT_COPY,
  HILOS_VIEW_MODE_COPY,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  PROTECTED_MODE_INACTIVE,
  RT_STALENESS_FRESH,
  HilosPages,
  hilosReaderDisplay,
  hilosAccountBlocked,
  hilosAdminAccess,
  hilosAccountStanding,
  hilosDeletionStrip,
  hilosFrozenScreen,
  hilosLegalReconsent,
  hilosLegalReconsentDue,
  hilosLegalReconsentOpen,
  hilosLegalReconsentPerson,
  hilosPageAboutView,
  hilosPageCopyright,
  hilosRoutedPages,
  hilosSiteMapView,
  LEGAL_RECONSENT_COPY,
  openLegalReconsent,
  hilosImpersonation,
  hilosSignedIn,
  hilosTakeoverViewOnly,
  IMPERSONATION_STRIP_COPY,
  keepMyAccount,
  isDisplayed,
  protectedModeBannerCopy,
  registerFocusReturnFallback,
  RECONNECT_DRAGGING_COPY,
  rtStalenessLabel,
  rtStalenessCompactLabel,
  signOut,
  SIGN_OUT_COPY,
  stopImpersonation,
  subscribeSignal,
} from '@hilos/core/base'

import { HilosLink } from './HilosLink.js'
import { HilosPageTemplate } from './HilosPageTemplate.js'
import { HilosAccountBlocked } from './HilosAccountBlocked.js'
import { HilosMaintenance } from './HilosMaintenance.js'
import { LoadingButton } from './LoadingButton.js'
import { HilosToastHost } from './HilosToastHost.js'
import type { HilosToastCorner } from './hilosToastCorner.js'
import { HilosOAuthCallbackPage } from './auth/HilosOAuthCallbackPage.js'
import { HilosOAuthWaitModal } from './auth/HilosOAuthWaitModal.js'
import { HilosLanguageMenu } from './HilosLanguageMenu.js'
import { HilosLanguageWindow } from './HilosLanguageWindow.js'
import { HilosModal } from './HilosModal.js'
import { HilosLegalReconsent } from './legal/HilosLegalReconsent.js'
import { HILOS_ROUTER } from './hilosRouterToken.js'
import { HILOS_TAKEOVER_VIEW_ONLY } from './hilosLookOnly.js'
import { HILOS_CONNECTION_INTERACTION } from './hilosConnectionInteraction.js'
import { HilosThemeMenu } from './HilosThemeMenu.js'
import { hilosSignal } from './hilosSignal.js'
import { createHilosTrackedAction } from './hilosTrackedAction.js'

// Each transport state maps to a Bootstrap Icon and a Bootstrap text color:
// green while the socket is live and green on a first connect too — the person
// has only just opened the page and nothing has broken yet, so a warning color
// there would invent a problem (HIL-831) — amber once a live link has dropped
// and is being repaired, red when it is down. `connecting` and `reconnecting`
// share the in-progress icon, and what distinguishes them is the color and the
// visually-hidden label.
type ConnVisual = { icon: string; color: string }
/** What the shell's own controls read: the takeover never locks them. */
const SHELL_NEVER_LOCKED = signal(false).asReadonly()

const CONN_VISUAL: Record<ConnectionState, ConnVisual> = {
  connected: { icon: 'bi-check-circle-fill', color: 'text-success' },
  connecting: { icon: 'bi-arrow-repeat', color: 'text-success' },
  reconnecting: { icon: 'bi-arrow-repeat', color: 'text-warning' },
  disconnected: { icon: 'bi-exclamation-triangle-fill', color: 'text-danger' },
}

/**
 * Whether an element is a direct child of the page area with no other element
 * or text beside it; the comments Angular anchors its blocks on do not count.
 *
 * @param element The element asked about.
 * @param area The page area, or undefined while the shell draws none.
 * @returns True when the element is all the area shows.
 */
function isSoleContent(
  element: HTMLElement,
  area: HTMLElement | undefined,
): boolean {
  return (
    area !== undefined &&
    element.parentNode === area &&
    Array.from(area.childNodes).every(
      (node) =>
        node === element ||
        node.nodeType === Node.COMMENT_NODE ||
        (node.nodeType === Node.TEXT_NODE && !node.textContent?.trim()),
    )
  )
}

/**
 * The application shell: top navigation with the brand, the admin gear, the
 * live connection indicator, and the routed page content.
 */
@Component({
  selector: 'hilos-layout',
  changeDetection: ChangeDetectionStrategy.OnPush,
  providers: [
    {
      provide: HILOS_CONNECTION_INTERACTION,
      useFactory: () => inject(HilosLayout).connectionInteraction,
    },
    {
      provide: HILOS_TAKEOVER_VIEW_ONLY,
      useFactory: () => hilosSignal(hilosTakeoverViewOnly),
    },
  ],
  viewProviders: [
    { provide: HILOS_TAKEOVER_VIEW_ONLY, useValue: SHELL_NEVER_LOCKED },
  ],
  imports: [
    HilosAccountBlocked,
    HilosLanguageMenu,
    HilosLanguageWindow,
    HilosLegalReconsent,
    HilosLink,
    HilosMaintenance,
    HilosModal,
    HilosOAuthWaitModal,
    HilosThemeMenu,
    HilosToastHost,
    LoadingButton,
    NgTemplateOutlet,
  ],
  template: `
    <!-- The one place the two boot outcomes are named, on the marker a test
    waits for rather than polling for chrome that is absent by design while
    held. -->
    <div
      data-id="hilos-boot-state"
      [attr.data-state]="bootState()"
      hidden
    ></div>
    @if (!firstFrameHeld() || publicStatus()) {
      <div
        class="d-flex flex-column hilos-viewport overflow-hidden"
        data-id="app-root"
      >
        <a
          href="#hilos-main-content"
          class="visually-hidden-focusable position-absolute top-0 start-0 m-2 btn btn-primary btn-sm z-3"
          data-id="skip-to-content"
          (click)="onSkipToContent($event, mainContent)"
          >Skip to main content</a
        >
        <div
          class="visually-hidden"
          role="status"
          aria-live="polite"
          data-id="page-title"
        >
          {{ pageTitle() }}
        </div>
        <nav
          class="navbar navbar-expand-md bg-body-tertiary border-bottom flex-shrink-0"
          aria-label="Main"
        >
          <div class="container">
            <ng-template #brand
              ><ng-content select="[brand]">Hilos</ng-content></ng-template
            >
            @if (publicStatus()) {
              <span
                class="navbar-brand mb-0 h1 text-truncate me-2 me-md-3"
                data-id="nav-brand"
                ><ng-container [ngTemplateOutlet]="brand"
              /></span>
            } @else if (!underMaintenance()) {
              <a
                hilosLink="/"
                class="navbar-brand mb-0 h1 text-truncate me-2 me-md-3"
                data-id="nav-brand"
              >
                <ng-container [ngTemplateOutlet]="brand" />
              </a>
            }
            @if (!underMaintenance()) {
              <div
                id="hilos-nav-panel"
                #navPanel
                class="collapse order-3 order-md-0"
                [class.show]="navOpen()"
                [class.navbar-collapse]="hasNav()"
                [class.d-none]="!hasNav()"
                [attr.data-id]="hasNav() ? 'nav-panel' : null"
                (keydown)="onNavKeydown($event)"
                (click)="onNavClick($event)"
              >
                <div class="navbar-nav me-auto">
                  <ng-content select="[nav]" />
                </div>
              </div>
            }
            <div
              class="d-flex align-items-center gap-2 gap-md-3 ms-auto flex-shrink-0"
            >
              @if (!underMaintenance()) {
                <ng-content select="[actions]" />
                <hilos-language-menu />
                <hilos-theme-menu />
                @if (adminAccess() !== 'none') {
                  <a
                    [hilosLink]="adminHref"
                    class="nav-link d-inline-flex align-items-center p-0 fs-5"
                    [class.position-relative]="adminAccess() === 'view'"
                    data-id="nav-admin"
                    [attr.data-access]="adminAccess()"
                    [attr.aria-label]="adminLabel()"
                    [attr.title]="
                      adminAccess() === 'view' ? adminLabel() : null
                    "
                  >
                    <i
                      class="bi bi-gear"
                      [class.text-info-emphasis]="adminAccess() === 'view'"
                      aria-hidden="true"
                    ></i>
                    @if (adminAccess() === 'view') {
                      <span
                        class="position-absolute top-100 start-100 translate-middle bg-body-tertiary lh-1 rounded-circle"
                        aria-hidden="true"
                      >
                        <i class="bi bi-eye" aria-hidden="true"></i>
                      </span>
                    }
                    <span class="visually-hidden">{{ adminLabel() }}</span>
                  </a>
                }
                <ng-content select="[user]" />
                @if (reconsentDue() !== null) {
                  <button
                    type="button"
                    class="btn btn-link nav-link d-inline-flex align-items-center p-0 fs-5 text-warning"
                    data-id="legal-reconsent-icon"
                    [attr.title]="reconsentBadge()"
                    (click)="openReconsent()"
                  >
                    <i class="bi bi-file-earmark-text" aria-hidden="true"></i>
                    <span class="visually-hidden">{{ reconsentBadge() }}</span>
                  </button>
                }
              }
              @if (!underMaintenance() && signedIn()) {
                <button
                  hilosLoadingButton
                  class="btn-link nav-link d-inline-flex align-items-center p-0 fs-5"
                  data-id="nav-logout"
                  [attr.aria-label]="signOutCopy.label"
                  [title]="signOutCopy.label"
                  [loading]="signOutAction.busy()"
                  [disabled]="unavailable()"
                  [attr.aria-describedby]="
                    unavailable() ? connectionStatusTextId : null
                  "
                  (click)="onSignOut()"
                >
                  <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                </button>
              }
              @if (!underMaintenance() && hasNav()) {
                <button
                  #navToggle
                  type="button"
                  class="btn btn-link nav-link d-md-none p-0 fs-5"
                  data-id="nav-toggle"
                  [attr.aria-label]="layoutCopy.navigation"
                  [attr.aria-expanded]="navOpen()"
                  aria-controls="hilos-nav-panel"
                  (click)="navOpen.set(!navOpen())"
                >
                  <i class="bi bi-list" aria-hidden="true"></i>
                </button>
              }
              <span
                [class]="connSpanClass()"
                data-id="conn-state"
                role="status"
                aria-live="polite"
                [title]="connLabel()"
              >
                <span class="position-relative d-inline-flex">
                  <i [class]="connIconClass()" aria-hidden="true"></i>
                  @if (showsDraggingRepair()) {
                    <span
                      class="badge p-0 position-absolute bottom-0 start-100 translate-middle"
                      aria-hidden="true"
                    >
                      <i
                        class="bi bi-exclamation-triangle-fill text-danger"
                      ></i>
                    </span>
                  }
                </span>
                <span [id]="connectionStatusTextId" class="visually-hidden">{{
                  connLabel()
                }}</span>
              </span>
            </div>
          </div>
        </nav>
        <div
          class="flex-shrink-0"
          role="status"
          aria-live="polite"
          data-id="app-banner"
        >
          @if (showsFrozenData()) {
            <div
              class="d-md-none small text-body-secondary border-bottom py-1"
              data-id="conn-stale-line"
              aria-hidden="true"
            >
              <div class="container">{{ compactStalenessLabel() }}</div>
            </div>
          }
          @if (verificationBanner(); as bannerMessage) {
            <div
              class="alert alert-warning border-0 rounded-0 mb-0 py-2"
              data-id="protected-mode-banner"
            >
              <div
                class="container d-flex flex-wrap align-items-center justify-content-center gap-3"
              >
                <span>
                  <i
                    class="bi bi-shield-exclamation me-1"
                    aria-hidden="true"
                  ></i>
                  {{ bannerMessage }}
                </span>
              </div>
            </div>
          }
          @if (impersonation(); as strip) {
            @if (!underMaintenance()) {
              <div
                class="alert border-0 rounded-0 mb-0 py-2"
                [class]="'alert-' + strip.tone"
                data-id="impersonation-banner"
              >
                <div
                  class="container d-flex flex-wrap align-items-center justify-content-center gap-3"
                >
                  <span [id]="stripTextId">
                    <i class="bi bi-people-fill me-1" aria-hidden="true"></i>
                    {{ stripCopy.lead }} <strong>{{ strip.userName }}</strong>
                    @if (strip.viewOnly) {
                      <span class="badge text-bg-secondary ms-1">{{
                        stripCopy.viewOnly
                      }}</span>
                    }
                  </span>
                  <button
                    hilosLoadingButton
                    class="btn-sm"
                    [class]="'btn-' + strip.tone"
                    data-id="impersonation-stop"
                    [loading]="impersonationStop.busy()"
                    [disabled]="unavailable()"
                    [attr.aria-describedby]="
                      unavailable() ? connectionStatusTextId : null
                    "
                    (click)="onImpersonationStop()"
                  >
                    {{ stripCopy.stop }}
                  </button>
                </div>
              </div>
            }
          }
          @if (deletionStrip() !== null && !underMaintenance()) {
            <div
              class="alert alert-warning border-0 rounded-0 mb-0 py-2"
              data-id="account-deletion-strip"
            >
              <div
                class="container d-flex flex-wrap align-items-center justify-content-center gap-3"
              >
                <span data-id="account-deletion-strip-text">
                  <i class="bi bi-trash me-1" aria-hidden="true"></i>
                  {{ deletionStripText() }}
                </span>
                @if (impersonation() === null) {
                  <button
                    hilosLoadingButton
                    class="btn-sm btn-warning"
                    data-id="account-deletion-strip-keep"
                    [loading]="keepAccount.busy()"
                    [disabled]="unavailable()"
                    [attr.aria-describedby]="
                      unavailable() ? connectionStatusTextId : null
                    "
                    (click)="onKeepAccount()"
                  >
                    {{ standingCopy.keep }}
                  </button>
                }
              </div>
            </div>
          }
          @if (viewModeStrip()) {
            <div
              class="alert alert-secondary border-0 rounded-0 mb-0 py-2"
              data-id="view-mode-banner"
            >
              <div
                class="container d-flex flex-wrap align-items-center justify-content-center gap-3"
              >
                <span [id]="viewModeStripTextId">
                  <i class="bi bi-eye me-1" aria-hidden="true"></i>
                  <strong>{{ viewModeCopy.mark }}</strong> ·
                  {{ viewModeCopy.explanation }}
                </span>
              </div>
            </div>
          }
          <ng-content select="[banner]" />
        </div>
        <div class="hilos-shell-scroll position-relative">
          <div class="hilos-shell-page d-flex flex-column">
            <main
              #mainContent
              id="hilos-main-content"
              #pageRoot
              tabindex="-1"
              class="hilos-shell-main"
            >
              <div
                class="container hilos-shell-fill py-4"
                [class.d-flex]="underMaintenance()"
                [class.flex-column]="underMaintenance()"
              >
                @if (underMaintenance() && !publicStatus()) {
                  <hilos-maintenance
                    [status]="protectedMode()"
                    [connection]="connection()"
                    [adminSurface]="adminSurface()"
                  />
                } @else {
                  <fieldset
                    #pageFieldset
                    class="border-0 m-0 p-0 hilos-shell-scope position-relative"
                    data-id="page-interaction-scope"
                  >
                    @if (!publicStatus() && accountBlocked(); as notice) {
                      <hilos-account-blocked [notice]="notice" />
                    } @else if (frozenShown()) {
                      <div
                        class="row justify-content-center"
                        data-id="legal-frozen-screen"
                      >
                        <div class="col-12 col-md-10 col-lg-8">
                          <div class="text-center mb-3">
                            <span
                              class="bg-info-subtle text-info rounded-circle d-inline-flex align-items-center justify-content-center p-3 fs-4 lh-1"
                            >
                              <i class="bi bi-snow" aria-hidden="true"></i>
                            </span>
                          </div>
                          <hilos-legal-reconsent
                            variant="frozen"
                            [content]="reconsentContent()"
                            [view]="reconsentView()"
                            [loading]="reconsentLoading()"
                            [error]="reconsentError()"
                            [busy]="reconsentBusy()"
                            [person]="reconsentPerson()"
                            [deletionScheduled]="deletionScheduled()"
                            [now]="reconsentNow()"
                            (accept)="onReconsentAccept()"
                            (retry)="onReconsentRetry()"
                            (show)="reconsent.show($event)"
                          />
                        </div>
                      </div>
                    } @else {
                      <ng-container
                        [ngTemplateOutlet]="pageTemplate()?.template ?? null"
                      />
                    }
                  </fieldset>
                }
              </div>
            </main>
            @if (!underMaintenance()) {
              <footer
                #footer
                class="footer flex-shrink-0 border-top bg-body-tertiary py-2"
                data-id="app-footer"
              >
                <div
                  class="container d-flex align-items-center gap-3 small text-nowrap"
                >
                  @let mark = copyrightMark();
                  @if (mark !== null) {
                    <button
                      #pageAboutTrigger
                      type="button"
                      class="btn btn-link p-0 border-0 link-body-emphasis text-decoration-none text-truncate btn-sm align-baseline"
                      aria-haspopup="dialog"
                      data-id="footer-copyright"
                      [attr.aria-label]="mark"
                      [disabled]="siteMapBlocked()"
                      [attr.aria-describedby]="
                        siteMapBlocked() ? connectionStatusTextId : null
                      "
                      (click)="openPageAbout(pageAboutTrigger)"
                    >
                      <span class="d-sm-none" aria-hidden="true">©</span>
                      <span class="d-none d-sm-inline" aria-hidden="true">{{
                        mark
                      }}</span>
                    </button>
                  }
                  @for (link of footerPages; track link.page) {
                    <a
                      [hilosLink]="pageRoutes[link.page]"
                      class="link-body-emphasis text-decoration-none"
                      [attr.data-id]="'footer-link-' + link.page"
                      >{{ link.label }}</a
                    >
                  }
                  <button
                    #siteMapTrigger
                    type="button"
                    class="btn btn-link p-0 border-0 link-body-emphasis text-decoration-none btn-sm align-baseline"
                    aria-haspopup="dialog"
                    [disabled]="siteMapBlocked()"
                    [attr.aria-describedby]="
                      siteMapBlocked() ? connectionStatusTextId : null
                    "
                    data-id="footer-site-map"
                    (click)="openSiteMap(siteMapTrigger)"
                  >
                    {{ layoutCopy.siteMap }}
                  </button>
                  @let badge = buildBadge();
                  <span
                    class="badge border text-body-secondary fw-normal ms-auto"
                    [class.invisible]="badge === null"
                    [attr.title]="badge?.title"
                    data-id="footer-build"
                  >
                    <span class="visually-hidden">{{
                      layoutCopy.build + ' '
                    }}</span
                    >{{ badge?.text }}
                  </span>
                </div>
              </footer>
            }
          </div>
        </div>
        @if (!underMaintenance()) {
          <!-- Apply the trigger's disabled binding before the modal releases focus. -->
          <hilos-modal
            [open]="siteMapOpen() && !siteMapBlocked()"
            [title]="layoutCopy.siteMap"
            initialFocus="dialog"
            (openChange)="siteMapOpen.set($event)"
          >
            <ng-template #modalBody>
              <div data-id="site-map-window">
                @for (group of siteMap(); track group.label) {
                  <section>
                    <h2 class="h6">{{ group.label }}</h2>
                    <ul class="list-unstyled">
                      @for (row of group.rows; track row.main.page) {
                        <li>
                          <a
                            [hilosLink]="row.main.href"
                            [attr.data-id]="'site-map-link-' + row.main.page"
                            >{{ row.main.label }}</a
                          >
                          @if (row.second; as second) {
                            <a
                              [hilosLink]="second.href"
                              class="link-body-emphasis ms-2"
                              [attr.aria-label]="second.title"
                              [attr.data-id]="'site-map-link-' + second.page"
                              >{{ second.label }}</a
                            >
                          }
                        </li>
                      }
                    </ul>
                  </section>
                }
              </div>
            </ng-template>
          </hilos-modal>
          <hilos-modal
            [open]="
              pageAboutOpen() &&
              !underMaintenance() &&
              copyright() !== null &&
              !siteMapBlocked()
            "
            [title]="layoutCopy.pageAbout"
            initialFocus="dialog"
            (openChange)="pageAboutOpen.set($event)"
          >
            <ng-template #modalBody>
              @let about = pageAbout();
              @if (about !== null) {
                <div data-id="page-about-window">
                  <dl class="mb-0">
                    <div
                      class="d-flex justify-content-between gap-3 py-1 border-bottom"
                    >
                      <dt class="fw-normal text-body-secondary">
                        {{ layoutCopy.pageCreated }}
                      </dt>
                      <dd class="mb-0" data-id="page-about-created">
                        {{ about.created }}
                      </dd>
                    </div>
                    <div
                      class="d-flex justify-content-between gap-3 py-1 border-bottom"
                    >
                      <dt class="fw-normal text-body-secondary">
                        {{ layoutCopy.pageModified }}
                      </dt>
                      <dd class="mb-0" data-id="page-about-modified">
                        {{ about.modified }}
                      </dd>
                    </div>
                    <div class="d-flex justify-content-between gap-3 py-1">
                      <dt class="fw-normal text-body-secondary">
                        {{ layoutCopy.copyrightHolder }}
                      </dt>
                      <dd
                        class="mb-0 toast-body p-0 overflow-auto"
                        data-id="page-about-holder"
                      >
                        {{ about.holder }}
                      </dd>
                    </div>
                  </dl>
                  <p class="text-body-secondary small mt-3 mb-0">
                    {{ layoutCopy.pageRights }}
                  </p>
                </div>
              }
            </ng-template>
          </hilos-modal>
        }
        <!-- Transient notices float over the shell, so every page inside it can
        report an outcome without owning a notification surface of its own. -->
        <hilos-toast-host [corner]="toastCorner()" />
        <!-- An OAuth trip runs in another window over whatever page started it, so
        the wait belongs to the shell too: the page underneath stays subscribed and
        alive, and no project mounts anything (HIL-633). -->
        <hilos-oauth-wait-modal />
        <!-- The shell's language window opens over any page from "All languages…"
        or from Change in the profile. The project mounts neither window. -->
        @if (!underMaintenance()) {
          <hilos-language-window />
        }
        <!-- The "the terms have changed" window (HIL-500): over the page, never
        over work in progress — the core raises it on a sign-in in this tab
        only; after that the icon in the header is the way back to it. Focus
        lands on the dialog, not on Accept, so Enter never accepts the terms by
        accident. -->
        <hilos-modal
          [open]="reconsentOpen() && !underMaintenance()"
          [aria-label]="reconsentCopy.heading"
          initialFocus="dialog"
          [busy]="reconsentBusy()"
          (openChange)="$event ? undefined : onReconsentLater()"
        >
          <ng-template #modalBody>
            <div data-id="legal-reconsent-modal">
              <hilos-legal-reconsent
                variant="window"
                [content]="reconsentContent()"
                [view]="reconsentView()"
                [loading]="reconsentLoading()"
                [error]="reconsentError()"
                [busy]="reconsentBusy()"
                [person]="reconsentPerson()"
                [now]="reconsentNow()"
                (accept)="onReconsentAccept()"
                (later)="onReconsentLater()"
                (retry)="onReconsentRetry()"
                (show)="reconsent.show($event)"
              />
            </div>
          </ng-template>
        </hilos-modal>
      </div>
    }
  `,
})
export class HilosLayout {
  protected readonly pageTemplate = contentChild(HilosPageTemplate)
  // Found by its type inside the page template, so a configured return path
  // needs no declaration of its own.
  private readonly oauthReturnPage = contentChild(HilosOAuthCallbackPage, {
    read: ElementRef<HTMLElement>,
  })

  /** The connection whose live state the shell indicator mirrors. */
  readonly connection = input.required<HilosConnection>()
  /** Allow local page interaction without changing the availability of shell requests. */
  readonly allowDisconnectedInteraction = input(false)

  // Required inputs are not readable during construction or provider creation.
  // Publish the core instance from the input effect, with one holder per shell.
  private readonly interactionHolder =
    createSignal<ConnectionInteractionState | null>(null)
  /** The readonly core-state holder supplied to projection and the shell's view. */
  readonly connectionInteraction: ReadonlySignal<ConnectionInteractionState | null> =
    this.interactionHolder
  private readonly interaction = {
    unavailable: computedSignal(
      () => this.connectionInteraction.get()?.unavailable.get() ?? false,
    ),
    blocked: computedSignal(
      () => this.connectionInteraction.get()?.blocked.get() ?? false,
    ),
  }
  protected readonly unavailable = hilosSignal(this.interaction.unavailable)
  protected readonly connectionStatusTextId = HILOS_CONNECTION_STATUS_TEXT_ID
  private readonly pageRoot = viewChild<ElementRef<HTMLElement>>('pageRoot')
  private readonly pageFieldset =
    viewChild<ElementRef<HTMLFieldSetElement>>('pageFieldset')
  /**
   * Which corner the toast stack sits in; the bottom end by default. A project
   * chooses it once here and never per notice: different corners in different
   * sections of one product is a reliable way to make the notices stop being
   * noticed (toasts.md).
   */
  readonly toastCorner = input<HilosToastCorner>('bottom-end')

  protected readonly layoutCopy = HILOS_LAYOUT_COPY
  private readonly build = signal<string | undefined>(undefined)
  protected readonly footerPages = HILOS_FOOTER_PAGES
  protected readonly pageRoutes = HILOS_PAGE_ROUTES
  private readonly routedPages = hilosSignal(hilosRoutedPages)
  protected readonly siteMap = computed(() =>
    hilosSiteMapView(this.routedPages()),
  )
  // Disclosure state belongs only to this mounted view, beside its DOM handles.
  protected readonly siteMapOpen = signal(false)
  protected readonly pageAboutOpen = signal(false)
  protected readonly siteMapBlocked = hilosSignal(this.interaction.blocked)
  private readonly footer = viewChild<ElementRef<HTMLElement>>('footer')
  protected readonly navOpen = signal(false)
  protected readonly hasNav = signal(false)
  private readonly navPanel = viewChild<ElementRef<HTMLElement>>('navPanel')
  private readonly navToggle =
    viewChild<ElementRef<HTMLButtonElement>>('navToggle')

  // The admin gear (HIL-1253, HIL-1289): drawn for an admin and, on a node in the admin
  // view mode, for a viewer who may look and not act; the core derives which
  // from the session's admin flag and the node's mode, so the project feeds it
  // nothing. It leads to the same dashboard either way - the server decides
  // what each is shown. Its URL is owned by the framework page catalog, not
  // restated here as a literal.
  protected readonly adminAccess = hilosSignal(hilosAdminAccess)
  protected readonly adminHref = HILOS_PAGE_ROUTES[HilosPages.DASHBOARD]
  protected readonly adminLabel = computed(() =>
    this.adminAccess() === 'view'
      ? `Hilos dashboard — ${this.viewModeCopy.mark}`
      : 'Hilos dashboard',
  )
  protected readonly connState = signal<ConnectionState>('connecting')
  // While the backend holds the node in protected mode the shell shows the
  // maintenance surface instead of the routed content, and drops everything
  // that leads anywhere: the brand, the nav, the user region, the admin gear,
  // and the footer all point at pages the freeze has shut. The connection
  // indicator is the one thing that stays — during planned work it is the only
  // status worth telling the visitor. The state is read from the connection,
  // not from a page store, so it outlives routing and subscription lifecycles.
  protected readonly protectedMode = signal<ProtectedModeStatus>(
    PROTECTED_MODE_INACTIVE,
  )
  protected readonly underMaintenance = computed(
    () => this.protectedMode().active || this.firstFrameHeld(),
  )
  // The opposite side of the same state: whoever the mode does NOT hold, while
  // it still holds the node, is inside a system that is closed to everybody else
  // and looks exactly like an open one. The banner is what says so, and it comes
  // from the connection for the same reason the surface does - navigation, a
  // reconnect, an F5 and a second tab all learn it from the frame rather than
  // from a store that would have to be rebuilt on each of them.
  protected readonly verificationBanner = computed(() =>
    this.publicStatus() ? null : protectedModeBannerCopy(this.protectedMode()),
  )
  // The second framework strip (HIL-1064): the session says an administrator
  // stands behind it, so the person is told whom they are acting as and given
  // the way back. It is the shell's and reads the core store bootHilos binds -
  // no project input. Stop is a tracked action with the driver's defaults: busy
  // disables it at once, a refusal is the error toast and leaves the strip
  // standing, and success needs no toast - the strip leaves by itself with the
  // identity the answer rides behind. Below the protected-mode strip because
  // what is about the node comes before what is about the session. Where the
  // administrator may only look (HIL-1170) the strip says so after the name,
  // and its text carries the id every control of the page then disabled names
  // in aria-describedby — the page alone: Stop stays live.
  protected readonly impersonation = hilosSignal(hilosImpersonation)
  protected readonly impersonationStop = createHilosTrackedAction()
  protected readonly stripCopy = IMPERSONATION_STRIP_COPY
  protected readonly stripTextId = HILOS_IMPERSONATION_STRIP_TEXT_ID
  // The third framework strip (HIL-945): the session's own account is scheduled
  // for deletion, so the person is told when, and how long there is left to
  // think, on every page — the product still works, and the state lives beside
  // the work. Under a takeover it describes the person taken over without a
  // personal cancellation control. "Keep my account" is the
  // impersonation strip's Stop once more — busy at once, a refusal is the error
  // toast, and success needs no toast: the strip leaves with the handshake that
  // no longer carries the deletion. The days left are counted again once a
  // minute while it stands (the constructor's tick).
  protected readonly deletionStrip = hilosSignal(hilosDeletionStrip)
  private readonly readerDisplay = hilosSignal(hilosReaderDisplay)
  protected readonly buildBadge = computed(() => {
    this.readerDisplay()
    return hilosBuildBadge(this.build())
  })
  protected readonly copyright = hilosSignal(hilosPageCopyright)
  protected readonly copyrightMark = computed(() => {
    this.readerDisplay()
    const copyright = this.copyright()
    return copyright === null ? null : hilosCopyrightMark(copyright)
  })
  protected readonly pageAbout = computed(() => {
    this.readerDisplay()
    const copyright = this.copyright()
    return copyright === null ? null : hilosPageAboutView(copyright)
  })
  private readonly deletionStanding = computed(
    () => this.deletionStrip() !== null,
  )
  private readonly deletionNow = signal(Date.now())
  protected readonly deletionStripText = computed(() => {
    this.readerDisplay()
    const strip = this.deletionStrip()

    return strip === null
      ? ''
      : formatHilosDeletionStrip(strip, this.deletionNow())
  })
  protected readonly keepAccount = createHilosTrackedAction()
  protected readonly standingCopy = ACCOUNT_STANDING_STRIP_COPY
  protected readonly signedIn = hilosSignal(hilosSignedIn)
  protected readonly signOutAction = createHilosTrackedAction()
  protected readonly signOutCopy = SIGN_OUT_COPY
  // The "Access closed" card (HIL-289): the session lost its account to a
  // block, so the content gives way to the card on every url - the header and
  // the footer stay, and whatever the content held, modals included, goes with
  // it. Under the maintenance surface rather than over it: what is about the
  // node comes first.
  protected readonly accountBlocked = hilosSignal(hilosAccountBlocked)
  // Before any of that can be read there is a frame where nothing has been
  // announced yet, and drawing the ordinary shell in it is what makes a reload
  // into a frozen node flash (HIL-613). On a browser that has met maintenance
  // here the core holds that frame back until the welcome lands, and the shell
  // draws nothing at all in the meantime — not a spinner, not a placeholder: the
  // wait is measured in the time one frame takes, and anything drawn in it is a
  // second flash replacing the first.
  protected readonly firstFrameHeld = signal(false)
  protected readonly bootState = computed(() =>
    this.firstFrameHeld() && !this.publicStatus() ? 'held' : 'ready',
  )
  protected readonly connSpanClass = computed(
    () =>
      'navbar-text d-inline-flex align-items-center ' +
      CONN_VISUAL[this.connState()].color,
  )
  // A live socket that is nonetheless showing part of a frozen replica
  // (HIL-711): the same green, with a snowflake instead of the tick. It replaces
  // the icon rather than standing beside it because the question is one — how
  // much of what you see can be trusted — and two marks would read as two
  // problems. Only while the socket is up: while it is down the transport itself
  // is the news, and a stale copy is the least of what is out of date.
  protected readonly rtStaleness = signal<RtStalenessStatus>(RT_STALENESS_FRESH)
  protected readonly showsFrozenData = computed(
    () => this.connState() === 'connected' && this.rtStaleness().stale,
  )
  protected readonly compactStalenessLabel = computed(() => {
    this.readerDisplay()
    return rtStalenessCompactLabel(this.rtStaleness())
  })
  protected readonly connIconClass = computed(() =>
    this.showsFrozenData()
      ? 'bi fs-5 bi-snow'
      : 'bi fs-5 ' + CONN_VISUAL[this.connState()].icon,
  )
  // A repair that has been running long enough for the backoff pauses to have
  // reached their ceiling (HIL-831): the same amber arrows, with a small red
  // triangle over their corner. An overlay rather than a replacement, because it
  // is the same process — merely longer than expected. Only while reconnecting:
  // on a first connect nothing has been repairing.
  protected readonly reconnectDragging = signal(false)
  protected readonly showsDraggingRepair = computed(
    () => this.connState() === 'reconnecting' && this.reconnectDragging(),
  )
  protected readonly connLabel = computed(() => {
    this.readerDisplay()
    const label = rtStalenessLabel(this.rtStaleness())

    if (this.showsFrozenData() && label !== undefined) {
      return `${this.connState()} - ${label}`
    }
    if (this.showsDraggingRepair()) {
      return `${this.connState()} - ${RECONNECT_DRAGGING_COPY.dragging}`
    }

    return this.connState()
  })

  // Mirror the navigator's current page title: set it as the document title so
  // the browser tab tracks the no-refresh navigation, and render it in the live
  // region below so a screen reader announces the page change (WCAG 2.4.2).
  // Without a router (tests, the hard-link fallback) the title stays empty.
  private readonly router = inject(HILOS_ROUTER, { optional: true })
  protected readonly pageTitle = this.router
    ? hilosSignal(this.router.currentTitle)
    : signal('')

  // The maintenance surface shows the verifier's code field only on an
  // administrative url, so the shell hands the route's surface type down to it.
  // Without a router there is no route and therefore no administrative surface:
  // the field then hides, which is the safe way round — a missing field is fixed
  // by typing the admin url, a field shown where it should not be is the defect
  // this closes.
  private readonly currentRoute = this.router
    ? hilosSignal(this.router.currentRoute)
    : signal<PageRouteMatch>({ page: null, params: {}, admin: false })
  protected readonly adminSurface = computed(() => this.currentRoute().admin)
  protected readonly publicStatus = computed(
    () => this.currentRoute().page === HilosPages.PUBLIC_STATUS,
  )
  // Derive the page exception from the same publication dialogs read, so nested
  // regions can lock before ancestor fieldsets and release them on focus return.
  private readonly pageBlocked = computedSignal(
    () =>
      this.interaction.blocked.get() &&
      this.router?.currentRoute.get().page !== HilosPages.PUBLIC_STATUS,
  )

  // The fourth framework strip (HIL-1260): a viewer of the admin view mode, on
  // an admin route — the framework's and a project's alike, the dashboard
  // included — is told once that the screen may be looked at and not changed.
  // Its text carries the id every control the mode disables names in
  // aria-describedby (HIL-1261), so the reason is said in one place. It is gray
  // because yellow, blue and red already mean "not well", frozen and blocked in
  // this region, and it is last of the framework's strips: it is about the
  // screen one stands on, so it sits nearest to it. A grant takes it down live
  // and a revoke brings it back, both through the access the session derives;
  // under maintenance there is no admin screen to speak of.
  protected readonly viewModeStrip = computed(
    () =>
      this.adminAccess() === 'view' &&
      this.adminSurface() &&
      !this.underMaintenance(),
  )
  protected readonly viewModeCopy = HILOS_VIEW_MODE_COPY
  protected readonly viewModeStripTextId = HILOS_VIEW_MODE_STRIP_TEXT_ID

  // The "the terms have changed" screen (HIL-500). The core decides everything
  // from the session: whether something is due (the icon), whether the window
  // stands (raised by a sign-in in this tab, or by the icon), and whether the
  // account is frozen (the screen in the content's place, on every page the
  // freeze does not leave open). The window and the freeze screen draw one
  // store; the days of the icon are counted again once a minute while it
  // stands, like the deletion strip's.
  protected readonly reconsent = hilosLegalReconsent
  protected readonly reconsentCopy = LEGAL_RECONSENT_COPY
  protected readonly reconsentDue = hilosSignal(hilosLegalReconsentDue)
  protected readonly reconsentOpen = hilosSignal(hilosLegalReconsentOpen)
  protected readonly reconsentPerson = hilosSignal(hilosLegalReconsentPerson)
  protected readonly reconsentContent = hilosSignal(hilosLegalReconsent.content)
  protected readonly reconsentLoading = hilosSignal(hilosLegalReconsent.loading)
  protected readonly reconsentError = hilosSignal(hilosLegalReconsent.error)
  protected readonly reconsentBusy = hilosSignal(hilosLegalReconsent.busy)
  protected readonly reconsentView = hilosSignal(hilosLegalReconsent.view)
  private readonly frozen = hilosSignal(hilosFrozenScreen)
  private readonly standing = hilosSignal(hilosAccountStanding)
  protected readonly deletionScheduled = computed(
    () => this.standing()?.deletionEffectiveAt != null,
  )
  protected readonly reconsentNow = signal(Date.now())
  private readonly reconsentCounting = computed(
    () => this.reconsentDue() !== null || this.frozen(),
  )
  protected readonly reconsentBadge = computed(() => {
    this.readerDisplay()
    const due = this.reconsentDue()
    return due === null
      ? ''
      : formatHilosLegalReconsentBadge(due, this.reconsentNow())
  })
  private readonly currentPath = this.router
    ? hilosSignal(this.router.currentPath)
    : signal('')
  // The path on which the OAuth return page was last drawn with nothing beside
  // it, or null. Such a page stays while its session turns frozen: the tab that
  // started the attempt waits for it. The path is kept because the page leaves
  // the query only after the shell has drawn: a departure has to raise the
  // freeze screen at once, before the next page is created under it.
  private readonly soleReturnPath = signal<string | null>(null)
  protected readonly frozenShown = computed(
    () =>
      !this.publicStatus() &&
      this.frozen() &&
      !HILOS_FROZEN_OPEN_PAGES.includes(this.currentRoute().page ?? '') &&
      this.soleReturnPath() !== this.currentPath(),
  )

  constructor() {
    const destroy = inject(DestroyRef)
    destroy.onDestroy(() => {
      this.connectionInteraction.get()?.dispose()
    })
    destroy.onDestroy(
      subscribeSignal(this.interaction.blocked, (blocked) => {
        if (blocked) {
          this.siteMapOpen.set(false)
          this.pageAboutOpen.set(false)
        }
      }),
    )
    destroy.onDestroy(
      subscribeSignal(hilosPageCopyright, (value) => {
        if (value === null) this.pageAboutOpen.set(false)
      }),
    )
    effect(() => {
      const connection = this.connection()
      const allow = this.allowDisconnectedInteraction()
      const state = this.connectionInteraction.get()
      if (state === null) {
        this.interactionHolder.set(
          createConnectionInteractionState(connection, allow),
        )
      } else {
        state.setConnection(connection)
        state.setAllowDisconnectedInteraction(allow)
      }
    })
    afterRenderEffect((onCleanup) => {
      const root = this.pageRoot()?.nativeElement
      const fieldset = this.pageFieldset()?.nativeElement
      if (!root || !fieldset) return
      onCleanup(
        bindInteractionBlock(root, {
          fieldset,
          blocked: this.pageBlocked,
          descriptionId: HILOS_CONNECTION_STATUS_TEXT_ID,
        }),
      )
    })
    // Every render, because what stands beside the return page is project
    // content the shell has no signal for.
    afterEveryRender({
      read: () => {
        const page = this.oauthReturnPage()?.nativeElement
        this.soleReturnPath.set(
          page !== undefined &&
            isSoleContent(page, this.pageFieldset()?.nativeElement)
            ? this.currentPath()
            : null,
        )
      },
    })
    afterRenderEffect((onCleanup) => {
      const root = this.footer()?.nativeElement
      if (!root) return
      onCleanup(
        registerFocusReturnFallback(root, () => root.querySelector('a[href]')),
      )
    })
    effect((onCleanup) => {
      const connection = this.connection()
      this.build.set(connection.build)
      onCleanup(
        connection.on('handshake', () => this.build.set(connection.build)),
      )
    })
    effect(() => {
      this.currentRoute()
      this.underMaintenance()
      this.navOpen.set(false)
      this.siteMapOpen.set(false)
      this.pageAboutOpen.set(false)
    })
    effect(() => {
      if (this.underMaintenance()) {
        untracked(closeLanguageWindow)
      }
    })
    // DOM work starts after rendering, including projected content that can
    // disappear without a new input. The observer and resize listener die here.
    afterRenderEffect((onCleanup) => {
      const panel = this.navPanel()?.nativeElement
      const read = (): void => {
        const present =
          !!panel &&
          (!!panel.textContent?.trim() ||
            panel.querySelector(
              'a[href], button, input, select, textarea, img, svg',
            ) !== null)
        this.hasNav.set(present)
        if (!present) this.navOpen.set(false)
      }
      read()
      if (!panel) return
      const observer = new MutationObserver(read)
      observer.observe(panel, {
        childList: true,
        subtree: true,
        characterData: true,
      })
      const resize = (): void => {
        const toggle = this.navToggle()?.nativeElement
        if (!toggle) return
        const active = panel.ownerDocument.activeElement
        if (!isDisplayed(toggle)) {
          this.navOpen.set(false)
          if (active === toggle) {
            ;(
              this.firstNavLink() ??
              panel
                .closest('nav')
                ?.querySelector<HTMLElement>('[data-id="nav-brand"]')
            )?.focus()
          }
        } else if (!this.navOpen() && active && panel.contains(active)) {
          toggle.focus()
        }
      }
      window.addEventListener('resize', resize)
      onCleanup(() => {
        observer.disconnect()
        window.removeEventListener('resize', resize)
      })
    })
    afterRenderEffect(() => {
      if (this.navOpen()) this.firstNavLink()?.focus()
    })

    // Read the connection input once it is bound and mirror its machine state;
    // the effect's cleanup releases the listener when the shell is destroyed.
    effect((onCleanup) => {
      const connection = this.connection()
      this.connState.set(connection.state)
      onCleanup(
        connection.on('state', (next) => {
          this.connState.set(next)
        }),
      )
    })

    // The same mirroring for the freeze: seeded from the connection (a shell
    // mounted mid-maintenance starts on the surface) and kept live by the
    // pushed frame.
    effect((onCleanup) => {
      const connection = this.connection()
      this.protectedMode.set(connection.protectedMode)
      onCleanup(
        connection.on('protectedMode', (next) => {
          this.protectedMode.set(next)
        }),
      )
    })

    // And the same for the frozen replicas this page reads: seeded from the
    // connection (a shell mounted during a break starts marked) and kept live by
    // the pushed frame, which also arrives on every page subscription.
    effect((onCleanup) => {
      const connection = this.connection()
      this.rtStaleness.set(connection.rtStaleness)
      onCleanup(
        connection.on('rtStaleness', (next) => {
          this.rtStaleness.set(next)
        }),
      )
    })

    // And the same for a repair that has dragged: seeded from the connection so
    // a shell mounted mid-outage starts marked, then kept live by the event the
    // core emits on the change alone.
    effect((onCleanup) => {
      const connection = this.connection()
      this.reconnectDragging.set(connection.reconnectDragging)
      onCleanup(
        connection.on('reconnectDragging', (next) => {
          this.reconnectDragging.set(next)
        }),
      )
    })

    // And the same for the boot hold, which the core only ever reports going
    // down: the value it starts on is read off the connection here, before this
    // component's template is first checked.
    effect((onCleanup) => {
      const connection = this.connection()
      this.firstFrameHeld.set(connection.firstFrameHeld)
      onCleanup(
        connection.on('firstFrameHold', (next) => {
          this.firstFrameHeld.set(next)
        }),
      )
    })

    // Count the deletion strip's days left again once a minute while it stands,
    // and afresh whenever it goes up.
    effect((onCleanup) => {
      const standing = this.deletionStanding()
      untracked(() => this.deletionNow.set(Date.now()))
      if (!standing) {
        return
      }
      const tick = setInterval(
        () => this.deletionNow.set(Date.now()),
        ACCOUNT_DELETION_TICK_MS,
      )
      onCleanup(() => clearInterval(tick))
    })

    // Count the re-consent icon's days again once a minute while something is
    // due, and read the freeze screen's content afresh each time it rises.
    effect((onCleanup) => {
      const counting = this.reconsentCounting()
      untracked(() => this.reconsentNow.set(Date.now()))
      if (!counting) {
        return
      }
      const tick = setInterval(
        () => this.reconsentNow.set(Date.now()),
        ACCOUNT_DELETION_TICK_MS,
      )
      onCleanup(() => clearInterval(tick))
    })
    effect(() => {
      if (this.frozenShown()) {
        untracked(() => void hilosLegalReconsent.load())
      }
    })

    // Track the page title onto the document title across no-refresh navigation.
    effect(() => {
      const title = this.pageTitle()
      if (title) {
        document.title = title
      }
    })
  }

  /** Focus this shell's main without resolving the fragment against the document base. */
  protected onSkipToContent(event: MouseEvent, main: HTMLElement): void {
    event.preventDefault()
    main.focus()
  }

  /** Open the Site map with its button recorded as the modal's focus target. */
  protected openSiteMap(trigger: HTMLButtonElement): void {
    if (this.interaction.blocked.get()) return
    trigger.focus()
    this.siteMapOpen.set(true)
  }

  /** Open the About window with its button recorded as the focus target. */
  protected openPageAbout(trigger: HTMLButtonElement): void {
    if (this.interaction.blocked.get() || this.copyright() === null) return
    trigger.focus()
    this.pageAboutOpen.set(true)
  }

  /** First available project link; the CSS answers which entries are displayed. */
  private firstNavLink(): HTMLAnchorElement | undefined {
    return Array.from(
      this.navPanel()?.nativeElement.querySelectorAll<HTMLAnchorElement>(
        'a[href]:not([aria-disabled="true"]):not([tabindex="-1"])',
      ) ?? [],
    ).find((link) => {
      for (
        let element: HTMLElement | null = link;
        element && element !== this.navPanel()?.nativeElement;
        element = element.parentElement
      ) {
        if (element.hidden || element.inert || !isDisplayed(element))
          return false
      }
      return true
    })
  }

  /** Escape closes this disclosure and returns focus to its button. */
  protected onNavKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape' && this.navOpen()) {
      event.preventDefault()
      this.navOpen.set(false)
      this.navToggle()?.nativeElement.focus()
    }
  }

  /** A link leaves focus to the router that handles the successful transition. */
  protected onNavClick(event: MouseEvent): void {
    if (event.target instanceof Element && event.target.closest('a[href]')) {
      this.navOpen.set(false)
    }
  }

  /** Leave the takeover through the tracked driver; a second press while busy is dropped. */
  protected onImpersonationStop(): void {
    if (this.interaction.unavailable.get() || this.impersonationStop.busy()) {
      return
    }
    void this.impersonationStop.run(stopImpersonation())
  }

  /** Keep the account through the tracked driver; a second press while busy is dropped. */
  protected onKeepAccount(): void {
    if (this.interaction.unavailable.get() || this.keepAccount.busy()) {
      return
    }
    void this.keepAccount.run(keepMyAccount())
  }

  /** Open the re-consent window from the header icon. */
  protected openReconsent(): void {
    openLegalReconsent()
  }

  /** Close the re-consent window: Later, Esc, the cross. */
  protected onReconsentLater(): void {
    closeLegalReconsent()
  }

  /** Accept the terms the screen shows; the store keeps its own busy flag. */
  protected onReconsentAccept(): void {
    void hilosLegalReconsent.accept()
  }

  /** Read the screen's content again after a failed read. */
  protected onReconsentRetry(): void {
    void hilosLegalReconsent.load()
  }

  /** Sign out through the tracked driver; a second press while busy is dropped. */
  protected onSignOut(): void {
    if (this.interaction.unavailable.get() || this.signOutAction.busy()) {
      return
    }
    void this.signOutAction.run(signOut())
  }
}
