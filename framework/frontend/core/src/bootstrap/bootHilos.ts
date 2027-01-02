// The single application boot sequence: bind the session and page scopes, build
// the navigator, open the socket, and apply the URL — the order every Hilos SPA
// repeats, lifted so a project's entry only configures and mounts
// (docs/agents/frontend/bootstrap-structure.md). The connection and scopes are
// created by the project (so its modules import them as singletons); bootHilos
// wires and starts them.
import { type ActionLifecycle } from '../connection/actionLifecycle.js'
import {
  finishSessionPreparation,
  holdForSessionPreparation,
  isProjectSignalFromCurrentSocket,
  type HilosConnection,
} from '../connection/HilosConnection.js'
import {
  bindAvailableLanguagesScope,
  hilosAvailableLanguages,
} from '../language/availableLanguages.js'
import {
  bindNotificationsScope,
  hilosNotifications,
} from '../notifications/notificationCenter.js'
import {
  browserNavigationEnvironment,
  createHilosRouter,
  type HilosRouter,
  type NavigationEnvironment,
} from '../routing/HilosRouter.js'
import { resolvePageTitle } from '../routing/pageTitle.js'
import { bindPageTurn } from '../routing/pageTurn.js'
import {
  hilosUnbuiltPages,
  type HilosViewLayer,
} from '../routing/hilosUnbuiltPages.js'
import { type PageRouter } from '../routing/PageRouter.js'
import { SIGNAL_HANDSHAKE_RESPONSE } from '../protocol/constants.js'
import {
  bindSessionScope,
  sessionAdminViewMode,
  sessionUserId,
  sessionUserIsAdmin,
  type SessionScopeOptions,
} from '../session/sessionScope.js'
import { isAuthReturnPath } from '../auth/authRoutes.js'
import { bindCodeSendProgress } from '../auth/authSendProgress.js'
import { bindProfileFlows } from '../profile/profileFlows.js'
import { bindProfileNameState } from '../profile/profileNameState.js'
import { bindStepUpConfirmed } from '../auth/stepUpConfirmed.js'
import { bindAccountBlocked } from '../session/accountBlocked.js'
import { bindAccessLoss } from '../session/accessLoss.js'
import { bindAccountStanding } from '../session/accountStanding.js'
import { bindLegalReconsent } from '../legal/legalReconsent.js'
import { bindAdminAccess } from '../session/adminAccess.js'
import { bindImpersonation } from '../session/impersonation.js'
import { bindSignOut } from '../session/signOut.js'
import { bindBrowserLanguages } from '../language/browserLanguages.js'
import { bindGroupTranslations } from '../language/groupTranslations.js'
import { bindLanguageAddressesState } from '../language/languageAddresses.js'
import { bindLanguageChoiceState } from '../language/languageChoiceState.js'
import { bindLanguageWindowSession } from '../language/languageWindow.js'
import { bindTabLanguageState } from '../language/tabLanguageState.js'
import { bindTranslationSwitch } from '../language/translationSwitch.js'
import { bindThemeState } from '../theme/themeState.js'
import { bindTimeZoneState } from '../timeZone/timeZoneState.js'
import {
  bindSessionToasts,
  clearToastsOnSignOut,
} from '../session/sessionToasts.js'
import { hilosToasts } from '../state/toasts.js'
import { type ScopeManager } from '../state/ScopeManager.js'
import { bindAccessReaction } from '../subscription/bindAccessReaction.js'
import { bindPageMove } from '../subscription/bindPageMove.js'
import {
  bindPageScope,
  pageSubscriptionFor,
  type BindPageScopeOptions,
} from '../subscription/bindPageScope.js'
import { releasePreparedSession } from '../subscription/PageSubscription.js'
import { bindPageReady, openPageReady } from '../subscription/pageReadyGate.js'
import { bindUploads } from '../uploads/hilosUploads.js'
import { bindBrowserEntry } from './browserEntry.js'

