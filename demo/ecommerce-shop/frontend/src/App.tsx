// Root view. The application shell is the SDK's HilosLayout; the demo fills its
// brand prop and routes the content through HilosView, which renders the
// component mapped to the navigator's current page. The brand and the shell's
// gear move between the home page and the framework dashboard with no refresh.
// The live connection state is the shell's own indicator (an extra status
// surface allowed by docs/agents/frontend/core-and-connection.md).
import {
  HilosAvatar,
  HilosLayout,
  HilosLink,
  HilosNotificationBell,
  HilosView,
  useSignal,
} from '@hilos/react/base'
import { hilosAdminViews } from '@hilos/react/admin-views'
import {
  HILOS_PAGE_ROUTES,
  HilosPages,
  hilosSessionAvatarMark,
  lazyPage,
  type AuthGate,
  type PageView,
} from '@hilos/core/base'
import type { ComponentType } from 'react'

import AuthSurface from './auth/AuthSurface.js'
import { connection } from './bootstrap/connection.js'
import { currentUserName } from './bootstrap/session.js'
import { ProductCountRegions } from './catalog/ProductCountRegions.js'
import {
  PAGE_ADMIN_CATEGORIES,
  PAGE_ADMIN_PRODUCT,
  PAGE_ADMIN_PRODUCT_STOCK,
  PAGE_ADMIN_PRODUCTS,
  PAGE_ADMIN_VOUCHERS,
  PAGE_ADMIN_WAREHOUSES,
  PAGE_CART,
  PAGE_CATEGORY,
  PAGE_CHECKOUT,
  PAGE_MAIN,
  PAGE_PRODUCT,
} from './pages/keys.js'
import About from './views/About/About.js'
import Cart from './views/Cart/Cart.js'
import CartHeaderLink from './views/Cart/CartHeaderLink.js'
import CartSkeleton from './views/Cart/CartSkeleton.js'
import CategorySkeleton from './views/Category/CategorySkeleton.js'
import Checkout from './views/Checkout/Checkout.js'
import CheckoutSkeleton from './views/Checkout/CheckoutSkeleton.js'
import License from './views/License/License.js'
import LicenseDependencies from './views/LicenseDependencies/LicenseDependencies.js'
import Main from './views/Main/Main.js'
import MainSkeleton from './views/Main/MainSkeleton.js'
import Privacy from './views/Privacy/Privacy.js'
import PrivacyHistory from './views/PrivacyHistory/PrivacyHistory.js'
import ProductSkeleton from './views/Product/ProductSkeleton.js'
import Profile from './views/Profile/Profile.js'
import ProfileData from './views/Profile/ProfileData.js'
import Terms from './views/Terms/Terms.js'
import TermsHistory from './views/TermsHistory/TermsHistory.js'

