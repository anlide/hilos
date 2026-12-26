<!-- HilosLayout — the tier-1 application shell (sdk-packaging.md): a slot-first
app frame a project fills rather than re-implements. It renders the top navigation
bar carrying the project's brand, nav, actions, and user slots, the project's own
header icons first in the right-hand group (the #actions slot: drawn with no
wrapper of its own, outside the collapsible nav panel so it stays in the row on a
narrow screen, and not drawn under maintenance), the shell's language icon
(while the tab knows its language; its "All languages…" opens the tab's one
language window, which the shell mounts beside the OAuth waiting modal over any
page, HIL-114) and theme icon after them (which disappears
when switching is off, and neither is drawn under maintenance), the framework
admin entry (the gear linking to the Hilos dashboard,
drawn for an admin and, in the admin view mode, for a viewer), the live connection
indicator the SDK owns (core-and-connection.md), after its tracked sign-out
control while a person stands behind the session; a full-width banner region below
the nav carrying, in this order, the framework's own protected-mode strip, its
impersonation strip (drawn from the session, with a Stop that waits for the
server's answer, colored by the standing of the person taken over, and marked
"view only" when the administrator may only look, HIL-1170), its account deletion
strip (the session's own scheduled deletion, with a "Keep my account" that waits
the same way, HIL-945), its view-mode strip (a viewer of the admin view mode on an
admin route, HIL-1260), and the app-wide status strip a project fills (e.g. a
trial notice) through the #banner slot — one live region for all, empty and
zero-height while none is up — the routed page content in the default slot (inside
HilosTakeoverScope, so in a takeover that only looks the page's controls stand
disabled and the shell's do not), and a footer with the content page's copyright
mark and About this page window, the public framework pages, and a Site map
window (HILOS_SITE_MAP). The shell is a viewport column (hilos-viewport): its
height is the dynamic viewport, with the classic viewport as the fallback, and
the document does not scroll. Below the md breakpoint the navbar expands at, the
nav and the banners stay in the frame and one region scrolls main with the
footer after the content — a short page leaves the footer at the bottom of that
region, a long page scrolls until the footer follows the content. From md up,
main keeps the scroll and the footer stays at the bottom of the shell. A page
either scrolls inside main or — like the chat page — fills it and scrolls an
inner region. The brand, the gear, and the footer links are
HilosLinks — no-refresh navigation that leaves the socket alive — so the shell
alone moves between the project home, the admin section, and the public pages.
While the connection reports protected mode the shell becomes the maintenance
surface (HilosMaintenance) and keeps only the connection indicator — every other
region of the shell links to a page the freeze has shut. Only PUBLIC_STATUS keeps
its public file reader, local day controls and a passive project brand. It also
paints during the first-frame hold without releasing that connection hold or
the restrictions on shell requests. On the very first frame
there is nothing to report yet, and on a browser that has met maintenance here the
core holds that frame back (HIL-613): the shell then renders only the hidden
hilos-boot-state marker, so a reload into a frozen node never flashes the ordinary
layout. While the session holds a blocked account the routed content gives way to
the "Access closed" card (HilosAccountBlocked, HIL-289) — the header and footer
stay, maintenance still comes first. The "the terms have changed" screen is the
shell's too (HIL-500): a yellow document icon right after the user slot while a
document waits for a decision, the window it opens (raised by itself on a sign-in
in this tab), and, once the deadline has passed and the account is frozen, the
same screen in the content's place on every page the freeze does not leave open —
after the "Access closed" card, before the content. Styling is Bootstrap classes
only and the shell carries no CSS of its own (styling-rules.md); the status and
admin icons are Bootstrap Icons (`bi-*`), shipped with the view layer
(src/index.ts) like Bootstrap. -->
<script setup lang="ts">
import type { ConnectionState, HilosConnection } from '@hilos/core/base'
import {
  ACCOUNT_DELETION_TICK_MS,
  ACCOUNT_STANDING_STRIP_COPY,
  bindInteractionBlock,
  createConnectionInteractionState,
  HILOS_CONNECTION_STATUS_TEXT_ID,
  formatHilosDeletionStrip,
  closeLanguageWindow,
  closeLegalReconsent,
  formatHilosLegalReconsentBadge,
  HILOS_FOOTER_PAGES,
  HILOS_FROZEN_OPEN_PAGES,
  HILOS_IMPERSONATION_STRIP_TEXT_ID,
  HILOS_PAGE_ROUTES,
  HILOS_LAYOUT_COPY,
  HILOS_VIEW_MODE_COPY,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosPages,
  hilosAccountBlocked,
  hilosAccountStanding,
  hilosFrozenScreen,
  hilosLegalReconsent,
  hilosLegalReconsentDue,
  hilosLegalReconsentOpen,
  hilosLegalReconsentPerson,
  LEGAL_RECONSENT_COPY,
  openLegalReconsent,
  hilosAdminAccess,
  hilosDeletionStrip,
  hilosImpersonation,
  hilosBuildBadge,
  hilosCopyrightMark,
  hilosPageAboutView,
  hilosPageCopyright,
  hilosRoutedPages,
  hilosSiteMapView,
  hilosSignedIn,
  hilosReaderDisplay,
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
} from '@hilos/core/base'
import {
  computed,
  h,
  inject,
  nextTick,
  onMounted,
  onScopeDispose,
  onServerPrefetch,
  onUnmounted,
  onUpdated,
  provide,
  ref,
  watch,
  type FunctionalComponent,
  type Slot,
} from 'vue'

import HilosAccountBlocked from './HilosAccountBlocked.vue'
import HilosLink from './HilosLink.vue'
import LoadingButton from './LoadingButton.vue'
import HilosMaintenance from './HilosMaintenance.vue'
import HilosTakeoverScope from './HilosTakeoverScope.vue'
import HilosLanguageMenu from './HilosLanguageMenu.vue'
import HilosThemeMenu from './HilosThemeMenu.vue'
import HilosToastHost from './HilosToastHost.vue'
import type { HilosToastCorner } from './hilosToastCorner.js'
import HilosOAuthCallbackPage from './auth/HilosOAuthCallbackPage.vue'
import HilosOAuthWaitModal from './auth/HilosOAuthWaitModal.vue'
import HilosLanguageWindow from './HilosLanguageWindow.vue'
import HilosModal from './HilosModal.vue'
import HilosLegalReconsent from './legal/HilosLegalReconsent.vue'
import { hilosRouterKey } from './hilosRouterKey.js'
import { hilosConnectionInteractionKey } from './hilosConnectionInteraction.js'
import { useFirstFrameHold } from './useFirstFrameHold.js'
import { useProtectedMode } from './useProtectedMode.js'
import { useReconnectDragging } from './useReconnectDragging.js'
import { useRtStaleness } from './useRtStaleness.js'
import { useSignal } from './useSignal.js'
import { useTrackedAction } from './useTrackedAction.js'

const props = defineProps<{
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
}>()

const router = inject(hilosRouterKey, undefined)
const currentRoute = router ? useSignal(router.currentRoute) : undefined
const siteMapOpen = ref(false)
const pageAboutOpen = ref(false)
const routedPages = useSignal(hilosRoutedPages)
const siteMap = computed(() => hilosSiteMapView(routedPages.value))
// Only this file reader has local content before welcome and under a freeze.
const publicStatus = computed(
  () => currentRoute?.value.page === HilosPages.PUBLIC_STATUS,
)
const allowDisconnectedInteraction = computed(
  () => publicStatus.value || (props.allowDisconnectedInteraction ?? false),
)
const connectionInteraction = createConnectionInteractionState(
  props.connection,
  props.allowDisconnectedInteraction,
)
// The automatic file-reader exception belongs to the page DOM only. Shell
// dialogs retain the caller's policy and cannot gain offline action controls.
const pageInteraction = createConnectionInteractionState(
  props.connection,
  allowDisconnectedInteraction.value,
)
provide(hilosConnectionInteractionKey, connectionInteraction)
const unavailable = useSignal(connectionInteraction.unavailable)
const siteMapBlocked = useSignal(connectionInteraction.blocked)
watch(
  siteMapBlocked,
  (blocked) => {
    if (blocked) {
      siteMapOpen.value = false
      pageAboutOpen.value = false
    }
  },
  { flush: 'sync' },
)
watch(() => props.connection, connectionInteraction.setConnection, {
  flush: 'sync',
})
watch(() => props.connection, pageInteraction.setConnection, {
  flush: 'sync',
})
watch(
  () => props.allowDisconnectedInteraction ?? false,
  connectionInteraction.setAllowDisconnectedInteraction,
  { flush: 'sync' },
)
watch(
  allowDisconnectedInteraction,
  pageInteraction.setAllowDisconnectedInteraction,
  { flush: 'sync' },
)
onScopeDispose(connectionInteraction.dispose)
onScopeDispose(pageInteraction.dispose)
// A server render has no unmount phase; retain its snapshot, not a live source.
onServerPrefetch(async () => {
  connectionInteraction.dispose()
  pageInteraction.dispose()
})

const pageRoot = ref<HTMLElement>()
const pageFieldset = ref<HTMLFieldSetElement>()
// The fieldset exists only in the ordinary branch. Removing it also removes
// the main's capture gate, so maintenance can establish its own pass connection.
watch(
  [pageRoot, pageFieldset],
  ([root, fieldset], _previous, onCleanup) => {
    if (!root || !fieldset) return
    onCleanup(
      bindInteractionBlock(root, {
        fieldset,
        blocked: pageInteraction.blocked,
        descriptionId: HILOS_CONNECTION_STATUS_TEXT_ID,
      }),
    )
  },
  { flush: 'post' },
)

const connectionState = ref<ConnectionState>(props.connection.state)
watch(
  () => props.connection,
  (connection, _previous, onCleanup) => {
    connectionState.value = connection.state
    onCleanup(
      connection.on('state', (next) => {
        connectionState.value = next
      }),
    )
  },
  { immediate: true },
)
const readerDisplay = useSignal(hilosReaderDisplay)
const build = ref(props.connection.build)
watch(
  () => props.connection,
  (connection, _previous, onCleanup) => {
    build.value = connection.build
    onCleanup(
      connection.on('handshake', () => {
        build.value = connection.build
      }),
    )
  },
  { immediate: true },
)
const buildBadge = computed(() => {
  void readerDisplay.value
  return hilosBuildBadge(build.value)
})
const copyright = useSignal(hilosPageCopyright)
watch(
  copyright,
  (value) => {
    if (value === null) pageAboutOpen.value = false
  },
  { flush: 'sync' },
)
const copyrightMark = computed(() => {
  void readerDisplay.value
  return copyright.value === null ? null : hilosCopyrightMark(copyright.value)
})
const pageAbout = computed(() => {
  void readerDisplay.value
  return copyright.value === null ? null : hilosPageAboutView(copyright.value)
})

// While the backend holds the node in protected mode the shell shows the
// maintenance surface instead of the routed page, and drops everything that leads
// anywhere: the brand, the nav, the theme icon, the user region, the admin gear,
// and the footer all point at pages the freeze has shut. The connection indicator
// is the one thing that stays — during planned work it is the only status worth
// telling the visitor. The state is read from the connection, not from a page
// store, so it outlives routing and subscription lifecycles.
const protectedMode = useProtectedMode(() => props.connection)
const firstFrameHeld = useFirstFrameHold(() => props.connection)
const underMaintenance = computed(
  () => protectedMode.value.active || firstFrameHeld.value,
)
const siteMapModalOpen = computed({
  get: () =>
    siteMapOpen.value && !underMaintenance.value && !siteMapBlocked.value,
  set: (open: boolean) => {
    siteMapOpen.value = open
  },
})
const pageAboutModalOpen = computed({
  get: () =>
    pageAboutOpen.value &&
    !underMaintenance.value &&
    copyright.value !== null &&
    !siteMapBlocked.value,
  set: (open: boolean) => {
    pageAboutOpen.value = open
  },
})
const footer = ref<HTMLElement>()
watch(
  footer,
  (root, _previous, onCleanup) => {
    if (!root) return
    onCleanup(
      registerFocusReturnFallback(root, () => root.querySelector('a[href]')),
    )
  },
  { flush: 'post' },
)
function openSiteMap(event: MouseEvent): void {
  const trigger = event.currentTarget
  if (
    !(trigger instanceof HTMLButtonElement) ||
    connectionInteraction.blocked.get()
  )
    return
  trigger.focus()
  siteMapOpen.value = true
}
function openPageAbout(event: MouseEvent): void {
  const trigger = event.currentTarget
  if (
    !(trigger instanceof HTMLButtonElement) ||
    connectionInteraction.blocked.get() ||
    copyright.value === null
  )
    return
  trigger.focus()
  pageAboutOpen.value = true
}

// The opposite side of the same state: whoever the mode does NOT hold, while it
// still holds the node, is inside a system that is closed to everybody else and
// looks exactly like an open one. The banner is what says so, and it comes from
// the connection for the same reason the surface does - navigation, a reconnect,
// an F5 and a second tab all learn it from the frame rather than from a store
// that would have to be rebuilt on each of them. It is drawn above the project's
// own banner slot: the SDK speaks first.
const verificationBanner = computed(() =>
  publicStatus.value ? undefined : protectedModeBannerCopy(protectedMode.value),
)

// The second framework strip (HIL-1064): the session says an administrator
// stands behind it, so the person is told whom they are acting as and given the
// way back. It is the shell's and reads the core store bootHilos binds - no
// project input. Stop is a tracked action with the driver's defaults: busy
// disables it at once, a refusal is the error toast and leaves the strip
// standing, and success needs no toast - the strip leaves by itself with the
// identity the answer rides behind. Below the protected-mode strip because what
// is about the node comes before what is about the session. Where the
// administrator may only look (HIL-1170) the strip says so after the name, and
// its text carries the id every control of the page's area then disabled names
// in aria-describedby — the page's area alone: Stop stays live.
const impersonation = useSignal(hilosImpersonation)

// The "Access closed" card (HIL-289): the session lost its account to a block,
// so the content gives way to the card on every url - the header and the footer
// stay, and whatever the content held, modals included, goes with it. Under the
// maintenance surface rather than over it: what is about the node comes first.
const accountBlocked = useSignal(hilosAccountBlocked)
const { busy: impersonationStopBusy, run: runImpersonationStop } =
  useTrackedAction()
const onImpersonationStop = (): void => {
  if (connectionInteraction.unavailable.get() || impersonationStopBusy.value) {
    return
  }
  void runImpersonationStop(stopImpersonation())
}

// The third framework strip (HIL-945): the session's own account is scheduled
// for deletion, so the person is told when, and how long there is left to think,
// on every page — the product still works, and the state lives beside the work.
// Under a takeover it describes the person taken over without a personal
// cancellation control. "Keep my account" is the impersonation strip's
// Stop once more — busy at once, a refusal is the error toast, and success needs
// no toast: the strip leaves with the handshake that no longer carries the
// deletion. The days left are counted again once a minute while it stands.
const deletionStrip = useSignal(hilosDeletionStrip)
const deletionNow = ref(Date.now())
let deletionTick: ReturnType<typeof setInterval> | undefined
watch(
  () => deletionStrip.value !== null,
  (standing) => {
    clearInterval(deletionTick)
    deletionTick = undefined
    deletionNow.value = Date.now()
    if (standing) {
      deletionTick = setInterval(() => {
        deletionNow.value = Date.now()
      }, ACCOUNT_DELETION_TICK_MS)
    }
  },
  { immediate: true },
)
onUnmounted(() => clearInterval(deletionTick))
const deletionStripText = computed(() => {
  void readerDisplay.value
  return deletionStrip.value === null
    ? ''
    : formatHilosDeletionStrip(deletionStrip.value, deletionNow.value)
})
const { busy: keepAccountBusy, run: runKeepAccount } = useTrackedAction()
const onKeepAccount = (): void => {
  if (connectionInteraction.unavailable.get() || keepAccountBusy.value) {
    return
  }
  void runKeepAccount(keepMyAccount())
}

const signedIn = useSignal(hilosSignedIn)

// The "the terms have changed" screen (HIL-500). The core decides everything
// from the session: whether something is due (the icon), whether the window
// stands (raised by a sign-in in this tab, or by the icon), and whether the
// account is frozen (the screen in the content's place). The window and the
// freeze screen draw one store; the days of the icon are counted again once a
// minute while it stands, like the deletion strip's.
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
const reconsentNow = ref(Date.now())
let reconsentTick: ReturnType<typeof setInterval> | undefined
watch(
  () => reconsentDue.value !== null || frozen.value,
  (counting) => {
    clearInterval(reconsentTick)
    reconsentTick = undefined
    reconsentNow.value = Date.now()
    if (counting) {
      reconsentTick = setInterval(() => {
        reconsentNow.value = Date.now()
      }, ACCOUNT_DELETION_TICK_MS)
    }
  },
  { immediate: true },
)
onUnmounted(() => clearInterval(reconsentTick))
const reconsentBadge = computed(() =>
  reconsentDue.value === null
    ? ''
    : formatHilosLegalReconsentBadge(reconsentDue.value, reconsentNow.value),
)
const onReconsentAccept = (): void => {
  void hilosLegalReconsent.accept()
}
const onReconsentRetry = (): void => {
  void hilosLegalReconsent.load()
}

// The admin gear (HIL-1253, HIL-1289): drawn for an admin and, on a node in the admin view
// mode, for a viewer who may look and not act; the core derives which from the
// session's admin flag and the node's mode, so the project feeds it nothing. It
// leads to the same dashboard either way - the server decides what each is shown.
const adminAccess = useSignal(hilosAdminAccess)
const adminLabel = computed(() =>
  adminAccess.value === 'view'
    ? `Hilos dashboard — ${HILOS_VIEW_MODE_COPY.mark}`
    : 'Hilos dashboard',
)
const { busy: signOutBusy, run: runSignOut } = useTrackedAction()
const onSignOut = (): void => {
  if (connectionInteraction.unavailable.get() || signOutBusy.value) {
    return
  }
  void runSignOut(signOut())
}

// Before any of that can be read there is a frame where nothing has been
// announced yet, and drawing the ordinary shell in it is what makes a reload
// into a frozen node flash (HIL-613). On a browser that has met maintenance
// here the core holds that frame back until the welcome lands, and the shell
// draws nothing at all in the meantime — not a spinner, not a placeholder: the
// wait is measured in the time one frame takes, and anything drawn in it is a
// second flash replacing the first.
// Release this screen's paint only; the connection's hold and identity persist.
const shellHeld = computed(() => firstFrameHeld.value && !publicStatus.value)
// The one place the two boot outcomes are named, on the marker a test waits for
// rather than polling for chrome that is absent by design while held.
const bootState = computed(() => (shellHeld.value ? 'held' : 'ready'))

// Mirror the navigator's current page title: set it as the document title so the
// browser tab tracks the no-refresh navigation, and render it in the live region
// below so a screen reader announces the page change (WCAG 2.4.2). Without a
// router (tests, the hard-link fallback) there is no title to track.
const pageTitle = router ? useSignal(router.currentTitle) : undefined

// This disclosure belongs to this mounted shell only. The router and connection
// remain the sources of navigation and server state; no shared state is needed.
const navOpen = ref(false)
const hasNav = ref(false)
const navPanel = ref<HTMLElement>()
const navToggle = ref<HTMLButtonElement>()
const firstNavLink = (): HTMLAnchorElement | undefined =>
  Array.from(
    navPanel.value?.querySelectorAll<HTMLAnchorElement>(
      'a[href]:not([aria-disabled="true"]):not([tabindex="-1"])',
    ) ?? [],
  ).find((link) => {
    for (
      let element: HTMLElement | null = link;
      element && element !== navPanel.value;
      element = element.parentElement
    ) {
      if (element.hidden || element.inert || !isDisplayed(element)) return false
    }
    return true
  })
const readNav = (): void => {
  const panel = navPanel.value
  hasNav.value =
    !!panel &&
    (!!panel.textContent?.trim() ||
      panel.querySelector(
        'a[href], button, input, select, textarea, img, svg',
      ) !== null)
  if (!hasNav.value) navOpen.value = false
}
onUpdated(readNav)
watch(
  navPanel,
  (panel, _previous, onCleanup) => {
    readNav()
    if (!panel) return
    const observer = new MutationObserver(readNav)
    observer.observe(panel, {
      childList: true,
      subtree: true,
      characterData: true,
    })
    onCleanup(() => observer.disconnect())
  },
  { flush: 'post' },
)
watch(
  () => currentRoute?.value,
  () => {
    navOpen.value = false
    siteMapOpen.value = false
    pageAboutOpen.value = false
  },
)
watch(underMaintenance, (held) => {
  navOpen.value = false
  if (held) {
    siteMapOpen.value = false
    pageAboutOpen.value = false
    closeLanguageWindow()
  }
})
const toggleNav = async (): Promise<void> => {
  navOpen.value = !navOpen.value
  if (navOpen.value) {
    await nextTick()
    if (navOpen.value) firstNavLink()?.focus()
  }
}
const onNavKeydown = (event: KeyboardEvent): void => {
  if (event.key === 'Escape' && navOpen.value) {
    event.preventDefault()
    navOpen.value = false
    navToggle.value?.focus()
  }
}
const onNavClick = (event: MouseEvent): void => {
  if (event.target instanceof Element && event.target.closest('a[href]')) {
    navOpen.value = false
  }
}
const onNavResize = (): void => {
  const toggle = navToggle.value
  const panel = navPanel.value
  if (!toggle || !panel) return
  const active = panel.ownerDocument.activeElement
  if (!isDisplayed(toggle)) {
    navOpen.value = false
    if (active === toggle) {
      ;(
        firstNavLink() ??
        panel
          .closest('nav')
          ?.querySelector<HTMLElement>('[data-id="nav-brand"]')
      )?.focus()
    }
  } else if (!navOpen.value && active && panel.contains(active)) {
    toggle.focus()
  }
}
onMounted(() => window.addEventListener('resize', onNavResize))
onUnmounted(() => window.removeEventListener('resize', onNavResize))

// The fourth framework strip (HIL-1260): a viewer of the admin view mode, on an
// admin route — the framework's and a project's alike, the dashboard included —
// is told once that the screen may be looked at and not changed. Its text
// carries the id every control the mode disables names in aria-describedby
// (HIL-1261), so the reason is said in one place. It is gray because yellow,
// blue and red already mean "not well", frozen and blocked in this region, and
// it is last of the framework's strips: it is about the screen one stands on,
// so it sits nearest to it. A grant takes it down live and a revoke brings it
// back, both through the access the session derives; under maintenance there is
// no admin screen to speak of.
const viewModeStrip = computed(
  () =>
    adminAccess.value === 'view' &&
    (currentRoute?.value.admin ?? false) &&
    !underMaintenance.value,
)

// The freeze screen stands on every page but those the freeze leaves open
// (HIL-945): the person's data, their agreements, their history and the four
// public pages. It reads its content afresh each time it rises.
const frozenShown = computed(
  () =>
    !publicStatus.value &&
    frozen.value &&
    !HILOS_FROZEN_OPEN_PAGES.includes(currentRoute?.value.page ?? ''),
)
watch(
  frozenShown,
  (shown) => {
    if (shown) {
      void hilosLegalReconsent.load()
    }
  },
  { immediate: true },
)

// Pass the page slot as an input so Vue updates this renderer when the caller
// replaces the slot. Keep the sole, direct callback in the same scope when
// its session becomes frozen, including on a configured return path.
const LayoutPage: FunctionalComponent<{ renderPage?: Slot }> = (
  { renderPage },
  { slots },
) => {
  const page = renderPage?.() ?? []
  if (
    frozenShown.value &&
    (page.length !== 1 || page[0]?.type !== HilosOAuthCallbackPage)
  ) {
    return slots.frozen?.()
  }

  return h(HilosTakeoverScope, null, () => page)
}
LayoutPage.props = ['renderPage']

watch(
  () => pageTitle?.value,
  (title) => {
    if (title) {
      document.title = title
    }
  },
  { immediate: true },
)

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
const connVisual = computed(() => CONN_VISUAL[connectionState.value])

// A live socket that is nonetheless showing part of a frozen replica (HIL-711):
// the same green, with a snowflake instead of the tick. It replaces the icon
// rather than standing beside it because the question is one — how much of what
// you see can be trusted — and two marks would read as two problems. Only while
// the socket is up: while it is down the transport itself is the news, and a
// stale copy is the least of what is out of date.
const staleness = useRtStaleness(() => props.connection)
const stalenessLabel = computed(() => {
  void readerDisplay.value
  return rtStalenessLabel(staleness.value)
})
const compactStalenessLabel = computed(() => {
  void readerDisplay.value
  return rtStalenessCompactLabel(staleness.value)
})
const showsFrozenData = computed(
  () => connectionState.value === 'connected' && staleness.value.stale,
)
const connIcon = computed(() =>
  showsFrozenData.value ? 'bi-snow' : connVisual.value.icon,
)
// A repair that has been running long enough for the backoff pauses to have
// reached their ceiling (HIL-831): the same amber arrows, with a small red
// triangle over their corner. An overlay rather than a replacement, because it
// is the same process — merely longer than expected. Only while reconnecting:
// on a first connect nothing has been repairing.
const reconnectDragging = useReconnectDragging(() => props.connection)
const showsDraggingRepair = computed(
  () => connectionState.value === 'reconnecting' && reconnectDragging.value,
)
const connLabel = computed(() => {
  if (showsFrozenData.value && stalenessLabel.value !== undefined) {
    return `${connectionState.value} - ${stalenessLabel.value}`
  }
  if (showsDraggingRepair.value) {
    return `${connectionState.value} - ${RECONNECT_DRAGGING_COPY.dragging}`
  }
  return connectionState.value
})

// The gear targets the framework's own dashboard page; its URL is owned by the
// framework page catalog, not restated here as a literal (routing/hilosPages).
const adminHref = HILOS_PAGE_ROUTES[HilosPages.DASHBOARD]
</script>

<template>
  <div data-id="hilos-boot-state" :data-state="bootState" hidden />
  <div
    v-if="!shellHeld"
    class="d-flex flex-column hilos-viewport overflow-hidden"
    data-id="app-root"
  >
    <a
      href="#hilos-main-content"
      class="visually-hidden-focusable position-absolute top-0 start-0 m-2 btn btn-primary btn-sm z-3"
      data-id="skip-to-content"
    >
      Skip to main content
    </a>
    <div
      class="visually-hidden"
      role="status"
      aria-live="polite"
      data-id="page-title"
    >
      {{ pageTitle }}
    </div>
    <nav
      class="navbar navbar-expand-md bg-body-tertiary border-bottom flex-shrink-0"
      aria-label="Main"
    >
      <div class="container">
        <HilosLink
          v-if="!underMaintenance"
          to="/"
          class="navbar-brand mb-0 h1 text-truncate me-2 me-md-3"
          data-id="nav-brand"
        >
          <slot name="brand">Hilos</slot>
        </HilosLink>
        <span
          v-else-if="publicStatus"
          class="navbar-brand mb-0 h1 text-truncate me-2 me-md-3"
          data-id="nav-brand"
        >
          <slot name="brand">Hilos</slot>
        </span>
        <div
          v-if="!underMaintenance && $slots.nav"
          id="hilos-nav-panel"
          ref="navPanel"
          class="collapse order-3 order-md-0"
          :class="{
            show: navOpen,
            'navbar-collapse': hasNav,
            'd-none': !hasNav,
          }"
          :data-id="hasNav ? 'nav-panel' : undefined"
          @keydown="onNavKeydown"
          @click="onNavClick"
        >
          <div class="navbar-nav me-auto"><slot name="nav" /></div>
        </div>
        <div
          class="d-flex align-items-center gap-2 gap-md-3 ms-auto flex-shrink-0"
        >
          <template v-if="!underMaintenance">
            <slot name="actions" />
            <HilosLanguageMenu />
            <HilosThemeMenu />
            <HilosLink
              v-if="adminAccess !== 'none'"
              class="nav-link d-inline-flex align-items-center p-0 fs-5"
              :class="{ 'position-relative': adminAccess === 'view' }"
              :to="adminHref"
              data-id="nav-admin"
              :data-access="adminAccess"
              :aria-label="adminLabel"
              :title="adminAccess === 'view' ? adminLabel : undefined"
            >
              <i
                class="bi bi-gear"
                :class="{ 'text-info-emphasis': adminAccess === 'view' }"
                aria-hidden="true"
              ></i>
              <span
                v-if="adminAccess === 'view'"
                class="position-absolute top-100 start-100 translate-middle bg-body-tertiary lh-1 rounded-circle"
                aria-hidden="true"
              >
                <i class="bi bi-eye" aria-hidden="true"></i>
              </span>
              <span class="visually-hidden">{{ adminLabel }}</span>
            </HilosLink>
            <slot name="user" />
            <button
              v-if="reconsentDue !== null"
              type="button"
              class="btn btn-link nav-link d-inline-flex align-items-center p-0 fs-5 text-warning"
              data-id="legal-reconsent-icon"
              :title="reconsentBadge"
              @click="openLegalReconsent"
            >
              <i class="bi bi-file-earmark-text" aria-hidden="true"></i>
              <span class="visually-hidden">{{ reconsentBadge }}</span>
            </button>
          </template>
          <LoadingButton
            v-if="!underMaintenance && signedIn"
            class="btn-link nav-link d-inline-flex align-items-center p-0 fs-5"
            data-id="nav-logout"
            :aria-label="SIGN_OUT_COPY.label"
            :title="SIGN_OUT_COPY.label"
            :loading="signOutBusy"
            :disabled="unavailable"
            :aria-describedby="
              unavailable ? HILOS_CONNECTION_STATUS_TEXT_ID : undefined
            "
            @click="onSignOut"
          >
            <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
          </LoadingButton>
          <button
            v-if="!underMaintenance && hasNav"
            ref="navToggle"
            type="button"
            class="btn btn-link nav-link d-md-none p-0 fs-5"
            data-id="nav-toggle"
            :aria-label="HILOS_LAYOUT_COPY.navigation"
            :aria-expanded="navOpen"
            aria-controls="hilos-nav-panel"
            @click="toggleNav"
          >
            <i class="bi bi-list" aria-hidden="true"></i>
          </button>
          <span
            class="navbar-text d-inline-flex align-items-center"
            :class="connVisual.color"
            data-id="conn-state"
            role="status"
            aria-live="polite"
            :title="connLabel"
          >
            <span class="position-relative d-inline-flex">
              <i class="bi fs-5" :class="connIcon" aria-hidden="true"></i>
              <span
                v-if="showsDraggingRepair"
                class="badge p-0 position-absolute bottom-0 start-100 translate-middle"
                aria-hidden="true"
              >
                <i class="bi bi-exclamation-triangle-fill text-danger"></i>
              </span>
            </span>
            <span
              :id="HILOS_CONNECTION_STATUS_TEXT_ID"
              class="visually-hidden"
              >{{ connLabel }}</span
            >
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
      <div
        v-if="showsFrozenData"
        class="d-md-none small text-body-secondary border-bottom py-1"
        data-id="conn-stale-line"
        aria-hidden="true"
      >
        <div class="container">{{ compactStalenessLabel }}</div>
      </div>
      <div
        v-if="verificationBanner !== undefined"
        class="alert alert-warning border-0 rounded-0 mb-0 py-2"
        data-id="protected-mode-banner"
      >
        <div
          class="container d-flex flex-wrap align-items-center justify-content-center gap-3"
        >
          <span>
            <i class="bi bi-shield-exclamation me-1" aria-hidden="true"></i>
            {{ verificationBanner }}
          </span>
        </div>
      </div>
      <div
        v-if="impersonation !== null && !underMaintenance"
        class="alert border-0 rounded-0 mb-0 py-2"
        :class="`alert-${impersonation.tone}`"
        data-id="impersonation-banner"
      >
        <div
          class="container d-flex flex-wrap align-items-center justify-content-center gap-3"
        >
          <span :id="HILOS_IMPERSONATION_STRIP_TEXT_ID">
            <i class="bi bi-people-fill me-1" aria-hidden="true"></i>
            {{ IMPERSONATION_STRIP_COPY.lead }}
            <strong>{{ impersonation.userName }}</strong>
            <span
              v-if="impersonation.viewOnly"
              class="badge text-bg-secondary ms-1"
              >{{ IMPERSONATION_STRIP_COPY.viewOnly }}</span
            >
          </span>
          <LoadingButton
            class="btn-sm"
            :class="`btn-${impersonation.tone}`"
            data-id="impersonation-stop"
            :loading="impersonationStopBusy"
            :disabled="unavailable"
            :aria-describedby="
              unavailable ? HILOS_CONNECTION_STATUS_TEXT_ID : undefined
            "
            @click="onImpersonationStop"
          >
            {{ IMPERSONATION_STRIP_COPY.stop }}
          </LoadingButton>
        </div>
      </div>
      <div
        v-if="deletionStrip !== null && !underMaintenance"
        class="alert alert-warning border-0 rounded-0 mb-0 py-2"
        data-id="account-deletion-strip"
      >
        <div
          class="container d-flex flex-wrap align-items-center justify-content-center gap-3"
        >
          <span data-id="account-deletion-strip-text">
            <i class="bi bi-trash me-1" aria-hidden="true"></i>
            {{ deletionStripText }}
          </span>
          <LoadingButton
            v-if="impersonation === null"
            class="btn-sm btn-warning"
            data-id="account-deletion-strip-keep"
            :loading="keepAccountBusy"
            :disabled="unavailable"
            :aria-describedby="
              unavailable ? HILOS_CONNECTION_STATUS_TEXT_ID : undefined
            "
            @click="onKeepAccount"
          >
            {{ ACCOUNT_STANDING_STRIP_COPY.keep }}
          </LoadingButton>
        </div>
      </div>
      <div
        v-if="viewModeStrip"
        class="alert alert-secondary border-0 rounded-0 mb-0 py-2"
        data-id="view-mode-banner"
      >
        <div
          class="container d-flex flex-wrap align-items-center justify-content-center gap-3"
        >
          <span :id="HILOS_VIEW_MODE_STRIP_TEXT_ID">
            <i class="bi bi-eye me-1" aria-hidden="true"></i>
            <strong>{{ HILOS_VIEW_MODE_COPY.mark }}</strong> ·
            {{ HILOS_VIEW_MODE_COPY.explanation }}
          </span>
        </div>
      </div>
      <slot name="banner" />
    </div>
    <div class="hilos-shell-scroll position-relative">
      <div class="hilos-shell-page d-flex flex-column">
        <main
          id="hilos-main-content"
          ref="pageRoot"
          tabindex="-1"
          class="hilos-shell-main"
        >
          <div
            class="container hilos-shell-fill py-4"
            :class="{ 'd-flex flex-column': underMaintenance && !publicStatus }"
          >
            <HilosMaintenance
              v-if="underMaintenance && !publicStatus"
              :status="protectedMode"
              :connection="props.connection"
              :admin-surface="currentRoute?.admin ?? false"
            />
            <fieldset
              v-else
              ref="pageFieldset"
              class="border-0 m-0 p-0 hilos-shell-scope position-relative"
              data-id="page-interaction-scope"
            >
              <HilosAccountBlocked
                v-if="accountBlocked !== null && !publicStatus"
                :notice="accountBlocked"
              />
              <LayoutPage v-else :render-page="$slots.default">
                <template #frozen>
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
                      <HilosLegalReconsent
                        variant="frozen"
                        :content="reconsentContent"
                        :view="reconsentView"
                        :loading="reconsentLoading"
                        :error="reconsentError"
                        :busy="reconsentBusy"
                        :person="reconsentPerson"
                        :deletion-scheduled="
                          standing?.deletionEffectiveAt != null
                        "
                        :now="reconsentNow"
                        @accept="onReconsentAccept"
                        @retry="onReconsentRetry"
                        @show="hilosLegalReconsent.show"
                      />
                    </div>
                  </div>
                </template>
              </LayoutPage>
            </fieldset>
          </div>
        </main>
        <footer
          v-if="!underMaintenance"
          ref="footer"
          class="footer flex-shrink-0 border-top bg-body-tertiary py-2"
          data-id="app-footer"
        >
          <div
            class="container d-flex align-items-center gap-3 small text-nowrap"
          >
            <button
              v-if="copyrightMark !== null"
              type="button"
              class="btn btn-link p-0 border-0 link-body-emphasis text-decoration-none text-truncate btn-sm align-baseline"
              aria-haspopup="dialog"
              data-id="footer-copyright"
              :aria-label="copyrightMark"
              :disabled="siteMapBlocked"
              :aria-describedby="
                siteMapBlocked ? HILOS_CONNECTION_STATUS_TEXT_ID : undefined
              "
              @click="openPageAbout"
            >
              <span class="d-sm-none" aria-hidden="true">©</span>
              <span class="d-none d-sm-inline" aria-hidden="true">{{
                copyrightMark
              }}</span>
            </button>
            <HilosLink
              v-for="link in HILOS_FOOTER_PAGES"
              :key="link.page"
              class="link-body-emphasis text-decoration-none"
              :to="HILOS_PAGE_ROUTES[link.page]"
              :data-id="`footer-link-${link.page}`"
            >
              {{ link.label }}
            </HilosLink>
            <button
              type="button"
              class="btn btn-link p-0 border-0 link-body-emphasis text-decoration-none btn-sm align-baseline"
              aria-haspopup="dialog"
              :disabled="siteMapBlocked"
              :aria-describedby="
                siteMapBlocked ? HILOS_CONNECTION_STATUS_TEXT_ID : undefined
              "
              data-id="footer-site-map"
              @click="openSiteMap"
            >
              {{ HILOS_LAYOUT_COPY.siteMap }}
            </button>
            <span
              class="badge border text-body-secondary fw-normal ms-auto"
              :class="{ invisible: buildBadge === null }"
              data-id="footer-build"
              :title="buildBadge?.title"
            >
              <span class="visually-hidden"
                >{{ HILOS_LAYOUT_COPY.build }}
              </span>
              {{ buildBadge?.text }}
            </span>
          </div>
        </footer>
      </div>
    </div>
    <!-- Transient notices float over the shell, so every page inside it can report
    an outcome without owning a notification surface of its own. -->
    <HilosToastHost :corner="props.toastCorner" />
    <!-- An OAuth trip runs in another window over whatever page started it, so the
    wait belongs to the shell too: the page underneath stays subscribed and alive,
    and no project mounts anything (HIL-633). -->
    <HilosOAuthWaitModal />
    <!-- The tab's language window stands over whatever page is open, so it belongs
    to the shell too: the header menu's "All languages…" opens it, no project
    mounts it, and maintenance takes it away with the rest of the shell (HIL-114). -->
    <HilosLanguageWindow v-if="!underMaintenance" />
    <HilosModal
      v-model="siteMapModalOpen"
      :title="HILOS_LAYOUT_COPY.siteMap"
      initial-focus="dialog"
    >
      <div data-id="site-map-window">
        <section v-for="group in siteMap" :key="group.label">
          <h2 class="h6">{{ group.label }}</h2>
          <ul class="list-unstyled">
            <li v-for="{ main, second } in group.rows" :key="main.page">
              <HilosLink
                :to="main.href"
                :data-id="`site-map-link-${main.page}`"
              >
                {{ main.label }}
              </HilosLink>
              <HilosLink
                v-if="second !== null"
                :to="second.href"
                class="link-body-emphasis ms-2"
                :aria-label="second.title"
                :data-id="`site-map-link-${second.page}`"
              >
                {{ second.label }}
              </HilosLink>
            </li>
          </ul>
        </section>
      </div>
    </HilosModal>
    <HilosModal
      v-model="pageAboutModalOpen"
      :title="HILOS_LAYOUT_COPY.pageAbout"
      initial-focus="dialog"
    >
      <div v-if="pageAbout !== null" data-id="page-about-window">
        <dl class="mb-0">
          <div class="d-flex justify-content-between gap-3 py-1 border-bottom">
            <dt class="fw-normal text-body-secondary">
              {{ HILOS_LAYOUT_COPY.pageCreated }}
            </dt>
            <dd class="mb-0" data-id="page-about-created">
              {{ pageAbout.created }}
            </dd>
          </div>
          <div class="d-flex justify-content-between gap-3 py-1 border-bottom">
            <dt class="fw-normal text-body-secondary">
              {{ HILOS_LAYOUT_COPY.pageModified }}
            </dt>
            <dd class="mb-0" data-id="page-about-modified">
              {{ pageAbout.modified }}
            </dd>
          </div>
          <div class="d-flex justify-content-between gap-3 py-1">
            <dt class="fw-normal text-body-secondary">
              {{ HILOS_LAYOUT_COPY.copyrightHolder }}
            </dt>
            <dd
              class="mb-0 toast-body p-0 overflow-auto"
              data-id="page-about-holder"
            >
              {{ pageAbout.holder }}
            </dd>
          </div>
        </dl>
        <p class="text-body-secondary small mt-3 mb-0">
          {{ HILOS_LAYOUT_COPY.pageRights }}
        </p>
      </div>
    </HilosModal>
    <!-- The "the terms have changed" window (HIL-500): over the page, never over
    work in progress — the core raises it on a sign-in in this tab only; after
    that the icon in the header is the way back to it. Focus lands on the dialog,
    not on Accept, so Enter never accepts the terms by accident. While the
    acceptance is out nothing closes it (HIL-1763) — the reading of the text is
    no such request. Accept stands inside the body, so the body is the screen's
    own (#body): it locks its content and leaves Accept outside the lock. -->
    <HilosModal
      :model-value="reconsentOpen && !underMaintenance"
      :aria-label="LEGAL_RECONSENT_COPY.heading"
      initial-focus="dialog"
      :busy="reconsentBusy"
      @update:model-value="
        (value) => {
          if (!value) closeLegalReconsent()
        }
      "
    >
      <template #body>
        <div data-id="legal-reconsent-modal">
          <HilosLegalReconsent
            variant="window"
            :content="reconsentContent"
            :view="reconsentView"
            :loading="reconsentLoading"
            :error="reconsentError"
            :busy="reconsentBusy"
            :person="reconsentPerson"
            :now="reconsentNow"
            @accept="onReconsentAccept"
            @later="closeLegalReconsent"
            @retry="onReconsentRetry"
            @show="hilosLegalReconsent.show"
          />
        </div>
      </template>
    </HilosModal>
  </div>
</template>
