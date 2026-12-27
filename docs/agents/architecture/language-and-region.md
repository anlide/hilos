# A Tab's Language And Region: Two Ladders And One Choice

Read this before deciding which language and region a tab shows, storing or
carrying a person's choice of them, formatting a date or a number for a reader,
switching a language, locale or country off, reading the country of a
connection, or choosing the language of a letter. For the reference itself —
its tables, their one writer, the switch and the reflow — read
[languages-and-countries.md](languages-and-countries.md).

This page was written ahead of its code and now describes it. One sentence
still ahead of the code names its leaf, HIL-2280; that leaf clears the marker
in the same commit, under [A Rule Written Ahead Of Its Code](../rule-authoring.md#a-rule-written-ahead-of-its-code).

## Words

- **The active language** — the language a tab shows now.
- **The active region** — the tab's locale: the formats its dates and numbers
  are written in.
- **A variant** — a locale with a country, such as `ru-UA`.
- **The countryless locale** — a language's locale without a country, such as
  `ru`.
- **A choice** — what a person picked themselves. It is kept.
- **A pick** — what a ladder gave. It is never stored.
- **Available** — offered to people; see *What Is Available*.
- **The default language** — the language `HILOS_DEFAULT_LANGUAGE` names.
- **A language address** — a host the project declares for one language.

## Core Rule

Decide a tab's language and region with two ladders. The language ladder runs
first; the region ladder runs for the language already decided. On each ladder
the first rung that fits wins.

Run both ladders for every tab each time it connects — in the worker, during
the handshake, never in the master (see
[heavy work in the master](../antipatterns/heavy-work-in-master.md)) — and
apply the result silently, with no banner and no reload.
They run where the framework stamps the handshake response,
`AbstractAgent::sendHandshakeResponse()`, on every session-state frame: a tab
connecting, signing in, signing out, and a state sent again.

Store only a choice; a pick is stored nowhere but on the tab's connection row,
which lives as long as the socket does (see *What Every Tab Knows*), so a
person who changes the browser's language or travels gets a new pick on the
next connection.

## What Is Available

- A language is available when it is switched on.
- A variant is available when its language, the locale itself and its country
  are all switched on.
- A countryless locale is available when its language and the locale itself are
  switched on.

For both ladders a switched-off country is an unknown country; this is the
owner's decision of 2026-11-26. Switching a country off says the product does
not work there, so nothing offers that country's variants.

The list every tab holds includes only available languages and locales.
The header's language menu shows only available choices.
The language window follows the same rule. The application shell mounts one
window per tab, and any surface opens it with `openLanguageWindow()` in
`@hilos/core` — today the menu's "All languages…".
No rung of either ladder takes a language or a locale that is not available.

The reflow creates known countries switched off and with no default locale,
and it creates neither languages nor locales: a person adds those. The one
exception is the default language, which the i18n library creates and switches
on at first startup, together with its countryless locale when the catalog has
one. On a fresh installation a variant therefore reaches people only after an
administrator has added the locale, and its language unless that is the
default language, and has switched on all three — the language, the locale
and its country.

## The Language Ladder

Take the first rung that fits, top down:

1. **The language address.** A host the project declares for a language sets
   that language for everyone, a signed-in person included
   ([On A Language Address](#on-a-language-address)).
2. **The person's own choice.** For a guest, the choice made in this browser
   (`hilos_session.language_id`); for a signed-in person, the language of
   the account (`hilos_user.language_id`).
3. **The browser.** The first available language of `Accept-Language`, taken by
   weight.
4. **The country of the connection.** The language of the locale that country
   holds as its default, `hilos_country.default_locale_id`, when that language
   is available.
5. **The default language**, which
   [`DefaultLanguage`](../../../framework/backend/I18n/DefaultLanguage.php)
   reads from `HILOS_DEFAULT_LANGUAGE`. Nobody can switch it off, so the ladder
   always ends.

A chosen language that is not available sends the tab straight to rung 5, past
the browser and the country; the choice is not erased and waits.

The sessions library reads the header at the handshake and sends it raw in the
state frame, `SessionStateSignalData::$acceptLanguage`, for the one socket that
connected; the project's side parses it with
[`BrowserLanguages`](../../../framework/backend/I18n/BrowserLanguages.php) —
weights by RFC 9110, the language is the first subtag taken literally with no
synonyms, the region the subtag after it or after an optional script, at most
16 tags. The tab's connection row remembers the list as `browserLanguages`, and
every later frame takes it from there, the frames that reach every tab of a
session included; a browser whose language changed reaches an open tab when
that tab reconnects.

## The Region Ladder

Run it for the language the first ladder decided. Take the first rung that
fits, top down:

1. The person's chosen variant of this language, when it is available. The
   choice reaches the ladder later, as on rung 2 of the language ladder:
   a guest's (`hilos_session.locale_id`), an account's (`hilos_user.locale_id`).
2. The variant of this language for the country of the connection.
3. The first available variant of this language that the browser names.
4. The countryless locale of this language, when it is available.
5. The countryless locale of the default language, when it is switched on.

When no rung fits, the tab has no stored locale, and its formats are those of
the built-in catalog's locale for the default language: its countryless
locale, otherwise its first locale in the catalog — `de-DE` for `de`
(owner's decision, 2026-11-26). Of the 50 built-in languages eight have a
countryless locale in the catalog (`en`, `zh`, `es`, `hi`, `ar`, `ru`, `pt`,
`fr`); with `de` as the default language a tab with no chosen variant ends
here until an administrator adds and switches on a countryless `de` locale.

The country stands ahead of the browser. A browser names the region of its own
build — a Russian Chrome asks for `ru-RU` anywhere — while the country says
where the person is now. The accepted price: a person who deliberately set
another region in the browser gets the local one until they choose a variant
themselves.

Example: Russian from Ukraine → `ru-UA`; a Russian Chrome asking `ru-RU` in
Ukraine → still `ru-UA`.

## A Person's Choice

What counts as a choice:

- Picking a language in the simple view of the language window chooses the
  language only; the region keeps following its ladder.
- Picking a variant in the full view, or taking a suggestion, chooses the
  language and the region.
- Opening and closing the window chooses nothing, and there is no "back to
  automatic" command.

Where a choice lives:

- **A guest:** the choice lives in this browser — a reload and a new tab keep
  it, the other tabs of this browser follow it, and another browser starts
  from the ladders. It is kept on the browser's session row,
  `hilos_session.language_id` and, when a variant was chosen,
  `hilos_session.locale_id`, so it survives a closed tab and a restarted daemon.
  The browser changes it through the `hilos_guest_language_choice` action with
  `{languageId, localeId}`, sent to the sessions library, the row's only writer;
  a signed-in tab is refused there, and so is a choice that is not
  [available](#what-is-available), in the same words as the account's. The same
  choice again writes nothing and is still answered. A choice is activity of the
  session: it moves `last_seen_at` and the expiry as a handshake does, so the
  weekly sweep of browsers that never came back leaves a browser that chose its
  language on its only visit. After the write the library restates the session to
  every tab of it on every master, and each tab receives a new handshake response
  with its new language. The choice lives as long as the session does, with no
  sweep of its own; "Erase" on /privacy ends the session and hands the browser a
  new one, and the choice goes with the old row.
  The server knows a guest's choice for every tab, because it needs it to move
  tabs, to record the choice at sign-up and to write a letter.
- **A signed-in person:** the choice lives in the account — `hilos_user.language_id`
  and, when a variant was chosen, `hilos_user.locale_id`. The browser changes it through
  the `hilos_language_choice` action with `{languageId, localeId}`. The ladder input is the
  choice of the account; a guest choice is not substituted for a signed-in person.
  All of that person's tabs, on every device and every node, switch at once
  and without a reload, by the same path the theme takes; see [theme.md](theme.md).
  The cluster theme test [cluster theme account choices and reset reach independent sessions on every master](../../../demo/roblox-game-server/tests/e2e/cluster/live/theme.spec.ts#L584)
  checks the shared session-state fan-out path.

Every handshake response carries `data.languageChoice`, `{languageId, localeId}`
or null: the choice the tab's language was built from — a guest's from the
session row, a signed-in person's from the account. It is handed over as
stored, even when it is not available now and the tab shows another language;
null means nothing was chosen or the project lacks the I18N feature. A signed-in
person's session row may still hold a guest choice; it is not read. The mark of
the language window moves by this frame of the server, not by the press.

In the browser the core reads the node off every response of the current socket
and publishes it as `hilosLanguageChoice` from `@hilos/core`, one for a guest
and a signed-in person alike: it is what the window marks. A choice whose
language is not available, or none, marks the tab's language without a region;
a chosen region that is not available leaves the chosen language marked alone.
On a language address the mark follows the address, see
[On A Language Address](#on-a-language-address).
A response without the node or with a malformed one keeps the last answer.
A press in the header menu or the language window sends the choice with
`sendHilosLanguageChoice()`: a signed-in tab sends `hilos_language_choice`, a
guest's tab `hilos_guest_language_choice`. Success applies nothing in the
browser. A row that shows a country
chooses that variant; a row without one chooses the language alone.

The profile's Language row reads `hilosLanguageChoice` and shows the native
name and the country of the chosen variant; with no choice in force it shows
the tab's language marked as automatic; Change opens the shell's window
(`openLanguageWindow`).

Sign-in, sign-up and sign-out follow this table.

| Event | What is written | The language and the region |
|---|---|---|
| sign-in | nothing | the screen takes the account's language: the account's choice enters the ladder, and the guest's choice on the session row is not read for a signed-in person, so it neither argues with the account's nor is carried into it |
| sign-up | the new account takes the tab's active language, `HilosSessionConnection.languageId`, and the guest's variant of that same language, `hilos_session.locale_id`, each only when it is [available](#what-is-available) by `LanguageChoiceAvailability::isChoosable()`; the language never refuses a sign-up ([`AbstractLibraryCommands::registrationLanguage()`](../../../framework/backend/Auth/Library/Command/AbstractLibraryCommands.php)) | the account records the language on screen, and the region only if it was chosen |
| sign-out | `SessionActions::unbindUser()` and `rotateTokenAndUnbindUser()` copy `hilos_user.language_id` and `locale_id` onto `hilos_session` in the same write that removes the person, on every path of sign-out ([`SessionActions`](../../../framework/backend/Database/Actions/Item/SessionActions.php)) | the screen keeps its language, and the browser keeps it as its own guest choice |

"Erase" on /privacy is none of these: it hands the browser a new session with
no choice.

Accounts made before this epic are owed no backfill and no conversion
(owner's decision, 2026-11-26); see
[Whose Data Is Owed Compatibility](../orm/migrations.md#whose-data-is-owed-compatibility).

## On A Language Address

On a host the project names in its environment for a language, the language
is that one for everyone, a signed-in person included, and the region ladder
runs as usual.

The project declares its addresses in `HILOS_LANGUAGE_HOSTS` as
comma-separated `code=host` pairs — a bare host, with no scheme, port or path,
and one host per language; every node of a cluster sets the same value, and an
I18N project refuses to start on a malformed one
([`LanguageAddresses`](../../../framework/backend/I18n/LanguageAddresses.php)).
It also refuses to start when `HILOS_ORIGINS` does not list the main host
(`HILOS_LANGUAGE_MAIN_HOST`, below) or a language host, or lacks one of them on
the scheme and port of a language host's entry
(`LanguageAddresses::assertListedFor()`).
The address of a page is the `Origin` of its handshake, not the `Host`: `Host`
names the socket, and a preview or a `VITE_WS_URL` keeps the socket on a host of
its own. Hosts are compared by name, without scheme, port or case. The sessions
library sends the `Origin` raw in the state frame,
`SessionStateSignalData::$pageOrigin`, for the one socket that connected;
`LanguageAddresses::languageOfOrigin()` on the project's side reads the
language out of it, and a malformed header names no address. The tab's
connection row remembers that language as `addressLanguage` — the declared
language, not the outcome — and every later frame takes it from there. A
language of the address that is not available skips the rung, and the ladder
goes on.

Choosing another language there is a move. A language with an address of its
own sends the browser to that address — the same path on the other host — and
nothing is remembered. A language without one is the ordinary choice — a
guest's on the browser's session, a signed-in person's on the account — and
after its success the browser goes to the main address,
`HILOS_LANGUAGE_MAIN_HOST` (owner's word, 2026-11-27): a bare host, required
once `HILOS_LANGUAGE_HOSTS` declares any, never one of the language hosts, and
the same on every node of a cluster. A refusal stays where it is. The address's
own language and its variants are the ordinary choice. A tab receives
`handshake_response.data.languageAddresses` — the `hosts` of every language
keyed by code, and the `mainHost` — only while its address names its language;
everywhere else the node is null. The door is `sendHilosLanguageChoice` in
`@hilos/core/base`, the one every view framework presses; without a
connection a move is refused as the ordinary choice is, with nothing sent.
When an installation declares `HILOS_SESSION_COOKIE_DOMAIN`, every host equal to
or under that domain receives the session cookie with `Domain=<domain>` and
shares one session with every other address under it; any host outside that
domain — and every installation that leaves it unset — receives a host-only
cookie and keeps a session of its own. Everything under the declared session
domain receives the session token: the domain is a single trust zone, so do not
host third-party or untrusted content under it. Every daemon writes one line at
start naming which hosts of `HILOS_ORIGINS` lie under the session domain and
which lie outside it (`SessionCookieDomain::coverage()`). That line is about the
hosts of the list; the cookie is decided by the `Host` of the socket. A
guest's choice of a language that has no address of its own reaches the main
address only when both the main host and the language address lie under the
session domain; otherwise the main address opens with a session of its own. In
the language window on an
address a person's choice counts only when it is of the tab's own language: a
choice of another language (Russian in the account on a German address) does not
take effect and is not marked — the address's language is marked without a
region.

On the main address both ladders and a person's choice work as
[Core Rule](#core-rule) and [A Person's Choice](#a-persons-choice) say.

Editions on language addresses and `hreflang` — HIL-130.

## What Every Tab Knows

- On connecting, a tab learns its active language and region, the formats of
  that region with its first weekday
  ([`LocaleFormats`](../../../framework/backend/I18n/DTO/LocaleFormats.php))
  and the language's `rtl` flag. Every handshake response carries them as
  `handshake_response.data.tabLanguage` — `languageId`, `languageCode`, `rtl`,
  `localeId`, `localeCode` and `formats`, the region's two keys null when no
  stored locale fits. The node itself is null in a project without the I18N
  feature, and while the default language has no row yet; the next frame
  brings it. In the browser the core reads the node off every response of the
  current socket and publishes it as `hilosTabLanguage` from `@hilos/core`; a
  response without the node or with a malformed one keeps the last answer.
- A tab whose language its address names also learns the addresses of the
  other languages, `handshake_response.data.languageAddresses` (null on every
  other tab), which the core keeps for the language door and the window's mark;
  see [On A Language Address](#on-a-language-address).
- The server remembers the language and the region of every tab: the tab's
  connection row carries `languageId` and `localeId`
  ([`HilosSessionConnection`](../../../framework/backend/Runtime/State/Item/HilosSessionConnection.php)),
  written before the response leaves and only when they change.
- The core sets the document's `lang` to the tab's language code and its `dir`
  to `rtl` or `ltr` from that language's `rtl` flag. Both attributes update
  at once, with no reload. A null node preserves their current values.
- A tab also learns the first day of the week of its region:
  `handshake_response.data.tabLanguage.formats.firstWeekday`, 0 = Sunday …
  6 = Saturday. In the browser `hilosTabPickerFactors()` from
  `@hilos/core/base` hands it to a date picker as its `firstWeekday` factor;
  a tab whose node is null reads the built-in formats, whose week starts on
  Monday.
- Bootstrap carries [both directions](../frontend/styling-rules.md#direction)
  for the shell and framework windows in all three view frameworks. A demo's
  own pages follow separately.
- With i18n enabled, guest and signed-in tabs receive a live list of available
  languages with their variants, native names and country names. The
  `hilos_languages` group supplies the list, and `@hilos/core/base` exposes it
  in the browser as `hilosAvailableLanguages`. On a cluster, the list stays
  live while the library's node is up, subject to the
  [group membership lifetime](../signals/subscriptions.md#group-subscription).
- The list uses each country's base English name and falls back to its code
  when that name is missing. By the owner's decision of 2026-11-26, country
  names will follow the tab's interface language, including regional overrides
  when available (not in the code yet — HIL-2280).
- The menu's suggestions come from the browser only, never from the country:
  the whole variant when it is available, otherwise the language without a
  region. The header menu reads them from `navigator.languages`
  (`hilosBrowserLanguages` in `@hilos/core`, following `languagechange`), not
  from `Accept-Language`: one per language in browser order, with the current
  language not repeated; the rule is `suggestBrowserLanguages`, shared with the
  window.
- The window's suggestions follow the same rule but keep the current language
  among them; a suggestion is marked only when it is exactly the tab's mark.

## The Formats A Reader Sees

Write a date, a time or a number on a screen in the formats of the tab's
region — the seven formats of the reference
([`LocaleTemplates`](../../../framework/backend/I18n/LocaleTemplates.php)),
which an administrator chose — and never by handing a locale tag to `Intl`;
this is the owner's decision of 2026-11-26. The client never formats by the
browser's locale: the formats come from the server, which reads the browser's
languages, `Accept-Language`, only on the two ladders. Three of the seven are
written on a screen: the date template (`DD.MM.YYYY` and six others), the time
template (`HH:mm:ss` or `hh:mm:ss a`) and the number template (`1,000.00`,
`1 000,00`, `1 000.00` or `1.000,00`).

- `formatMoment()` writes a moment; its kinds and flags are in
  [One Core Formatter](time-zones.md#one-core-formatter).
- `formatNumber(value, options?)`, exported from `@hilos/core/base`, writes a
  number: thousands grouped by three with the template's group separator, the
  template's decimal separator, rounded half up as the number is written in
  its shortest decimal (1.005 gives `1.01`), and trailing fraction zeros
  dropped down to the minimum. A space of a template is printed as a no-break
  space, so the figure never wraps. The options are `minimumFractionDigits`,
  `maximumFractionDigits` (0…3 by default) and `compact`, which writes `K`,
  `M` or `B` with one fraction digit unless a maximum is given — `1.2K`; a
  figure that rounds up to the next step is written in that step, so 999950
  is `1M`. A fraction-digit option that is not a non-negative integer, or a
  maximum below the minimum, throws `RangeError`, as `Intl` would; a figure
  that rounds to zero carries no minus sign; NaN and the infinities are
  written as `String(value)`; a template not of the form `1?000?00` gives way
  to the built-in separators.
- `formatBytes()` writes a byte figure through `formatNumber()`: `1,023 B`,
  `1.5 MB`.

Checked automatically: `NUMBER-FORMAT`, see
[automated-checks.md](../code-style/automated-checks.md) for what it reads and
what stays with review.

A project without the I18N feature, and every tab before its first handshake
response, writes in the formats of the built-in English locale without a
country: `HILOS_DEFAULT_READER_FORMATS`, exported from `@hilos/core/base`, a
copy of that row of the built-in catalog
([`BuiltInI18nCatalog`](../../../framework/backend/I18n/Catalog/BuiltInI18nCatalog.php)) —
`DD.MM.YYYY`, `HH:mm:ss` and `1,000.00`. Another region reaches a tab from the
browser when a locale of the language it names is
[available](#what-is-available): the variant it names — only with its locale,
its language and its country switched on — or the language's countryless
locale, rungs 3 and 4 of [the region ladder](#the-region-ladder). It also
reaches a tab from the person's choice. A stand's browser names
`en-US` or `en-GB`, and the stand keeps the countries `us` and `gb` switched
off, so a stand's tab writes in the formats of the countryless `en` locale. An
administrator's edit of a locale's formats reaches an open tab with that tab's
next handshake response.

The templates are numeric only, so every word inside a written date — the
names of months and weekdays, `today`, `yesterday` and `tomorrow`, `AM` and
`PM` — is an interface string: English, like the rest of the interface, until
the interface is translated (HIL-2280). The words live in one module,
[`readerWords.ts`](../../../framework/frontend/core/src/format/readerWords.ts),
which the formatter and the date picker both read.

`hilosTabPickerFactors()`, exported from `@hilos/core/base`, gives a date
picker the order of the date parts and their separator from the region's date
template, its clock from the time template — twelve-hour when the template
carries the `hh` token, the same token the formatter writes by — and the
region's first day of the week, on which the picker starts its week. A picker
takes them when it opens, as it takes the zone, and an open picker keeps them;
a date template that is not three distinct tokens keeps the picker's default
order and separator. The Works window of the Status section takes its factors
this way
([date-time-picker.md](../frontend/date-time-picker.md#existing-foundations-and-scope)).
An administrator edits the first day of the week in the locale window beside
the formats.

When the region or the reader's zone changes, an open screen reformats without
a reload. `hilosReaderDisplay`, exported from `@hilos/core/base`, is how the
tab reads — the zone and the region's formats as one signal — and it is the
signal to redraw by, not a source: the formatters read the zone from
`hilosTimeZone` and the formats from the internal `hilosReaderFormats()` on
every call. Bind the redraw so:

- a component that calls a core formatter itself holds its own binding to
  `hilosReaderDisplay` — `useSignal()` in Vue and React, `hilosSignal()` in
  Angular — even under a parent that already holds one;
- a formatter called straight from a template or a table cell goes through a
  wrapper or a computed value that reads the signal;
- a text put together at the moment of an event keeps its moment or its
  number as data, and is written when it is drawn;
- under Angular's `OnPush` the read of the signal stands inside the cell's call
  or the computed value itself: the embedded view of a cell, stamped through
  `ngTemplateOutlet`, has no reactive consumer of its own;
- where the zone is data rather than drawing — a picker's zone, the zone a
  filter sends — read `hilosTimeZone`.

The reader's time zone is another question and lives in
[time-zones.md](time-zones.md): the zone decides which hour it is, the region
decides how to write it down.

## Switching Off

- **A language.** Every open tab where it is active moves at once, with no
  click from the person: a tab whose person chose it moves to the default
  language, and a tab the ladder gave it moves wherever the ladder leads now.
  The choice is not erased and waits: when the language is switched on again,
  every tab it left returns.
  The reply to that switch-off names how many tabs leave —
  `Language <native name> (<code>) switched off. Tabs moved to <the default language's native name>: <n>`:
  every tab showing the language at that moment, zero included; a tab its browser
  chose for leaves by its ladder, not always for the default language. The number
  is the tab rows carrying that language at the moment of the switch-off, read
  before the write.
- **A chosen variant.** The language stays, and the region ladder picks the
  region again at once; when the variant is switched on again, the tab
  returns to it.
- **A country.** Its variants stop being available. A chosen variant of that
  country is treated as a switched-off variant, and the open tabs move at
  once, the same way; when the country is switched on again, they return.
- **The default language** cannot be switched off, so a tab always has a
  language to move to.

How a switch reaches the open tabs: after any committed write of languages,
locales or countries, the i18n library, on its next tick, decides both ladders
again for every open tab from what that tab has — the person's choice, and what
its connection row remembers: the browser's request, the country of the
connection and the language of the page's address
([`TabLanguageReassessment`](../../../framework/backend/I18n/TabLanguageReassessment.php)).
The choice is read by the same rule the handshake response reads it by
([`TabLanguageChoice`](../../../framework/backend/I18n/TabLanguageChoice.php)).
The tabs whose outcome differs from what their row keeps are named in one
`hilos_tab_sessions_restate` frame, `{acceptKeys}`, to the sessions library,
which restates the sessions of those tabs; the project answers each of them
with a new `handshake_response` and writes the row in it. A write that moves
nobody sends nothing, and several writes before one tick send one frame.

A new rung of either ladder owes this pass its input: what a tab's row does not
remember, the pass cannot see. Such a rung keeps its input on the row beside
the others, as the browser's request, the country and the address language are
kept.

## Deleting A Chosen Language

The server refuses to delete a language while it is chosen in at least one
account, and the refusal names the number of those accounts. Both delete
actions — `hilos_i18n_language_delete` on the card and
`hilos_i18n_language_row_delete` on the list — refuse it; its deletion reason
is `chosen`, and the accounts are counted by
`Hilos::$db->users->countChoosingLanguage()`.
By the owner's decision of 2026-11-26, guests' choices are not counted. The
refusal's words, the order of the reasons and what the removal itself checks:
[Deleting](languages-and-countries.md#deleting).

## The Country Of A Connection

The address of a connection is what `resolveClientIp()` in
[`AbstractClient`](../../../framework/backend/Socket/Client/AbstractClient.php)
answers under `HILOS_TRUSTED_PROXIES`. That part is in the code.

- The country of an address comes from an IP-to-country database file in the
  MMDB format — DB-IP Lite Country or GeoLite2 Country. The lookup is
  `countryOf()` of
  [`IpCountryFile`](../../../framework/backend/I18n/Country/IpCountryFile.php):
  an ISO 3166-1 alpha-2 code, or `null` when the country is unknown.
- The operator puts that file, named `country.mmdb`, into the installation's
  country directory: the logical `$fs` directory `ip_country`
  (`FsContext::IP_COUNTRY`) registered `CLUSTER` (see
  [Node Or Cluster](filesystem.md#node-or-cluster)), whose path the environment
  value `HILOS_IP_COUNTRY_DIR` can override.
- With no file, or with no such address in the file, the country is unknown
  and nothing fails.

The stand has no file. An end-to-end test names the country the stand's new
connections arrive from with `test:i18n:connection-country <country|none>`: the
lookup answers that command past the file, and `none` clears the substitute.
The command is test-only.

- A file that cannot be read leaves one line in the log, and the country is
  unknown.
- By the owner's decision of 2026-11-26, a new file is seen after the daemon
  restarts and is not picked up on the fly.
- A rung takes the country as given and does not know where it came from.
- An unknown country silently skips the rung, behind a VPN the country is the
  exit's, and the country never feeds a suggestion.

The sessions library looks the country up at the handshake — `countryOf()` of
the address the transport handed it, `WebSocketHandshakeSignalDTO::$clientIp` —
and sends it as a code in the state frame,
`SessionStateSignalData::$connectionCountry`, for the one socket that
connected; the address never leaves the library. The tab's connection row
remembers the country as `connectionCountry`, and every later frame takes it
from there, so a move or a VPN reaches an open tab when that tab reconnects.
The default locale of the country gives its language even when that locale is
itself switched off.

How the file is kept fresh is not decided.

## The Language Of A Letter

A letter, an SMS and any other outgoing message is written in the language of
its reader. The caller that orders the send decides it, top down:

1. **The address belongs to an account** — the account's language, even when a
   guest's tab ordered the letter.
2. **Otherwise** — the language of the tab that ordered the letter, which is
   what its ladder gave, the browser and the country included. A letter to a
   guest and the screen that ordered it never differ.
3. **The order did not come from a tab** — the default language.

Example: a sign-in link ordered from a German screen for the address of an
account whose language is Russian is written in Russian. The letter speaks the
reader's language, and after the sign-in the screen takes the account's
language anyway.

The caller decides the language and passes it in. A delivery agent never
resolves it again: it has neither the ordering tab nor the account in reach.
Nothing remembers the language of a flow: the second letter of a flow is
decided again by the same rule.

Today no caller passes a locale and every template is written in English, so
every letter is in English; passing it and translating letters — HIL-2281.
The region of a letter to an account's owner — HIL-2281.

The interface comment of
[`MailTemplate`](../../../framework/backend/Mail/Template/MailTemplate.php)
retells this rule for the code that orders a send; this section is the canon.

## What This Page Does Not Decide

These keys are pointers to later work, not implementation markers:

- The region and the translation of letters — HIL-2281.
- Translation of the interface and a preview of a switched-off language —
  HIL-2280.
- Editions on language addresses, `hreflang`, and prerendering chat by
  `Accept-Language` — HIL-130.
- The week start of analytics — HIL-1402.
- A locale does not store a time zone; time-zone selection and the profile
  picker's `Your region · <country>` group for an active chosen variant live in
  [time-zones.md](time-zones.md#profile-time-zone-choice-and-preview).

## Anti-Patterns

- **Wrong:** store a pick as if it were a choice. The product this framework
  grew from did that, and the language of the first visit stayed forever.
  Store only a choice.
- **Wrong:** show a banner or reload the page when a ladder picks. Apply the
  pick silently.
- **Wrong:** put the browser's region ahead of the country. The country of the
  connection comes first.
- **Wrong:** feed the country into suggestions. Suggestions come from the
  browser only.
- **Wrong:** run a ladder in the master. Run it in the worker, during the
  handshake.
- **Wrong:** write a date or a number for a reader with the browser's default
  locale, or with a locale tag handed to `Intl` past the region's formats.
  Write it with `formatMoment()` or `formatNumber()`, in the formats of the
  tab's region.
- **Wrong:** let a delivery agent resolve the language of a letter. The caller
  that orders the send decides it and passes it in.
- **Wrong:** offer a language or a locale that is not available — in the
  menu, in the window or on a rung. Offer only what is available.

## Related

- [languages-and-countries.md](languages-and-countries.md) — the reference:
  its tables, the switch and the reflow.
- [theme.md](theme.md) — the same questions for the theme, and the path an
  account's choice takes to every tab.
- [time-zones.md](time-zones.md) — the reader's zone and the moment formatter.
- [filesystem.md](filesystem.md) — node and cluster directories.
- [../antipatterns/heavy-work-in-master.md](../antipatterns/heavy-work-in-master.md)
  — why a ladder never runs in the master.
- [../rule-authoring.md](../rule-authoring.md) — clearing a marker when its
  code lands.
