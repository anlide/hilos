# Installation addresses

How a Hilos installation declares its public browser origins, language hosts,
dedicated WebSocket endpoint, and session cookie domain across the frontend
build and every daemon node. Project scaffolding, Docker stacks, and baseline
setup live in [README.md](README.md); view-framework specifics live in
[frontend-vue.md](frontend-vue.md), [frontend-react.md](frontend-react.md), and
[frontend-angular.md](frontend-angular.md).

Declaring public addresses defines where an installation is served, not which
capabilities it exposes: a public URL or path takes effect only when the project
activates the corresponding feature in `FEATURES`, or for Site MCP registers its
server in `AGENTS`, on its `backend/Hilos.php` facade.

## Available in this version

The demo Compose stacks pass one ordered `HILOS_ORIGINS` list to the frontend
build and daemon where the stack provides both. For the dev stacks and
standalone clusters, supply the same list separately to the external frontend
build and daemon deployment. The list belongs to the installation's process
environment, outside the database and node identity.

`HILOS_ORIGINS` is required in `EnvCatalogStub`, and daemon startup enforces
`InstallationOrigins::assertConfigured()` alongside required catalog keys,
`DefaultLanguage`, `LanguageAddresses`, and `SessionCookieDomain` (backed by
the shared `InstallationOrigins` / `InstallationOrigin` parser, host/origin
matching contract, and `framework/tests/Fixtures/installation-origins.json`).
In a project with `HilosFeature::I18N`, startup then compares the language
addresses with the list (`LanguageAddresses::assertListedFor()`).
Subsystems read their addresses from these sources.

- **WebSocket endpoint:** same-origin `/ws` on the page's address by default in
  Vue, React, and Angular. Vue and React builds accept `VITE_WS_URL` when the
  socket lives on a separate origin ([frontend-vue.md](frontend-vue.md),
  [frontend-react.md](frontend-react.md)); the current Angular template always
  uses `/ws` on the page's own origin ([frontend-angular.md](frontend-angular.md)).
- **Language hosts** (projects declaring `HilosFeature::I18N`):
  `HILOS_LANGUAGE_HOSTS` and `HILOS_LANGUAGE_MAIN_HOST` on every daemon node.
- **Session cookie domain:** `HILOS_SESSION_COOKIE_DOMAIN` on every daemon node
  (unset or empty keeps host-only session cookies).