// The page-key → view map HilosView renders from. A page with no mapped view
// renders nothing; a page the backend does not register is refused by the
// server, and the outlet draws that refusal instead.
const pages: Record<string, PageView<ComponentType>> = {
  [PAGE_MAIN]: Main,
  [PAGE_CATEGORY]: lazyPage(() =>
    import('./views/Category/Category.js').then((m) => m.default),
  ),
  [PAGE_PRODUCT]: lazyPage(() =>
    import('./views/Product/Product.js').then((m) => m.default),
  ),
  [PAGE_CART]: Cart,
  [PAGE_CHECKOUT]: Checkout,
  // The Hilos admin section. The framework ships a real default page for every
  // admin key (hilosAdminViews) — including the dashboard — so the demo maps only
  // the pages it implements itself; the rest render the framework default, never
  // recopied per project (page-module-structure.md).
  ...hilosAdminViews(),
  [HilosPages.INTEGRATIONS]: lazyPage(() =>
    import('./views/Hilos/Integrations/Integrations.js').then((m) => m.default),
  ),
  [HilosPages.INTEGRATIONS_SECRETS]: lazyPage(() =>
    import('./views/Hilos/Integrations/IntegrationsSecrets.js').then(
      (m) => m.default,
    ),
  ),
  // The framework Contacts section, mounted outside hilosAdminViews(): the SDK
  // subpath loads only with this lazy module.
  [HilosPages.CONTACTS]: lazyPage(() =>
    import('./views/Hilos/Contacts/Contacts.js').then((m) => m.default),
  ),
  // The shop's own admin pages, in their own dashboard group (views/AdminWarehouses,
  // views/AdminCategories, views/AdminProducts, views/AdminProduct,
  // views/AdminVouchers).
  [PAGE_ADMIN_WAREHOUSES]: lazyPage(() =>
    import('./views/AdminWarehouses/AdminWarehouses.js').then((m) => m.default),
  ),
  [PAGE_ADMIN_CATEGORIES]: lazyPage(() =>
    import('./views/AdminCategories/AdminCategories.js').then((m) => m.default),
  ),
  [PAGE_ADMIN_PRODUCTS]: lazyPage(() =>
    import('./views/AdminProducts/AdminProducts.js').then((m) => m.default),
  ),
  [PAGE_ADMIN_PRODUCT]: lazyPage(() =>
    import('./views/AdminProduct/AdminProduct.js').then((m) => m.default),
  ),
  [PAGE_ADMIN_PRODUCT_STOCK]: lazyPage(() =>
    import('./views/AdminProductStock/AdminProductStock.js').then(
      (m) => m.default,
    ),
  ),
  [PAGE_ADMIN_VOUCHERS]: lazyPage(() =>
    import('./views/AdminVouchers/AdminVouchers.js').then((m) => m.default),
  ),
  // The framework Change Log section: the framework owns the feed, the tables
  // viewport, the history and the receipt reader; the project binds its
  // connection, page scope and action lifecycle (views/Hilos/ChangeLog).
  [HilosPages.CHANGE_LOG]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/ChangeLog.js').then((m) => m.default),
  ),
  [HilosPages.CHANGE_LOG_FEED]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/ChangeLogFeed.js').then((m) => m.default),
  ),
  [HilosPages.CHANGE_LOG_ARCHIVE]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/ChangeLogArchive.js').then(
      (m) => m.default,
    ),
  ),
  [HilosPages.CHANGE_LOG_NOISY]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/ChangeLogNoisy.js').then((m) => m.default),
  ),
  [HilosPages.CHANGE_LOG_TABLES]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/ChangeLogTables.js').then((m) => m.default),
  ),
  [HilosPages.CHANGE_LOG_TABLE]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/ChangeLogTable.js').then((m) => m.default),
  ),
  [HilosPages.CHANGE_LOG_TABLE_COLUMNS]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/ChangeLogTableColumns.js').then(
      (m) => m.default,
    ),
  ),
  [HilosPages.CHANGE_LOG_TABLE_TRIGGERS]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/ChangeLogTableTriggers.js').then(
      (m) => m.default,
    ),
  ),
  [HilosPages.CHANGE_LOG_TABLE_HISTORY]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/ChangeLogTableHistory.js').then(
      (m) => m.default,
    ),
  ),
  [HilosPages.I18N]: lazyPage(() =>
    import('./views/Hilos/I18n/I18n.js').then((m) => m.default),
  ),
  [HilosPages.I18N_LANGUAGES]: lazyPage(() =>
    import('./views/Hilos/I18n/Languages/Languages.js').then((m) => m.default),
  ),
  [HilosPages.I18N_LANGUAGE]: lazyPage(() =>
    import('./views/Hilos/I18n/Language/Language.js').then((m) => m.default),
  ),
  [HilosPages.I18N_LANGUAGE_NAMES]: lazyPage(() =>
    import('./views/Hilos/I18n/LanguageNames/LanguageNames.js').then(
      (m) => m.default,
    ),
  ),
  [HilosPages.I18N_LANGUAGE_LOCALES]: lazyPage(() =>
    import('./views/Hilos/I18n/LanguageLocales/LanguageLocales.js').then(
      (m) => m.default,
    ),
  ),
  [HilosPages.I18N_COUNTRIES]: lazyPage(() =>
    import('./views/Hilos/I18n/Countries/Countries.js').then((m) => m.default),
  ),
  [HilosPages.I18N_COUNTRY]: lazyPage(() =>
    import('./views/Hilos/I18n/Country/Country.js').then((m) => m.default),
  ),
  [HilosPages.I18N_COUNTRY_NAMES]: lazyPage(() =>
    import('./views/Hilos/I18n/CountryNames/CountryNames.js').then(
      (m) => m.default,
    ),
  ),
  [HilosPages.DAEMON]: lazyPage(() =>
    import('./views/Hilos/Daemon/Daemon.js').then((m) => m.default),
  ),
  [HilosPages.DAEMON_PLACEMENT]: lazyPage(() =>
    import('./views/Hilos/Daemon/Placement.js').then((m) => m.default),
  ),
  [HilosPages.DAEMON_NODE]: lazyPage(() =>
    import('./views/Hilos/Daemon/Node.js').then((m) => m.default),
  ),
  [HilosPages.DAEMON_WORKERS]: lazyPage(() =>
    import('./views/Hilos/Daemon/Workers.js').then((m) => m.default),
  ),
  [HilosPages.DAEMON_CRON]: lazyPage(() =>
    import('./views/Hilos/Daemon/Cron.js').then((m) => m.default),
  ),
  [HilosPages.DAEMON_AGENTS]: lazyPage(() =>
    import('./views/Hilos/Daemon/Agents.js').then((m) => m.default),
  ),
  [HilosPages.DAEMON_WEBSOCKETS]: lazyPage(() =>
    import('./views/Hilos/Daemon/Websockets.js').then((m) => m.default),
  ),
  [HilosPages.DAEMON_HTTP_SERVER]: lazyPage(() =>
    import('./views/Hilos/Daemon/Http.js').then((m) => m.default),
  ),
  [HilosPages.DAEMON_ENV]: lazyPage(() =>
    import('./views/Hilos/Daemon/Env.js').then((m) => m.default),
  ),
  [HilosPages.DAEMON_ENV_ORPHANS]: lazyPage(() =>
    import('./views/Hilos/Daemon/EnvOrphans.js').then((m) => m.default),
  ),
  [HilosPages.DAEMON_ENV_MISMATCH]: lazyPage(() =>
    import('./views/Hilos/Daemon/EnvMismatch.js').then((m) => m.default),
  ),
  // The framework settings admin page, activated configure-only: the framework
  // owns the table and the add/update/delete lifecycle; the project binds only its
  // scope stores + action lifecycle (views/Hilos/Settings) and its catalog on the backend.
  [HilosPages.SETTINGS]: lazyPage(() =>
    import('./views/Hilos/Settings/Settings.js').then((m) => m.default),
  ),
  // The framework Appearance admin page: the framework owns the table of the two
  // theme settings and both edit windows; the project binds only its connection,
  // scope stores + action lifecycle (views/Hilos/Appearance).
  [HilosPages.APPEARANCE]: lazyPage(() =>
    import('./views/Hilos/Appearance/Appearance.js').then((m) => m.default),
  ),
  // The framework users/user admin pages: the framework owns the table, the
  // detail, and the rename round-trip; the project binds its scope stores,
  // connection, and typed user collection (views/Hilos/Users) and supplies its
  // user entity + presence sources on the backend.
  [HilosPages.USERS]: lazyPage(() =>
    import('./views/Hilos/Users/Users.js').then((m) => m.default),
  ),
  [HilosPages.USER]: lazyPage(() =>
    import('./views/Hilos/Users/User.js').then((m) => m.default),
  ),
  // The framework Analytics pages: the framework owns the header, the tables and
  // every word; the project binds its connection and page scope
  // (views/Hilos/Analytics).
  [HilosPages.ANALYTICS]: lazyPage(() =>
    import('./views/Hilos/Analytics/Analytics.js').then((m) => m.default),
  ),
  [HilosPages.ANALYTICS_PEOPLE]: lazyPage(() =>
    import('./views/Hilos/Analytics/People.js').then((m) => m.default),
  ),
  [HilosPages.ANALYTICS_BROWSER_SESSIONS]: lazyPage(() =>
    import('./views/Hilos/Analytics/BrowserSessions.js').then((m) => m.default),
  ),
  [HilosPages.ANALYTICS_BROWSER_SESSION]: lazyPage(() =>
    import('./views/Hilos/Analytics/BrowserSession.js').then((m) => m.default),
  ),
  [HilosPages.ANALYTICS_PERSON]: lazyPage(() =>
    import('./views/Hilos/Analytics/Person.js').then((m) => m.default),
  ),
  // The framework backup page, activated configure-only: the framework owns the
  // archive and verifier-circle tables, the create / delete / keep / reopen
  // round-trips and the monopoly agent; the project binds its context
  // (views/Hilos/Backup) and, on its backend, the catalog, the page and the table.
  [HilosPages.BACKUP]: lazyPage(() =>
    import('./views/Hilos/Backup/Backup.js').then((m) => m.default),
  ),
  // Maintenance has no feature switch: the framework owns the circle and both
  // actions; the project binds its context and registers the page and table.
  [HilosPages.MAINTENANCE]: lazyPage(() =>
    import('./views/Hilos/Maintenance/Maintenance.js').then((m) => m.default),
  ),
  [HilosPages.MAINTENANCE_CIRCLE]: lazyPage(() =>
    import('./views/Hilos/Maintenance/Circle.js').then((m) => m.default),
  ),
  [HilosPages.MAINTENANCE_WORDS]: lazyPage(() =>
    import('./views/Hilos/Maintenance/Words.js').then((m) => m.default),
  ),
  [HilosPages.MAINTENANCE_NODES]: lazyPage(() =>
    import('./views/Hilos/Maintenance/Nodes.js').then((m) => m.default),
  ),
  // The framework Status section: its SDK pages own the incident flows and
  // tables; the project binds its connection, page scopes and action lifecycle.
  [HilosPages.STATUS]: lazyPage(() =>
    import('./views/Hilos/Status/Status.js').then((m) => m.default),
  ),
  [HilosPages.STATUS_COMPONENTS]: lazyPage(() =>
    import('./views/Hilos/Status/Components/Components.js').then(
      (m) => m.default,
    ),
  ),
  [HilosPages.STATUS_SUBSCRIBERS]: lazyPage(() =>
    import('./views/Hilos/Status/Subscribers/Subscribers.js').then(
      (m) => m.default,
    ),
  ),
  [HilosPages.STATUS_WORKS]: lazyPage(() =>
    import('./views/Hilos/Status/Works/Works.js').then((m) => m.default),
  ),
  [HilosPages.STATUS_HISTORY]: lazyPage(() =>
    import('./views/Hilos/Status/History/History.js').then((m) => m.default),
  ),
  // The public /status page reads the published files without a page answer.
  [HilosPages.PUBLIC_STATUS]: lazyPage(() =>
    import('./views/Status/Status.js').then((m) => m.default),
  ),
  // The public /contacts page with its live list of visible contacts.
  [HilosPages.PUBLIC_CONTACTS]: lazyPage(() =>
    import('./views/Contacts/Contacts.js').then((m) => m.default),
  ),
  [HilosPages.COMMUNICATIONS]: lazyPage(() =>
    import('./views/Hilos/Communications/Communications.js').then(
      (m) => m.default,
    ),
  ),
  [HilosPages.COMMUNICATIONS_CHANNEL]: lazyPage(() =>
    import('./views/Hilos/Communications/Channel.js').then((m) => m.default),
  ),
  [HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION]: lazyPage(() =>
    import('./views/Hilos/Communications/Configuration.js').then(
      (m) => m.default,
    ),
  ),
  [HilosPages.COMMUNICATIONS_CHANNEL_FRAME]: lazyPage(() =>
    import('./views/Hilos/Communications/Frame.js').then((m) => m.default),
  ),
  [HilosPages.COMMUNICATIONS_DELIVERIES]: lazyPage(() =>
    import('./views/Hilos/Communications/Deliveries.js').then((m) => m.default),
  ),
  // The person's own profile pages: the framework owns every section, the project
  // binds its connection, scope stores and action lifecycle (views/Profile,
  // views/Hilos/ProfileNotifications). The sign-in, security, sessions, devices and
  // agreements pages are not served here, so they are not mounted either.
  [HilosPages.PROFILE]: Profile,
  [HilosPages.PROFILE_DATA]: ProfileData,
  [HilosPages.PROFILE_NOTIFICATIONS]: lazyPage(() =>
    import('./views/Hilos/ProfileNotifications/ProfileNotifications.js').then(
      (m) => m.default,
    ),
  ),
  [HilosPages.ABOUT]: About,
  [HilosPages.TERMS]: Terms,
  [HilosPages.TERMS_HISTORY]: TermsHistory,
  [HilosPages.PRIVACY]: Privacy,
  [HilosPages.PRIVACY_HISTORY]: PrivacyHistory,
  [HilosPages.LICENSE]: License,
  [HilosPages.LICENSE_DEPENDENCIES]: LicenseDependencies,
}