/** Configuration for {@link bootHilos}. */
export interface BootHilosConfig {
  /** The application's connection (e.g. from `createHilosConnection`). */
  connection: HilosConnection
  /**
   * The application's one action reply lifecycle (the `actions` created beside
   * the connection). The shell dispatches its own tracked controls on it — Stop
   * on the impersonation strip, Sign out in the navbar — and a second lifecycle
   * on the same connection would mint colliding request ids, since each counts
   * its own.
   */
  actions: ActionLifecycle
  /** The application's scope-partitioned stores. */
  scopes: ScopeManager
  /** The page router resolving a URL to its page key and route params. */
  router: PageRouter
  /** The app's view layer: pass the kit's HILOS_VIEW_LAYER, not a literal. */
  viewLayer: HilosViewLayer
  /**
   * Pages in HILOS_UNBUILT_PAGES the project renders itself, visible only in
   * this application. Name their sections too: the frontend carries no tree.
   */
  projectViews?: readonly string[]
  /** Per-slot canonical entity types for the page payloads. */
  pageEntityTypes?: Record<string, string>
  /** Per-page checks run before publishing or buffering the page response. */
  pageResponseMatchers?: BindPageScopeOptions['pageResponseMatchers']
  /**
   * Project page key → document title, for the project's own pages. The
   * framework's admin and footer pages are titled from their own catalogs, so a
   * project lists only its own pages here. Merged with {@link BootHilosConfig.appName}
   * into `HilosRouter.currentTitle` for the browser tab and the page-change
   * announcement (WCAG 2.4.2).
   */
  pageTitles?: Record<string, string>
  /**
   * The application name composed into every document title as `"<page> ·
   * <app>"`. Omit it and a title is the bare page label.
   */
  appName?: string
  /** Current-user slot, entity-type, and name-field overrides. */
  session?: SessionScopeOptions
  /**
   * Activate the notification center: bind the shared {@link hilosNotifications}
   * store to the connection (join the notification group, whose answer carries the
   * snapshot, and react to live signals). Set only where the backend registers the
   * framework notification group; a demo without it leaves this off so no join
   * reaches a group nobody serves. Default off.
   */
  notifications?: boolean
  /**
   * Browser binding for the navigator; defaults to the window-backed one. Tests
   * inject a fake to stay DOM-free.
   */
  navigationEnvironment?: NavigationEnvironment
}

/**
 * Boot the application: bind the session scope, the page scope, and the
 * page-ready gate to the connection, create the navigator over the page
 * subscription, open the socket, and apply the current URL. The session-token
 * cookie must already be minted (the project's session module does this at
 * import) so it rides the handshake. Boot once per connection. Starting or
 * stopping the returned router only changes URL handling.
 *
 * @param config The connection, action lifecycle, scopes, router, and optional overrides.
 * @returns The navigator the app provides to `HilosView` / `HilosLink`.
 */
