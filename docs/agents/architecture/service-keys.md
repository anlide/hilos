# Architecture: Service Keys

Read this when declaring a key to an outside service, making it settable,
showing it in the section that uses it, or activating Integrations. These
rules are written ahead of the code for epic HIL-2415. Each rule for upcoming
behavior carries the marker of the leaf that implements it.

## What A Service Key Is

A service key is a credential the installation uses to identify itself to an
outside service. Passwords, tokens, API keys, private keys and client secrets
qualify. In a username/password pair, the username is a service key too. For
example, the mail channel already treats the SMTP username as a secret field.

The shared catalog lists these keys when the project has their consumers.

| Key | Outside service | Section that uses it |
|---|---|---|
| `MAIL_SMTP_USERNAME` | SMTP server | Communications · Email |
| `MAIL_SMTP_PASSWORD` | SMTP server | Communications · Email |
| `SMS_API_KEY` | SMS gateway | Communications · SMS |
| `SMS_API_PASSWORD` | SMS gateway | Communications · SMS |
| `VAPID_PRIVATE` | Web Push service | Communications · Push |
| `TELEGRAM_GATEWAY_TOKEN` | Telegram Gateway | Verification codes |
| `LLM_EXTERNAL_API_KEY` | OpenAI-compatible service | Settings |
| `LLM_OPENAI_API_KEY` | OpenAI | Settings |
| `LLM_CLAUDE_API_KEY` | Claude | Settings |
| `BACKUP_SHIP_SSH_KEY` (path to the private key file) | Off-site backup destination | Backups |
| `WATCHDOG_ALERT_SMTP_USERNAME` | Watchdog alert SMTP server | The node watchdog's alert mail |
| `WATCHDOG_ALERT_SMTP_PASSWORD` | Watchdog alert SMTP server | The node watchdog's alert mail |
| `oauth:<provider>` | The project's OAuth provider | Security · OAuth providers |

For `BACKUP_SHIP_SSH_KEY`, “Set” means the sensitive path is configured,
“Not set” leaves SSH to use its agent or a default key, and checking either
state requires no read of the key file.

Internal secrets are credentials the installation uses within its own systems.
List them only in Daemon:

- `DB_PASSWORD`
- `DB_ROOT_PASSWORD`
- `DB_SECONDARY_PASSWORD`
- `HILOS_WEBAUTHN_CHALLENGE_SECRET`
- `OAUTH_STATE_SECRET`

Public identifiers that the browser needs stay in their section. The OAuth
Client ID travels in the authorization URL and stays in Security along with
Scope. The browser uses `VAPID_PUBLIC` to subscribe to push notifications.

## Who Declares A Key

The framework's `ServiceKeyCatalogStub` declares keys by environment variable
name. Each entry has a `label` and a `service`. A framework entry uses `use`
to name its framework consumer. A project entry can use `page` to name the
page that uses the key. The section address carries the page key alone. At
startup, validation checks that the project serves the page and gives it a
label in the page catalog. It also rejects pages that only host actions. The
project is responsible for opening the address from the page key. When the
address needs a route parameter, the browser shows the label as plain text,
as it does for dashboard cards. The page's view supplies the context it needs
after navigation, just as when opened from the menu.

An entry can declare at most one of `use` and `page`. A project adds its own
entries with `array_replace(ServiceKeyCatalogStub::getCatalog(), [...])` in
its catalog provider and sets `SERVICE_KEY_CATALOG` on its Hilos facade.

The project's [OAuth provider directory](../../../framework/backend/Auth/OAuth/OAuthProviderDirectory.php)
contributes one `Client secret · <provider>` row per provider. The provider declaration's
`envClientSecretKey` supplies the row's env source as a project variable name
or an env catalog constant, and `null` leaves the row without an env source.
`OAUTH_<P>_CLIENT_SECRET` is an example of a demo's naming convention. The
catalog lists the credential once under its provider.

