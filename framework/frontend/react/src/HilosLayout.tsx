// HilosLayout — the tier-1 application shell (sdk-packaging.md): a slot-first
// app frame a project fills rather than re-implements. React has no named
// slots, so the brand and nav regions are node props and the routed page
// content is children. It renders the top navigation bar carrying the brand and
// nav, the project's own header icons first in the right-hand group (the actions
// prop: drawn with no wrapper of its own, outside the collapsible nav panel so
// it stays in the row on a narrow screen, and not drawn under maintenance), the
// shell's language icon after them (while the tab knows its language; its
// "All languages…" opens the tab's one language window, which the shell mounts
// beside the OAuth waiting modal over any page), then the shell's theme icon
// (it disappears when switching is off, and neither icon is drawn under
// maintenance), the framework admin entry (the gear
// linking to the Hilos dashboard, drawn for an admin and, in the admin view
// mode, for a viewer), the live connection indicator the SDK owns
// (core-and-connection.md), after its tracked sign-out control while a
// person stands behind the session;
// a full-width banner region below the nav carrying, in this order, the
// framework's own protected-mode strip, its impersonation strip (drawn from the
// session, with a Stop that waits for the server's answer, colored by the
// standing of the person taken over, and marked "view only" when the
// administrator may only look, HIL-1170), its account deletion strip (the
// session's own scheduled deletion, with a "Keep my account" that waits the
// same way, HIL-945), its view-mode strip (a viewer of the admin view mode on
// an admin route, HIL-1260), and the app-wide status strip a project fills
// (e.g. a trial notice) through the banner prop — one live region for all,
// empty and zero-height while none is up — the content (inside
// HilosTakeoverViewOnlyContext, so in a takeover that only looks the page's
// controls stand disabled and the shell's do not), and a footer with the
// current page's copyright mark and About this page window, Privacy, the Site
// map window for mounted public pages, and the build badge. The
// shell is a viewport column (hilos-viewport): its height is the dynamic
// viewport, with the classic viewport as the fallback, and the document does
// not scroll. Below the md breakpoint the navbar expands at, the nav and the
// banners stay in the frame and one region scrolls main with the footer after
// the content — a short page leaves the footer at the bottom of that region, a
// long page scrolls until the footer follows the content. From md up, main
// keeps the scroll and the footer stays at the bottom of the shell. A page
// either scrolls inside main or — like the chat page — fills it and scrolls an
// inner region. The brand, the gear, and the footer links are HilosLinks —
// no-refresh navigation that leaves the socket alive — so the shell alone moves
// between the project home, the admin section, and the public pages. While the
// connection reports protected mode the shell becomes the maintenance surface
// (HilosMaintenance) and keeps only the connection indicator — every other
// region of the shell links to a page the freeze has shut. Only PUBLIC_STATUS
// keeps its public file reader, local day controls and a passive project brand.
// It also paints during the first-frame hold without releasing that connection
// hold or the restrictions on shell requests. On the very first
// frame there is nothing to report yet, and on a browser that has met
// maintenance here the core holds that frame back (HIL-613): the shell then
// renders only the hidden hilos-boot-state marker, so a reload into a frozen
// node never flashes the ordinary layout. While the session holds a blocked
// account the routed content gives way to the "Access closed" card
// (HilosAccountBlocked, HIL-289) — the header and footer stay, maintenance
// still comes first. The "the terms have changed" screen is the shell's too
// (HIL-500): a yellow document icon right after the user region while a
// document waits for a decision, the window it opens (raised by itself on a
// sign-in in this tab), and, once the deadline has passed and the account is
// frozen, the same screen in the content's place on every page the freeze does
// not leave open — after the "Access closed" card, before the content. An OAuth
// return page standing alone in the content stays up instead.
// Styling is Bootstrap classes only and
// the shell carries no CSS of its own (styling-rules.md); the status and admin
// icons are Bootstrap Icons (`bi-*`), shipped with the view layer
// (src/index.ts) like Bootstrap.
import type {
  ConnectionState,
  ConnectionInteractionState,
  HilosConnection,
  PageRouteMatch,
  ReadonlySignal,
} from '@hilos/core/base'
import {
  ACCOUNT_DELETION_TICK_MS,
  ACCOUNT_STANDING_STRIP_COPY,
  bindInteractionBlock,
  createConnectionInteractionState,
  HILOS_CONNECTION_STATUS_TEXT_ID,
  closeLanguageWindow,
  closeLegalReconsent,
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
  HilosPages,
  createSignal,
  hilosAccountBlocked,
  hilosAccountStanding,
  hilosAdminAccess,
  hilosFrozenScreen,
  hilosLegalReconsent,
  hilosLegalReconsentDue,
  hilosLegalReconsentOpen,
  hilosLegalReconsentPerson,
  hilosPageAboutView,
  hilosPageCopyright,
  hilosReaderDisplay,
  hilosRoutedPages,
  hilosSiteMapView,
  LEGAL_RECONSENT_COPY,
  openLegalReconsent,
  hilosDeletionStrip,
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
import {
  isValidElement,
  useCallback,
  useContext,
  useEffect,
  useLayoutEffect,
  useMemo,
  useRef,
  useState,
  useSyncExternalStore,
} from 'react'
import type { ReactNode } from 'react'

import { HilosAccountBlocked } from './HilosAccountBlocked.js'
import { HilosLink } from './HilosLink.js'
import { HilosMaintenance } from './HilosMaintenance.js'
import { LoadingButton } from './LoadingButton.js'
import { HilosToastHost } from './HilosToastHost.js'
import type { HilosToastCorner } from './hilosToastCorner.js'
import { HilosOAuthCallbackPage } from './auth/HilosOAuthCallbackPage.js'
import { HilosOAuthWaitModal } from './auth/HilosOAuthWaitModal.js'
import { HilosLanguageWindow } from './HilosLanguageWindow.js'
import { HilosModal } from './HilosModal.js'
import { HilosLegalReconsent } from './legal/HilosLegalReconsent.js'
import { HilosRouterContext } from './hilosRouterContext.js'
import { HilosTakeoverViewOnlyContext } from './hilosLookOnly.js'
import { HilosConnectionInteractionContext } from './hilosConnectionInteraction.js'
import { HilosLanguageMenu } from './HilosLanguageMenu.js'
import { HilosThemeMenu } from './HilosThemeMenu.js'
import { useConnectionState } from './useConnectionState.js'
import { useFirstFrameHold } from './useFirstFrameHold.js'
import { useProtectedMode } from './useProtectedMode.js'
import { useReconnectDragging } from './useReconnectDragging.js'
import { useRtStaleness } from './useRtStaleness.js'
import { useSignal } from './useSignal.js'
import { useTrackedAction } from './useTrackedAction.js'

/** Props for {@link HilosLayout}. */
export interface HilosLayoutProps {
  /** The connection whose live state the shell indicator mirrors. */
  connection: HilosConnection
  /** Allow local page interaction without changing the availability of shell requests. */
  allowDisconnectedInteraction?: boolean
  /**
   * Which corner the toast stack sits in; the bottom end by default. A project
   * chooses it once here and never per notice: different corners in different
   * sections of one product is a reliable way to make the notices stop being
   * noticed (toasts.md).
   */
  toastCorner?: HilosToastCorner
  /** The home-linked brand region content. Defaults to `Hilos`. */
  brand?: ReactNode
  /** The navigation region placed next to the brand. */
  nav?: ReactNode
  /**
   * The project's own header icons (a cart, a search lens), placed first in the
   * right-hand group, before the shell's theme icon (the Vue shell's `#actions`
   * slot). It sits outside the collapsible nav panel, so it stays in the row on
   * a narrow screen, and the shell draws nothing around it. Additive — omit it
   * and the header is unchanged; it is not drawn under maintenance.
   */
  actions?: ReactNode
  /**
   * The right-aligned user region placed after the admin gear (the Vue shell's
   * `#user` slot): the profile link, the notification bell, a guest's Sign in.
   * Additive — omit it and the shell still draws its own sign-out control before the connection indicator.
   */
  user?: ReactNode
  /**
   * The app-wide status strip a project draws in the banner region below the
   * nav (the Vue shell's `#banner` slot), under the framework's own strips: a
   * trial notice. Optional — omit it and the region carries only those.
   */
  banner?: ReactNode
  /**
   * The routed page content rendered in the shell body. HilosOAuthCallbackPage has
   * to be the direct, only element here to stay up over the terms screen.
   */
  children?: ReactNode
}

// Each transport state maps to a Bootstrap Icon and a Bootstrap text color:
// green while the socket is live and green on a first connect too — the person
// has only just opened the page and nothing has broken yet, so a warning color
// there would invent a problem (HIL-831) — amber once a live link has dropped
// and is being repaired, red when it is down. `connecting` and `reconnecting`
// share the in-progress icon, and what distinguishes them is the color and the
// visually-hidden label.
type ConnVisual = { icon: string; color: string }
const CONN_VISUAL: Record<ConnectionState, ConnVisual> = {
  connected: { icon: 'bi-check-circle-fill', color: 'text-success' },
  connecting: { icon: 'bi-arrow-repeat', color: 'text-success' },
  reconnecting: { icon: 'bi-arrow-repeat', color: 'text-warning' },
  disconnected: { icon: 'bi-exclamation-triangle-fill', color: 'text-danger' },
}

// The gear targets the framework's own dashboard page; its URL is owned by the
// framework page catalog, not restated here as a literal (routing/hilosPages).
const ADMIN_HREF = HILOS_PAGE_ROUTES[HilosPages.DASHBOARD]

// A stable empty fallback so useSignal always has a real signal without a router
// (tests, the hard-link fallback); the page title then stays empty.
const NO_TITLE = createSignal('')
const NO_INTERACTION_RESTRICTIONS: ReadonlySignal<boolean> = Object.freeze({
  get: () => false,
})

// The same for the route: without a router there is no route and therefore no
// administrative surface, so the maintenance surface hides the verifier's code
// field. That is the safe way round — a missing field is fixed by typing the
// admin url, a field shown where it should not be is the defect this closes.
const NO_ROUTE = createSignal<PageRouteMatch>({
  page: null,
  params: {},
  admin: false,
})

/**
 * One connection interaction state owned by the mounted shell. Rendering
 * (including a discarded StrictMode render or SSR) creates no connection
 * subscription. Effect replay gets a fresh core instance after disposal;
 * committed input changes update that instance in place.
 *
 * @param connection The shell's current connection.
 * @param allowDisconnectedInteraction Whether this state releases interaction without a connection.
 * @returns The holder of the live state, empty before mount and after disposal.
 */
function useShellInteractionState(
  connection: HilosConnection,
  allowDisconnectedInteraction: boolean,
): ReadonlySignal<ConnectionInteractionState | null> {
  const [holder] = useState(() =>
    createSignal<ConnectionInteractionState | null>(null),
  )
  useLayoutEffect(() => {
    let state = holder.get()
    if (state === null) {
      state = createConnectionInteractionState(
        connection,
        allowDisconnectedInteraction,
      )
      holder.set(state)
    } else {
      state.setConnection(connection)
      state.setAllowDisconnectedInteraction(allowDisconnectedInteraction)
    }
  }, [holder, connection, allowDisconnectedInteraction])
  useLayoutEffect(
    () => () => {
      holder.get()?.dispose()
      holder.set(null)
    },
    [holder],
  )

  return holder
}

/**
 * The application shell: top navigation with the brand, the admin gear, the
 * live connection indicator, and the routed page content.
 *
 * @param props The connection plus the brand, nav, and content regions.
 */
export function HilosLayout({
  connection,
  allowDisconnectedInteraction = false,
  toastCorner,
  brand = 'Hilos',
  nav,
  actions,
  user,
  banner,
  children,
}: HilosLayoutProps) {
  // Mirror the navigator's current page title: set it as the document title so
  // the browser tab tracks the no-refresh navigation, and render it in the live
  // region below so a screen reader announces the page change (WCAG 2.4.2).
  // Without a router (tests, the hard-link fallback) the title stays empty.
  const router = useContext(HilosRouterContext)
  const pageTitle = useSignal(router?.currentTitle ?? NO_TITLE)
  const currentRoute = useSignal(router?.currentRoute ?? NO_ROUTE)
  // Only this file reader has local content before welcome and under a freeze.
  const publicStatus = currentRoute.page === HilosPages.PUBLIC_STATUS

  const interactionHolder = useShellInteractionState(
    connection,
    allowDisconnectedInteraction,
  )
  const interaction = useSignal(interactionHolder)
  const unavailable = useSignal(
    interaction?.unavailable ?? NO_INTERACTION_RESTRICTIONS,
  )
  const siteMapBlock = interaction?.blocked ?? NO_INTERACTION_RESTRICTIONS
  const siteMapBlocked = useSignal(siteMapBlock)
  // The automatic file-reader exception belongs to the page DOM only. Shell
  // dialogs retain the caller's policy and cannot gain offline action controls.
  const pageInteractionHolder = useShellInteractionState(
    connection,
    publicStatus || allowDisconnectedInteraction,
  )
  const pageInteraction = useSignal(pageInteractionHolder)

  const pageRoot = useRef<HTMLElement>(null)
  const pageFieldset = useRef<HTMLFieldSetElement>(null)
  const readerDisplay = useSignal(hilosReaderDisplay)
  const connectionState = useConnectionState(connection)
  const visual = CONN_VISUAL[connectionState]
  const subscribeBuild = useCallback(
    (changed: () => void) => connection.on('handshake', () => changed()),
    [connection],
  )
  const readBuild = useCallback(() => connection.build, [connection])
  const build = useSyncExternalStore(subscribeBuild, readBuild, readBuild)
  const buildBadge = useMemo(
    () => hilosBuildBadge(build),
    [build, readerDisplay],
  )
  const copyright = useSignal(hilosPageCopyright)
  const copyrightMark = useMemo(() => {
    void readerDisplay
    return copyright === null ? null : hilosCopyrightMark(copyright)
  }, [copyright, readerDisplay])
  const pageAbout = useMemo(() => {
    void readerDisplay
    return copyright === null ? null : hilosPageAboutView(copyright)
  }, [copyright, readerDisplay])
  const [siteMapOpen, setSiteMapOpen] = useState(false)
  const [pageAboutOpen, setPageAboutOpen] = useState(false)
  const routedPages = useSignal(hilosRoutedPages)
  const siteMap = useMemo(() => hilosSiteMapView(routedPages), [routedPages])
  useLayoutEffect(
    () =>
      subscribeSignal(siteMapBlock, (blocked) => {
        if (blocked) {
          setSiteMapOpen(false)
          setPageAboutOpen(false)
        }
      }),
    [siteMapBlock],
  )
  useLayoutEffect(
    () =>
      subscribeSignal(hilosPageCopyright, (value) => {
        if (value === null) setPageAboutOpen(false)
      }),
    [],
  )
  const bindFooter = useCallback((root: HTMLElement | null) => {
    if (!root) return
    return registerFocusReturnFallback(root, () =>
      root.querySelector('a[href]'),
    )
  }, [])

  // While the backend holds the node in protected mode the shell shows the
  // maintenance surface instead of the routed page, and drops everything that
  // leads anywhere: the brand, the nav, the user region, the admin gear, and
  // the footer all point at pages the freeze has shut. The connection indicator
  // is the one thing that stays — during planned work it is the only status
  // worth telling the visitor. The state is read from the connection, not from
  // a page store, so it outlives routing and subscription lifecycles.
  const protectedMode = useProtectedMode(connection)
  const firstFrameHeld = useFirstFrameHold(connection)
  const underMaintenance = protectedMode.active || firstFrameHeld

  // Close the shell windows on entry to maintenance so they stay closed on exit.
  useEffect(() => {
    if (underMaintenance) {
      closeLanguageWindow()
      setSiteMapOpen(false)
      setPageAboutOpen(false)
    }
  }, [underMaintenance])

  // The opposite side of the same state: whoever the mode does NOT hold, while
  // it still holds the node, is inside a system that is closed to everybody else
  // and looks exactly like an open one. The banner is what says so, and it comes
  // from the connection for the same reason the surface does - navigation, a
  // reconnect, an F5 and a second tab all learn it from the frame rather than
  // from a store that would have to be rebuilt on each of them.
  const verificationBanner = publicStatus
    ? undefined
    : protectedModeBannerCopy(protectedMode)

  // The second framework strip (HIL-1064): the session says an administrator
  // stands behind it, so the person is told whom they are acting as and given
  // the way back. It is the shell's and reads the core store bootHilos binds -
  // no project input. Stop is a tracked action with the driver's defaults: busy
  // disables it at once, a refusal is the error toast and leaves the strip
  // standing, and success needs no toast - the strip leaves by itself with the
  // identity the answer rides behind. Below the protected-mode strip because
  // what is about the node comes before what is about the session. Where the
  // administrator may only look (HIL-1170) the strip says so after the name,
  // and its text carries the id every control of the page's area then disabled
  // names in aria-describedby — the page's area alone: Stop stays live.
  const impersonation = useSignal(hilosImpersonation)
  const takeoverViewOnly = useSignal(hilosTakeoverViewOnly)
  const impersonationStop = useTrackedAction()
  // The "Access closed" card (HIL-289): the session lost its account to a
  // block, so the content gives way to the card on every url - the header and
  // the footer stay, and whatever the content held, modals included, goes with
  // it. Under the maintenance surface rather than over it: what is about the
  // node comes first.
  const accountBlocked = useSignal(hilosAccountBlocked)
  const onImpersonationStop = (): void => {
    if (
      (interactionHolder.get()?.unavailable.get() ?? true) ||
      impersonationStop.busy
    ) {
      return
    }
    void impersonationStop.run(stopImpersonation())
  }

  // The third framework strip (HIL-945): the session's own account is scheduled
  // for deletion, so the person is told when, and how long there is left to
  // think, on every page — the product still works, and the state lives beside
  // the work. Under a takeover it describes the person taken over without a
  // personal cancellation control. "Keep my account" is the
  // impersonation strip's Stop once more — busy at once, a refusal is the error
  // toast, and success needs no toast: the strip leaves with the handshake that
  // no longer carries the deletion. The days left are counted again once a
  // minute while it stands.
  const deletionStrip = useSignal(hilosDeletionStrip)
  const deletionStanding = deletionStrip !== null
  const [deletionNow, setDeletionNow] = useState(() => Date.now())
  useEffect(() => {
    setDeletionNow(Date.now())
    if (!deletionStanding) {
      return
    }
    const tick = setInterval(
      () => setDeletionNow(Date.now()),
      ACCOUNT_DELETION_TICK_MS,
    )

    return () => clearInterval(tick)
  }, [deletionStanding])
  const keepAccount = useTrackedAction()
  const onKeepAccount = (): void => {
    if (
      (interactionHolder.get()?.unavailable.get() ?? true) ||
      keepAccount.busy
    ) {
      return
    }
    void keepAccount.run(keepMyAccount())
  }

  // The admin gear (HIL-1253, HIL-1289): drawn for an admin and, on a node in the admin
  // view mode, for a viewer who may look and not act; the core derives which
  // from the session's admin flag and the node's mode, so the project feeds it
  // nothing. It leads to the same dashboard either way - the server decides
  // what each is shown.
  const adminAccess = useSignal(hilosAdminAccess)
  const adminLabel =
    adminAccess === 'view'
      ? `Hilos dashboard — ${HILOS_VIEW_MODE_COPY.mark}`
      : 'Hilos dashboard'

  const signedIn = useSignal(hilosSignedIn)
  const signOutAction = useTrackedAction()
  const onSignOut = (): void => {
    if (
      (interactionHolder.get()?.unavailable.get() ?? true) ||
      signOutAction.busy
    ) {
      return
    }
    void signOutAction.run(signOut())
  }

  // A live socket that is nonetheless showing part of a frozen replica
  // (HIL-711): the same green, with a snowflake instead of the tick. It replaces
  // the icon rather than standing beside it because the question is one — how
  // much of what you see can be trusted — and two marks would read as two
  // problems. Only while the socket is up: while it is down the transport itself
  // is the news, and a stale copy is the least of what is out of date.
  const staleness = useRtStaleness(connection)
  const stalenessLabel = rtStalenessLabel(staleness)
  const showsFrozenData = connectionState === 'connected' && staleness.stale
  const connIcon = showsFrozenData ? 'bi-snow' : visual.icon

  // A repair that has been running long enough for the backoff pauses to have
  // reached their ceiling (HIL-831): the same amber arrows, with a small red
  // triangle over their corner. An overlay rather than a replacement, because it
  // is the same process — merely longer than expected. Only while reconnecting:
  // on a first connect nothing has been repairing.
  const reconnectDragging = useReconnectDragging(connection)
  const showsDraggingRepair =
    connectionState === 'reconnecting' && reconnectDragging
  const connLabel =
    showsFrozenData && stalenessLabel !== undefined
      ? `${connectionState} - ${stalenessLabel}`
      : showsDraggingRepair
        ? `${connectionState} - ${RECONNECT_DRAGGING_COPY.dragging}`
        : connectionState

  // Before any of that can be read there is a frame where nothing has been
  // announced yet, and drawing the ordinary shell in it is what makes a reload
  // into a frozen node flash (HIL-613). On a browser that has met maintenance
  // here the core holds that frame back until the welcome lands, and the shell
  // draws nothing at all in the meantime — not a spinner, not a placeholder: the
  // wait is measured in the time one frame takes, and anything drawn in it is a
  // second flash replacing the first.
  // Release this screen's paint only; the connection's hold and identity persist.
  const shellHeld = firstFrameHeld && !publicStatus

  // The disclosure is private to this mounted shell. Navigation still belongs
  // to the existing router; server and shared runtime state do not hold it.
  const [navOpen, setNavOpen] = useState(false)
  const [hasNav, setHasNav] = useState(false)
  const navPanel = useRef<HTMLDivElement>(null)
  const navToggle = useRef<HTMLButtonElement>(null)
  const firstNavLink = useCallback(
    () =>
      Array.from(
        navPanel.current?.querySelectorAll<HTMLAnchorElement>(
          'a[href]:not([aria-disabled="true"]):not([tabindex="-1"])',
        ) ?? [],
      ).find((link) => {
        for (
          let element: HTMLElement | null = link;
          element && element !== navPanel.current;
          element = element.parentElement
        ) {
          if (element.hidden || element.inert || !isDisplayed(element))
            return false
        }
        return true
      }),
    [],
  )
  useEffect(() => {
    const panel = navPanel.current
    const read = (): void => {
      const present =
        !!panel &&
        (!!panel.textContent?.trim() ||
          panel.querySelector(
            'a[href], button, input, select, textarea, img, svg',
          ) !== null)
      setHasNav(present)
      if (!present) setNavOpen(false)
    }
    read()
    if (!panel) return
    const observer = new MutationObserver(read)
    observer.observe(panel, {
      childList: true,
      subtree: true,
      characterData: true,
    })
    return () => observer.disconnect()
  }, [nav, underMaintenance, firstFrameHeld])
  useEffect(() => {
    setNavOpen(false)
    setSiteMapOpen(false)
    setPageAboutOpen(false)
  }, [currentRoute])
  useEffect(() => {
    if (navOpen) firstNavLink()?.focus()
  }, [navOpen, firstNavLink])
  useEffect(() => {
    const resize = (): void => {
      const toggle = navToggle.current
      const panel = navPanel.current
      if (!toggle || !panel) return
      const active = panel.ownerDocument.activeElement
      if (!isDisplayed(toggle)) {
        setNavOpen(false)
        if (active === toggle) {
          ;(
            firstNavLink() ??
            panel
              .closest('nav')
              ?.querySelector<HTMLElement>('[data-id="nav-brand"]')
          )?.focus()
        }
      } else if (!navOpen && active && panel.contains(active)) {
        toggle.focus()
      }
    }
    window.addEventListener('resize', resize)
    return () => window.removeEventListener('resize', resize)
  }, [navOpen, firstNavLink])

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
  const viewModeStrip =
    adminAccess === 'view' && currentRoute.admin && !underMaintenance

  // The "the terms have changed" screen (HIL-500). The core decides everything
  // from the session: whether something is due (the icon), whether the window
  // stands (raised by a sign-in in this tab, or by the icon), and whether the
  // account is frozen (the screen in the content's place, on every page the
  // freeze does not leave open). The window and the freeze screen draw one
  // store; the days of the icon are counted again once a minute while it
  // stands, like the deletion strip's.
  const reconsentDue = useSignal(hilosLegalReconsentDue)
  const reconsentOpen = useSignal(hilosLegalReconsentOpen)
  const reconsentPerson = useSignal(hilosLegalReconsentPerson)
  const reconsentContent = useSignal(hilosLegalReconsent.content)
  const reconsentLoading = useSignal(hilosLegalReconsent.loading)
  const reconsentError = useSignal(hilosLegalReconsent.error)
  const reconsentBusy = useSignal(hilosLegalReconsent.busy)
  const reconsentView = useSignal(hilosLegalReconsent.view)
  const frozen = useSignal(hilosFrozenScreen)
  const standing = useSignal(hilosAccountStanding)
  const reconsentCounting = reconsentDue !== null || frozen
  const [reconsentNow, setReconsentNow] = useState(() => Date.now())
  useEffect(() => {
    setReconsentNow(Date.now())
    if (!reconsentCounting) {
      return
    }
    const tick = setInterval(
      () => setReconsentNow(Date.now()),
      ACCOUNT_DELETION_TICK_MS,
    )

    return () => clearInterval(tick)
  }, [reconsentCounting])
  const reconsentBadge =
    reconsentDue === null
      ? ''
      : formatHilosLegalReconsentBadge(reconsentDue, reconsentNow)
  const frozenShown =
    !publicStatus &&
    frozen &&
    !HILOS_FROZEN_OPEN_PAGES.includes(currentRoute.page ?? '')
  // A provider's return finishes its hand-over even in a frozen session. The type
  // names the page on whatever path a project configured for it.
  const oauthReturnShown =
    isValidElement(children) && children.type === HilosOAuthCallbackPage
  useEffect(() => {
    if (frozenShown) {
      void hilosLegalReconsent.load()
    }
  }, [frozenShown])
  useEffect(() => {
    if (pageTitle) {
      document.title = pageTitle
    }
  }, [pageTitle])

  // The maintenance surface stands in the content's place on every page but the
  // public file reader, which neither a freeze nor the first-frame hold replaces.
  const maintenanceShown = underMaintenance && !publicStatus
  // The fieldset exists only in the ordinary branch. Removing it also removes
  // the main's capture gate, so maintenance can establish its own pass connection.
  const pageScopeDrawn = !shellHeld && !maintenanceShown
  useLayoutEffect(() => {
    const root = pageRoot.current
    const fieldset = pageFieldset.current
    if (!root || !fieldset || !pageInteraction) return
    return bindInteractionBlock(root, {
      fieldset,
      blocked: pageInteraction.blocked,
      descriptionId: HILOS_CONNECTION_STATUS_TEXT_ID,
    })
  }, [pageInteraction, pageScopeDrawn])

  return (
    <HilosConnectionInteractionContext.Provider value={interaction}>
      {/* The one place the two boot outcomes are named, on the marker a test
      waits for rather than polling for chrome that is absent by design while
      held. */}
      <div
        data-id="hilos-boot-state"
        data-state={shellHeld ? 'held' : 'ready'}
        hidden
      />
      {!shellHeld && (
        <div
          className="d-flex flex-column hilos-viewport overflow-hidden"
          data-id="app-root"
        >
          <a
            href="#hilos-main-content"
            className="visually-hidden-focusable position-absolute top-0 start-0 m-2 btn btn-primary btn-sm z-3"
            data-id="skip-to-content"
          >
            Skip to main content
          </a>
          <div
            className="visually-hidden"
            role="status"
            aria-live="polite"
            data-id="page-title"
          >
            {pageTitle}
          </div>
          <nav
            className="navbar navbar-expand-md bg-body-tertiary border-bottom flex-shrink-0"
            aria-label="Main"
          >
            <div className="container">
              {!underMaintenance ? (
                <HilosLink
                  to="/"
                  className="navbar-brand mb-0 h1 text-truncate me-2 me-md-3"
                  data-id="nav-brand"
                >
                  {brand}
                </HilosLink>
              ) : publicStatus ? (
                <span
                  className="navbar-brand mb-0 h1 text-truncate me-2 me-md-3"
                  data-id="nav-brand"
                >
                  {brand}
                </span>
              ) : null}
              {!underMaintenance && nav != null && nav !== false && (
                <div
                  id="hilos-nav-panel"
                  ref={navPanel}
                  className={`collapse order-3 order-md-0${navOpen ? ' show' : ''}${hasNav ? ' navbar-collapse' : ' d-none'}`}
                  data-id={hasNav ? 'nav-panel' : undefined}
                  onKeyDown={(event) => {
                    if (event.key === 'Escape' && navOpen) {
                      event.preventDefault()
                      setNavOpen(false)
                      navToggle.current?.focus()
                    }
                  }}
                  onClick={(event) => {
                    if (
                      event.target instanceof Element &&
                      event.target.closest('a[href]')
                    ) {
                      setNavOpen(false)
                    }
                  }}
                >
                  <div className="navbar-nav me-auto">{nav}</div>
                </div>
              )}
              <div className="d-flex align-items-center gap-2 gap-md-3 ms-auto flex-shrink-0">
                {!underMaintenance && (
                  <>
                    {actions}
                    <HilosLanguageMenu />
                    <HilosThemeMenu />
                    {adminAccess !== 'none' ? (
                      <HilosLink
                        className={`nav-link d-inline-flex align-items-center p-0 fs-5${adminAccess === 'view' ? ' position-relative' : ''}`}
                        to={ADMIN_HREF}
                        data-id="nav-admin"
                        data-access={adminAccess}
                        aria-label={adminLabel}
                        title={adminAccess === 'view' ? adminLabel : undefined}
                      >
                        <i
                          className={`bi bi-gear${adminAccess === 'view' ? ' text-info-emphasis' : ''}`}
                          aria-hidden="true"
                        />
                        {adminAccess === 'view' && (
                          <span
                            className="position-absolute top-100 start-100 translate-middle bg-body-tertiary lh-1 rounded-circle"
                            aria-hidden="true"
                          >
                            <i className="bi bi-eye" aria-hidden="true" />
                          </span>
                        )}
                        <span className="visually-hidden">{adminLabel}</span>
                      </HilosLink>
                    ) : null}
                    {user}
                    {reconsentDue !== null && (
                      <button
                        type="button"
                        className="btn btn-link nav-link d-inline-flex align-items-center p-0 fs-5 text-warning"
                        data-id="legal-reconsent-icon"
                        title={reconsentBadge}
                        onClick={openLegalReconsent}
                      >
                        <i
                          className="bi bi-file-earmark-text"
                          aria-hidden="true"
                        />
                        <span className="visually-hidden">
                          {reconsentBadge}
                        </span>
                      </button>
                    )}
                  </>
                )}
                {!underMaintenance && signedIn && (
                  <LoadingButton
                    className="btn-link nav-link d-inline-flex align-items-center p-0 fs-5"
                    data-id="nav-logout"
                    aria-label={SIGN_OUT_COPY.label}
                    title={SIGN_OUT_COPY.label}
                    loading={signOutAction.busy}
                    disabled={unavailable}
                    aria-describedby={
                      unavailable ? HILOS_CONNECTION_STATUS_TEXT_ID : undefined
                    }
                    onClick={onSignOut}
                  >
                    <i className="bi bi-box-arrow-right" aria-hidden="true" />
                  </LoadingButton>
                )}
                {!underMaintenance && hasNav && (
                  <button
                    ref={navToggle}
                    type="button"
                    className="btn btn-link nav-link d-md-none p-0 fs-5"
                    data-id="nav-toggle"
                    aria-label={HILOS_LAYOUT_COPY.navigation}
                    aria-expanded={navOpen}
                    aria-controls="hilos-nav-panel"
                    onClick={() => setNavOpen((open) => !open)}
                  >
                    <i className="bi bi-list" aria-hidden="true" />
                  </button>
                )}
                <span
                  className={`navbar-text d-inline-flex align-items-center ${visual.color}`}
                  data-id="conn-state"
                  role="status"
                  aria-live="polite"
                  title={connLabel}
                >
                  <span className="position-relative d-inline-flex">
                    <i className={`bi fs-5 ${connIcon}`} aria-hidden="true" />
                    {showsDraggingRepair && (
                      <span
                        className="badge p-0 position-absolute bottom-0 start-100 translate-middle"
                        aria-hidden="true"
                      >
                        <i className="bi bi-exclamation-triangle-fill text-danger" />
                      </span>
                    )}
                  </span>
                  <span
                    id={HILOS_CONNECTION_STATUS_TEXT_ID}
                    className="visually-hidden"
                  >
                    {connLabel}
                  </span>
                </span>
              </div>
            </div>
          </nav>
          <div
            className="flex-shrink-0"
            role="status"
            aria-live="polite"
            data-id="app-banner"
          >
            {showsFrozenData && (
              <div
                className="d-md-none small text-body-secondary border-bottom py-1"
                data-id="conn-stale-line"
                aria-hidden="true"
              >
                <div className="container">
                  {rtStalenessCompactLabel(staleness)}
                </div>
              </div>
            )}
            {verificationBanner !== undefined && (
              <div
                className="alert alert-warning border-0 rounded-0 mb-0 py-2"
                data-id="protected-mode-banner"
              >
                <div className="container d-flex flex-wrap align-items-center justify-content-center gap-3">
                  <span>
                    <i
                      className="bi bi-shield-exclamation me-1"
                      aria-hidden="true"
                    ></i>{' '}
                    {verificationBanner}
                  </span>
                </div>
              </div>
            )}
            {impersonation !== null && !underMaintenance && (
              <div
                className={`alert alert-${impersonation.tone} border-0 rounded-0 mb-0 py-2`}
                data-id="impersonation-banner"
              >
                <div className="container d-flex flex-wrap align-items-center justify-content-center gap-3">
                  <span id={HILOS_IMPERSONATION_STRIP_TEXT_ID}>
                    <i
                      className="bi bi-people-fill me-1"
                      aria-hidden="true"
                    ></i>{' '}
                    {IMPERSONATION_STRIP_COPY.lead}{' '}
                    <strong>{impersonation.userName}</strong>
                    {impersonation.viewOnly ? (
                      <span className="badge text-bg-secondary ms-1">
                        {IMPERSONATION_STRIP_COPY.viewOnly}
                      </span>
                    ) : null}
                  </span>
                  <LoadingButton
                    className={`btn-sm btn-${impersonation.tone}`}
                    data-id="impersonation-stop"
                    loading={impersonationStop.busy}
                    disabled={unavailable}
                    aria-describedby={
                      unavailable ? HILOS_CONNECTION_STATUS_TEXT_ID : undefined
                    }
                    onClick={onImpersonationStop}
                  >
                    {IMPERSONATION_STRIP_COPY.stop}
                  </LoadingButton>
                </div>
              </div>
            )}
            {deletionStrip !== null && !underMaintenance && (
              <div
                className="alert alert-warning border-0 rounded-0 mb-0 py-2"
                data-id="account-deletion-strip"
              >
                <div className="container d-flex flex-wrap align-items-center justify-content-center gap-3">
                  <span data-id="account-deletion-strip-text">
                    <i className="bi bi-trash me-1" aria-hidden="true"></i>{' '}
                    {formatHilosDeletionStrip(deletionStrip, deletionNow)}
                  </span>
                  {impersonation === null && (
                    <LoadingButton
                      className="btn-sm btn-warning"
                      data-id="account-deletion-strip-keep"
                      loading={keepAccount.busy}
                      disabled={unavailable}
                      aria-describedby={
                        unavailable
                          ? HILOS_CONNECTION_STATUS_TEXT_ID
                          : undefined
                      }
                      onClick={onKeepAccount}
                    >
                      {ACCOUNT_STANDING_STRIP_COPY.keep}
                    </LoadingButton>
                  )}
                </div>
              </div>
            )}
            {viewModeStrip && (
              <div
                className="alert alert-secondary border-0 rounded-0 mb-0 py-2"
                data-id="view-mode-banner"
              >
                <div className="container d-flex flex-wrap align-items-center justify-content-center gap-3">
                  <span id={HILOS_VIEW_MODE_STRIP_TEXT_ID}>
                    <i className="bi bi-eye me-1" aria-hidden="true" />{' '}
                    <strong>{HILOS_VIEW_MODE_COPY.mark}</strong> ·{' '}
                    {HILOS_VIEW_MODE_COPY.explanation}
                  </span>
                </div>
              </div>
            )}
            {banner}
          </div>
          <div className="hilos-shell-scroll position-relative">
            <div className="hilos-shell-page d-flex flex-column">
              <main
                id="hilos-main-content"
                ref={pageRoot}
                tabIndex={-1}
                className="hilos-shell-main"
              >
                <div
                  className={`container hilos-shell-fill py-4${
                    maintenanceShown ? ' d-flex flex-column' : ''
                  }`}
                >
                  {maintenanceShown ? (
                    <HilosMaintenance
                      status={protectedMode}
                      connection={connection}
                      adminSurface={currentRoute.admin}
                    />
                  ) : (
                    <fieldset
                      ref={pageFieldset}
                      className="border-0 m-0 p-0 hilos-shell-scope position-relative"
                      data-id="page-interaction-scope"
                    >
                      {accountBlocked !== null && !publicStatus ? (
                        <HilosAccountBlocked notice={accountBlocked} />
                      ) : frozenShown && !oauthReturnShown ? (
                        <div
                          className="row justify-content-center"
                          data-id="legal-frozen-screen"
                        >
                          <div className="col-12 col-md-10 col-lg-8">
                            <div className="text-center mb-3">
                              <span className="bg-info-subtle text-info rounded-circle d-inline-flex align-items-center justify-content-center p-3 fs-4 lh-1">
                                <i className="bi bi-snow" aria-hidden="true" />
                              </span>
                            </div>
                            <HilosLegalReconsent
                              variant="frozen"
                              content={reconsentContent}
                              view={reconsentView}
                              loading={reconsentLoading}
                              error={reconsentError}
                              busy={reconsentBusy}
                              person={reconsentPerson}
                              deletionScheduled={
                                standing?.deletionEffectiveAt != null
                              }
                              now={reconsentNow}
                              onAccept={() => void hilosLegalReconsent.accept()}
                              onRetry={() => void hilosLegalReconsent.load()}
                              onShow={hilosLegalReconsent.show}
                            />
                          </div>
                        </div>
                      ) : (
                        <HilosTakeoverViewOnlyContext.Provider
                          value={takeoverViewOnly}
                        >
                          {children}
                        </HilosTakeoverViewOnlyContext.Provider>
                      )}
                    </fieldset>
                  )}
                </div>
              </main>
              {!underMaintenance && (
                <footer
                  ref={bindFooter}
                  className="footer flex-shrink-0 border-top bg-body-tertiary py-2"
                  data-id="app-footer"
                >
                  <div className="container d-flex align-items-center gap-3 small text-nowrap">
                    {copyrightMark !== null && (
                      <button
                        type="button"
                        className="btn btn-link p-0 border-0 link-body-emphasis text-decoration-none text-truncate btn-sm align-baseline"
                        aria-haspopup="dialog"
                        data-id="footer-copyright"
                        aria-label={copyrightMark}
                        disabled={siteMapBlocked}
                        aria-describedby={
                          siteMapBlocked
                            ? HILOS_CONNECTION_STATUS_TEXT_ID
                            : undefined
                        }
                        onClick={(event) => {
                          if (
                            siteMapBlock.get() ||
                            hilosPageCopyright.get() === null
                          )
                            return
                          event.currentTarget.focus()
                          setPageAboutOpen(true)
                        }}
                      >
                        <span className="d-sm-none" aria-hidden="true">
                          ©
                        </span>
                        <span className="d-none d-sm-inline" aria-hidden="true">
                          {copyrightMark}
                        </span>
                      </button>
                    )}
                    {HILOS_FOOTER_PAGES.map((link) => (
                      <HilosLink
                        key={link.page}
                        className="link-body-emphasis text-decoration-none"
                        to={HILOS_PAGE_ROUTES[link.page]}
                        data-id={`footer-link-${link.page}`}
                      >
                        {link.label}
                      </HilosLink>
                    ))}
                    <button
                      type="button"
                      className="btn btn-link p-0 border-0 link-body-emphasis text-decoration-none btn-sm align-baseline"
                      aria-haspopup="dialog"
                      disabled={siteMapBlocked}
                      aria-describedby={
                        siteMapBlocked
                          ? HILOS_CONNECTION_STATUS_TEXT_ID
                          : undefined
                      }
                      data-id="footer-site-map"
                      onClick={(event) => {
                        if (siteMapBlock.get()) return
                        event.currentTarget.focus()
                        setSiteMapOpen(true)
                      }}
                    >
                      {HILOS_LAYOUT_COPY.siteMap}
                    </button>
                    <span
                      className={`badge border text-body-secondary fw-normal ms-auto${buildBadge === null ? ' invisible' : ''}`}
                      data-id="footer-build"
                      title={buildBadge?.title}
                    >
                      <span className="visually-hidden">
                        {HILOS_LAYOUT_COPY.build}{' '}
                      </span>
                      {buildBadge?.text}
                    </span>
                  </div>
                </footer>
              )}
            </div>
          </div>
          <HilosModal
            open={siteMapOpen && !underMaintenance && !siteMapBlocked}
            title={HILOS_LAYOUT_COPY.siteMap}
            initialFocus="dialog"
            onClose={() => setSiteMapOpen(false)}
          >
            <div data-id="site-map-window">
              {siteMap.map(({ label, rows }) => (
                <section key={label}>
                  <h2 className="h6">{label}</h2>
                  <ul className="list-unstyled">
                    {rows.map(({ main, second }) => (
                      <li key={main.page}>
                        <HilosLink
                          to={main.href}
                          data-id={`site-map-link-${main.page}`}
                        >
                          {main.label}
                        </HilosLink>
                        {second !== null && (
                          <HilosLink
                            to={second.href}
                            className="link-body-emphasis ms-2"
                            aria-label={second.title}
                            data-id={`site-map-link-${second.page}`}
                          >
                            {second.label}
                          </HilosLink>
                        )}
                      </li>
                    ))}
                  </ul>
                </section>
              ))}
            </div>
          </HilosModal>
          <HilosModal
            open={
              pageAboutOpen &&
              !underMaintenance &&
              copyright !== null &&
              !siteMapBlocked
            }
            title={HILOS_LAYOUT_COPY.pageAbout}
            initialFocus="dialog"
            onClose={() => setPageAboutOpen(false)}
          >
            {pageAbout !== null && (
              <div data-id="page-about-window">
                <dl className="mb-0">
                  <div className="d-flex justify-content-between gap-3 py-1 border-bottom">
                    <dt className="fw-normal text-body-secondary">
                      {HILOS_LAYOUT_COPY.pageCreated}
                    </dt>
                    <dd className="mb-0" data-id="page-about-created">
                      {pageAbout.created}
                    </dd>
                  </div>
                  <div className="d-flex justify-content-between gap-3 py-1 border-bottom">
                    <dt className="fw-normal text-body-secondary">
                      {HILOS_LAYOUT_COPY.pageModified}
                    </dt>
                    <dd className="mb-0" data-id="page-about-modified">
                      {pageAbout.modified}
                    </dd>
                  </div>
                  <div className="d-flex justify-content-between gap-3 py-1">
                    <dt className="fw-normal text-body-secondary">
                      {HILOS_LAYOUT_COPY.copyrightHolder}
                    </dt>
                    <dd
                      className="mb-0 toast-body p-0 overflow-auto"
                      data-id="page-about-holder"
                    >
                      {pageAbout.holder}
                    </dd>
                  </div>
                </dl>
                <p className="text-body-secondary small mt-3 mb-0">
                  {HILOS_LAYOUT_COPY.pageRights}
                </p>
              </div>
            )}
          </HilosModal>
          {/* Transient notices float over the shell, so every page inside it
          can report an outcome without owning a notification surface of its
          own. */}
          <HilosToastHost corner={toastCorner} />
          {/* An OAuth trip runs in another window over whatever page started
          it, so the wait belongs to the shell too: the page underneath stays
          subscribed and alive, and no project mounts anything (HIL-633). */}
          <HilosOAuthWaitModal />
          {/* The language window stands over any page, so it belongs to the
          shell too: "All languages…" and the profile's Change open it, and no
          project mounts it (HIL-114). */}
          {!underMaintenance && <HilosLanguageWindow />}
          {/* The "the terms have changed" window (HIL-500): over the page,
          never over work in progress — the core raises it on a sign-in in this
          tab only; after that the icon in the header is the way back to it.
          Focus lands on the dialog, not on Accept, so Enter never accepts the
          terms by accident. */}
          <HilosModal
            open={reconsentOpen && !underMaintenance}
            aria-label={LEGAL_RECONSENT_COPY.heading}
            initialFocus="dialog"
            onClose={closeLegalReconsent}
            busy={reconsentBusy}
            body={({ busy }) => (
              <div data-id="legal-reconsent-modal">
                <HilosLegalReconsent
                  variant="window"
                  content={reconsentContent}
                  view={reconsentView}
                  loading={reconsentLoading}
                  error={reconsentError}
                  busy={busy}
                  person={reconsentPerson}
                  now={reconsentNow}
                  onAccept={() => void hilosLegalReconsent.accept()}
                  onLater={closeLegalReconsent}
                  onRetry={() => void hilosLegalReconsent.load()}
                  onShow={hilosLegalReconsent.show}
                />
              </div>
            )}
          />
        </div>
      )}
    </HilosConnectionInteractionContext.Provider>
  )
}
