<!-- Root view. The application shell is the SDK's HilosLayout; the site fills
its brand, nav, and user slots and routes the content slot through HilosView, which
renders the component mapped to the navigator's current page. The live connection
state, the theme menu and the MCP mark are the shell's own. The site has no
header icons of its own, so the #actions slot stays empty. The signed-in
region is the avatar — a link to the profile root — and a
visitor gets nothing there: the public site asks nobody to sign in, and the owner
signs in where /hilos answers that it wants an account (the approved layout mockup). -->
<script setup lang="ts">
import {
  HilosAvatar,
  HilosLayout,
  HilosLink,
  HilosView,
  hilosRouterKey,
  useSignal,
} from '@hilos/vue/base'
import { hilosAdminViews } from '@hilos/vue/admin-views'
import {
  HILOS_PAGE_ROUTES,
  HilosPages,
  hilosSessionAvatarMark,
  lazyPage,
} from '@hilos/core/base'
import type { AuthGate, PageView } from '@hilos/core/base'
import { computed, inject, type Component } from 'vue'

import AuthSurface from './auth/AuthSurface.vue'
import { connection } from './bootstrap/connection.js'
import { currentUserName } from './bootstrap/session.js'
import {
  PAGE_DEMOS,
  PAGE_FACTORY,
  PAGE_FACTORY_CHECKS,
  PAGE_FACTORY_DARK,
  PAGE_FACTORY_PIPELINE,
  PAGE_HISTORY,
  PAGE_MAIN,
  PAGE_VIDEO,
} from './pages/keys.js'
import { router } from './pages/routes.js'
import About from './views/About/About.vue'
import Demos from './views/Demos/Demos.vue'
import Checks from './views/Factory/Checks.vue'
import Dark from './views/Factory/Dark.vue'
import Factory from './views/Factory/Factory.vue'
import Pipeline from './views/Factory/Pipeline.vue'
import History from './views/History/History.vue'
import License from './views/License/License.vue'
import LicenseDependencies from './views/LicenseDependencies/LicenseDependencies.vue'
import Main from './views/Main/Main.vue'
import MainSkeleton from './views/Main/MainSkeleton.vue'
import Privacy from './views/Privacy/Privacy.vue'
import PrivacyHistory from './views/PrivacyHistory/PrivacyHistory.vue'
import Profile from './views/Profile/Profile.vue'
import ProfileData from './views/Profile/ProfileData.vue'
import ProfileSignIn from './views/Profile/ProfileSignIn.vue'
import Terms from './views/Terms/Terms.vue'
import TermsHistory from './views/TermsHistory/TermsHistory.vue'
import Video from './views/Video/Video.vue'

// The auth gate is created in bootstrap (it needs the navigator, the current
// user, and the connection) and passed in as a root prop; App wires it and the
// project's AuthSurface to the outlet so a 401 shows sign-in in place.
const props = defineProps<{ authGate: AuthGate }>()