Integrations shows **API key · OpenAI-compatible service**, **API key ·
OpenAI**, and **API key · Claude**. The declarations in `ServiceKeyCatalogStub`
keep their labels, Settings links and environment variable names.
`ModelProviderServiceKeys` supplies those same rows with the effective
source for `external`, `openai`, and `claude`, respectively. See
[profile resolution](llm-routing.md#2-resolution-env-defaults-settings-override).

The connector registry owns connector keys under HIL-203. Billing declares
its payment keys when that section is built.

## The Value Never Reaches A Browser

Never send the stored or resolved value to a browser, even in part. This applies
to every screen, table row and socket reply. Integrations shows whether the
key is set and where it comes from.

Keep service key values in env or the key owner's storage.
Declare the env variable a key rests on as `sensitive` in the environment
catalog. Daemon may show “set · N chars” or “not set”. See
[What Never Leaves A Node](daemon-section.md#what-never-leaves-a-node).
The two SMTP usernames, `MAIL_SMTP_USERNAME` and
`WATCHDOG_ALERT_SMTP_USERNAME`, are marked `sensitive`.
At startup, topology validation checks the project's final environment catalog,
including overrides. Every env variable named by a service key or an OAuth
client secret must be declared there with `sensitive` set to `true` and `type`
set to `string`. Startup rejects `per_node: true` for both kinds of key.
Omit `default_value` or set it to `''`. When `default_value`
is omitted, leave `throw_if_missing` unset or set it to `false`. Startup
rejects `null` and nonempty default values.

A key is never a settings row. The Settings table sends those rows to the
browser, and the `Setting` entity opts its table into the change log.

The OAuth provider's `client_secret` column shows the storage boundary.
`@object-exclude` keeps it outside the object, view and cross-worker row
sync. Only the provider's own primitives read and write it, and its `_pii`
entry specifies `NULLIFY` for an anonymized restore. See
[OAuthProvider.php](../../../framework/backend/Database/Entity/Item/OAuthProvider.php).
Apply that boundary to every settable key. Declare its column Secret in
`_journalSecrets` so the journal records neither its value nor the fact of
its change, and use `NULLIFY` in `_pii` to clear the column in the restored
database during an anonymized restore.
See the [journal column modes](change-log.md#what-an-entity-declares) and
[restore strategies](backup-anonymization.md#the-seven-strategies).
The backup archive retains the value.
See [Anonymization Belongs To The Restore, Not To The Archive](backup-anonymization.md#anonymization-belongs-to-the-restore-not-to-the-archive).

## Where The Value Comes From

Report one of three sources. **Set here** means the owner holds a value that
overrides env on every node. **From env** means the node supplies the key from
its environment. **Not set** means neither source supplies a key.

An OAuth preset starts with empty client credentials. For a preset provider,
`secretState()` checks the provider row before env and reports presence and
source. See [OAuthConfigResolver.php](../../../framework/backend/Auth/OAuth/OAuthConfigResolver.php).

A hand-built recipe supplies the provider's endpoints and defaults for Client
ID and Scope below env, and the provider declaration rejects a non-empty
recipe secret with a reason directing the project to env or Integrations.
Startup reports that refusal alongside the other topology errors.
A secret in code lives in the repository, requires a deployment to rotate,
and would return when an administrator resets the override.

On a standalone node, show “Set” or “Not set” alongside the source. In a
cluster, apply the same display to a stored override and to an env key whose
reports cover the entire roster and agree on presence. When reports confirm
both presence and absence, show “Set on N of M nodes” and link to Environment
differences if the Daemon tab is served and the browser can resolve its route.

Before a roster snapshot is available, show that coverage is being checked.
A missing report leaves that node's presence unknown. Show how many nodes
have the key and how many still owe a report. If all reports received omit the
key, say it is unset on reporting nodes. If none have arrived, say so. Hide
the source badge while presence is unknown and no report confirms it.

Overview counts confirmed absences and confirmed differences. It calls out
incomplete coverage and reserves “All set” for a conclusive picture. A new
collector picture updates Overview and the Service keys table through the
existing browser fan-out, including the table's current window and pending
changes under Apply.

A committed OAuth provider change also refreshes an open Service keys window through
the existing fan-out. The table and Overview use the existing cluster
presence picture to show confirmed partial coverage and link to Daemon. This
path was verified on the concert-tickets cluster with two of five nodes
reporting the key, without stopping any node.

In cluster mode the Index uses the [same viewer lease client as Daemon](daemon-section.md#the-circulation).
The two Integrations pages share one viewer set and one presence mirror. A
complete page response adds its connection. Leaving the section or closing
the socket removes it. The next tick reports a changed count, including zero.
The mirror drops its picture when the last viewer leaves.

A page served on another node follows the [peer session contract](transport.md).
A link cut that resumes the living session keeps the transport's replay
guarantees. A delta missed in an ended session is outside the replay of the
next session. A new window request or ordinary page subscription reads the
current projection.

## A Settable Key

The agent that holds the table containing the value owns the write. For
OAuth, the index agent serves the Integrations and Security pages and holds
the `OWNS_DB` claim on the provider table. The `OAuthServiceKeys` catalog
source implements `ServiceKeyWritableOwnerInterface`. It marks its rows
settable, supplies their labels, consumers and effective sources, and writes
the override through the provider's actions.

The Integrations page accepts the administrator's key code and new value.
`ServiceKeyCatalog` checks the value and routes the write to the matching
settable row's owner. The page acknowledges after the write succeeds.
The committed provider change refreshes the Service keys row through the
table's existing window and filter rules. The inline slot includes the same
`settable` capability for administrators and viewers. It reports presence
and source. A client secret already saved in Security counts as “Set here”.

The owner reads the effective key on each use without a private cache and
makes a change take effect on the next use on every node without a restart.
Today OAuth reads the stored secret with a fresh query. The provider lookup
answers hits and misses from memory, and the provider object caches whether
the secret is set until DB sync. On another node the change takes effect
when the provider row sync arrives. The live cluster scenario first verifies
an OAuth exchange using the initial env value. After a successful Set,
Replace or Reset acknowledgement, the first new OAuth exchange through another
ingress node uses the committed value. After Reset, the first new exchange
uses the original env value. The exchange is initiated separately from the
table update. An exchange already in progress continues with the configuration
it selected when it began, under the existing contract. See the [live cluster scenario](../../../demo/concert-tickets/tests/e2e/cluster/live/integrations-service-keys.spec.ts).

When a write changes a consumer's readiness, the owner broadcasts its new
state. For OAuth, the owner compares the offered sign-in methods before
and after the write and sends the changed set to all connections.

Administrators set or replace a key only in Integrations. The Integrations
dialog in Vue, React and Angular is write-only: it offers “Set” for an unset
key and “Replace” for a configured key. It names the consumer and opens with
an empty password field. The dialog closes on the write acknowledgement.

For “Set here”, ↺ opens the Integrations reset dialog in all three SDKs.
It shows “Current” and “After reset”, each with its source. The owner resolves the
preview without the stored override. An OAuth client secret falls back to
“From env” when its declared environment variable supplies a non-empty
value. Otherwise it becomes “Not set”, including when no variable is
declared. The owner supplies a warning only when removing the secret would
withdraw an enabled, ready sign-in method. Before removing the override, the
owner rechecks the confirmed default source and whether a warning is due.
For “From env” and “Not set”, ↺ is disabled and “?” displays the owner's
reason for that source.

In [admin view mode](admin-view-mode.md), the viewer can read reset details.
The set, replace and reset controls are disabled and the server refuses
those writes.

### Model Provider Keys

With Moderation enabled, the built-in catalog presents these rows through the
writable model-provider owner. Administrators can Set, Replace and Reset a
provider key in Service keys. Without Moderation, the same rows are read-only
and use env alone.

Choose the [provider and model in Settings](moderation.md#models-and-settings).
For the OpenAI image role in that example, find the OpenAI row in
**Integrations → Service keys**.
Use the [shared Set or Replace dialog](#a-settable-key) to enter the key for
that provider. When the source is **Set here**, open the shared reset dialog
to see **Current** and **After reset**. Before confirmation, the preview shows
**From env** if reset will restore the env key or **Not set** if the provider
will have no key. If a moderation role currently uses that provider and reset
would leave it without a key, the preview warns that its checks will become
unavailable. On confirmation, the owner rereads the source and warning
condition; a stale preview is refused. Set, Replace and Reset affect only the
selected provider's key.

With Moderation enabled, the owner reads the private `hilos_llm_provider_key`
table afresh. A stored value gives **Set here** across the cluster. A missing
row or SQL `NULL` leaves **From env** and its node coverage, or **Not set** if
env has no key. Projects without Moderation read env alone. A storage failure
on a project with Moderation fails the read. The stored key follows the
[settable-key storage rules](#the-value-never-reaches-a-browser), including
`NULLIFY` on anonymized restore.

A committed Add or Update refreshes Overview and the existing Service keys
row under the window's normal filter and facet rules. DB sync identifies the
provider and the browser receives its presence and source.

The next moderation check reads the current key. An active check keeps its
resolved profile and client, including the key used to redact its diagnostics.
A PHP integration test verifies that the next resident check sends the
environment credential after a reset.

On the Concert Tickets cluster, a person submits a profile name through the
master hosting the moderator as soon as another master acknowledges the key
change. For OpenAI, the first check after Set uses the saved key, the first
after Replace uses its replacement, and the first after a Reset preview of
**From env** uses the environment key. Each check publishes the name.
For Claude with an empty environment key, Reset previews **Not set** and warns
that checks using Claude will become unavailable. The next rename reports
“Names cannot be checked right now.” The person keeps their previous name
and neither model service receives a request.

For an existing `external` role, keep its configured env key during the
[upgrade](llm-routing.md#upgrading-an-existing-external-role). The existing env
credential remains in use without re-entry.

The `openai` and `claude` providers read `LLM_OPENAI_API_KEY` and
`LLM_CLAUDE_API_KEY`, which the environment catalog declares as `sensitive`.

## A Section That Uses A Key

Once its frontend moves to Integrations, a section that uses a key shows
its state, links to the Service keys tab in Integrations
(`/hilos/integrations/secrets`) as a whole without a row address or search
state, and removes its set, replace and reset dialogs. Administrators find
the key using the tab's search. Vue, React and Angular show the OAuth client
secret's state in Security and link to Integrations; the Security server
refuses its write and reset.

- In Security, the provider's Client secret row shows “Set / Not set · kept
  in Integrations” with a link to the Service keys tab in Integrations. The
  provider list's Secret column links to the same tab.
- In Communications, a secret channel field shows “Set in env / Not set ·
  kept in Integrations” with a link to the Service keys tab in Integrations.
  The Fields tile reads “N secret, kept in Integrations”.

## The Integrations Section

Integrations is a framework-owned section with an Overview in
`binance-btc-tracker`, `chat`, `pmd` and `roblox-game-server`.
React mounts both pages in `tasks`, `solar-system-model`, `ecommerce-shop` and
`file-gallery-manager`. Angular mounts both pages in `polls`, `online-testing`,
`concert-tickets` and `preferans`.
`hilos-website` does not register the page. Follow
[Mode 1](admin-features.md) and the [activation recipe](admin-feature-scaffold.md#integrations--the-integrations-section).
The pages activate through the project topology. Startup checks that their
owner is the unindexed cluster `HILOS_INDEX` with an
`AbstractHilosIndexAgent` worker and requires both
[Daemon data agent pairs](daemon-section.md#switching-the-section-on).
The dashboard card comes from the page catalog, and Overview shows the
Service keys tile.

OAuth client secrets are the only settable keys today. A secret saved in
Integrations, or saved through Security before the move, has the **Set here**
source.
When an administrator sets, replaces or resets a secret on any node, the
provider row change refreshes its Service keys row. The future **Changed**
column will show when and by whom a key changed using the R5 change log.

The Connectors tab belongs to HIL-209. Daemon continues to show the whole
environment of each node, including the masked entries for service keys.

## Anti-Patterns

- Do not store a key in Settings. Store an override through the owning agent.
- Do not leave a key's env variable unmarked. Declare it `sensitive`.
- Do not put a key editor in a section that uses the key once its frontend
  has moved to Integrations. Link to Service keys in Integrations. The Security
  server refuses the old writes and resets.
- Do not put a client secret into a hand-built recipe. Declare its env
  variable or let the administrator set it in Integrations.
- Do not list an internal secret in Integrations. Keep its environment entry in Daemon.
- Do not put a value, a fragment or a mask with a visible suffix in a row or reply frame. Send only its state and source.
- Do not build set or reset dialogs for a new owner. Declare the row and its text for the shared dialogs.
