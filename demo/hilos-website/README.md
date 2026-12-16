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
  `framework/frontend/core/src/routing/hilosPages.ts`); the site's own pages
  are not in it.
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
  prerendered metadata use `HILOS_SITE_ORIGIN` from the build environment.
  It defaults to `https://localhost` and is set to `https://hilos-dev.org`
  in the production compose file.
- **Sign-in only at `/hilos`**, and registration is closed: an address without
  an account is told so, and no account is created. The one account is issued
  by a command — `admin:create <sessionToken>` makes the browser session an
  administrator; on the profile's "Ways to sign in" tab the owner then adds a
  password, confirmed by a code sent by mail.
- **Admin**: Analytics — the visits of the site — Settings, Contacts, and the
  journal of the email deliveries.

The site has no e2e: its PHP tests and frontend checks and unit tests run in
its test stack, and the owner accepts the visible result by hand.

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

```bash
composer run setup-env          # create .env from .env.example (tests/.env is tracked)
composer run install-deps       # composer install in the PHP container
# once per checkout, from the repo root: install the framework SDK npm workspace.
#   docker compose -f framework/docker/docker-compose.frontend.yml \
#     run --rm hilos-frontend-cli npm install
composer run frontend:install   # npm install in the frontend container
composer run daemon-start       # MySQL + Mailpit + daemon + Vite dev server
```

The daemon applies migrations on startup. Endpoints (defaults):

| Endpoint | URL |
|---|---|
| Frontend dev server (HMR) | http://localhost:5185 |
| Built frontend behind nginx (`daemon-start-build`) | https://localhost:8296 |
| Mailpit (the codes the site sends) | http://localhost:8300 |
| Daemon status API | http://localhost:8290/status |
| Daemon WebSocket | ws://localhost:8292 |
| MySQL (from host) | localhost:33085 |

A file put into `data/media/` is served by the nginx of `daemon-start-build` at
`https://localhost:8296/media/<name>`.

These host-side ports are compose *interpolation* values, so `.env` cannot
change them — compose reads them from the shell environment or from
`docker/.env` before any container exists (`HTTP_STATUS_HOST_PORT=18290 composer
run daemon-start`). A port written into `.env` is silently ignored: that file is
the container `env_file`.

## Stack commands

| Command | What it does |
|---|---|
| `composer run daemon-start` | start the local stack (MySQL, Mailpit, daemon, Vite dev server) |
| `composer run daemon-start-build` | the same plus the prod-parity nginx over the built artifact |
| `composer run daemon-stop` | stop the local stack |
| `composer run daemon-restart` | restart the daemon container |
| `composer run daemon-status` | daemon status via the CLI |
| `composer run cli -- admin:create <sessionToken>` | make a browser session the administrator |
| `composer run frontend:install` | `npm install` in the frontend container |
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
| `composer run test:phpunit` | run the whole PHPUnit suite |
| `composer run test:check` | frontend type-check, unit tests, lint and format check |
| `composer run test:down` | stop the test stack |

## Thin on purpose

The site carries only the owner's sign-in and Analytics. A change that switches
a framework feature on in every demo leaves this one out, and the site has no
cluster stand. The thinner the site, the cheaper its move.

## Its own repository

Planned: the site moves to its own repository, `hilos-dev/website`, and
installs Hilos as a package (HIL-2153).

## License

This project is licensed under the MIT License - see the LICENSE file in the root of the Hilos framework for details.