// The page-key → view map HilosView renders from: the home, the site's own
// history page, the demo catalog, the video and the four pages of its factory
// section, the framework admin defaults (hilosAdminViews, of which only the
// dashboard is served by this backend), and then exactly the other pages the
// backend serves (Hilos.php PAGES): the Analytics, Settings, Logs, Daemon,
// Status, Maintenance, Backup, Change Log and Contacts sections and the delivery
// journal — mapped by the site itself, because those pages need the project's
// context and hilosAdminViews leaves them out — the profile pages, the public
// Contacts page the header links to, and the footer pages whose text is this site's.
// Each descriptor is created once for this App instance; selecting a page
// loads only its project wrapper and SDK section. The prose pages stay eager.
const pages: Record<string, PageView<Component>> = {
  [PAGE_MAIN]: Main,
  [PAGE_HISTORY]: History,
  [PAGE_FACTORY]: Factory,
  [PAGE_FACTORY_PIPELINE]: Pipeline,
  [PAGE_FACTORY_CHECKS]: Checks,
  [PAGE_FACTORY_DARK]: Dark,
  [PAGE_DEMOS]: Demos,
  [PAGE_VIDEO]: Video,
  ...hilosAdminViews(),
  [HilosPages.SETTINGS]: lazyPage(() =>
    import('./views/Hilos/Settings/Settings.vue').then((m) => m.default),
  ),
  [HilosPages.LOGS]: lazyPage(() =>
    import('./views/Hilos/Logs/Overview.vue').then((m) => m.default),
  ),
  [HilosPages.LOGS_KEYS]: lazyPage(() =>
    import('./views/Hilos/Logs/Keys.vue').then((m) => m.default),
  ),
  [HilosPages.LOGS_WORKERS]: lazyPage(() =>
    import('./views/Hilos/Logs/Workers.vue').then((m) => m.default),
  ),
  [HilosPages.LOGS_ROTATIONS]: lazyPage(() =>
    import('./views/Hilos/Logs/Rotations.vue').then((m) => m.default),
  ),
  [HilosPages.LOGS_SETTINGS]: lazyPage(() =>
    import('./views/Hilos/Logs/Settings.vue').then((m) => m.default),
  ),
  [HilosPages.LOGS_VIEW]: lazyPage(() =>
    import('./views/Hilos/Logs/View.vue').then((m) => m.default),
  ),
  [HilosPages.DAEMON]: lazyPage(() =>
    import('./views/Hilos/Daemon/Daemon.vue').then((m) => m.default),
  ),
  [HilosPages.DAEMON_PLACEMENT]: lazyPage(() =>
    import('./views/Hilos/Daemon/Placement.vue').then((m) => m.default),
  ),
  [HilosPages.DAEMON_NODE]: lazyPage(() =>
    import('./views/Hilos/Daemon/Node.vue').then((m) => m.default),
  ),
  [HilosPages.DAEMON_WORKERS]: lazyPage(() =>
    import('./views/Hilos/Daemon/Workers.vue').then((m) => m.default),
  ),
  [HilosPages.DAEMON_AGENTS]: lazyPage(() =>
    import('./views/Hilos/Daemon/Agents.vue').then((m) => m.default),
  ),
  [HilosPages.DAEMON_CRON]: lazyPage(() =>
    import('./views/Hilos/Daemon/Cron.vue').then((m) => m.default),
  ),
  [HilosPages.DAEMON_WEBSOCKETS]: lazyPage(() =>
    import('./views/Hilos/Daemon/Websockets.vue').then((m) => m.default),
  ),
  [HilosPages.DAEMON_HTTP_SERVER]: lazyPage(() =>
    import('./views/Hilos/Daemon/Http.vue').then((m) => m.default),
  ),
  [HilosPages.DAEMON_ENV]: lazyPage(() =>
    import('./views/Hilos/Daemon/Env.vue').then((m) => m.default),
  ),
  [HilosPages.DAEMON_ENV_ORPHANS]: lazyPage(() =>
    import('./views/Hilos/Daemon/EnvOrphans.vue').then((m) => m.default),
  ),
  [HilosPages.DAEMON_ENV_MISMATCH]: lazyPage(() =>
    import('./views/Hilos/Daemon/EnvMismatch.vue').then((m) => m.default),
  ),
  [HilosPages.STATUS]: lazyPage(() =>
    import('./views/Hilos/Status/Status.vue').then((m) => m.default),
  ),
  [HilosPages.STATUS_COMPONENTS]: lazyPage(() =>
    import('./views/Hilos/Status/Components.vue').then((m) => m.default),
  ),
  [HilosPages.STATUS_SUBSCRIBERS]: lazyPage(() =>
    import('./views/Hilos/Status/Subscribers.vue').then((m) => m.default),
  ),
  [HilosPages.STATUS_WORKS]: lazyPage(() =>
    import('./views/Hilos/Status/Works.vue').then((m) => m.default),
  ),
  [HilosPages.STATUS_HISTORY]: lazyPage(() =>
    import('./views/Hilos/Status/History.vue').then((m) => m.default),
  ),
  [HilosPages.MAINTENANCE]: lazyPage(() =>
    import('./views/Hilos/Maintenance/Maintenance.vue').then((m) => m.default),
  ),
  [HilosPages.MAINTENANCE_CIRCLE]: lazyPage(() =>
    import('./views/Hilos/Maintenance/Circle.vue').then((m) => m.default),
  ),
  [HilosPages.MAINTENANCE_WORDS]: lazyPage(() =>
    import('./views/Hilos/Maintenance/Words.vue').then((m) => m.default),
  ),
  [HilosPages.MAINTENANCE_NODES]: lazyPage(() =>
    import('./views/Hilos/Maintenance/Nodes.vue').then((m) => m.default),
  ),
  [HilosPages.CHANGE_LOG]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/ChangeLog.vue').then((m) => m.default),
  ),
  [HilosPages.CHANGE_LOG_FEED]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/Feed.vue').then((m) => m.default),
  ),
  [HilosPages.CHANGE_LOG_NOISY]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/Noisy.vue').then((m) => m.default),
  ),
  [HilosPages.CHANGE_LOG_ARCHIVE]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/Archive.vue').then((m) => m.default),
  ),
  [HilosPages.CHANGE_LOG_TABLES]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/Tables.vue').then((m) => m.default),
  ),
  [HilosPages.CHANGE_LOG_TABLE]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/Table.vue').then((m) => m.default),
  ),
  [HilosPages.CHANGE_LOG_TABLE_COLUMNS]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/TableColumns.vue').then((m) => m.default),
  ),
  [HilosPages.CHANGE_LOG_TABLE_TRIGGERS]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/TableTriggers.vue').then((m) => m.default),
  ),
  [HilosPages.CHANGE_LOG_TABLE_HISTORY]: lazyPage(() =>
    import('./views/Hilos/ChangeLog/TableHistory.vue').then((m) => m.default),
  ),
  [HilosPages.BACKUP]: lazyPage(() =>
    import('./views/Hilos/Backup/Backup.vue').then((m) => m.default),
  ),
  [HilosPages.CONTACTS]: lazyPage(() =>
    import('./views/Hilos/Contacts/Contacts.vue').then((m) => m.default),
  ),
  [HilosPages.ANALYTICS]: lazyPage(() =>
    import('./views/Hilos/Analytics/Analytics.vue').then((m) => m.default),
  ),
  [HilosPages.ANALYTICS_BROWSER_SESSIONS]: lazyPage(() =>
    import('./views/Hilos/Analytics/BrowserSessions.vue').then(
      (m) => m.default,
    ),
  ),
  [HilosPages.ANALYTICS_PEOPLE]: lazyPage(() =>
    import('./views/Hilos/Analytics/People.vue').then((m) => m.default),
  ),
  [HilosPages.ANALYTICS_BROWSER_SESSION]: lazyPage(() =>
    import('./views/Hilos/Analytics/BrowserSession.vue').then((m) => m.default),
  ),
  [HilosPages.ANALYTICS_PERSON]: lazyPage(() =>
    import('./views/Hilos/Analytics/Person.vue').then((m) => m.default),
  ),
  // The notification delivery journal of a channel: the one Communications page
  // the backend serves, because the notification delivery feature refuses to
  // start without it. The Communications hub, its channel page, configuration
  // and frame are not served here, so they are not mounted either.
  [HilosPages.COMMUNICATIONS_DELIVERIES]: lazyPage(() =>
    import('./views/Hilos/Communications/Deliveries.vue').then(
      (m) => m.default,
    ),
  ),
  [HilosPages.PROFILE]: Profile,
  [HilosPages.PROFILE_DATA]: ProfileData,
  [HilosPages.PROFILE_SIGN_IN]: ProfileSignIn,
  [HilosPages.ABOUT]: About,
  [HilosPages.PUBLIC_CONTACTS]: lazyPage(() =>
    import('./views/Contacts/Contacts.vue').then((m) => m.default),
  ),
  [HilosPages.PUBLIC_STATUS]: lazyPage(() =>
    import('./views/Status/Status.vue').then((m) => m.default),
  ),
  [HilosPages.TERMS]: Terms,
  [HilosPages.TERMS_HISTORY]: TermsHistory,
  [HilosPages.PRIVACY]: Privacy,
  [HilosPages.PRIVACY_HISTORY]: PrivacyHistory,
  [HilosPages.LICENSE]: License,
  [HilosPages.LICENSE_DEPENDENCIES]: LicenseDependencies,
}