// The pages that draw a skeleton of their own shape while they wait for their
// first answer (HIL-983); every other page gets the outlet's default skeleton.
const pageSkeletons: Record<string, ComponentType> = {
  [PAGE_MAIN]: MainSkeleton,
  [PAGE_CATEGORY]: CategorySkeleton,
  [PAGE_PRODUCT]: ProductSkeleton,
  [PAGE_CART]: CartSkeleton,
  [PAGE_CHECKOUT]: CheckoutSkeleton,
}

export interface AppProps {
  /**
   * The application's auth gate. Passed as well as provided: HilosView needs it
   * to open the sign-in modal over a live page, and the shell's Sign in button
   * calls it directly.
   */
  authGate: AuthGate
}

/** The profile root the avatar leads to (HIL-1169). */
const profileHref = HILOS_PAGE_ROUTES[HilosPages.PROFILE]

export default function App({ authGate }: AppProps) {
  const userName = useSignal(currentUserName)
  // The standing mark by the avatar (HIL-945): a takeover, or the session's own
  // scheduled deletion, in the color of the strip that says it in words.
  const avatarMark = useSignal(hilosSessionAvatarMark)

  return (
    <HilosLayout
      connection={connection}
      actions={<CartHeaderLink />}
      brand={
        <span className="d-inline-flex align-items-center gap-2">
          <img src="/ecommerce-shop-medium.svg" width={32} height={32} alt="" />
          {/* The name folds down to the sign on a narrow screen and stays the
              link's accessible name there, as shown in the narrow-screen section of the approved layout mockup. */}
          <span className="d-none d-md-inline">Hilos Flowers</span>
          <span className="visually-hidden d-md-none">Hilos Flowers</span>
        </span>
      }
      user={
        userName ? (
          <>
            <HilosNotificationBell connection={connection} />
            <HilosLink
              to={profileHref}
              className="nav-link d-inline-flex align-items-center p-0"
              data-id="nav-profile-name"
              title={userName}
            >
              <HilosAvatar name={userName} mark={avatarMark} />
              <span className="visually-hidden">{userName}</span>
            </HilosLink>
          </>
        ) : (
          // A visitor gets one button that opens the surface over the page they are
          // standing on (mockups/framework/layout, the "guest" tile): neither bell
          // nor gear. The gear a visitor sees on a node in the admin view mode is
          // the shell's own.
          <button
            type="button"
            className="btn btn-sm btn-primary"
            data-id="nav-signin"
            onClick={() => authGate.requireAuth()}
          >
            Sign in
          </button>
        )
      }
    >
      <ProductCountRegions>
        <HilosView
          pages={pages}
          pageSkeletons={pageSkeletons}
          authSurface={AuthSurface}
          authGate={authGate}
        />
      </ProductCountRegions>
    </HilosLayout>
  )
}