- **WebAuthn passkeys** use the full canonical `HILOS_ORIGINS` list. The browser's
  origin must match an entry exactly. In a project with `HilosFeature::AUTH` the
  daemon returns the same list at `GET /.well-known/webauthn`. A new installation
  records the first host as its relying-party domain (`rpId`) in the database
  and keeps it when the list changes. See [Passkeys (WebAuthn)](#passkeys-webauthn).
- **Magic sign-in, second-factor removal cancellation and Status subscription
  links, and the OAuth callback** use the first canonical origin in
  `HILOS_ORIGINS` with `/auth/magic`, `/auth/second-factor/cancel`, `/status`,
  and `/auth/callback`, respectively.
- **SEO output of a Vue or React prerender and of an Angular static build** uses
  the first entry of `HILOS_ORIGINS` as the site address.

## Where to set the list

Set `HILOS_ORIGINS` in the shell that launches Compose or in the stack's
`docker/.env` used for Compose interpolation. When running from the demo
directory, you can select that file explicitly with `--env-file docker/.env`.
The shell value takes precedence. The service `env_file` loads application
settings into PHP containers. Frontend builders receive the address list
through their own environment and keep server settings and secrets on the
server. Use the plain `HILOS_ORIGINS` key, without a `VITE_` prefix.

- **Local.** The daemon, frontend dev server, and frontend CLI receive the
  same list. With no explicit value, the stack supplies its local browser
  addresses using the configured published ports, starting with the frontend
  dev address and then the full-stack HTTPS address. The full stack serves
  the files produced by the frontend build.
- **Dev.** The Chat, Tasks, and Polls dev stacks pass the operator's list to
  the daemon. Set the addresses of the served pages and any separate socket
  and pass the same string to the external frontend build.
- **Production and staging.** Set the external HTTPS list before running the
  daemon or the `build` profile's frontend builder. Use the port visitors open
  even when the reverse proxy connects to a different port. For an independent
  staging deployment using the production Compose file, supply its own list
  and project name. The Vue, React, and Angular builders, the Hilos website's
  among them, refuse to build without the list. See the website's
  [installation steps](../../demo/hilos-website/README.md#clean-install).
- **External build.** Pass the same string in the build process environment,
  in the same order as for every daemon. For the site address, a Vue or React
  prerender or an Angular static build needs `HILOS_ORIGINS` alone, so the
  server's `.env` stays on the server. With `APP_ENV` naming `prod` or
  `staging`, as the frontend builders of `docker-compose.prod.yml` set it, the
  build also refuses an `http://` entry.
- **Standalone cluster.** Start from `docker/cluster/standalone.env.example`
  and pass the completed file with Compose's `--env-file` when starting
  each node. Set the same explicit list for the external build. The node
  loads `.env.example`, `common.env`, and the file selected by
  `HILOS_CLUSTER_NODE_ENV`, in that order. The final `origins.env` then takes
  the list from Compose interpolation, so changing the selected node file
  preserves the installation-wide value.

When the list changes, build and redeploy the frontend with the new string
and recreate the daemon containers with that exact value. For deployments
outside Compose, restart the daemons with the updated process environment.
Keep the per-feature values required by the release you are deploying.

### Browser addresses on test stands

The test stacks supply their own lists. The test nginx and cluster entry
names are HTTPS addresses for a browser inside the stand's network. At the six
demos with both ordinary and cluster stands, their browsers use the same
frontend build and list. The first entry is the ordinary browser's
`BASE_URL` without a stand suffix. The cluster address uses the actual
`<demo>-cluster-entry${HILOS_STAND_SUFFIX:-}` container name. When the cluster
has a browser entry, its network also resolves the ordinary nginx name to
that entry.

The ordinary stands of `tasks` and `polls` each carry one additional address,
`https://tasks.test` and `https://polls.test`, with a session of its own. The
additional addresses a stand's browser opens are listed by the e2e runner in
`STAND_ADDITIONAL_ORIGINS`, beside `BASE_URL`.

A manual browser stand with a fixed published HTTPS port includes
`https://localhost:<port>`. With `NGINX_TEST_HTTPS_PORT=0`, the list omits
this address because Docker chooses the port. The ordinary stand and cluster
runner recognize zero from the shell or Compose's `docker/.env`. For a direct
cluster Compose invocation with port zero, pass the interpolation files
explicitly. For example, from a demo directory with a `docker/.env`:

```bash
NGINX_TEST_HTTPS_PORT=0 docker compose --env-file docker/.env \
  --env-file docker/test-https-port-0.env -f docker/docker-compose.cluster.yml config
```

Omit the first `--env-file` when `docker/.env` is absent. The Hilos website
test stack has no published browser HTTPS port and supplies only its test origin.

## Rollout across upcoming changes

`HILOS_ORIGINS` is required in the environment catalog (`EnvCatalogStub`) and
validated at daemon startup (`InstallationOrigins::assertConfigured()`). Keep the
per-feature keys listed under *Available in this version* set alongside the list
until their readers switch as described below.

Every statement, table row, or example caption in this chapter that describes
behavior not yet in the codebase carries `(not in the code yet — HIL-<n>)`
naming the change that implements it. Markers always appear in prose or captions
outside copyable configuration blocks so snippets stay clean to copy. Each
implementing change verifies the wording against the code and removes its own
marker in the same commit.

## Walkthrough 1: Single-origin site

The simplest production or staging deployment serves HTML pages, HTTP endpoints,
and `/ws` WebSocket upgrades from a single public HTTPS address.

Write `HILOS_ORIGINS` as one comma-separated list of public
`scheme://host[:port]` origins with the primary address first. Omit spaces,
credentials, paths, trailing slashes, query strings, and fragments. Include
the external HTTPS port when it is non-standard. The first entry sets the
origin for magic sign-in links, second-factor removal cancellation links,
Status subscription links, the Vue and React prerender, and the Angular static
build. The host of that entry also supplies the passkey domain for a new
installation when the domain is first recorded.
See *Subsystem transition and expected outputs* for the other readers.

On the standard HTTPS port, set the following value.

```dotenv
HILOS_ORIGINS=https://app.example.org
```

For an external HTTPS port of 8443, include it in the value.

```dotenv
HILOS_ORIGINS=https://app.example.org:8443
```

At daemon startup, before claiming the log directory, opening log files, or
opening any entrances, the daemon refuses to start if `HILOS_ORIGINS` is
missing, empty, or whitespace-only, has spaces or uppercase scheme/host,
contains userinfo, a path, query, or fragment, has an invalid port or
non-canonical IP host, or uses `http` when `APP_ENV` is `prod` or `staging`. Use
explicit lowercase `https://host` or `https://host:port` entries in `prod` and
`staging` so they pass that check as written.

On a single-origin site today, `VITE_WS_URL` and `HILOS_SESSION_COOKIE_DOMAIN`
stay unset. Browsers open `/ws` on the page's own origin, sending
`Origin: https://app.example.org` and `Host: app.example.org` (or
`Origin: https://app.example.org:8443` and `Host: app.example.org:8443` on port
`8443`), and the daemon issues a host-only session cookie for that host.

## Walkthrough 2: Language hosts and a separate WebSocket origin

A multi-host installation within **one trusted project** can separate its
primary application origin (`https://app.example.org`), its main language host
(`www.example.org`), per-language hosts (`de.example.org`), and a dedicated
WebSocket endpoint (`ws.example.org:8443`). Note that the main language host
does not have to be the installation's primary origin.

Pass this list to the frontend build and every daemon node.

```dotenv
HILOS_ORIGINS=https://app.example.org,https://www.example.org,https://de.example.org,https://ws.example.org:8443
```

Each entry in that ordered list has a distinct role:

- `https://app.example.org` stands **first**, so it is the installation's
  primary public origin.
- `https://www.example.org` and `https://de.example.org` are the browser page
  origins for the main language site and the German site. Include every
  language origin in use, including the main language site when it has a
  different address from the primary origin.
- `https://ws.example.org:8443` is the dedicated WebSocket endpoint written as
  an `https://` origin with its explicit `:8443` port. Use `https://` for
  `wss://` and `http://` for `ws://`, omitting the socket path. A socket
  served on the page's origin shares that entry.

### Language hosts vs. the primary origin

In a project with `HilosFeature::I18N`, configure the language hosts in the
daemon environment on every cluster node (active in this version):

```dotenv
HILOS_LANGUAGE_MAIN_HOST=www.example.org
HILOS_LANGUAGE_HOSTS=de=de.example.org
```

Both variables take **bare host names only** — no scheme, no port, and no path —
with one host per built-in language code, one language per host, and the same
values on every node of a cluster. `HILOS_LANGUAGE_MAIN_HOST` is required once
`HILOS_LANGUAGE_HOSTS` declares any pair and must not match any declared
language host; a malformed value refuses daemon startup. Each of these hosts
must also stand in `HILOS_ORIGINS` on the same scheme and port as the other
language addresses, or the daemon does not start.

Keeping `app.example.org` first in `HILOS_ORIGINS` while setting
`HILOS_LANGUAGE_MAIN_HOST=www.example.org` splits language navigation from
primary-origin links:

- **Language switch from `de.example.org` (active in this version):** Choosing a
  language that has its own host in `HILOS_LANGUAGE_HOSTS` sends the browser to
  the same path on that language host without storing a language preference.
  Choosing a language without a dedicated host of its own saves the ordinary
  preference (on the session for a guest, on the account for a signed-in user)
  and sends the browser to `HILOS_LANGUAGE_MAIN_HOST` (`www.example.org`).
- **Outbound email links** use the first entry of `HILOS_ORIGINS`
  (`https://app.example.org`). Magic sign-in uses `/auth/magic`,
  second-factor removal cancellation uses `/auth/second-factor/cancel`, and
  Status subscription confirmation and unsubscribe use `/status`.
- **Startup check against `HILOS_ORIGINS` (active in this version):** The daemon
  refuses to start when `HILOS_LANGUAGE_MAIN_HOST` or a host in
  `HILOS_LANGUAGE_HOSTS` is not a host of `HILOS_ORIGINS`. It also refuses when,
  for a listed entry of a language host, the main host or another language host
  is not listed on that entry's scheme and port: choosing a language changes only
  the host in the page's address. Without `https://de.example.org` in the list
  above, the daemon refuses with
  `Environment variable 'HILOS_LANGUAGE_HOSTS' has a host that HILOS_ORIGINS does not list in 'de=de.example.org'`.

### Separate WebSocket origin and client headers

For Vue and React frontends, point the client build at the dedicated WebSocket
endpoint (active in this version; see [frontend-vue.md](frontend-vue.md) and
[frontend-react.md](frontend-react.md)):

```dotenv
VITE_WS_URL=wss://ws.example.org:8443/ws
```

Vue and React pass `import.meta.env.VITE_WS_URL` to
`createHilosConnection({ url: import.meta.env.VITE_WS_URL })`, defaulting to
same-origin `/ws` when unset. The current Angular project template calls
`createHilosConnection()` without `VITE_WS_URL` and always uses `/ws` on the
page's own origin ([frontend-angular.md](frontend-angular.md)).

Set the full `wss://ws.example.org:8443/ws` endpoint in `VITE_WS_URL`.
Write the corresponding `https://ws.example.org:8443` origin in
`HILOS_ORIGINS`.

When a browser tab on `https://de.example.org` opens
`wss://ws.example.org:8443/ws`, the WebSocket handshake carries two different
host headers:

- `Origin: https://de.example.org` — the page origin, which the daemon reads
  (by bare hostname, ignoring scheme, port, and case) to recognize that the tab
  is on the `de` language address.
- `Host: ws.example.org:8443` — the WebSocket endpoint's host and port, which
  the daemon reads when deciding the session cookie's `Domain` attribute.

### Session cookie domain and its limits

To share one session across `app.example.org`, `www.example.org`,
`de.example.org`, and the WebSocket host `ws.example.org:8443`, declare the
parent cookie domain on every daemon node (active in this version):

```dotenv
HILOS_SESSION_COOKIE_DOMAIN=example.org
```

`HILOS_SESSION_COOKIE_DOMAIN` is chosen separately from `HILOS_ORIGINS` and
carries strict boundaries:

- **Bare multi-label domain only:** Write `example.org` with no scheme and no
  port (never an IP address or a single-label host, and never paired with a
  `__Host-` session cookie name; daemon startup refuses invalid values). Leaving
  `HILOS_SESSION_COOKIE_DOMAIN` empty keeps host-only session cookies.
- **One subdomain trust zone:** Every host equal to `example.org` or under
  `*.example.org` receives the `SameSite=Strict` session cookie (and its
  rotation ticket cookie) with `Domain=example.org`. Because every subdomain
  under `example.org` receives that session token, all hosts under the declared
  domain must belong to one trusted project — never host untrusted or
  third-party services under `HILOS_SESSION_COOKIE_DOMAIN`.
- **Dependence on the WebSocket `Host` header — log coverage does not guarantee
  shared sign-in:** At startup, every daemon logs which hosts of `HILOS_ORIGINS`
  fall under `HILOS_SESSION_COOKIE_DOMAIN` and which lie outside it (here all
  four are covered: `app.example.org (primary)`, `www.example.org`,
  `de.example.org`, and `ws.example.org`). At runtime, `SessionCookieDomain::forHost()`
  evaluates the incoming WebSocket request's `Host` header (`ws.example.org:8443`,
  stripped of `:8443` to `ws.example.org`). Shared sign-in works only when the
  socket's `Host` also equals or sits beneath `example.org` and the reverse
  proxy forwards that public `Host` header intact; coverage in the startup log
  line alone does not guarantee a shared session.
- **No shared session across independent sites:** Listing unrelated registrable
  domains together in `HILOS_ORIGINS` never merges their sessions or provides
  cross-site single sign-on. Browsers reject cookie `Domain` values outside
  the request host's site and withhold
  `SameSite=Strict` cookies on cross-site WebSocket connections, so independent
  sites always keep separate sessions.

## Walkthrough 3: Changing the primary origin and staging copies

Moving an existing installation to a new primary public address is a different
operation from standing up an independent staging copy of its database. Keep the
two cases separate so a migration preserves existing user credentials while an
isolated copy never inherits production domains.

### Same installation vs. an isolated staging copy

When migrating the **same installation** (or rehearsing that exact primary-origin
change on a staging mirror of the cutover procedure), update the first entry of
`HILOS_ORIGINS` from the previous primary origin to the new full origin,
including any non-standard port. Keep the existing language settings if they
pass the
[startup check for language addresses](#language-hosts-vs-the-primary-origin)
with the proposed list. This includes installations with no language hosts
configured. A single origin also passes the check when its host matches
`HILOS_LANGUAGE_MAIN_HOST` and `HILOS_LANGUAGE_HOSTS` is empty. If a language
host moves, update the corresponding language setting and apply it with the
new list at startup.

In this I18N example, the primary origin and the main language host move
together. `HILOS_LANGUAGE_HOSTS` is empty throughout.

```dotenv
HILOS_ORIGINS=https://old.example.org
HILOS_LANGUAGE_MAIN_HOST=old.example.org
```

Start the same installation with both new values.

```dotenv
HILOS_ORIGINS=https://new.example.net:8443
HILOS_LANGUAGE_MAIN_HOST=new.example.net
```

This removes `https://old.example.org` from `HILOS_ORIGINS`. The installation
keeps its saved `rpId` of `old.example.org`. The former domain can serve just
[`/.well-known/webauthn`](#former-rpid-domain-proxy) over HTTPS.

When running an **independent staging copy** — including a staging environment
loaded from a separate copy of the production database — treat it as its own
installation with its own environment, its own public origins, and its own
passkey relying-party domain (`rpId`). The copy takes that domain by itself: the
record names the environment it was made in, and in another environment the
first start replaces it with the host of the copy's own first `HILOS_ORIGINS`
entry. Passkeys carried over in the copy answer to the production domain and do
not sign in there. Give the copy an `APP_ENV` that names another environment.
Hilos tells apart `prod`, `staging`, `dev`, `local` and `test`, under those names
or their synonyms (`production`, `stg`, `ci` and the like), and any name it does
not recognize counts as `prod`. So the copy needs one of these other than `prod`:
in the source's environment it counts as the same installation and keeps the
production domain.
To rehearse a primary-origin change on the copy, start it on its old list first,
so that it has a domain on record to keep.

An independent staging copy has its own list.

```dotenv
HILOS_ORIGINS=https://staging.example.org
```

During a primary-origin migration, **do not** recreate the installation from
scratch, **do not** edit database rows by hand, and **do not** delete all
registered passkeys at once.

### Primary-origin migration sequence

Use the following order when moving an existing installation from
`https://old.example.org` to `https://new.example.net:8443`:

1. **Prepare before switching:**
   - **Check language addresses.** Check `HILOS_LANGUAGE_MAIN_HOST` and
     `HILOS_LANGUAGE_HOSTS` against the proposed `HILOS_ORIGINS` before
     switching. If the main language host is moving, prepare its new bare host
     name in `HILOS_LANGUAGE_MAIN_HOST` and apply it with the new list at
     startup, as in the
     [same-installation example](#same-installation-vs-an-isolated-staging-copy).
     Include the intended main host even when `HILOS_LANGUAGE_HOSTS` is empty.
     If separate language hosts are configured, include each of them too. For
     each origin used by a separate language host, list the main host and every
     language host on that origin's scheme and port. For example, switching from
     `https://de.example.net:8443` to the main host
     `new.example.net` requires `https://new.example.net:8443`. A missing
     destination fails the [daemon's startup check](#language-hosts-vs-the-primary-origin).
   - **Find the passkey domain (`rpId`).** Read `rp_id` and `environment` in
     `hilos_webauthn_rp`. The domain may be a parent such as `example.org`
     even when the old primary host was `old.example.org`. If this move also
     upgrades an installation with passkeys and no record yet, keep
     `HILOS_WEBAUTHN_RP_ID` set to the old domain until you verify the record
     in the intended environment ([Passkeys (WebAuthn)](#passkeys-webauthn)).
   - **Prepare domains, HTTPS, and reverse proxies:** Provision DNS, TLS
     certificates, and reverse proxy routing for `https://new.example.net:8443`.
     Keep HTTPS active on the `rpId` domain so its reverse proxy can forward the
     single path `GET /.well-known/webauthn` to an allowed entrance of the
     installation ([example](#former-rpid-domain-proxy)).
   - **Pre-register the new OAuth callback URL:** The callback moves together
     with the primary origin. Register the complete new callback address —
     including the port, `https://new.example.net:8443/auth/callback` — with
     every enabled OAuth provider before changing the primary origin.
   - **Drop the former OAuth callback overrides:** A non-empty
     `oauth_redirect_uri` setting saved by an earlier version is not read; it
     stays in the database and is visible in Settings. Remove
     `OAUTH_REDIRECT_URI` from the environment: it is not read either
     ([OAuth callbacks](#oauth-callbacks-and-provider-settings)).
2. **Rebuild, redeploy, and update all nodes:**
   - Pass the full `HILOS_ORIGINS` list starting with `https://new.example.net:8443`
     to the frontend build, **rebuild and redeploy the static files**, and
     recreate **every daemon container** with that same list and the matching
     language host configuration. Outside Compose, restart each daemon with
     the updated process environment.
   - **Restarting daemon nodes without rebuilding and redeploying static files
     does not fix already-emitted build outputs** (`robots.txt`, `sitemap.xml`,
     prerendered `canonical` tags, or bundled client configuration).
3. **Verify full URLs (including port) after cutover:**
   - Check the resulting URLs and documents across every subsystem against the
     full new primary origin `https://new.example.net:8443` (including `:8443`),
     comparing them with the transition tables below — including
     `https://new.example.net:8443/auth/magic?email=user%40example.org&token=<magic-token>`,
     `https://new.example.net:8443/auth/second-factor/cancel?token=<cancel-token>`,
     `https://new.example.net:8443/auth/callback`,
     `https://new.example.net:8443/sitemap.xml` in Vue/React prerender and
     Angular static builds, and `GET /.well-known/webauthn` on the `rpId` domain.
   - End-to-end verification of the live primary-origin update procedure across
     an installation is tracked separately (not in the code yet — HIL-2839).

## Subsystem transition and expected outputs

The tables and notes below map each address-dependent subsystem from its active
source today to its target behavior when the installation's primary (first)
entry in `HILOS_ORIGINS` is `https://new.example.net:8443`. Every expected URL
preserves the full primary origin including its explicit `:8443` port; markers
in `<angle-brackets>` and `user%40example.org` are synthetic placeholders.

### Emails and verification links

| Outbound link | Active source today | Transition status | Expected output for `HILOS_ORIGINS=https://new.example.net:8443` |
|---|---|---|---|
| Magic sign-in link | First canonical origin in `HILOS_ORIGINS` plus `/auth/magic` (`VerificationService` + `MagicLinkUrl::build()`) | Active | `https://new.example.net:8443/auth/magic?email=user%40example.org&token=<magic-token>` |
| Second-factor removal cancel link ("it was not me") | First canonical origin in `HILOS_ORIGINS` plus `/auth/second-factor/cancel` (`SecondFactorResetNotifier::cancelUrl()`) | Active with the token in the query string | `https://new.example.net:8443/auth/second-factor/cancel?token=<cancel-token>` |
| Status subscription confirm and unsubscribe links | First entry of `HILOS_ORIGINS` plus `/status` (`StatusSubscriptionLink::fromEnvironment()`) | Active with the token in the URL fragment | `https://new.example.net:8443/status#status-confirm=<64-hex-token>` and `https://new.example.net:8443/status#status-unsubscribe=<64-hex-token>` |

Path, parameter, and session rules:

- **Preserved parameters and fragments:** Magic sign-in links keep the existing
  RFC-3986-encoded `email` (normalized lowercase address) and `token` query
  parameters on `/auth/magic` (`AUTH_MAGIC_LINK_PATH`).
  Second-factor removal cancellation links keep the `token` query parameter on
  `/auth/second-factor/cancel` (`AUTH_SECOND_FACTOR_CANCEL_PATH`) and work
  without an authenticated session because the token in the link is the whole
  proof. Status subscription confirmation and unsubscribe links keep their
  64-character hexadecimal secret strictly inside
  the URL fragment (`#status-confirm=…` and `#status-unsubscribe=…`), never in
  the query string or path.
- **Two completion choices from one magic-link email:** Every magic-link email
  carries both a clickable link and a 6-digit companion code for the same
  sign-in request (`confirmMagicLink` vs. `confirmMagicLinkCode`):
  - **Open the link on the primary site:** Clicking the link opens `/auth/magic`
    on the primary origin (`https://new.example.net:8443`) and signs in the
    session of that browser tab on the primary site.
  - **Enter the code in the originating tab:** Typing the 6-digit companion code
    into the waiting screen completes sign-in directly inside the originating
    tab on the address where the user started.
- **Independent sessions do not merge:** Sign-in finishes only in the session of
  whichever option the user completes. If the primary origin and the originating
  tab sit on independent sites that do not share `HILOS_SESSION_COOKIE_DOMAIN`,
  their sessions remain separate and are never combined.

### Passkeys (WebAuthn)

| Passkey surface | Active source today | Transition and retirement | Expected behavior for `HILOS_ORIGINS=https://new.example.net:8443` |
|---|---|---|---|
| Relying-party ID (`rpId`) | The one row of `hilos_webauthn_rp`: the domain and the environment (`APP_ENV`) it was recorded in (`WebAuthnRpIdResolver`, read by `WebAuthnConfig::fromEnv()`, bound via `SHA-256(rpId)`) | Active; recorded from the host of the first `HILOS_ORIGINS` entry and kept when the list changes. `HILOS_WEBAUTHN_RP_ID` has left the environment catalog and is read only for an installation that has passkeys and no record yet | Migrated installation keeps its recorded `rpId` (for example, `old.example.org`); a staging copy with an `APP_ENV` of its own records the host of its own first entry (for example, `staging.example.org`) |
| Related Origin Requests document | `HILOS_ORIGINS` — `GET /.well-known/webauthn`, answered by the daemon of a project with `HilosFeature::AUTH` (`WebAuthnRelatedOriginsHandler`) | Active; public, needs no session, and reads the list on every request. It has to be reachable over HTTPS on the `rpId` domain | `200` `application/json` returning `{"origins":["https://new.example.net:8443"]}`, forwarded by the `rpId` domain's proxy for that path alone |
| Allowed ceremony origins | `WebAuthnConfig::isAllowedOrigin()` matches `clientDataJSON.origin` exactly against the canonical entries of `HILOS_ORIGINS` | Remove `HILOS_WEBAUTHN_ORIGIN`. Its value has no effect, even when still set. | The server accepts `https://new.example.net:8443` as the ceremony origin. Keeping `old.example.org` as the `rpId` grants no access from the old origin. |

Operational boundaries for passkeys during and after a move:

- **Where `rpId` is stored and when it changes:** A passkey answers only to the
  `rpId` domain it was registered under, so the installation records that domain
  instead of deriving it from `HILOS_ORIGINS` on every read. The record is the
  one row of `hilos_webauthn_rp`, a table that comes with `HilosFeature::AUTH`.
  The users library writes it on its start and checks it before every passkey
  ceremony; everything else only reads it.
  - **Recorded in this environment:** the recorded domain holds, whatever
    `HILOS_ORIGINS` says now.
  - **Recorded in another environment** (a raw copy of the database opened where
    `APP_ENV` names a different one): the row is overwritten with the host of
    this installation's first `HILOS_ORIGINS` entry. `HILOS_WEBAUTHN_RP_ID` is
    not read.
  - **Not recorded yet:** the host of the first `HILOS_ORIGINS` entry is
    recorded, unless passkeys are already registered and the next rule applies.
- **Upgrading an installation that already has passkeys.** If the domain has
  yet to be recorded, keep `HILOS_WEBAUTHN_RP_ID` set to its previous bare
  domain, without scheme or port. A missing or invalid value makes the users
  library record the first host in `HILOS_ORIGINS`, and passkeys registered
  under any other domain stop working.

  Remove the variable **only after verifying** both fields in `hilos_webauthn_rp`.
  The `rp_id` must hold the old domain and `environment` must match the intended
  environment (for example, `prod` for `APP_ENV=production`). A failed startup
  check prevents the users library from recording the domain. Keep the variable
  in place while correcting the configuration and retrying. Once the record
  exists the library ignores the variable. [Restoring a backup](#restoring-a-backup-with-passkeys)
  taken before the record existed may call for it again. An installation
  without passkeys ignores the variable.
- <a id="restoring-a-backup-with-passkeys"></a>**Restoring a backup:** A
  production backup restored into production brings back the passkeys, and their
  recorded domain when the archive was taken after that domain had been recorded.
  - **Archive taken before the record existed:** it brings the passkeys back
    without a domain — the restore is allowed, and the migrations create
    `hilos_webauthn_rp` empty. If the domain of those passkeys is not the host of
    the first `HILOS_ORIGINS` entry (it is a parent domain, or the installation
    has moved since), set `HILOS_WEBAUTHN_RP_ID` to that bare domain again
    **before restoring** the archive, and remove it once `hilos_webauthn_rp`
    holds the domain. Do not leave it until the next start: a running users
    library records the domain before the first passkey ceremony, without waiting
    for a restart, and the variable does not replace that record. A running
    daemon reads `.env` afresh for this variable, while a value set in the
    process environment reaches it only if the daemon is restarted with it before
    the restore.
  - **Anonymizing restore:** it empties `hilos_webauthn_rp` together with the
    passkeys, and the installation then records its own domain.
- **No hand edits:** Do not create or change the row by hand. Passkeys registered
  under one domain do not sign in once the row names another.
- **Public `GET /.well-known/webauthn` on the `rpId` domain:** On the `rpId`
  domain over HTTPS, `GET /.well-known/webauthn` must be reachable publicly
  without a session and return `200` with `Content-Type: application/json` in
  the W3C WebAuthn Level 3 Related Origin Requests format
  (`https://www.w3.org/TR/webauthn-3/#sctn-related-origins`). The daemon of a
  project with `HilosFeature::AUTH` answers it with the entries of `HILOS_ORIGINS`
  in their declared order and `Cache-Control: no-store`; any other method on that
  path gets `404`.

  Example `200` `application/json` response body for a single-entry list
  `HILOS_ORIGINS=https://new.example.net:8443`:

  ```json
  {"origins":["https://new.example.net:8443"]}
  ```

  <a id="former-rpid-domain-proxy"></a>When the installation has moved away from
  the `rpId` host, keep HTTPS on the former domain and configure its reverse proxy
  to forward **only** that exact path (`/.well-known/webauthn`) to an allowed
  entrance of the installation. For nginx, with `old.example.org` as the former
  domain:

  ```nginx
  server {
      listen 443 ssl;
      server_name old.example.org;

      ssl_certificate     /etc/nginx/ssl/old.example.org.pem;
      ssl_certificate_key /etc/nginx/ssl/old.example.org.key;

      location = /.well-known/webauthn {
          proxy_pass https://new.example.net:8443;
          proxy_ssl_server_name on;
          proxy_set_header Host new.example.net:8443;
      }

      location / {
          add_header Cache-Control "no-store" always;
          return 404;
      }
  }
  ```

  `Host` names the allowed entrance here, port included, instead of passing on
  the former domain. The former domain itself stays out of `HILOS_ORIGINS`:
  serving `/.well-known/webauthn` on it does **not** grant the old domain general
  admission as an application or WebSocket origin. The chat test stand runs the
  same proxy (`demo/chat/tests/e2e/former-webauthn-rp.conf`).

  The daemon checks this request like every other: a proxy that leaves the former
  domain in `Host` gets `421`. Re-verify `GET /.well-known/webauthn` through the
  former domain's proxy after each update of the daemon, so the forwarded request
  still lands on an allowed entrance and returns `200` `application/json`.
- **Exact origin matching.** For account creation, profile enrollment, sign-in
  and action confirmation, list each browser origin in `HILOS_ORIGINS`,
  including language addresses. Parsing the list removes duplicates and default
  ports. The server compares the browser's `clientDataJSON.origin` verbatim.
  An entry of `https://app.example.org:443` therefore allows
  `https://app.example.org`, and `https://pl.example.org:8443` requires that
  exact port. There is no implicit localhost entry.
- **Using a key after a move.** To sign in to the same account with the
  original key on `https://new.example.net:8443`, keep the recorded `rpId`
  and serve the updated list over HTTPS on that domain as described above.
  This cross-domain move requires a client that supports Related Origin
  Requests. Check the browser, platform authenticator and passkey manager
  together. Keep another sign-in method available for unsupported clients.

### OAuth callbacks and provider settings

Every OAuth provider returns the popup to one address: `/auth/callback` on the
first entry of `HILOS_ORIGINS`, its port included. The daemon computes it in
`OAuthConfigResolver` and sends it as `redirect_uri` in the authorization
request and in the code exchange. Register that same URL with the provider.
No setting and no other environment variable changes it.

Earlier versions took the callback from the `oauth_redirect_uri` setting or the
`OAUTH_REDIRECT_URI` environment variable. Neither is read now. A saved setting
stays in the database: Settings lists it as a key outside the catalog, and an
administrator can delete it there. Remove the variable from the environment. If
either named another address, register the computed one with every enabled
provider before upgrading.

Vue, React and Angular OAuth sign-in already support a callback on another
configured origin from the one where sign-in started, including when those
origins use independent browser sessions. The return continues the same attempt in its open
initiating tab, including first consent and repeat sign-in. If that tab closes before the
return is delivered, the return window continues through the ordinary form only
when it has the original session. With a separate session, it shows an
unfinished sign-in and `Back to sign in`; the attempt is not handed to another
session. After upgrading from a version that used the previous OAuth state
format, start any unfinished attempt from that version again. Existing sessions
and account links continue to work.

OAuth separates **where the provider redirects** from **where the user's attempt
finishes**:

1. **Provider return to the primary `/auth/callback`:** Every OAuth provider
   redirects to `<primary-origin>/auth/callback` (`AUTH_OAUTH_CALLBACK_PATH`) —
   for example, `https://new.example.net:8443/auth/callback`.
2. **Completion of the specific attempt in the originating tab:** Vue, React and
   Angular sign-in already complete the attempt in its originating tab, even when
   it started on another origin in `HILOS_ORIGINS` with an independent browser
   session. Vue, React and Angular account linking also complete their specific
   attempt in the originating profile tab for the person who started it, including
   when the callback returns on another declared origin and its window uses a
   separate browser session.

| OAuth component | Active behavior today | Transition and retirement | Expected behavior for `HILOS_ORIGINS=https://new.example.net:8443` |
|---|---|---|---|
| Backend redirect URI resolution | First entry of `HILOS_ORIGINS` plus `/auth/callback` (`OAuthConfigResolver::resolveRedirectUri()`) | Active. `oauth_redirect_uri` and `OAUTH_REDIRECT_URI` are retired and not read; all other provider settings (client IDs, secrets, enabled flags, endpoints) are preserved | Daemon always resolves and sends `https://new.example.net:8443/auth/callback` |
| Vue OAuth sign-in | Attempt-specific popup return to the originating Vue tab across configured origins | Active: both the primary callback and delivery to the originating tab | The provider redirects to `https://new.example.net:8443/auth/callback`; the originating Vue tab completes sign-in |
| Vue OAuth account linking | The callback can return on the same or another declared origin, even when its window has a separate browser session; the originating profile tab completes the specific attempt for the person who started it | If the originating tab closes before it receives the provider's return, start again from that profile, even if both windows share a session. An exchange the server has already accepted continues after the tab closes. The local continuation described above applies to sign-in only | The provider redirects to `https://new.example.net:8443/auth/callback`; the originating profile tab completes the attempt for its original person |
| React OAuth sign-in and account linking | Sign-in: attempt-specific popup return to the originating React tab across configured origins. Linking: the callback can return on the same or another declared origin, even when its window has a separate browser session; the originating profile tab completes the specific attempt for the person who started it | Active: both the primary callback and delivery to the originating tab. If the originating tab closes before a linking return is delivered, start again from that profile, even if both windows share a session. An exchange the server has already accepted continues after the tab closes. The local continuation described above applies to sign-in only | The provider redirects to `https://new.example.net:8443/auth/callback`; the originating React tab completes sign-in, and the originating profile tab completes linking for its original person |
| Angular OAuth sign-in and account linking | Sign-in: attempt-specific popup return to the originating Angular tab across configured origins. Linking: the callback can return on the same or another declared origin, even when its window has a separate browser session; the originating profile tab completes the specific attempt for the person who started it | Active: both the primary callback and delivery to the originating tab. If the originating tab closes before a linking return is delivered, start again from that profile, even if both windows share a session. An exchange the server has already accepted continues after the tab closes. The local continuation described above applies to sign-in only | The provider redirects to `https://new.example.net:8443/auth/callback`; the originating Angular tab completes sign-in, and the originating profile tab completes linking for its original person |
| Vue admin redirect URI display | The read-only Return address card shows the effective redirect URI supplied by the server and its source | Active: the card shows the callback computed from the primary origin | Shows `https://new.example.net:8443/auth/callback` |
| React admin redirect URI display | The read-only Return address card shows the effective redirect URI supplied by the server and its source | Active: the card shows the callback computed from the primary origin | Shows `https://new.example.net:8443/auth/callback` |
| Angular admin redirect URI display | The read-only Return address card shows the effective redirect URI supplied by the server and its source | Active: the card shows the callback computed from the primary origin | Shows `https://new.example.net:8443/auth/callback` |

At cutover, compare the read-only callback URI displayed in the Vue, React,
or Angular admin with the redirect URI
registered in every enabled provider's console and the decoded `redirect_uri`
parameter sent on live OAuth requests.
All three should match the full computed address, including the scheme, port,
and path, as in `https://new.example.net:8443/auth/callback`.

### Build outputs and static SEO files

| Build artifact | Active source today | When legacy source is retired | Expected output for `HILOS_ORIGINS=https://new.example.net:8443` |
|---|---|---|---|
| `robots.txt` and `sitemap.xml` (Vue and React prerender); on the Hilos website also the prerendered `canonical`, `og:url`, and `og:image` addresses | First entry of `HILOS_ORIGINS` (`resolveSiteOrigin()` from `@hilos/prerender`) | Retired: neither `HILOS_SITE_ORIGIN` nor an `https://localhost` fallback determines the site address | `Sitemap: https://new.example.net:8443/sitemap.xml` in `robots.txt`, `<loc>https://new.example.net:8443/...</loc>` in `https://new.example.net:8443/sitemap.xml`, and, on the Hilos website, `https://new.example.net:8443/...` in emitted `canonical` links |
| Angular static SEO files (`public/robots.txt` and `public/sitemap.xml`) | First entry of `HILOS_ORIGINS`, which the build writes over the `https://localhost` address in the copies of the files inside `dist` | Retired: the `https://localhost` entries written in the files under `public/` do not determine the site address of a build | `Sitemap: https://new.example.net:8443/sitemap.xml` in `robots.txt` and `<loc>https://new.example.net:8443/...</loc>` entries in `https://new.example.net:8443/sitemap.xml` |

Build and verification rules:

- **Restarting does not rewrite static files:** Because `robots.txt`,
  `sitemap.xml`, and prerendered `<link rel="canonical">` tags are emitted at
  build time, restarting daemon nodes without rebuilding and redeploying the
  frontend leaves previously built URLs in place. Rebuild and redeploy static
  assets when the installation list changes, with the current build origin
  configured as shown in the table. Reordering the list changes the output of
  the next Vue or React prerender or Angular static build.
- **A refused list leaves the previous build in place:** in a Vue or React
  prerender project and in an Angular one, `prebuild` checks `HILOS_ORIGINS`
  before `vite build` or `ng build` empties `dist`, so a missing or refused list
  leaves the previous `dist` untouched.
- **Check full URLs including port after changing or reordering origins:** After
  rebuilding with `HILOS_ORIGINS=https://new.example.net:8443`, verify:
  - `Sitemap: https://new.example.net:8443/sitemap.xml` in `robots.txt` for
    Vue/React prerender and Angular static builds;
  - `<loc>https://new.example.net:8443/...</loc>` entries (such as `/`,
    `/about`, `/terms`, `/privacy`, `/license`) inside
    `https://new.example.net:8443/sitemap.xml` for Vue/React prerender and
    Angular static builds;
  - on the Hilos website, emitted
    `<link rel="canonical" href="https://new.example.net:8443/...">` tags
    carrying the full origin and `:8443` port.
- **Same pages and indexing rules:** In the Vue and React prerender and in the
  Angular static build the first entry of `HILOS_ORIGINS` sets only the origin
  prefix; the set of public pages and the indexing rules (`User-agent: *`,
  `Allow: /`) do not depend on it.

## Proxy configuration before enforcement

The daemon refuses HTTP requests and WebSocket upgrades by `Host` and `Origin`, and
[nothing turns that off](#final-stage-http-and-websocket-hostorigin-enforcement).
Configure reverse proxies, internal file gateways, and local development proxies
**before** they carry traffic, so every proxied HTTP request and `/ws` upgrade
reaches the daemon with the visitor's public `Host` (including any non-standard
port) and client-supplied `Origin` intact. The nginx templates, file gateways,
and development proxies of the demos forward both headers this way. The proxies
of your project and the web server in front of them owe the same.

Header-forwarding and boundary rules:

- **Preserve external `Host` (with port) and incoming `Origin` everywhere:**
  Forward the external `Host` header — keeping its explicit `:port` whenever the
  public origin uses a non-standard port — and pass through any incoming
  `Origin` header unchanged in every location that proxies to the daemon: the
  `/ws` upgrade, `/_hilos/file`, `/_hilos/data-export`,
  `/_hilos/legal-acceptances-export`, `/.well-known/webauthn`, and any HTTP route
  of your project. A demo proxies only those of the named paths it serves. A route
  beyond them needs a location of its own with the same header. The demos' nginx
  keeps `/.well-known` out of the trailing-slash redirect and answers every path
  there other than `/.well-known/webauthn` with `404` instead of the application
  shell. Development proxies and internal file-serving
  gateways follow the same rule, so a file download keeps the public `Host` and
  port in local and test environments as well.
- **A client that dials the proxy by address still names the installation:** A
  readiness check or a script that connects to the proxy by IP address or by an
  internal name sends an address from `HILOS_ORIGINS` in `Host`. The cluster
  harness opens `/ws` this way: `entry_upgrade()` in
  `framework/docker/cluster/control.py` connects to the IP address of the entry
  and sends the entry's name, which the stand lists in `HILOS_ORIGINS`.
- **Monitoring and probes that call the daemon directly do the same:** Connect
  to the node by any address and send an address from `HILOS_ORIGINS` in `Host`.
  A request with any other `Host` gets `421`, `GET /status` included.
- **Never widen `HILOS_ORIGINS` with internal service addresses:**
  Each entry in `HILOS_ORIGINS` is an entrance from the browser's network.
  Do not add internal probe, peer, upstream, database, SMTP, emulator, or
  command-channel addresses. This includes loopback proxy targets and
  internal Docker service addresses such as `http://chat-local:8090`,
  `http://chat-local:8092`, and `http://chat-files-local`. A proxy that forwards
  `Host` as it came needs none of them in the list.
- **Forward `Host` the way the demo proxies do:**
  - **Nginx (`demo/chat/docker/nginx.conf.template`):** Every proxied location
    (`/.well-known/webauthn`, `/_hilos/data-export`,
    `/_hilos/legal-acceptances-export`, `/ws`, and `/_hilos/file`, as well as
    `/_hilos/file` in `demo/chat/docker/nginx.files-local.conf`) sets
    `proxy_set_header Host $http_host;`. `$http_host` is the header as the
    browser sent it, so `Host: app.example.org:8443` and
    `Host: ws.example.org:8443` arrive with their port. `$host` drops the port,
    `$server_port` is the port nginx listens on rather than the one the visitor
    opened, and a location without a `Host` line sends the name of its upstream,
    such as `chat-local:8090`. `Origin` needs no line: nginx passes on the
    request headers it is not told to change.
  - **Vite development proxy (`demo/chat/frontend/vite.config.ts`):** Every entry
    (`/status-data`, `/_hilos/data-export`, `/.well-known/webauthn`,
    `/_hilos/legal-acceptances-export`, `/ws`, and `/_hilos/file`) is an object
    with its `target`, and `/ws` adds `ws: true`. Vite then keeps the browser's `Host` and `Origin`.
    `changeOrigin: true` would put the host and port of the target, such as
    `chat-local:8090` or `chat-files-local`, in place of the browser's. An entry
    written as a bare string (`'/ws': 'http://…'`) turns `changeOrigin` on by
    itself, so write the object. The Angular demos write their entries in
    `frontend/proxy.conf.json`, also as objects without `changeOrigin`.
  - **What holds the demos to it:**
    `framework/tests/Unit/Environment/DemoProxyHostGuardTest.php` reads the nginx
    files and the development proxy configurations of every demo. It refuses any
    other `Host` line, a `proxy_pass` without one, and `changeOrigin`; a
    bare-string entry it does not notice. It reads files and sends no request,
    and it does not see the proxies of your project: compare there the `Host` a
    browser sent with the one the daemon received.
- **Narrow forwarding on a former `rpId` domain:** When a migrated installation
  serves `GET /.well-known/webauthn` on its previous passkey `rpId` domain, the
  reverse proxy on that former domain forwards **only** that exact path to an
  allowed entrance of the installation, so the daemon receives an allowed `Host`
  without admitting the retired domain as a general HTTP or WebSocket origin.
- **Project-owned web-server and domain duties:** DNS records, TLS certificates,
  virtual-host `server_name` blocks, `www` vs. bare-domain canonicalization,
  HTTP-to-HTTPS or host-to-host redirects, and web-server static or error pages
  stay under the project's and operator's control.

## Final stage: HTTP and WebSocket host/origin enforcement

Supply the same ordered list to the frontend build and every daemon node.

**The refusals are on in every daemon and have no switch.** Every proxy in front
of the daemon has to forward the external `Host` with its port and `Origin` from
the start, as the [demo proxies](#proxy-configuration-before-enforcement) do. Both
entrances check `Host` and any present `Origin` against `HILOS_ORIGINS`:

- **HTTP requests.** The daemon builds its router with the check required
  (`DaemonManager::boot()`). `HttpRouter::route()`
  (`framework/backend/API/Router/HttpRouter.php`) finds the route and compares both
  headers with the list before anything answers: a handler of the framework or the
  project, an agent, or the `404` of an address without a route
  (`framework/tests/Unit/HttpRouterTrafficTest.php`). Each following request on a
  kept connection is checked too, and a refusal leaves the connection open under
  the ordinary keep-alive rules. A `GET` or `DELETE` to a mounted
  [Site MCP](../agents/architecture/site-mcp.md#which-requests-reach-site) address
  that no route of the project answers takes the check first too, and only a
  request that passes it gets HTTP `405 Method Not Allowed`
  (`framework/tests/Unit/HttpRouterMcpAddressTest.php`). A request that cannot be
  read never reaches the router and keeps its `400`, `411`, `413` or `431`.
- **The WebSocket handshake.** `WebSocketClient::handleHandshake()`
  (`framework/backend/Socket/Client/WebSocketClient.php`) makes the check before
  it sends `101 Switching Protocols`, mints or rotates a session token, or creates
  a session. A refused upgrade gets an ordinary HTTP response, after which the
  daemon closes the connection; it **never sends a WebSocket refusal frame**. The
  chat e2e holds this through a real nginx, the port of `Host` included
  (`demo/chat/tests/e2e/tests/connection.spec.ts`).

### Finding a forgotten address in the daemon log

A socket that does not open after an address was added or a proxy was changed is
looked up in `daemon.log` of the node that took the connection. Search for
`is not listed in HILOS_ORIGINS`: the warning names the header and its value as
the daemon received it.

```text
WARNING: Error in client read handler for WebSocket Server: Hilos\Socket\WebSocket\Exception\HandshakeAddressRefusedException in HandshakeAddressRefusedException.php:55 - WebSocket handshake failed: Host "ws.example.org" is not listed in HILOS_ORIGINS
```

- **An address of yours that the list lacks**, in `Host` or in `Origin`: add it to
  `HILOS_ORIGINS` on every daemon node and restart the daemons.
- **`Host` without the port the visitor opened, or with an internal name:** the
  list is right and a proxy on the way changed the header; see
  [Proxy configuration before enforcement](#proxy-configuration-before-enforcement).
- **`Host header is missing`:** the request named no host at all.

One node writes at most three such lines a minute and counts the rest, whatever
addresses they named. When the minute is over, one more line says how many were
held back:

```text
Suppressed 12 more Hilos\Socket\WebSocket\Exception\HandshakeAddressRefusedException failures for WebSocket Server in the last 60 seconds
```

An address you look for may be among those: open the page again after that line
and read the next ones (`framework/backend/Utils/ClientReadFailureLog.php`).

### HTTP and WebSocket response summary

In the table and the rules below it, a mounted `POST /mcp` stands also for a `GET`
or `DELETE` to that address without a route of its own. When a project route
matches such a request, it is one of the other HTTP routes. An address without a
route follows the rows of the other HTTP routes, and a request that passes the
gate there gets `404`.

| Surface and route | Incoming `Host` | Incoming `Origin` | Daemon response / next step |
|---|---|---|---|
| Mounted `POST /mcp` | Absent or unrecognized — not in `HILOS_ORIGINS` (even when `Origin` is also unrecognized) | Absent, allowed, or unrecognized | Refused immediately with HTTP `421 Misdirected Request` before agent parking; `Host` takes priority over `Origin` |
| HTTP routes other than a mounted `POST /mcp` | Absent or unrecognized — not in `HILOS_ORIGINS` (even when `Origin` is also unrecognized) | Absent, allowed, or unrecognized | Refused immediately with HTTP `421 Misdirected Request` before route handling; `Host` takes priority over `Origin` |
| WebSocket upgrade (`/ws`) | Absent or unrecognized — not in `HILOS_ORIGINS` (even when `Origin` is also unrecognized) | Absent, allowed, or unrecognized | Refused on the HTTP handshake with `421 Misdirected Request` before `101 Switching Protocols` and session creation; no WebSocket refusal frame |
| HTTP routes other than a mounted `POST /mcp` | Allowed by `HILOS_ORIGINS` | Present, not in `HILOS_ORIGINS` | Refused immediately with HTTP `421 Misdirected Request` before route handling |
| Opt-in `POST /mcp` route when mounted by the project | Allowed by `HILOS_ORIGINS` | Present, not in `HILOS_ORIGINS` | Narrow exception: refused with HTTP `403 Forbidden` instead of `421` (applies only when the project mounts `POST /mcp`) |
| WebSocket upgrade (`/ws`) | Allowed by `HILOS_ORIGINS` | Present, not in `HILOS_ORIGINS` | Refused on the HTTP handshake with `421 Misdirected Request` before `101 Switching Protocols` and session creation; no WebSocket refusal frame |
| Mounted `POST /mcp` | Allowed by `HILOS_ORIGINS` | Absent, or present and matching the same or another entry in `HILOS_ORIGINS` | Passes the host/origin gate (`Host` check suffices when `Origin` is omitted) and proceeds to the MCP protocol checks; `200` is not guaranteed. A `GET` or `DELETE` without a route of its own gets `405` here |
| HTTP routes other than a mounted `POST /mcp` (including `GET /.well-known/webauthn`) | Allowed by `HILOS_ORIGINS` | Absent | Passes the host/origin gate (`Host` check suffices when `Origin` is omitted) and proceeds to ordinary route, method, and authorization checks; `200` is not guaranteed |
| WebSocket upgrade (`/ws`) | Allowed by `HILOS_ORIGINS` | Absent | Passes the host/origin gate (`Host` check suffices when `Origin` is omitted) and proceeds to ordinary WebSocket upgrade and protected-mode checks; `101` is not guaranteed |
| HTTP routes other than a mounted `POST /mcp` | Allowed by `HILOS_ORIGINS` | Present, matches the same or another entry in `HILOS_ORIGINS` | Passes the host/origin gate and proceeds to ordinary route, method, and authorization checks; `200` is not guaranteed |
| WebSocket upgrade (`/ws`) | Allowed by `HILOS_ORIGINS` (for example, `ws.example.org:8443`) | Present, matches the same or another entry in `HILOS_ORIGINS` (for example, `https://de.example.org` in Walkthrough 2) | Passes the host/origin gate and proceeds to ordinary WebSocket upgrade, session, and protected-mode checks; `101` is not guaranteed |

Key rules when reading or testing these responses:

- **`Host` takes priority over `Origin`:** On a mounted `POST /mcp`, an
  unrecognized `Host` returns `421` rather than `403` even when `Origin` is also
  invalid. On every other HTTP route, an unrecognized `Host` likewise returns
  `421` even when `Origin` is also invalid.
  On `/ws` upgrades, an unrecognized `Host` likewise returns `421` on the HTTP
  handshake before `101` even when `Origin` is also invalid.
- **Narrow `403` exception on `POST /mcp` only when mounted:** When a project
  mounts the opt-in `POST /mcp` route, an allowed `Host` paired with a foreign
  `Origin` returns `403` instead of `421`.
  Mentioning `POST /mcp` here does not enable or promise Site MCP on every site:
  projects that do not mount `POST /mcp` have no `/mcp` endpoint.
- **Two different allowed entries from `HILOS_ORIGINS` are valid together:** On
  WebSocket upgrades, `Host` may match one entry in `HILOS_ORIGINS` while
  `Origin` matches another — as in Walkthrough 2, where a page on
  `https://de.example.org` opens `/ws` with `Origin: https://de.example.org` and
  `Host: ws.example.org:8443`. A cross-origin
  request between two entries of `HILOS_ORIGINS` that sends both headers
  passes the gate on a mounted `POST /mcp` and on every other HTTP route.
- **Passing the gate does not guarantee `200` or `101`:** An allowed `Host`
  with an absent or allowed `Origin` only clears the host/origin check. The
  request still has to satisfy normal route existence, HTTP method, payload
  limits, session or bearer authentication, WebSocket upgrade headers, and
  protected-mode admission.
- **Re-verify `GET /.well-known/webauthn` after an update:** On an
  installation that migrated away from its passkey `rpId` domain, test
  `GET /.well-known/webauthn` on the `rpId` domain again after each update of the
  daemon to confirm that the former domain's proxy forwards that single path to
  an allowed entrance and still returns `200` `application/json`. A `421` there
  means the proxy sends a `Host` outside the list.