// The pages that draw a skeleton of their own shape while they wait for their
// first answer (HIL-983); every other page gets the outlet's default skeleton.
const pageSkeletons: Record<string, Component> = {
  [PAGE_MAIN]: MainSkeleton,
}

const headerLinks = [
  { page: PAGE_FACTORY, label: 'Factory' },
  { page: PAGE_DEMOS, label: 'Demos' },
  { page: PAGE_VIDEO, label: 'Video' },
  { page: PAGE_HISTORY, label: 'History' },
  { page: HilosPages.PUBLIC_CONTACTS, label: 'Contacts' },
].map(({ page, label }) => ({ page, label, href: router.path(page) ?? '' }))

const hilosRouter = inject(hilosRouterKey, undefined)
const currentPath = hilosRouter ? useSignal(hilosRouter.currentPath) : undefined
const factorySubpagePaths = [
  PAGE_FACTORY_PIPELINE,
  PAGE_FACTORY_CHECKS,
  PAGE_FACTORY_DARK,
].map((page) => router.path(page))
const isFactorySubpage = computed(() => {
  const path = currentPath?.value
  return path !== undefined && factorySubpagePaths.includes(path)
})

const userName = useSignal(currentUserName)
const profileHref = HILOS_PAGE_ROUTES[HilosPages.PROFILE]
// The standing mark by the avatar (HIL-945): a takeover, or the session's own
// scheduled deletion, in the color of the strip that says it in words.
const avatarMark = useSignal(hilosSessionAvatarMark)
</script>

