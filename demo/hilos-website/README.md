# Hilos Website Demo Project

**Complexity: 1/5**

The official Hilos site at hilos-dev.org, itself an application on Hilos: what
Hilos is, how the AI factory that builds it works, the demos, the video and the
history.

## What is this?

A Vue site on Hilos. What is not built yet ends with the mark
`(not built yet: HIL-…)`, naming the task that builds it: closing a list item,
the mark covers the whole item; in the table of pages, the whole row; inside an
item, its own sentence. Paths are relative to this directory, except those that
start with `framework/`, `docs/` or `demo/` — these are from the repository
root.

### Pages

| Address | Heading | What the page shows | Its text lives in |
|---|---|---|---|
| `/` | "Hilos" | The name, one line, two paragraphs and four links, a line each — The factory, Demos, Video, History; at the bottom, a line leading to Contacts | `frontend/src/views/Main/Main.vue` |
| `/factory` | "The factory" | How Hilos is built: the figures as of 7 December 2026, what makes it a factory, what it does not need, four practices, four vendors, self-observation | `frontend/src/views/Factory/Factory.vue` |
| `/factory/pipeline` | "How a task travels" | How a task travels from the plan to merged code: who leads it, the plan, the estimate, the interview in three phases, the work, Verify, Ready and Done | `frontend/src/views/Factory/Pipeline.vue` |
| `/factory/checks` | "Checks and acceptance" | How work is checked and accepted: guards, tests, the pass and the full run, the shared run, flaky tests, review, acceptance, learning from mistakes | `frontend/src/views/Factory/Checks.vue` |
| `/factory/dark` | "Dark factory" | Why the factory keeps a person in the loop: what "dark" means, the table "Where the person stays", money, subscriptions, the checks worth keeping, when Hilos is published, commercial projects | `frontend/src/views/Factory/Dark.vue` |
| `/demos` | "Demos" | The catalog in two groups — "Working demos" (Chat, E-commerce shop) and "Application starters" | `frontend/src/views/Demos/Demos.vue`; the cards in `frontend/src/views/Demos/DemoCatalog.vue` |
| `/video` | "Video" | The video about Hilos under the page head; when it cannot be played, a line leading to `/demos` | `frontend/src/views/Video/Video.vue`; the player in `frontend/src/views/Video/VideoPlayer.vue` |
| `/history` | "History" | The chronicle from 2007–2009 to the factory of 2026, with the quote of 2023; kosk.online, hleb.studio and hilos-dev.org are external links that open in a new tab | `frontend/src/views/History/History.vue` |
| `/about` | "About" | What the site is, with links to the factory, the demos, the video and the history; at the bottom, a line leading to Contacts | `frontend/src/views/About/About.vue`, in the framework's frame `HilosAboutPage` |
| `/contacts` | "Contacts" | The author's contacts: an intro line and the blocks Author and Project with their links. A framework page; its content is the data of the Contacts admin section (see "Contacts" below) | the framework's `HilosContactsPage`, bound in `frontend/src/views/Contacts/Contacts.vue` |
| `/status` | "System status" | Public service status for the Website component, announced and active maintenance, incident and 90-day history, and guest email subscriptions, read from published static JSON files even during maintenance or without a live connection (see [Guest status page and status mail](#guest-status-page-and-status-mail)) | the framework's `HilosStatusPage`, bound in `frontend/src/views/Status/Status.vue` |

Terms, Privacy and License — with their revision histories and Dependencies —
are framework pages that carry the site's text; they open from the footer's
Site map window, and Privacy from a direct footer link as well.

Each catalog entry carries its demo sign, a description, its frontend, a
source link and, where available, an "Open demo" link. Entries without a
public address say so.

The browser tab and phone home-screen tile show the Hilos logo; the header
shows the logo and name (on a narrow screen, only the logo); catalog entries
show demo signs. Link previews for prerendered pages use the page title and
the Hilos logo image, with a description when one is available.
There is no sign-in button. Static brand assets come from
`docs/demo-brand/README.md` (see "Installed copies").

### Menu and the factory section

- **Header menu**: Factory · Demos · Video · History · Contacts, in the order of
  the home page's links. The item of the current page is marked, and Factory
  stays marked throughout its section. On a narrow screen the menu folds under a
  button; it opens and is walked from the keyboard. The menu fills the `nav`
  slot of the SDK shell
  (`framework/frontend/vue/src/HilosLayout.vue`), the way
  `demo/chat/frontend/src/App.vue` holds its own.
- **Site map window**: the footer's Site map window is assembled from
  framework pages only (`HILOS_SITE_MAP` in
  `framework/frontend/core/src/routing/hilosPages.ts`), filtered to the routes
  the site mounts: Terms, Privacy and License (with their companion pages),
  About, Contacts and Status (`/status`) today. The site's own pages are not in
  it.
- **Factory section**: four pages — `/factory` "The factory",
  `/factory/pipeline` "How a task travels", `/factory/checks` "Checks and
  acceptance" and `/factory/dark` "Dark factory". Under the heading of each
  stands a row of four tabs with these full names; the tab of the current page
  is marked, and every page leads to every other. On a narrow screen the row
  scrolls sideways. It is the tab row of the static page frame — `navigation`
  of `HilosStaticPage` (`HilosStaticPageNavigation` in
  `framework/frontend/core/src/public/staticPageHead.ts`); License ·
  Dependencies are tied by the same mechanism
  (`frontend/src/views/License/License.vue`). The line "Pages of this section"
  that closes `/factory` is text of the page. The nested addresses are served
  as ready HTML.

### Around the pages

- **Contacts**: `/contacts` and the admin section `/hilos/contacts` are the
  framework's (`docs/agents/architecture/contacts.md`); the site supplies the
  rows. The block Author — LinkedIn, an email address, Telegram and GitHub — and
  the block Project — the source repository — are written once by the site's
  own migration `backend/Database/Migration/Schema/006_populate_site_contacts.sql`,
  after the framework's install pair 004 and 005, and only while
  `hilos_contact_block` holds no block. The intro line is the default of
  `contacts.intro_line` in `backend/Database/Settings/HilosWebsiteSettingsCatalog.php`.
  From then on the contacts and the intro line change only in the admin
  section.
- **Video**: put `hilos.mp4` in the installation's `media/` data directory
  (`demo/hilos-website/data/media/hilos.mp4` locally). nginx serves it
  read-only at `/media/hilos.mp4`. When the file is missing, the `/video`
  page says that the video is unavailable and leads to `/demos`. The file stays
  out of git.
- **Search engines.** The build writes `/` to `home.html` and the other
  prerendered public pages to `<address>.html`. Their canonical and Open Graph
  URLs match the addresses in `sitemap.xml`. The home page has its own
  description. For every other prerendered page, the build uses the visible
  subtitle under the heading for both description tags. A page with an empty
  or missing subtitle keeps its link preview metadata and omits the two
  description tags. The SPA fallback for other deep links is `index.html`.
  Privacy explains visit recording. `robots.txt`, `sitemap.xml` and the
  prerendered metadata take the site address from the first entry of
  `HILOS_ORIGINS` in the build environment. There is no default address: the
  build refuses a missing or malformed list, and the production builder also
  refuses an `http://` entry.
- **Sign-in only at `/hilos`**, and registration is closed: an address without
  an account is told so, and no account is created. The one account is issued
  by a command — `admin:create <sessionToken>` makes the browser session an
  administrator; on the profile's "Ways to sign in" tab the owner then adds a
  password, confirmed by a code sent by mail.
- **Admin**: behind `/hilos`, the site serves the dashboard, Analytics — the
  visits of the site (with browser sessions and people drill-downs) —
  Settings (`/hilos/settings`), Logs (`/hilos/logs`, `/hilos/logs/keys`,
  `/hilos/logs/workers`, `/hilos/logs/rotations/{state?}`,
  `/hilos/logs/settings`,
  `/hilos/logs/view/{nodeId?}/{source?}/{stream?}/{anchor?}`), Contacts
  (`/hilos/contacts`), Daemon (`/hilos/daemon` and its node views), Status
  (`/hilos/status`, `/hilos/status/components`, `/hilos/status/subscribers`,
  `/hilos/status/works`, `/hilos/status/history`), Maintenance
  (`/hilos/maintenance`, `/hilos/maintenance/circle`,
  `/hilos/maintenance/words`), Change Log
  (`/hilos/change-log`, `/hilos/change-log/feed`, `/hilos/change-log/noisy`,
  `/hilos/change-log/archive`, `/hilos/change-log/tables`,
  `/hilos/change-log/table/{tableId}`,
  `/hilos/change-log/table/{tableId}/columns`,
  `/hilos/change-log/table/{tableId}/triggers`,
  `/hilos/change-log/table/{tableId}/history/{record?}`), and the email
  delivery journal
  (`/hilos/communications/channel/{channelId}/deliveries` for the `email`
  channel registered in
  `backend/Notification/HilosWebsiteDeliveryChannelRegistry.php`; the rest of
  Communications is not mounted), alongside the owner's profile pages
  (`/profile`, `/profile/data`, `/profile/sign-in`). Node process log files
  live on disk under `/var/log/hilos` (`${HILOS_DATA_ROOT}/logs*`), whereas
  logging modes, rotation thresholds, and retention settings live in the
  database (`hilos_setting`). What the Status section publishes, guests read
  on public `/status`. See [Backups and media preservation](#backups-and-media-preservation)
  for storage setup and acceptance.

The site has no e2e: its PHP tests and frontend checks and unit tests run in
its test stack, and the owner accepts the visible result by hand
(`docs/agents/testing/ordinary-carriers.md`).

### Where the text of a page lives

The words of each page live in its view,
`frontend/src/views/<Page>/<Page>.vue`, in a folder named by the page key
(`docs/agents/frontend/page-module-structure.md`); the catalog cards live in
`frontend/src/views/Demos/DemoCatalog.vue`, and the video player and its
fallback line in `frontend/src/views/Video/VideoPlayer.vue`; the contacts are
data of the Contacts section, not text of a page. The words are accepted by the
maintainer: a task that builds, moves or re-lays a page carries them over
verbatim, and changing them is the maintainer's decision.

### How to add a page

History is the sample; each step names its place there.

1. `backend/Constants/PageConstants.php` — the constant of the page key, like
   `HISTORY = 'history'`.
2. `backend/Pages/<Name>Page.php` — after `backend/Pages/HistoryPage.php`: an
   `AbstractPage` with `PAGE`, `REACH = PageReach::ROUTE` and
   `SUBSCRIPTION_AGENT_TYPE = AgentType::WEBSITE`. No actions, signals or
   data: the text lives in the frontend.
3. `backend/Hilos.php` — a row in `PAGES`.
4. `tests/Unit/HilosWebsiteTopologyRegistryTest.php` — the page in the `PAGES`
   snapshot, its owning agent as in `testHistoryPageIsOwnedByTheAppAgent`, and
   its empty `ACTIONS` and `SIGNALS` in `testAppOwnSurfaceStaysTransportOnly`.
5. `frontend/src/pages/keys.ts` — the key, byte for byte equal to the backend
   constant.
6. `frontend/src/pages/routes.ts` — a row of `APP_ROUTES`,
   `{ path, admin: false }`. The `check` and `test` scripts start with the route
   guard `check-app-routes.mjs` (`frontend/package.json`); the general rules are
   in `docs/agents/frontend/page-registry.md`.
7. `frontend/src/pages/pageTitles.ts` — the title of the browser tab.
8. `frontend/src/views/<Page>/<Page>.vue` — the view in the `HilosStaticPage`
   frame (`title`, `icon`, `subtitle`), like
   `frontend/src/views/History/History.vue`.
9. `frontend/src/App.vue` — the import and a row of the `pages` map.
10. Add the page to `projectPages` in
    [prerenderSite.ts](frontend/scripts/prerenderSite.ts). The build writes
    `<address>.html` with preview metadata and adds the URL to `sitemap.xml`.
    Add the route and output filename to `PUBLIC_FILES` and the expected
    sitemap URL in [prerenderSite.test.ts](frontend/test/scripts/prerenderSite.test.ts),
    following `/history`. Give the page's frame a subtitle for the description,
    or assert that both description tags are omitted if the page has no subtitle.
11. A nested address (`/factory/pipeline`) is prerendered and served as ready
    HTML too; the build writes its files in
    `frontend/scripts/prerenderEntry.ts`.
12. A page of a section with tabs passes `navigation` to its frame, as
    `frontend/src/views/License/License.vue` does; the factory section is the
    first such section of the site, and its tab row,
    `frontend/src/views/Factory/factorySection.ts`, is the sample.
13. This README — the row of the page in the table; a task that builds what a
    mark names removes that mark.

## Run it locally

Everything in this section and in [Stack commands](#stack-commands) runs the
**local development stack** (`docker/docker-compose.local.yml`). Outgoing mail
is pinned to the local Mailpit interceptor (`hilos-website-mailpit-local`), and
the daemon's HTTP diagnostic port, WebSocket, and MariaDB are published on host
loopback ports for local development only. Production runs
`docker/docker-compose.prod.yml` with the installation's real `MAIL_*` settings
in `.env`, no Mailpit service, and no host-published database or daemon ports
(see [Single-node operations](#single-node-operations)).

```bash
composer run setup-env          # create .env from .env.example (tests/.env is tracked)
composer run install-deps       # composer install in the PHP container
# once per checkout, from the repo root: install the framework SDK npm workspace.
#   docker compose -f framework/docker/docker-compose.frontend.yml \
#     run --rm hilos-frontend-cli npm install
composer run frontend:install   # npm install in the frontend container
composer run daemon-start       # MySQL + Mailpit + daemon + Status files gateway + Vite dev server (local only)
```

The daemon applies migrations on startup. Local endpoints (loopback defaults):

| Endpoint | URL |
|---|---|
| Frontend dev server (HMR, local) | http://localhost:5185 |
| Built frontend behind nginx (`daemon-start-build`, local) | https://localhost:8296 |
| Mailpit (local mail interceptor for codes the site sends) | http://localhost:8300 |
| Daemon local HTTP diagnostic API | http://localhost:8290/status |
| Daemon WebSocket (local direct publish) | ws://localhost:8292 |
| MySQL (from host, local) | localhost:33085 |

A file put into `data/media/` is served by the nginx of `daemon-start-build` at
`https://localhost:8296/media/<name>`. The dev server gets the public Status
files from the `hilos-website-files-local` service, an nginx over `data/status/`
that has no host port and does not depend on the daemon.

These host-side ports are compose *interpolation* values, so `.env` cannot
change them — compose reads them from the shell environment or from
`docker/.env` before any container exists (`HTTP_STATUS_HOST_PORT=18290 composer
run daemon-start`). A port written into `.env` is silently ignored: that file is
the container `env_file`.

**Companion Change Log database provisioning.** Fresh `local`, `test`, and
`prod` MariaDB volumes run `docker/mysql/init-change-log.sh` (which calls
`/usr/local/bin/provision-change-log.sh`) on first initialization to create
`<main-db>-change-log` (`utf8mb4` / `utf8mb4_0900_ai_ci`) and grant
`MYSQL_USER` privileges on it alongside the primary database. When updating an
existing local database, run this from `demo/hilos-website` in the target release
with the same Compose project, `../data/mysql` mount relative to the Compose
file, and Compose environment. `up` applies the target service configuration,
including the new script mount, to MariaDB alone. The populated data directory
skips the initialization scripts, so run provisioning explicitly.

```bash
docker compose -f docker/docker-compose.local.yml up -d hilos-website-mysql-local &&
  docker compose -f docker/docker-compose.local.yml exec -T hilos-website-mysql-local sh -c '
    MYSQL_PWD="$MYSQL_PASSWORD" mariadb --protocol=TCP -h127.0.0.1 --connect-timeout=5 \
      -u"$MYSQL_USER" "$MYSQL_DATABASE" -e "SELECT 1;"
  ' &&
  docker compose -f docker/docker-compose.local.yml exec -T hilos-website-mysql-local \
    /usr/local/bin/provision-change-log.sh
```

If the TCP check fails while MariaDB is starting, wait briefly and rerun the
block. If the check still fails, inspect the MariaDB logs and verify the existing
database name and credentials. Continue the update after provisioning succeeds.
You can safely repeat provisioning on the same data directory.

The application opens both databases on every start
(`Database::openConnections()` in `backend/Database/Database.php`): the primary
one at connection index `0` and the journal at index `1`, with the same host,
port, user, and password. A missing journal database or grant keeps the daemon
from starting.

**What the Change Log journals.** The site declares `CHANGE_LOG` and journals
exactly `hilos_user`, `hilos_identity`, `hilos_second_factor`, `hilos_setting`,
`hilos_contact_block` and `hilos_contact`. No additional environment keys are
needed. The primary migration track creates the journal's tables; connection `1`
runs no separate migrator.

The Change Log triggers of the journaled tables are files under
`backend/Database/Migration/Triggers`; the daemon installs them at startup, after
the migrations. To regenerate them on the test stand after migrations, use
`composer run test:change-log:generate`; repeating it leaves matching files
untouched. Commit the complete generated set before starting a daemon: a file
that is missing or differs from the generated one refuses the start. See the
[Change Log guide](../../docs/agents/architecture/change-log.md) for the
journal's database and its triggers.

## Stack commands

Local development shortcuts from `composer.json` (every script below targets
`docker/docker-compose.local.yml`). Do not run `composer run cli`,
`composer run daemon-*`, or `composer run test:db-reset` against a production
installation — production operations invoke `docker/docker-compose.prod.yml`
directly with `-p <environment>` (see
[Production environment, persistent data, and CLI context](#production-environment-persistent-data-and-cli-context)).

| Command | What it does |
|---|---|
| `composer run daemon-start` | start the local stack (MySQL, Mailpit, daemon, Status files gateway, Vite dev server) |
| `composer run daemon-start-build` | the same plus the prod-parity nginx over the built artifact (local) |
| `composer run daemon-stop` | stop the local stack |
| `composer run daemon-restart` | restart the local daemon container |
| `composer run daemon-status` | daemon status on the local stack via the CLI |
| `composer run cli -- admin:create <sessionToken>` | make a browser session the administrator on the local stack |
| `composer run frontend:install` | `npm install` in the local frontend CLI container |
| `composer run frontend:check` | type-check the frontend (`vue-tsc`) |
| `composer run frontend:lint` | lint the frontend (`eslint . --max-warnings 0`) |
| `composer run frontend:format-check` | check frontend formatting (`prettier --check .`) |
| `composer run frontend:build` | production build into `frontend/dist` |
| `composer run frontend:logs` | follow the dev-server logs |

## Tests

| Command | What it does |
|---|---|
| `composer run test:install-deps` | install the locked PHP dependencies in the test CLI container |
| `composer run test:db-reset` | reset the test database |
| `composer run test:change-log:generate` | regenerate the Change Log trigger files from the migrated test database |
| `composer run test:phpunit` | run the whole PHPUnit suite |
| `composer run test:check` | frontend type-check, unit tests, lint and format check |
| `composer run test:down` | stop the test stack |

## Single-node operations

`hilos-website` runs as a single-node Vue installation with no cluster stand.
The rollout before the move to its own repository (`HIL-2153`) covers six
administrative sections. Logs, Daemon, Status, Maintenance, Change Log, and
Backups are active alongside public `/status`.

The framework route catalog (`framework/frontend/core/src/routing/hilosPages.ts`)
already declares `/hilos/logs`, `/hilos/daemon`, `/hilos/status`,
`/hilos/maintenance` and its child paths, `/hilos/change-log`,
`/hilos/backup`, and `/status`, and the site's nginx configuration
(`docker/nginx.conf.template`) falls back to `/index.html` with HTTP `200` for
any unmounted path (`try_files $uri $uri.html /index.html;`), except names under
`/status-data` and `/.well-known`, which never get the shell. Neither an entry
in `hilosPages.ts` nor an HTTP `200` HTML shell means a screen is wired on the
site: a feature works only when `backend/Hilos.php` registers its pages, agents,
tables, and storage, `frontend/src/App.vue` mounts its views, and nginx serves
any static files it owns. Public `/status` needs no backend page: its view is
mounted in `App.vue` and its content is the two files nginx serves.

### Active today and target rollout

What already runs on the single node today:

- Public content pages (`/` in `frontend/src/views/Main/Main.vue`, the four
  `/factory` pages, `/demos`, `/video`, `/history`, `/about`, and
  Terms/Privacy/License with their revision histories and Dependencies)
  prerendered for the first `HILOS_ORIGINS` entry, read-only `/media/`
  assets, and live `/contacts`.
- One primary MariaDB database (`ONE_LOGICAL_DATABASE` in `backend/Hilos.php`)
  and the Change Log journal database beside it on the same server, with schema
  migrations applied automatically on daemon startup.
- **Companion Change Log database provisioning**: fresh `local`, `test`, and
  `prod` MariaDB volumes run `docker/mysql/init-change-log.sh` (calling
  `/usr/local/bin/provision-change-log.sh`) to create `<main-db>-change-log`
  (`utf8mb4` / `utf8mb4_0900_ai_ci`) on the same server and grant `MYSQL_USER`
  privileges on it, and `/usr/local/bin/provision-change-log.sh` provisions
  existing data volumes idempotently without clearing data; the application
  opens it at connection index `1`, beside the primary database at index `0`.
- Sign-in only at `/hilos` with registration closed, one owner administrator
  account bootstrapped with `admin:create <sessionToken>` and email-confirmed
  password setup on `/profile/sign-in`, and the active admin surfaces: `/hilos`
  dashboard, Analytics (`/hilos/analytics`), Settings (`/hilos/settings`),
  Logs (`/hilos/logs`, `/hilos/logs/keys`, `/hilos/logs/workers`,
  `/hilos/logs/rotations/{state?}`, `/hilos/logs/settings`,
  `/hilos/logs/view/{nodeId?}/{source?}/{stream?}/{anchor?}`), Contacts
  (`/hilos/contacts`), and the `email` channel's delivery journal
  (`/hilos/communications/channel/{channelId}/deliveries`).
- **Daemon** (`/hilos/daemon`): inspect the active node and its workers, agents,
  cron, WebSocket connections, HTTP routes, and masked environment; follow node,
  worker, or agent log links into `Logs`.
- **Status** (`/hilos/status` with its Components, Subscribers, Scheduled
  maintenance, and History tabs): `StatusAgent` watches one component,
  `Website`, through the public-pages agent (`HilosWebsiteAgent`), records its
  outages, holds the scheduled works, and publishes `status.json` and
  `heartbeat.json` into the persistent `data/status/` directory
  (`${HILOS_DATA_ROOT}/status` in production). It also answers the guest
  subscribe, confirm, and unsubscribe actions and mails confirmed subscribers.
- **Public status reader and guest subscription relay (`/status`)**: the site
  mounts `/status` (`Status` in the footer's Site map window), nginx serves
  `/status-data/status.json` and `/status-data/heartbeat.json` with
  `Cache-Control: no-store`, and the page gives guests the screen for the email
  subscribe, confirm, and unsubscribe actions, without an account (see
  [Guest status page and status mail](#guest-status-page-and-status-mail)).
- **Audit trail (`Change Log`)** (`/hilos/change-log` with its Feed, Noisy,
  Archive, and Tables pages and each table's Columns, Triggers, and History
  tabs): database triggers record new edits to contacts, settings, and the owner
  account in the companion journal database, and a separate archive agent keeps
  the archived journal months in the persistent `data/change_log_archive/`
  directory (`${HILOS_DATA_ROOT}/change_log_archive` in production). Rows that
  existed before the section was activated get no retrospective history.
- **Node process logs (`Logs`)**: reads the single node's log files and
  rotation batches from disk (`/var/log/hilos`, mounted from
  `${HILOS_DATA_ROOT}/logs-prod` in production and `logs*` in local/test
  stacks) through `LogStoreAgent`, while logging modes, rotation thresholds,
  and retention controls live in the database (`hilos_setting`) and take effect
  without restarting the daemon.
- The daemon's local HTTP diagnostic endpoint `http://localhost:8290/status`
  (see [Run it locally](#run-it-locally)), which is internal to the host and
  distinct from admin `/hilos/status` and guest `/status`.
- **Manual maintenance (`Maintenance`)**: administrators can close and reopen
  the application from Overview, manage the verifier circle in Circle, and
  inspect the visitor and verifier wording in Words. The Nodes tab is hidden
  on this single-node installation. A direct subscription to
  `/hilos/maintenance/nodes` returns not found even when nginx serves the HTML
  shell at that address.

- **Backups**. Administrators can create and manage backups at `/hilos/backup`.
  The default Full schedule runs daily at 03:00 project time. Manual and
  scheduled Full backups include both databases and available Change Log
  archive batches. The page shows integrity results and offers production
  CLI guidance through **How to restore**.

### Administrator task directory

All paths below come from `framework/frontend/core/src/routing/hilosPages.ts`.

| When you need to… | Entry and child addresses | What proves it is wired (beyond opening the URL) |
|---|---|---|
| Read node process logs, follow a log file, or manage rotations and retention | **Logs** — `/hilos/logs`, `/hilos/logs/keys`, `/hilos/logs/workers`, `/hilos/logs/rotations/{state?}`, `/hilos/logs/settings`, `/hilos/logs/view/{nodeId?}/{source?}/{stream?}/{anchor?}` | `LogStoreAgent` lists the single node's own log streams and rotation batches from `/var/log/hilos` (`${HILOS_DATA_ROOT}/logs*`), logging modes and retention settings read/write `hilos_setting` in MariaDB, and `/hilos/logs/view/...` streams real lines from the node (`docs/agents/architecture/logs.md`) |
| Inspect the active node, workers, agents, cron, connections, or environment, or jump to a process log | **Daemon** — `/hilos/daemon`, `/hilos/daemon/placement`, `/hilos/daemon/node/{nodeId}` (`/workers`, `/agents`, `/cron`, `/websockets`, `/http`, `/env`, `/env/orphans`), `/hilos/daemon/env-mismatch` | Shows one active standalone node (`Single installation` on `/hilos/daemon/node/{nodeId}`), populated Workers, Agents, Cron, HTTP, and masked Environment tabs, a numeric `WebSocket connections now` tile, and working jumps from the node, workers, and agents into `Logs` (`/hilos/logs/view/...`) (`docs/agents/architecture/daemon-section.md`) |
| Check the `Website` component, publish incidents or scheduled works, or review 90-day history and subscribers | **Status** — `/hilos/status`, `/hilos/status/components`, `/hilos/status/subscribers`, `/hilos/status/works`, `/hilos/status/history` | Reports one `Website` component observed internally from the public-pages agent (`HilosWebsiteAgent`) — not an external HTTP probe — and publishes `status.json` and `heartbeat.json` into `${HILOS_DATA_ROOT}/status`; scheduling a work in `/hilos/status/works` announces a window only and never closes visitor access. The Overview's link to the public page opens guest `/status` (`docs/agents/architecture/status-page.md`) |
| Close or reopen the site by hand, inspect visitor stub wording, or manage the verifier circle | **Maintenance** — `/hilos/maintenance`, `/hilos/maintenance/circle`, `/hilos/maintenance/words` | Open Overview from the admin menu or directly. `/hilos/status` shows admitted administrators **View Maintenance** only while maintenance is active and the router can resolve `/hilos/maintenance`. See [Manual maintenance on one node](#manual-maintenance-on-one-node). |
| Audit who changed contacts, settings, or the owner account and when, or browse archived journal months | **Change Log** — `/hilos/change-log`, `/hilos/change-log/feed`, `/hilos/change-log/noisy`, `/hilos/change-log/archive`, `/hilos/change-log/tables`, `/hilos/change-log/table/{tableId}` (`/columns`, `/triggers`, `/history/{record?}`) | Backed by the companion journal database; records new edits made after activation with author and timestamp and never writes secret values (no retrospective backfill of earlier rows), and a fresh contact or setting edit appears in the feed while `/hilos/change-log/archive` loads cleanly (`docs/agents/architecture/change-log.md`) |
| Take a full backup, check verification and schedule history, pin or delete copies, or read production restore commands | **Backups** — `/hilos/backup` | History comes from the persistent private backup directory. Full backups cover both databases and available Change Log archive batches. **Maintenance Circle** opens `/hilos/maintenance/circle`. See [manual acceptance](#backups-manual-acceptance). |

### Manual maintenance on one node

Use two separate browser sessions, A and B, signed in as the same administrator
with a verified email address. Use a third browser session, C, as a guest.
Registration stays closed throughout.

1. In A, open **Maintenance** from the admin menu. In **Words**, read the
   `manual_maintenance` title, visitor message, and banner for admitted
   sessions. Words is read-only and shows when an operation uses the default
   wording. In **Circle**, add the administrator's verified email address and
   check the live online marker while B is connected. Circle accepts verified
   addresses of existing accounts and rejects duplicate memberships.
2. In A, open **Overview**, select **Turn on maintenance**, and confirm. The
   application enters the verification window immediately and background
   processes keep running. A stays admitted as the initiator. B stays admitted
   because its session was online when the circle was captured. Check the
   maintenance banner against Words. From B, open `/hilos/status` and use
   **View Maintenance** to return to Overview.
3. In C, compare the **Closed for maintenance** screen with the title and
   visitor message in Words. Open **Service status**, then open `/status`
   directly. Both lead to the public status page, which reads its files even
   without a WebSocket connection. nginx continues serving the built public
   HTML during maintenance.
4. In A, select the trash button for the address in **Circle**. Check the
   address and the warning about the captured circle. Cancel and check that
   the row remains, then open the dialog again and confirm removal. B stays
   admitted for the rest of the window. Circle changes apply at the next
   closure. From an admitted admin session, confirm **Turn off maintenance**
   and check that the pages reload in all three sessions.
5. From A, turn maintenance on again. B now sees the maintenance screen. In
   A, select **Issue code** on Overview and confirm. The code is shown once.
   In B, open `/hilos` and enter it on the maintenance screen. A code can
   admit several browsers during the window. Administrator rights still come
   from the signed-in account. Confirm **Turn off maintenance** again to
   reopen the site and invalidate the code.
6. Confirm that there is no **Nodes** tab and that opening
   `/hilos/maintenance/nodes` directly gives a page-not-found result from the
   subscription.

A daemon restart keeps manual maintenance active and clears existing admissions,
the captured circle, and issued codes. In the console, run `maintenance:pass`
to issue a fresh code for `/hilos`, or `maintenance:disable` to reopen the site.
The console can also close the site with `maintenance:enable`. Locally, run
these commands with `composer run cli -- <command>`. In production, use the
[production CLI context](#production-environment-persistent-data-and-cli-context).

### Guest status page and status mail

Keep the three status addresses separate: guest `/status` is the public visitor
page, admin `/hilos/status` is the operator console, and
`http://localhost:8290/status` is the daemon's local HTTP diagnostic API on the
host (see [Run it locally](#run-it-locally)). `docker/nginx.conf.template`
serves the `/index.html` shell on `/status`, JSON on exactly two names,
`/status-data/status.json` and `/status-data/heartbeat.json`, and `404` on
`/status-data` and every other name under it. An HTTP `200` on `/status`
therefore proves only the shell; the state is in the two files.

For email delivery, `MailDeliveryChannel` (`email`) is registered in
`backend/Notification/HilosWebsiteDeliveryChannelRegistry.php` for the site's
`MAIL_*` transport and the email delivery journal used by dispatched
notifications. Auth verification codes and Status subscriber emails are direct
raw mail sends and leave no delivery-journal rows.

Status email subscriptions are active: guest `/status` calls the subscribe,
confirm, and unsubscribe actions, and `StatusAgent` answers them, sends
confirmation mail after a subscription challenge commits, and sends post-commit
mail to confirmed subscribers for published incident timeline events and
scheduled works.

The framework code (`framework/backend/Status/StatusSubscriptionLink.php`)
derives the confirmation and unsubscribe links from the first `HILOS_ORIGINS`
entry and appends `/status`. Locally that first entry is the dev server,
`http://localhost:5185`; to follow the links on the built site, put
`https://localhost:8296` first in `HILOS_ORIGINS` (in the shell or
`docker/.env`), keeping the other entries. Then run
`composer run daemon-start-build` again, which recreates the daemon container
with the new list; a plain `composer run daemon-restart` keeps the old address.
Magic sign-in links are built on the same first entry, with no URL variable of
their own. Set `HILOS_SECOND_FACTOR_CANCEL_URL` only while the target release
still reads it.
The active source of every link is in the table "Emails and verification links"
of `docs/new-project/installation-addresses.md` at that release.

Guest `/status` behavior (`docs/agents/architecture/status-page.md`):

- **Direct, Site map, and maintenance-freeze access over static JSON**: the
  direct `/status` address always opens for guests as long as nginx is
  reachable — even during manual maintenance and without a live WebSocket
  connection or daemon reply. The footer's Site map window is a way in only
  while the connection is live and outside maintenance; on the maintenance stub,
  the way in is the **Service status** link. Under `/status-data`, nginx serves
  only `/status-data/status.json` and `/status-data/heartbeat.json` (`GET` and
  `HEAD` only, `Cache-Control: no-store`, directory listing disabled, every
  other `/status-data/` path refused), and the reader accepts a pair only when
  both files share a matching publication `revision` and a supported
  `schemaVersion`.
- **Temporary read errors, stale heartbeat, and current state vs history**: a
  missing, empty, malformed, or temporarily unreadable file on reread does not
  replace the last accepted coherent pair; the reader retains that pair and
  keeps aging its accepted `aliveAt` heartbeat against the browser clock. Once
  heartbeat age exceeds `staleAfterSeconds` (120 s by default) — or before any
  first coherent pair has been accepted — the reader never invents
  `Operational`: the banner reports `not responding` (or `Unknown` before a
  first pair), **current** component state becomes `Unknown`, and the live
  `Checking` list is hidden (with any retained active maintenance observation
  marked unconfirmed current), whereas **history** remains distinct and keeps
  accepted open outages, scheduled maintenance announcements, and completed
  90-day incident/maintenance history (marking silent elapsed calendar
  intervals as `No data` rather than `Operational`).
- **Guest subscribe, confirm, and unsubscribe without an account**: while the
  application is running and reachable, a visitor on `/status` can subscribe by
  email without an account, open the confirmation link (`#status-confirm=…`),
  receive published notifications, and unsubscribe from the unsubscribe link
  (`#status-unsubscribe=…`) without signing in; verification inspects the
  destination URL of both links in the delivered emails to confirm they point
  to the installation's public `/status` address.

### Production environment, persistent data, and CLI context

Run every production command from the site's project directory
(`demo/hilos-website` inside the framework checkout, with Git LFS objects
materialized in `framework/data/` via `git lfs install && git lfs pull` and
Docker Compose 2.17+ / BuildKit available for the `hilos-event` native build
context in `docker/docker-compose.prod.yml`). Before any install or upgrade,
record the exact checked-out release revision (`git rev-parse HEAD`) and the
target `<environment>` name.

`docker/docker-compose.prod.yml` omits `container_name` on every service (`name:
hilos-hilos-website-prod` is only a fallback). Pass `-p <environment> -f
docker/docker-compose.prod.yml` on every invocation so containers, networks,
and volumes belong to `<environment>`. Both `hilos-website-prod` and
`hilos-website-cli-prod` run with `APP_ENV=prod` (`HILOS_ADMIN_VIEW_MODE_ENABLED`
is omitted and stays off).

Configuration is split across two separate layers — never commit secret values
or reuse local development defaults in production:

- **Compose interpolation (`docker/.env` or shell environment)** — resolved by
  Docker Compose before any container starts (see `docker/.env.example`), never
  read from `.env`:
  - **Six required keys with no default** (`docker/docker-compose.prod.yml`
    refuses to start when any is unset): `MYSQL_ROOT_PASSWORD` and
    `MYSQL_PASSWORD` (root and application database passwords), plus
    `DOCKER_NETWORK_SUBNET`, `DOCKER_MYSQL_IP`, `DOCKER_DAEMON_IP`, and
    `DOCKER_NGINX_IP` (one dedicated subnet outside Docker's default pools —
    such as one `/24` from `10.240.0.0/16` per host environment,
    `docs/new-project/README.md` — and the three fixed container addresses on
    it; `hilos-website-prod` trusts only
    `HILOS_TRUSTED_PROXIES=${DOCKER_NGINX_IP}/32`).
  - **One persistent `HILOS_DATA_ROOT` outside replaceable release
    directories**: defaults to `../data` inside the checkout, but an
    installation whose code is updated or unpacked into a new release directory
    sets `HILOS_DATA_ROOT` to one permanent absolute path outside every release
    tree. All stateful mounts hang off that single root:
    `${HILOS_DATA_ROOT}/mysql` (`/var/lib/mysql` on
    `hilos-website-mysql-prod`), `${HILOS_DATA_ROOT}/media` (`/media:ro` on
    `hilos-website-frontend-prod`, e.g. `hilos.mp4`),
    `${HILOS_DATA_ROOT}/logs-prod` (`/var/log/hilos` on `hilos-website-prod`),
    `${HILOS_DATA_ROOT}/data_export` (`/data_export:ro` on
    `hilos-website-frontend-prod`), `${HILOS_DATA_ROOT}/status` (`/status:ro` on
    `hilos-website-frontend-prod`), and `${HILOS_DATA_ROOT}` (`/app/data` on
    `hilos-website-prod` and `hilos-website-cli-prod`, holding
    `analytics_journal/`, `data_export/`, `status/`, `change_log_archive/`,
    `backup/`, and `media/`):
    - Persistent `change_log_archive/` directory under `${HILOS_DATA_ROOT}` for
      monthly journal batches.
    - Private persistent `backup/` directory under `${HILOS_DATA_ROOT}` with
      mode `0700` and the PHP runtime's ownership.
  - **Optional Compose overrides**: `MYSQL_DATABASE` (default
    `hilos-demo-hilos-website`), `MYSQL_USER` (default `hilos`),
    `HILOS_BIND_HOST` (default
    `0.0.0.0`; set `127.0.0.1` behind a host reverse proxy), `NGINX_HTTP_PORT`
    (`80`), `NGINX_HTTPS_PORT` (`443`), and `NGINX_REAL_IP_FROM`
    (comma-separated upstream proxy CIDRs; leave empty when
    `hilos-website-frontend-prod` is the public front door).
  - **Required public addresses (`HILOS_ORIGINS`)** — each production or
    staging daemon needs a non-empty comma-separated list of public HTTPS
    `scheme://host[:port]` origins, with the primary visitor address first.
    Set it in `docker/.env` or export it in the shell before building the
    frontend and starting the daemon. Compose passes the same list to the
    frontend builder and daemon. Include the main language host and every
    public language address.
    Include any separate WebSocket host and port using `https://` for `wss://`.
    Omit spaces, credentials, paths, trailing slashes, queries, and fragments.
    Use a separate list for staging with its own `-p <environment>` and the
    real HTTPS address visitors open, including its port if it differs from
    443. Keep the value in `docker/.env` for later restarts, or export it in
    every shell that starts the daemon. For a build outside this Compose
    project, pass the identical list in the build environment and keep the
    application `.env` on the server. The frontend builder refuses to build
    without the list, and writes its first entry into `robots.txt`,
    `sitemap.xml`, and the prerendered canonical/Open Graph tags.
- **Application container `.env` (`.env`, copied from `.env.example`)** —
  loaded as `env_file` by `hilos-website-prod` and `hilos-website-cli-prod`
  (Compose `environment` entries such as `APP_ENV=prod` and `DB_*` take
  precedence over `.env`):
  - Outgoing `MAIL_*` settings for the installation's real SMTP relay (no
    Mailpit runs in production) and `HILOS_PROJECT_TIME_ZONE` (keep constant
    across upgrades so cron rules and calendar retention buckets do not shift).
  - **Mail URL keys across releases (`HIL-2810`)**: magic sign-in links and
    Status subscription links are built from the first `HILOS_ORIGINS` entry
    and have no URL variable of their own. Set
    `HILOS_SECOND_FACTOR_CANCEL_URL` only when the target release still reads
    it: check the source of each link in the table "Emails and verification
    links" of `docs/new-project/installation-addresses.md` at that release.

**Production CLI entry point.** Never run `composer run cli` or
`composer run test:db-reset` against production: those shortcuts target the
local and test stacks. Run the site's CLI (`backend/Bootstrap/cli.php` from
`working_dir: /app`) inside `<environment>` through `hilos-website-cli-prod`
(declared under the `composer` profile in `docker/docker-compose.prod.yml`,
reaching the daemon on `HILOS_DAEMON_HOST=${DOCKER_DAEMON_IP}` and
`COMMAND_PORT=8094`):

```bash
docker compose -p <environment> -f docker/docker-compose.prod.yml \
  --profile composer run --rm hilos-website-cli-prod \
  php backend/Bootstrap/cli.php <command>
```

When `hilos-website-prod` is already running, `docker compose -p <environment>
-f docker/docker-compose.prod.yml exec hilos-website-prod php
backend/Bootstrap/cli.php <command>` also reaches the daemon's command channel
over loopback from `/app`; `hilos-website-cli-prod` works whether the daemon
container is running or stopped.

### Clean install

Run all commands from `demo/hilos-website`:

1. **Prepare the release checkout, persistent `HILOS_DATA_ROOT`, and env
   files:**
   - **Active today**: verify `git lfs pull` has materialized
     `framework/data/`. Create the permanent `HILOS_DATA_ROOT` directory
     outside the release directory (with `mysql/`, `media/`, `logs-prod/`,
     `data_export/`, `status/`, `analytics_journal/`, and
     `change_log_archive/`; place `hilos.mp4` in
     `${HILOS_DATA_ROOT}/media/hilos.mp4` when serving the video). Configure
     `docker/.env` (the six required passwords/network keys, `HILOS_DATA_ROOT`,
     `HILOS_ORIGINS` as a non-empty HTTPS list, and bind/port settings) and
     `.env` (real `MAIL_*` delivery settings,
     `HILOS_PROJECT_TIME_ZONE`, and release-matched URL keys).
   - Before the first daemon start, provision
     [the private backup directory](#backups-and-media-preservation). The PHP
     runtime image provides the `mysqldump` and `mysql` client utilities.
2. **Build the PHP images and install locked PHP dependencies:**
   ```bash
   docker compose -p <environment> -f docker/docker-compose.prod.yml \
     --profile composer build hilos-website-prod hilos-website-cli-prod

   docker compose -p <environment> -f docker/docker-compose.prod.yml \
     --profile composer run --rm hilos-website-cli-prod \
     composer install --no-dev --no-interaction
   ```
3. **Build the production frontend artifact before starting nginx.**
   `hilos-website-frontend-prod` mounts `../frontend/dist:/usr/share/nginx/html:ro`
   and serves prerendered HTML from it. Set the required non-empty public HTTPS
   `HILOS_ORIGINS` list in the shell or in `docker/.env` before running the
   builder, and keep the same value for daemon startup and later restarts. The
   builder prerenders with its first entry, and refuses a missing, malformed or
   `http://` list before `vite build` empties `frontend/dist`.

   ```bash
   docker compose -p <environment> -f docker/docker-compose.prod.yml \
     --profile build run --rm hilos-website-frontend-builder
   ```
4. **Start MariaDB and complete first-boot database catalog and privilege
   initialization:**
   ```bash
   docker compose -p <environment> -f docker/docker-compose.prod.yml \
     up -d hilos-website-mysql-prod
   ```
   Initializing an empty MariaDB data directory and installing tables via
   project migrations are separate steps: `/docker-entrypoint-initdb.d/` runs
   once on an empty `${HILOS_DATA_ROOT}/mysql` volume to create empty database
   catalogs and user grants, and creates no tables.
   - On an empty `${HILOS_DATA_ROOT}/mysql` volume, `docker/mysql/init.sql` and
     `docker/mysql/init-change-log.sh` (which calls
     `/usr/local/bin/provision-change-log.sh`) create the primary database
     (`hilos-demo-hilos-website` by default) and `<actual-primary-db>-change-log`
     (`utf8mb4` / `utf8mb4_0900_ai_ci`) on the same MariaDB server and grant
     `MYSQL_USER` privileges on both databases. If `MYSQL_DATABASE` or
     `MYSQL_USER` in `docker/.env` differs from `docker/mysql/init.sql`, ensure
     matching primary-database creation and grants exist for the configured
     names; `init-change-log.sh` reads `MYSQL_DATABASE`, `MYSQL_USER`, and
     `MYSQL_ROOT_PASSWORD` from the container environment.
   - If binary logging is enabled on the MariaDB server, configure
     `log_bin_trust_function_creators=1` before the daemon's first start
     (otherwise MariaDB refuses `CREATE TRIGGER` with error 1419 and the daemon
     does not start). The site's own Compose files leave binary logging off.
   - The application opens both databases (`Database::openConnections()` in
     `backend/Database/Database.php`): the primary one at connection index `0`
     and `<actual-primary-db>-change-log` at index `1`.
5. **Start the application daemon (automatic migrations) and nginx.**
   Keep the same `HILOS_ORIGINS` input in the shell or `docker/.env` for the
   build and this start. If the list changes, rebuild the frontend and recreate
   the daemon with the new list.

   ```bash
   docker compose -p <environment> -f docker/docker-compose.prod.yml \
     up -d hilos-website-prod hilos-website-frontend-prod
   ```
   - On startup, `backend/Bootstrap/docker.php` (`DockerApplication::run()`)
     connects to both databases with retries, applies pending migrations on the
     primary track, extends the monthly journal partitions, runs
     `Hilos::init()`, installs the journal triggers on the site's six journaled
     tables, and supervises `daemon.php`. A trigger file that is missing or
     differs from the generated one refuses the start. Run the post-startup CLI
     checks immediately and confirm `Overall status: ✓ UP TO DATE` (see
     [Migrations and post-startup verification](#migrations-and-post-startup-verification)).
6. **Bootstrap the single owner administrator account.** Registration is
   closed (see [Around the pages](#around-the-pages)). Open `/hilos` in a
   browser over HTTPS so the WebSocket handshake creates a guest session, copy
   that browser tab's `sessionToken`, and promote it to the administrator
   account:
   ```bash
   docker compose -p <environment> -f docker/docker-compose.prod.yml \
     --profile composer run --rm hilos-website-cli-prod \
     php backend/Bootstrap/cli.php admin:create <sessionToken>
   ```
   In that promoted browser session, open `/profile/sign-in` ("Ways to sign
   in"), add a password, and confirm it with the verification code delivered by
   the configured `MAIL_*` relay.

### Upgrade an existing installation

This procedure preserves an existing installation's owner account, database
rows, settings, contacts, analytics, and persistent files across a release
change. It was rehearsed end to end on 2026-12-28 on an isolated populated
installation (`HIL-2694`), from release
`45783313f73b84fc3ec3331d323c6c3896b919c5` to release
`ec4cc50c77bac36903776586c59b575215a4dee7`:

- Started without the companion Change Log database, the new release refused to
  run, named that database in its log, and applied no migration.
- After the upgrade and again after a second start, every row of every earlier
  table kept its primary key and its earlier values, apart from the last visit,
  session expiry, and closing times that a start or a returning browser moves.
  Media and data export files kept their checksums, and the chosen past
  Analytics sessions stayed the same.
- The existing administrator signed in with the same password, an unknown
  address was refused, and the six operational sections showed this
  installation's own data. A Full backup passed `backup:verify`.

The rehearsal did not cover restoring or deleting a backup, a file copy of the
MariaDB directory, an external MariaDB server, delivery through a real mail
relay, mail to Status subscribers, confirming the takeout of rotated logs, or
restarting an agent from the Daemon section.

1. **Record control facts and take an independent backup before touching code
   or containers.** Sign in at `/hilos` as the existing administrator and note
   baseline values to verify after the upgrade: working owner sign-in and
   closed registration, Settings (`/hilos/settings`, including
   `contacts.intro_line`), Contacts (`/hilos/contacts` and public `/contacts`),
   the numeric IDs and contents of several past Analytics browser sessions
   (`/hilos/analytics/browser-session/{browserSessionId}`) whose browsers will
   not return during the upgrade, recent `email` delivery journal rows, and
   files under `HILOS_DATA_ROOT` (`media/hilos.mp4` on `/video` when present,
   `data_export/`, `logs-prod/`, `status/` when the running release already has
   the Status section, and `change_log_archive/` when it already has the
   Change Log section).

   Then stop the application and nginx from the running release's
   `demo/hilos-website`, and leave MariaDB running. The site stays closed until
   step 4. Without this stop the application writes while the copy is taken and
   loses its connection when step 3 recreates the MariaDB container.

   ```bash
   docker compose -p <environment> -f docker/docker-compose.prod.yml \
     stop hilos-website-prod hilos-website-frontend-prod
   ```

   After the stop, note the name of the `.jsonl` file left under
   `analytics_journal/`. The stop itself creates it, and it waits there for the
   next start to load it.

   Take an **independent host-level backup** of MariaDB, every other directory
   under `HILOS_DATA_ROOT`, `docker/.env`, and `.env`. Keep this pre-upgrade
   safety copy independent of the site's Backups section. Copy MariaDB in one
   of two ways:
   - **Consistent SQL dump.** Take it from the running MariaDB.
   - **File copy of `${HILOS_DATA_ROOT}/mysql`.** Stop MariaDB for the time of
     the copy, because files copied from a running server are not consistent.
     Step 3 starts it again.

     ```bash
     docker compose -p <environment> -f docker/docker-compose.prod.yml \
       stop hilos-website-mysql-prod
     ```
2. **Preserve environment, project time zone, data, and volume mounts when
   switching code.** Keep the same `-p <environment>`, the same external
   `HILOS_DATA_ROOT` path, the same `docker/.env` (database credentials,
   subnet, fixed container IPs, bind/proxy settings), and the same `.env`
   (`MAIL_*`, `HILOS_PROJECT_TIME_ZONE`, and release-appropriate URL keys per
   `HIL-2810`). Never clear `HILOS_DATA_ROOT`, never pass `down -v` /
   `--volumes`, never run `test:db-reset` or `test:stand:reset`, and never
   delete or recreate the owner administrator account. In the target release
   checkout (`demo/hilos-website`), materialize LFS files (`git lfs pull`),
   rebuild PHP images and run `composer install --no-dev --no-interaction` via
   `hilos-website-cli-prod`. If you are carrying forward an older `docker/.env`,
   add your non-empty public HTTPS list as `HILOS_ORIGINS` in that file or
   export it in the shell before running `hilos-website-frontend-builder`.
   Keep that input for daemon startup and later restarts as well. Rebuild
   `frontend/dist` before restarting nginx.
3. **Provision the companion Change Log database on populated storage before
   the first Change Log startup.** Because `${HILOS_DATA_ROOT}/mysql` is
   already populated, MariaDB will **not** re-run `/docker-entrypoint-initdb.d/`
   initialization scripts on restart (`docs/agents/architecture/change-log.md`).
   - **Compose-managed MariaDB.** From `demo/hilos-website` in the target
     release, keep the same `-p <environment>`, `HILOS_DATA_ROOT`, and Compose
     environment from step 2. Start MariaDB alone with the target service
     configuration so that the container gets the new script mount on the
     existing data directory. Check readiness over TCP with the application
     account on the primary database before running the provisioning script.

     ```bash
     docker compose -p <environment> -f docker/docker-compose.prod.yml \
       up -d hilos-website-mysql-prod &&
       docker compose -p <environment> -f docker/docker-compose.prod.yml \
         exec -T hilos-website-mysql-prod sh -c '
           MYSQL_PWD="$MYSQL_PASSWORD" mariadb --protocol=TCP -h127.0.0.1 --connect-timeout=5 \
             -u"$MYSQL_USER" "$MYSQL_DATABASE" -e "SELECT 1;"
         ' &&
       docker compose -p <environment> -f docker/docker-compose.prod.yml \
         exec -T hilos-website-mysql-prod /usr/local/bin/provision-change-log.sh
     ```

     If the TCP check fails while MariaDB is starting, wait briefly and rerun
     the block. If the check still fails, inspect the MariaDB logs and verify
     the existing database name and credentials before proceeding.
     This script is idempotent and creates `<actual-primary-db>-change-log`
     (`utf8mb4` / `utf8mb4_0900_ai_ci`) and grants `MYSQL_USER` privileges
     without clearing or resetting existing data in the primary database.

     After provisioning succeeds, verify both database connections with the
     application account and check the schema properties. The shell stops at
     the first failed query.

     ```bash
     docker compose -p <environment> -f docker/docker-compose.prod.yml \
       exec -T hilos-website-mysql-prod sh -ec '
         export MYSQL_PWD="$MYSQL_PASSWORD"
         mariadb --protocol=TCP -h127.0.0.1 --connect-timeout=5 \
           -u"$MYSQL_USER" "$MYSQL_DATABASE" -e "SELECT 1;"
         mariadb --protocol=TCP -h127.0.0.1 --connect-timeout=5 \
           -u"$MYSQL_USER" "${MYSQL_DATABASE}-change-log" -e "SELECT 1;"
         mariadb --protocol=TCP -h127.0.0.1 --connect-timeout=5 -u"$MYSQL_USER" -e "
           SELECT SCHEMA_NAME, DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME
           FROM INFORMATION_SCHEMA.SCHEMATA
           WHERE SCHEMA_NAME IN ('\''${MYSQL_DATABASE}'\'', '\''${MYSQL_DATABASE}-change-log'\'')
           ORDER BY SCHEMA_NAME;
         "
       '
     ```
   - **External or custom MariaDB.** Check TCP access to the primary database
     with the existing application account at the host and port the site uses.
     Once the check succeeds, run the statements on that server with the actual
     primary database name, application user, and grant host. Escape `_` and
     `%` in the `GRANT` database identifier because MariaDB treats them as
     wildcards there even inside backticks.

     ```sql
     CREATE DATABASE IF NOT EXISTS `<main>-change-log`
       CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
     GRANT ALL PRIVILEGES ON `<escaped-main>-change-log`.* TO '<app-user>'@'<app-host>';
     ```

     Verify both database connections and query `INFORMATION_SCHEMA.SCHEMATA`
     on that same server from the application's network with its existing
     account. If binary logging is enabled, ensure
     `log_bin_trust_function_creators=1` before the first start of the target
     release to avoid `CREATE TRIGGER` error 1419
     (see `docs/agents/architecture/change-log.md`).

   Continue to step 4 when both connections succeed, `INFORMATION_SCHEMA.SCHEMATA`
   shows `utf8mb4` / `utf8mb4_0900_ai_ci` for both databases, and repeating
   provisioning leaves the existing control rows intact. Connection index `1`
   requires the companion schema and grant: without them the daemon does not
   start.
4. **Restart the application and web server, verify startup and control data,
   and confirm persistence across a second restart:**
   Before restarting, prepare the [backup directory](#backups-and-media-preservation)
   with mode `0700` and ownership for the daemon's runtime user. Confirm that
   the production CLI can read and write it.
   Use the same `HILOS_ORIGINS` input in the shell or `docker/.env` as for
   the frontend build in step 2.

   ```bash
   docker compose -p <environment> -f docker/docker-compose.prod.yml \
     up -d --build hilos-website-prod hilos-website-frontend-prod
   ```
   Complete the CLI and browser checks in
   [Migrations and post-startup verification](#migrations-and-post-startup-verification),
   compare every recorded control point against the pre-upgrade baseline, then
   restart the running containers once more and repeat the check to confirm
   that every database row and `HILOS_DATA_ROOT` mount survives a second start:
   ```bash
   docker compose -p <environment> -f docker/docker-compose.prod.yml \
     restart hilos-website-prod hilos-website-frontend-prod
   ```

### Migrations and post-startup verification

All release migrations run on the single primary track
(`backend/Database/Migration/Schema/`) during container startup
(`backend/Bootstrap/docker.php` →
`framework/backend/Core/Daemon/DockerApplication.php`): the watchdog connects
without reading table schemas, takes the primary `hilos_migration_claim`
(`docs/agents/orm/migrations.md`), applies pending migrations via
`Migration::migrateUp()`, prepares the current and next 24 UTC monthly journal
partitions, calls `Hilos::init()`, installs the journal triggers on the site's
six journaled tables (users, identities, second factor, settings, contact
blocks, and contacts), and releases the claim before it starts `daemon.php`.
`<actual-primary-db>-change-log` has no separate migration journal. The track
carries the `Status` tables (incidents and their updates, scheduled works,
maintenance and silence periods, observed components, and email subscribers)
and, after them, the `Change Log` tables, created in
`<actual-primary-db>-change-log`. The archived journal months live beside the
databases, in the persistent `change_log_archive` directory under
`HILOS_DATA_ROOT`.

**Mandatory CLI check after every startup and restart:**

```bash
docker compose -p <environment> -f docker/docker-compose.prod.yml \
  --profile composer run --rm hilos-website-cli-prod \
  php backend/Bootstrap/cli.php daemon:status

docker compose -p <environment> -f docker/docker-compose.prod.yml \
  --profile composer run --rm hilos-website-cli-prod \
  php backend/Bootstrap/cli.php db:migration:status
```

The daemon answers only after the startup migrations finish. Until then
`daemon:status` prints `OFFLINE`, also with exit code `0`, and
`db:migration:status` can still report `PENDING`. Repeat `daemon:status` until
it prints `ONLINE`, then read the migration report. If the daemon does not come
up, read the log of `hilos-website-prod`: a refused start names its cause there.

`MigrationStatusCommand`
(`framework/backend/Core/CLI/Commands/MigrationStatusCommand.php`) returns exit
code `0` (`ExitCode::SUCCESS`) even when its report prints
`Overall status: ⚠ HAS FAILURES` or `Overall status: ○ PENDING`. Always read
the printed report and verify **`Overall status: ✓ UP TO DATE`** (with no stuck
`Rollout claim:` line) alongside a healthy `daemon:status`. If database access
is refused, or if `db:migration:status` reports `HAS FAILURES` or `PENDING`,
**stop immediately and investigate the cause** (check logs, grants, and the
failed SQL statement, running the offline `db:migration:retry <version>`
command via `hilos-website-cli-prod` only while the daemon container
`hilos-website-prod` is stopped and after fixing the underlying issue) — never
reset or wipe a live database.

**Baseline checks active today (run after startup and again after a second
restart):**

- Public pages (`/`, `/factory` and its three sibling tabs, `/demos`, `/video`
  and `/media/hilos.mp4` when present, `/history`, `/about`, `/contacts`,
  Legal/License pages, `robots.txt`, and `sitemap.xml`) load with the
  first `HILOS_ORIGINS` entry as their site address.
- `/hilos` signs in the existing owner administrator, refuses unknown addresses
  with registration closed, and preserves Settings (`/hilos/settings`),
  Contacts (`/hilos/contacts`), Analytics (`/hilos/analytics`), the `email`
  delivery journal, and persistent files under `HILOS_DATA_ROOT`.
- Analytics keeps the past browser sessions recorded before the upgrade: open
  the same IDs at `/hilos/analytics/browser-session/{browserSessionId}` after
  each start and compare their contents. The current counters on
  `/hilos/analytics` depend on the selected window and the time of reading, so
  a changed total is no loss and an equal one is no proof. A file in
  `analytics_journal/` is removed once it is loaded. Instead of the directory,
  check that `hilos_analytics_journal_file` has one row with the file name noted
  after the stop: every stop leaves such a file, and the next start loads it.
- Owner verification codes leave through the configured `MAIL_*` relay (verify
  receipt through the relay or inbox, since Auth codes use direct raw sends
  without writing delivery-journal rows), while
  `/hilos/communications/channel/email/deliveries` opens for the registered
  `email` channel and records dispatched notifications.
- **`Logs` (`/hilos/logs` — single-node owner acceptance; verify live behavior,
  not an HTTP `200` shell, and never delete live production data)**:
  - Open all six Logs pages through admin (`/hilos/logs`, `/hilos/logs/keys`,
    `/hilos/logs/workers`, `/hilos/logs/rotations/{state?}`,
    `/hilos/logs/settings`,
    `/hilos/logs/view/{nodeId?}/{source?}/{stream?}/{anchor?}`).
  - Match a specific log line in `/hilos/logs/view/...` against the node's log
    file on disk (`/var/log/hilos` / `${HILOS_DATA_ROOT}/logs*`), check
    filtering, by-key (`/hilos/logs/keys`) and by-worker
    (`/hilos/logs/workers`) navigation, incoming live lines, and that the
    chosen selection survives reloading the direct URL.
  - Open `/hilos/logs/rotations`, confirm takeout on a deliberately copied test
    batch, and undo the confirmation before cleanup (leaving working data
    untouched).
  - Apply a logging mode on `/hilos/logs/settings`, change the retention period
    through general Settings (`/hilos/settings`, stored in `hilos_setting` in
    MariaDB rather than on disk under `/var/log/hilos`), verify the drift is
    shown and persists when re-entering without restarting the daemon, then
    restore the original values.
  - On a direct Logs URL, confirm that a guest is prompted to sign in, a
    non-`ADMIN` session is refused, and registration stays closed.

**Daemon acceptance on one test node:** as the administrator, open the
`Daemon` card under `Observability` in the admin panel, then open the one node
shown in its overview. Confirm that it is the intended node, with `Single
installation`, its real process ID and `Busy` state, placement, agents, cron
schedule, and HTTP routes. Keep a second connected tab open, then close it and
watch the WebSocket count change without reloading. From the node header, open
`Logs` and confirm it keeps the same node and `Live` source, then offers a
stream after the catalog loads. From a worker row and an agent row, open each
specific log stream; those addresses include the row's `logStream` value.
Check that a declared ordinary environment value such as `APP_ENV` is visible
with its source, secrets are masked, and the original value of an undeclared
key is hidden in `Env orphans`. Confirm there are no comparison links. Open
`/hilos/daemon/env-mismatch` directly and confirm its explanation for a single
installation. Start an agent restart, cancel it once, then confirm a restart
for one available agent and check its result. Separately check direct URL
access: a guest is prompted to sign in, an ordinary user is refused, and
registration remains closed.

**Post-activation checklist for the target rollout (verify live behavior, not
HTTP `200`, because nginx falls back to `/index.html` for unmounted paths):**

- **`Daemon` (`/hilos/daemon`)**: shows one active standalone node (`Single
  installation` on `/hilos/daemon/node/{nodeId}`), populated Workers, Agents,
  Cron, HTTP, and masked Environment tabs, a numeric `WebSocket connections
  now` count, and working jumps from the node, workers, and agents into `Logs`
  (`/hilos/logs/view/...`).
- **Companion Change Log database**: both `<actual-primary-db>` and
  `<actual-primary-db>-change-log` exist with `utf8mb4` / `utf8mb4_0900_ai_ci`,
  and the application database account (`MYSQL_USER`) connects to and accesses
  both cleanly on fresh and upgraded volumes alike without altering existing
  primary rows; the running application holds both, the primary at connection
  index `0` and the journal at index `1`.
- **`Status` (`/hilos/status`)**: `/hilos/status` and its child tabs report one
  `Website` component observed internally from `HilosWebsiteAgent`,
  `/hilos/status/works` announces a scheduled window without closing visitor
  access, and `status.json` and `heartbeat.json` update on disk in
  `${HILOS_DATA_ROOT}/status`.
- **Status subscriber mail**: this check needs a confirmed subscriber, so
  subscribe on guest `/status` and open the confirmation link first. Incident
  and work publications then send post-commit mail directly through the
  configured `MAIL_*` relay — verify delivery via the relay or the subscriber
  inbox (or Mailpit locally), not in
  `/hilos/communications/channel/email/deliveries`, because subscriber mail
  bypasses the notification delivery journal.
- **Public `/status`, `/status-data/*`, and guest email subscriptions**:
  the direct `/status` address always opens while nginx is reachable — even
  during manual maintenance, with WebSocket disconnected, or without a daemon
  reply — the footer's Site map window leads there only while the connection is
  live and outside maintenance, and the maintenance stub offers the **Service
  status** link; the page reads `/status-data/status.json` and
  `/status-data/heartbeat.json` (`Cache-Control: no-store`, every other
  `/status-data/` path refused, showing `not responding` / `Unknown` when stale
  or missing); while the daemon is up, a guest without an account can
  subscribe, confirm (`#status-confirm=…`), and unsubscribe
  (`#status-unsubscribe=…`), with both email links pointing to the
  installation's public `/status` URL.
- **`Maintenance` (`/hilos/maintenance`)**. Follow the
  [single-node maintenance procedure](#manual-maintenance-on-one-node) to
  check the guest screen, admission by circle and by code, the Status link,
  and browser reloads when the site reopens.
- **`Change Log` (`/hilos/change-log`)**: make a new edit to a contact in
  `/hilos/contacts` or a setting in `/hilos/settings` after activation, locate
  that new change in `/hilos/change-log` with its author and timestamp across
  the six covered tables, confirm secret values are not written and
  pre-activation rows are not retrospectively backfilled, and verify
  `/hilos/change-log/archive` reads the persistent archive directory cleanly.
- **Backups** (`/hilos/backup`). Use the [manual acceptance procedure](#backups-manual-acceptance)
  on disposable data before the rollout.

### Backups and media preservation

Before starting the production daemon, create `${HILOS_DATA_ROOT}/backup`
with mode `0700` and give ownership to the runtime user of
`hilos-website-prod`. Ensure `hilos-website-cli-prod` can read and write it.
Both images run as the same user, so creating the directory through the CLI
service, once its image is built, sets the owner and checks the access:

```bash
docker compose -p <environment> -f docker/docker-compose.prod.yml \
  --profile composer run --rm hilos-website-cli-prod sh -ec '
    install -d -m 0700 /app/data/backup
    touch /app/data/backup/.check
    rm /app/data/backup/.check
    stat -c "%a %U %n" /app/data/backup
  '
```

Both services mount the same root at `/app/data` and use `/app/data/backup`
by default. Keep the directory outside all nginx mounts and mappings.
The test daemon and CLI share the separate `data/test` root.

The default daily Full schedule runs at 03:00 in `HILOS_PROJECT_TIME_ZONE`.
Retention calendar buckets use the same zone. For each Full backup, look
under `backup/full/` for `<id>-<env>-full.tar.gz` and its sibling `.json`.
The sidecar includes the SHA-256 digest when it was computed. A backup can
be published with a warning if the digest could not be computed.
For that backup, `backup:verify` reports `skipped`. The integrity check did
not run, so there is no checksum comparison result.
The archive carries original data in `db-0.sql`
(primary database), `db-1.sql` (the `-change-log` companion), and the batches
available under `journal-archive/`. Its `metadata.json` describes the
contents. Review `journalArchiveOmissions` in history for any skipped month
and its reason. Preparation can also fail before an archive is published.
A passing checksum establishes file integrity. Check coverage separately.

Back up `${HILOS_DATA_ROOT}/media/` separately, including `hilos.mp4` when
present. Database backups cover database and journal data. This single-node
setup uses local storage.

### Backups manual acceptance

Use an isolated site with a live daemon, a browser frontend, and disposable
data. Run CLI commands from `/app` as `php backend/Bootstrap/cli.php`. On the
test stack, from `demo/hilos-website` in the same Compose project and stand
instance used to prepare the database, use the wrapper below.

```sh
test_cli() {
  docker compose -f docker/docker-compose.test.yml exec -T \
    hilos-website-daemon-test php backend/Bootstrap/cli.php "$@"
}
```

The test Compose file serves the daemon and toolchain. Use the site's Vite
frontend with `VITE_WS_TARGET` pointing to the isolated daemon and add the
frontend origin to the daemon's `HILOS_ORIGINS` for browser checks. Run these
checks on the disposable installation.

1. As an administrator, open **Platform → Backups** and visit
   `/hilos/backup` directly. Confirm the shared heading and the single view.
   Follow the circle link to `/hilos/maintenance/circle`. Check direct access
   separately as a guest and as a signed-in user without ADMIN, and confirm
   the Backups data and actions are unavailable to both.
2. Identify an archived Change Log month with a known batch file via
   `test_cli test:change-log:batches`. On a fresh disposable test node with
   an empty archive, create a contact through the normal editor and open its
   receipt in `/hilos/change-log/feed` to read the receipt ID. Use a completed
   operation. Save the JSON from
   `test_cli test:settings:snapshot change_log.retention_months`.
   Use `test_cli test:change-log:age "$receipt_id" --months-ago=4` to move
   just that receipt into a free month. Temporarily set the retention with
   `test_cli settings:set change_log.retention_months 3` and run
   `test_cli test:cron:fire hilos_change_log_archiver/hilos_change_log_transfer`.
   Confirm the month is `archived` and record its filename from
   `test_cli test:change-log:batches`. Restore the original setting with
   `test_cli test:settings:restore "$snapshot_json"` even if a step fails.
3. On the test node, run `test_cli test:backup:run-schedule` without a name.
   It starts the configured default schedule immediately. Record the reported
   ID and scope and wait for that Full copy to finish in history. Open
   **Create backup** in the browser, cancel once, then reopen and confirm
   that **Full** is selected. Create it, watch the progress row, and record
   the separate completed backup ID. Search by environment, scope, or status
   and exercise the scope and date filters. Match the results to each copy's
   creation time and confirm the ID in its row dialog.
4. For each ID, use `tar -tzf` to list the archive contents. Inspect
   `metadata.json` and both nonempty SQL dumps privately to confirm the
   expected database names and table definitions. Confirm the known month
   appears under `journal-archive/` and that the metadata and history list
   no omission for it. Keep the contents of both dumps and journal files
   private. Run `test_cli backup:verify "$backup_id" --scope=full` for each
   ID. Require exit code 0 and
   `checked 1: ok 1, mismatch 0, skipped 0, unverified 0`. Confirm the
   verification result updates in history for each ID. Use **Apply** if the
   open table has pending changes.
5. Pin one verified copy and record its ID, verification time, and pin
   state. Recreate only the daemon with the same data mounts and Compose
   project, leaving the database running.

   ```sh
   docker compose -f docker/docker-compose.test.yml up -d --no-deps \
     --force-recreate hilos-website-daemon-test
   ```

   On return to Backups, find the same ID and compare the verification date
   and pin. Compare the exact `verifiedAt` in the sidecar before and after.
   Keep the existing database and filesystem state throughout this check.
   Inspect the nginx mounts and request the archive and sidecar under
   `/backup/full/` on the frontend serving nginx.
   Require that neither file is served. A SPA shell with HTTP 200 is a
   fallback, so inspect the returned content type and body.
6. Use expendable copies to try single and bulk deletion. Cancel each kind
   of confirmation and check that all target rows and files survive. Then
   explicitly confirm each kind and check that the targeted rows, archives,
   and sidecars disappear and that the interface reports progress and any
   errors. Leave the pinned check copy in place.
7. In an isolated production configuration with a compatible expendable
   archive, check **How to restore** opens a command with that ID and scope.
   The server disallows the UI restore action in production and when the
   environment is unknown. The existing `RestoreUiGateTest` covers the server
   policy. The displayed `php cli.php` command assumes
   `/app/backend/Bootstrap` as the working directory. Keep restore commands
   unexecuted during acceptance.

### Emergency restore in production

Emergency restore is an owner-only disaster-recovery procedure — keep it
completely separate from clean installs, upgrades, and routine acceptance
checks, and never execute `backup:restore` as a smoke test.

- **Production UI exposes `How to restore` only**: because `hilos-website-prod`
  runs with `APP_ENV=prod`, `/hilos/backup` withholds the interactive Restore
  button (`docs/agents/architecture/admin-feature-scaffold.md`) and displays
  only `How to restore` with the archive's `<id>` and `--scope` (archives from
  newer code are badged `incompatible` and refused permanently because there is
  no downgrade path, and non-prod archives are always refused in `prod`).
- **1. Verify the archive from the site's production CLI (`/app`) before
  deciding to restore**: from `demo/hilos-website`, run `backup:verify`
  (`backend/Bootstrap/cli.php` inside `hilos-website-cli-prod`) against the
  candidate full backup and confirm exit code `0` and a matched SHA-256 digest
  on a compatible `prod` archive.

  ```bash
  docker compose -p <environment> -f docker/docker-compose.prod.yml \
    --profile composer run --rm hilos-website-cli-prod \
    php backend/Bootstrap/cli.php backup:verify <id> --scope=full
  ```
- **2. Destructive replacement warning and deliberate owner restore command
  (reference only — do not run during checks)**: `backup:restore`
  (`framework/backend/Core/CLI/Commands/BackupRestoreCommand.php`) is
  **destructive** — it drops and recreates the tables carried by the dump in
  both configured databases (and on `--scope=full` drops late tables proved to
  be recreated empty by newer migrations), permanently replacing live database
  changes written after the backup was taken. Run it only as a deliberate owner
  decision for a verified, compatible production archive (hot restore is the
  default when the daemon is running; `--cold` is only for a stopped daemon,
  and a silent daemon fails rather than falling back to cold).

  ```bash
  # Reference only. Do not execute as a test.
  docker compose -p <environment> -f docker/docker-compose.prod.yml \
    --profile composer run --rm hilos-website-cli-prod \
    php backend/Bootstrap/cli.php backup:restore <id> --scope=full --yes
  ```
- **3. Post-restore verification window and separate reopening by the owner**:
  during a hot restore, `BackupAgent` freezes the node in protected mode
  (`docs/agents/architecture/protected-mode.md`), replays the dumps (migrating
  forward if the archive was behind the current code), and runs the
  `REHYDRATING` barrier across the daemon and workers. Completing the restore
  **does not reopen the site automatically**: once rehydration closes, the node
  remains in the **verification window** (closed to ordinary visitors, open
  only to the initiating session, pass holders via `protected-mode:pass`, and
  the verifier circle photographed when the freeze began; if rehydration fails,
  the node stays shut to everyone and `protected-mode:inspect` reports the
  phase). After inspecting the restored state, the owner reopens public access
  separately (`protected-mode:close` re-freezes if needed).

  ```bash
  docker compose -p <environment> -f docker/docker-compose.prod.yml \
    --profile composer run --rm hilos-website-cli-prod \
    php backend/Bootstrap/cli.php protected-mode:open
  ```

## Thin on purpose

The site carries its public content pages (the filled home page, the Factory
section, Demos, Video, History, About, Legal and License pages, `/contacts`, and
`/status`) and, behind `/hilos` with registration closed, the owner's sign-in
and profile, Analytics, Settings, Logs, Daemon, Status, Maintenance, Change Log,
Backups, Contacts, and the email delivery journal (`backend/Hilos.php`,
`frontend/src/App.vue`). The site has no e2e suite of its own and no cluster
stand.

## Its own repository

Planned: the site moves to its own repository, `hilos-dev/website`, and
installs Hilos as a package (HIL-2153).

## License

This project is licensed under the MIT License - see the LICENSE file in the root of the Hilos framework for details.