export function bootHilos(config: BootHilosConfig): HilosRouter {
  holdForSessionPreparation(config.connection)
  bindSessionScope(config.connection, config.scopes, config.session)
  // The reader's zone reads the browser and the connection's project zone now,
  // then follows every welcome and session response from the first one.
  bindTimeZoneState(config.connection, config.session)
  // Where this document was opened from, for analytics. Bound before the socket
  // opens because the first welcome alone decides whether it may be read. No
  // option: a server without analytics never enables it in a welcome.
  bindBrowserEntry(config.connection)
  // Theme belongs to the common browser shell. It reads cached values and
  // applies the mode before the socket opens, then follows session frames.
  bindThemeState(config.connection, config.scopes, config.actions)
  // The tab's language belongs to the same shell, with no option: every session
  // response names it, and a project without I18N is told null, which leaves the
  // document's lang as the page was served.
  bindTabLanguageState(config.connection)
  // The choice that language was built from, which the language window marks,
  // and the door a choice leaves by. No option either.
  bindLanguageChoiceState(config.connection, config.actions)
  bindLanguageWindowSession()
  // The addresses of the languages, which only a tab whose language its address
  // names is told: there the door goes to another language's address instead of
  // keeping a choice. No option: a tab on the main address is told null.
  bindLanguageAddressesState(config.connection)
  // Languages requested by the browser, used for menu and modal suggestions.
  // Read immediately and updated on 'languagechange'; no option, like tab language.
  bindBrowserLanguages()
  // No option to switch on: a project that carries sessions carries their toasts
  // (HIL-768), and a project without them is never sent a frame. One behavior
  // rather than a flag nobody would ever want off.
  bindSessionToasts(config.connection, hilosToasts)
  // Bound beside it and for the same reason (HIL-916): a session left with
  // nobody behind it owes nobody its toasts. One behavior, no option.
  clearToastsOnSignOut(
    hilosToasts,
    sessionUserId(config.scopes, config.session),
  )
  // Bound here for the same reason and one sharper (HIL-826): the send-progress
  // line is published on every HANDSHAKE, and on a gated page the auth surface
  // only mounts once that handshake has been answered. A surface that listened
  // for itself would miss the frame it exists to draw - which is the reload the
  // leaf promises. No option either: a project with codes has the line, and one
  // without them is never sent a frame.
  bindCodeSendProgress(config.connection)
  // The profile windows' list (HIL-1182) is published on the handshake too, before
  // any page mounts its window - a window opened after a reload reads the step it
  // stands on from what was held here.
  bindProfileFlows(config.connection)
  // Name attempts are complete session snapshots too. Hold the first answer
  // before a page mounts, against the same configured identity as its session.
  bindProfileNameState(config.connection, config.scopes, config.session)
  // The identity confirmations of the session (HIL-1330) are told on the
  // handshake as well, before the page has mounted any window: a confirmation
  // step left open while the tab was away passes on the frame that arrives here.
  bindStepUpConfirmed(config.connection)
  // The impersonation strip (HIL-1064) is the shell's, drawn in every SDK from
  // the session this binding follows, and its Stop runs on the application's
  // own lifecycle. One behavior, no option: a project with takeovers has the
  // strip, and one without them is never told it is impersonated.
  bindImpersonation(config.scopes, config.actions, config.session)
  // The "Access closed" card (HIL-289) is the shell's for the same reason: the
  // server stamps it on the handshake of a browser whose account was blocked,
  // and its Sign out runs on the application's own lifecycle. One behavior, no
  // option: a project that never blocks anybody is never sent a card.
  bindAccountBlocked(config.scopes, config.actions, config.connection)
  // The account's standing (HIL-945) is the shell's too: the server stamps it
  // on every handshake, the shell draws the deletion strip and the avatar mark
  // from it, and "Keep my account" runs on the application's own lifecycle. One
  // behavior, no option: an account with nothing standing against it draws
  // nothing.
  bindAccountStanding(config.scopes, config.actions, config.session)
  // The "the terms have changed" screen (HIL-500) is the shell's as well: the
  // window rises on a sign-in in this tab while a document waits for a
  // decision, the header's reminder holds it afterwards, and the freeze screen
  // takes the content's place once the deadline has passed. One behavior, no
  // option: a project whose people hold the revisions in force draws nothing.
  bindLegalReconsent(config.scopes, config.actions, config.session)
  // The sign-out control (HIL-1063) is the shell's, drawn in every SDK while a
  // person stands behind the session, on the application's own lifecycle. One
  // behavior, no option: a project without sign-in never has a person behind
  // its sessions.
  bindSignOut(config.scopes, config.actions, config.session)
  // The admin gear (HIL-1253) is the shell's as well: what the admin section is
  // to this browser - full, view or none - is derived from the admin flag and
  // the node's admin view mode of the same session response. One behavior, no
  // option: a node without the mode never tells a non-admin there is a way in.
  bindAdminAccess(config.scopes, config.session)
  // One upload client follows the application connection for its whole life.
  // It uses the same action lifecycle as the shell: another lifecycle on the
  // same connection would mint the same request ids and mix up their replies.
  bindUploads(
    config.connection,
    config.actions,
    sessionUserId(config.scopes, config.session),
  )
  if (config.notifications === true) {
    bindNotificationsScope(
      config.connection,
      hilosNotifications,
      sessionUserId(config.scopes, config.session),
    )
  }
  bindAvailableLanguagesScope(
    config.connection,
    hilosAvailableLanguages,
    sessionUserId(config.scopes, config.session),
  )
  // The strings that pages share, for the groups opened through
  // groupTranslations(). No option: until one is opened nothing is sent.
  bindGroupTranslations(
    config.connection,
    sessionUserId(config.scopes, config.session),
  )
  const pages = bindPageScope(config.connection, config.scopes, {
    entityTypes: config.pageEntityTypes,
    pageResponseMatchers: config.pageResponseMatchers,
  })
  // Another language reaches the screen whole: its page and its shared strings
  // wait for each other. Bound here, after every part it waits for and before the
  // socket opens. No option: a server that numbers no decisions never makes the
  // switch wait.
  bindTranslationSwitch(config.connection, config.scopes, pages, config.session)
  // The page-ready gate (HIL-607): latch the first page answer so a relay route
  // that loads cold — /auth/magic, /auth/callback — can hold its dispatch until
  // the connection can carry one. Bound here, before the socket opens, so the
  // first answer is never missed.
  bindPageReady(config.connection)
  const hilosRouter = createHilosRouter(
    config.router,
    pages,
    config.navigationEnvironment ?? browserNavigationEnvironment(),
    // The signal reads happen INSIDE the closure, which is what makes the
    // title reactive: currentTitle is a computed over this call, so it recomputes
    // when the page's heading lands, not only when the route changes.
    (pageKey) => {
      const identity = pageKey === null ? undefined : pages.pageIdentity.get()
      return resolvePageTitle(
        pageKey,
        config.pageTitles ?? {},
        config.appName ?? '',
        // A miss is named before any lookup, so the page being left does not
        // lend its catalog heading to the route-404 title.
        identity?.label,
        pageKey !== null && !pages.pageLoading.get(),
        identity?.pageHeadOwner?.label,
      )
    },
    hilosUnbuiltPages(config.viewLayer, config.projectViews),
  )
  // The page-turn counter every open window closes on: a leave, another person
  // behind the session, a new session in this tab or another of the browser.
  // The navigator's first leave listener, so no other one can end a leave
  // before it is counted; after the session scope, whose person it reads off
  // the same answer; before the socket opens, so no answer passes unheard. No
  // option: a window left over a page that is gone is never what anybody wants.
  bindPageTurn(hilosRouter, config.scopes, config.connection, config.session)
  // A page answers that its address moved (HIL-2190): the navigator rewrites
  // the address without a history entry, and the same page is subscribed again
  // in place under the new params.
  bindPageMove(pages, hilosRouter)
  // Bind before other page-clearing reactions and before the socket opens.
  bindAccessLoss(config.scopes, hilosRouter, config.session)
  // A rights change reaches the open tab (HIL-621): the handshake response the
  // grant re-sends moves this marker, and the page on screen is judged again -
  // here by its surface type, on the server by the whole access verdict. Bound
  // beside the handshake reaction below because both read the same answer.
  // Signing out moves the person on that same answer (HIL-652), which is the
  // second input: the marker falling says "no longer allowed", the identity
  // going says "no longer anybody", and the two are drawn differently. The
  // node's admin view mode from that answer is the third (HIL-1253): with it
  // on, the server answers a lost marker with the view rather than a 403, so the
  // tab waits for that answer instead of drawing the refusal ahead of it.
  bindAccessReaction(
    hilosRouter,
    sessionUserIsAdmin(config.scopes, config.session),
    sessionUserId(config.scopes, config.session),
    sessionAdminViewMode(config.scopes),
  )
  // The page subscribe is held until the session answers: the connection's
  // identity is established by the handshake and reaches the other workers on
  // its own, so a subscribe that overtook it was judged against a connection
  // nobody had heard of yet and refused as anonymous. The route still resolves
  // now — only the frame waits.
  // TODO(HIL-599): the server now holds a frame from a connection it has not been
  // told about yet and judges it once the identity lands, so this hold is a second
  // lock rather than the only one. It stays until the server side has been in the
  // wild long enough to trust alone - revisit after 2027-12-28, and only on the
  // owner's word, as a leaf of its own.
  config.connection.on('projectSignal', (signal) => {
    if (
      signal.type === SIGNAL_HANDSHAKE_RESPONSE &&
      finishSessionPreparation(config.connection, signal)
    ) {
      pageSubscriptionFor(config.connection)[releasePreparedSession]()
      // A return path subscribed nobody, so the page answer the gate waits on
      // will never arrive. The session this frame carries is what the relay's
      // agent action binds to; opening the latch here is that moment, and not
      // the welcome that precedes it. A plain miss stays shut.
      if (
        isAuthReturnPath(hilosRouter.currentPath.get()) &&
        isProjectSignalFromCurrentSocket(signal)
      ) {
        openPageReady()
      }
    }
  })
  config.connection.connect()
  hilosRouter.start()

  return hilosRouter
}