<template>
  <HilosLayout :connection="connection">
    <!-- The logo beside the name; on a narrow screen the name is visually hidden so the mark stands alone while keeping the accessible link label. -->
    <template #brand>
      <span class="d-inline-flex align-items-center gap-2">
        <img src="/hilos-medium.svg" width="32" height="32" alt="" />
        <span class="d-none d-md-inline">Hilos</span>
        <span class="visually-hidden d-md-none">Hilos</span>
      </span>
    </template>
    <template #nav>
      <HilosLink
        v-for="link in headerLinks"
        :key="link.page"
        :to="link.href"
        class="nav-link"
        :class="{
          'active fw-semibold':
            link.href === currentPath ||
            (link.page === PAGE_FACTORY && isFactorySubpage),
        }"
        v-bind="
          link.page === PAGE_FACTORY && isFactorySubpage
            ? { 'aria-current': 'location' }
            : {}
        "
      >
        {{ link.label }}
      </HilosLink>
    </template>
    <template #user>
      <HilosLink
        v-if="userName"
        :to="profileHref"
        class="nav-link d-inline-flex align-items-center p-0"
        data-id="nav-profile-name"
        :title="userName"
      >
        <HilosAvatar :name="userName" :mark="avatarMark" />
        <span class="visually-hidden">{{ userName }}</span>
      </HilosLink>
    </template>
    <HilosView
      :pages="pages"
      :page-skeletons="pageSkeletons"
      :auth-surface="AuthSurface"
      :auth-gate="props.authGate"
    />
  </HilosLayout>
</template>
