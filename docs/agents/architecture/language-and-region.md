# A Tab's Language And Region: Two Ladders And One Choice

Read this before deciding which language and region a tab shows, storing or
carrying a person's choice, writing or reviewing
[interface translations](#interface-translations), formatting dates or numbers,
switching a language, locale or country off, reading the country of a connection,
or choosing the language of a letter. For the reference itself — its tables,
their one writer, the switch and the reflow — read
[languages-and-countries.md](languages-and-countries.md).

Each rule ahead of the code names its implementing leaf. In the commit that
lands the behavior, search all of `docs/` for that key, check the text against
the code, clear only what landed and redirect any remainder under
[A Rule Written Ahead Of Its Code](../rule-authoring.md#a-rule-written-ahead-of-its-code).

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
that tab reconnects. Until that row has reached the library, its frames to the
tab repeat the header, and the country and the `Origin` described below with it:
the shared connection owner, `AbstractSessionConnectionsAgent`, may register the
row from any of them that answers no action.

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
  All of that person's tabs, on every device and every node, switch without a
  reload, each tab [as a whole](../frontend/core-and-connection.md#another-language-reaches-the-screen-whole).
  The choice reaches them by the same path the theme takes; see [theme.md](theme.md).
  The cluster theme test [cluster theme account choices and reset reach independent sessions on every master](../../../demo/roblox-game-server/tests/e2e/cluster/live/theme.spec.ts#L584)
  checks the shared session-state fan-out path.

Every handshake response carries `data.languageChoice`, `{languageId, localeId}`
or null: the choice the tab's language was built from — a guest's from the
session row, a signed-in person's from the account. It is handed over as
stored, even when it is not available now and the tab shows another language;
null means nothing was chosen or the project lacks the I18N feature. A signed-in
person's session row may still hold a guest choice; it is not read. The mark of
the language window moves by this frame of the server, not by the press, and in
one step with the tab's language: when that waits for
[the rest of its decision](../frontend/core-and-connection.md#another-language-reaches-the-screen-whole),
the choice waits with it, so neither the mark nor the profile's Language row is
drawn from the new choice beside the language the tab is leaving.

In the browser the core reads the node off the responses of the current socket
and publishes it as `hilosLanguageChoice` from `@hilos/core`, one for a guest
and a signed-in person alike: it is what the window marks. A choice whose
language is not available, or none, marks the tab's language without a region;
a chosen region that is not available leaves the chosen language marked alone.
On a language address the mark follows the address, see
[On A Language Address](#on-a-language-address).
A response without the node or with a malformed one keeps the last answer, and
so does a response numbered below the latest decision the socket has named, or
without a number after a numbered one.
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
  brings it. In the browser the core reads the node off the responses of the
  current socket and publishes it as `hilosTabLanguage` from `@hilos/core`,
  another language or region together with
  [everything written in it](../frontend/core-and-connection.md#another-language-reaches-the-screen-whole);
  a response without the node or with a malformed one keeps the last answer, and
  so does a response numbered below the latest decision the socket has named, or
  without a number after a numbered one.
- A tab whose language its address names also learns the addresses of the
  other languages, `handshake_response.data.languageAddresses` (null on every
  other tab), which the core keeps for the language door and the window's mark;
  see [On A Language Address](#on-a-language-address).
- The server remembers the language and the region of every tab: the tab's
  connection row carries `languageId` and `localeId`
  ([`HilosSessionConnection`](../../../framework/backend/Runtime/State/Item/HilosSessionConnection.php)),
  written before the response leaves and only when they change.
- In the browser frame, `handshake_response.data.data.translationRevision`
  sits beside `tabLanguage`. The
  [handshake serializer](../../../framework/backend/Socket/WebSocket/DTO/HandshakeResponseSignalData.php)
  includes it when the session owner confirms a translation decision for the
  connection, including an accepted null language. Without a confirmed decision,
  including with I18N off, the key is absent. See
  [Translation Decisions On The Wire](#translation-decisions-on-the-wire).
- The core sets the document's `lang` to the tab's language code and its `dir`
  to `rtl` or `ltr` from that language's `rtl` flag, both in the step that
  publishes the language, with no reload. A null node preserves their current
  values.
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
- The list names each country for the tab that holds it, in the tab's accepted
  language and variant, and carries the country's code in capitals when that
  reader has no [name](#country-names) for it. A tab without an accepted
  language reads the default language. A new language or variant brings the tab
  its whole list again, and so does a committed change of the reference; the
  order of these frames is in
  [The language list](../signals/subscriptions.md#the-language-list).
- The menu's suggestions come from the browser only, never from the country:
  the whole variant when it is available, otherwise the language without a
  region. The header menu reads them from `navigator.languages`
  (`hilosBrowserLanguages` in `@hilos/core`, following `languagechange`), not
  from `Accept-Language`: one per language in browser order, with the current
  language not repeated; the rule is `suggestBrowserLanguages`, shared with the
  window.
- The window's suggestions follow the same rule but keep the current language
  among them; a suggestion is marked only when it is exactly the tab's mark.

## Interface Translations

Start with [the server's answer for this connection](#what-every-tab-knows).
The existing I18N feature supplies the page's full reply and the shared
`hilos_strings:<key>` replies from that connection's accepted decision.
[Switching in place](#switching-in-place) repeats both deliveries for the
current subscriptions, and the browser
[applies them together](../frontend/core-and-connection.md#another-language-reaches-the-screen-whole).
The in-place examples use the main address. [On a language address](#on-a-language-address)
the existing rules for moving to another host still apply.

An I18N project requires a valid [default language](../../../framework/backend/I18n/DefaultLanguage.php)
at startup. While that language has no row, or in a project without I18N,
`tabLanguage` is null and the document keeps its attributes. If only the
stored locale is missing, the tab still has a language and catalog formats.

Call [`TabTranslations::forConnection($acceptKey)`](../../../framework/backend/I18n/Translation/TabTranslations.php)
to read interface texts for one response. The reader takes `languageId` and
`translationVariantId` from the recipient's accepted RT row. The accepted
variant names a regional locale of that language with a country ID. The
reader uses the base tag if this variant is absent or no longer fits. The
formatting locale is `localeId`. A tab showing `he` with countryless `en`
formats or no stored locale starts its text lookup at base `he`.

The reader has no context if I18N is off, the connection or a required
language row is missing, or `translationGeneration` differs from
`membershipGeneration`. A generation mismatch also withholds the revision
until the current recipient has an accepted decision. An
accepted null language also gives no reader, but
[`TabTranslationDecision::capture()`](../../../framework/backend/I18n/Translation/TabTranslationDecision.php)
keeps its revision in the current generation. The page and group rules
[below](#from-users-to-profile) describe how each represents absent context.

### Translation Decisions On The Wire

The session connection writer numbers accepted decisions within the physical
connection in
[`HilosSessionConnectionsActions::setTabLanguage()`](../../../framework/backend/Runtime/View/Actions/Collection/HilosSessionConnectionsActions.php).
The first is 1.
Accepting a different language, matching text variant or membership
generation advances the number. Changes confined to formats or ladder
inputs keep it. A return to `en` in `en → ru → en` therefore has its own
revision. Sign-in, sign-out and a different recipient invalidate the old
generation even when the language is the same.

| Browser frame | Where the optional numbers appear |
|---|---|
| `handshake_response` | `data.data.translationRevision`, beside `tabLanguage` |
| Full `page_response`, `subscription_page_error`, `page_moved` | `data.translationRevision` when the outcome has an accepted decision. The socket adds `data.translationOpening` on delivery to the matching opening. |
| `group_response`, `subscription_group_error` | `data.translationRevision` on an outcome of `hilos_languages` or `hilos_strings:<key>` with a decision. A refusal before admission carries no revision. |

The numbers are positive safe integers when present. Replies without a
translation number retain the earlier wire shape. Ordinary partial page
updates carry neither number, and neither does `hilos_languages_state`: it
[follows the outcome](../signals/subscriptions.md#the-language-list) of the
decision it was written for. The socket counts each `page_subscribe` it
opens, starting at 1 on a new socket. A parameter update or a server resend
keeps the opening, and opening the same page again takes a new number.
The [socket's delivery frame](../../../framework/backend/Socket/WebSocket/Delivery/DeliveryFrame.php)
adds the number to the browser frame using the original opening's authority.
Across nodes this uses [peer protocol 71](transport.md#the-node-session).

### Which Set Wins

Declare interface texts in code, in two catalogs: the framework's
[`HilosTranslationCatalog`](../../../framework/backend/I18n/Translation/HilosTranslationCatalog.php)
and the project's own, a `CatalogProviderInterface` class that its facade
names in `TRANSLATION_CATALOG`; null means the project adds nothing.
Strings that both declare for one group or one page combine. So do the lists
of words a page needs, and either catalog may declare a listed word.
Redeclare a framework string with the same kind (simple string or counted
phrase), the same parameter names in any order and the same `number`, the
parameter that picks the form. Words live apart, under `entities`, so a word
and a string never meet.

1. For **each declared key**, take the first complete set in the active
   language, falling back to the default language. When neither has one, there
   is no winner; show the key itself.
2. Within each language try **project variant → project base → framework
   variant → framework base**, skipping variants without a matching tag.
   The fallback to the default language tries its base tag alone.
3. Take all required forms from one source and tag, skipping an incomplete
   set even when it contains the form needed now.

[`TranslationResolver`](../../../framework/backend/I18n/Translation/TranslationResolver.php)
applies them to one page, word or string, and
[`TranslationReader`](../../../framework/backend/I18n/Translation/TranslationReader.php)
asks it for a word or a string by key. For each full successful page reply,
`TabTranslations::forConnection()` obtains a reader from the recipient's
[accepted decision](#interface-translations) when the required rows are
available. `AbstractPage::withPageIdentity()` uses that reader for the existing
catalog identity and navigation, and for catalog cards the page has already
selected. It does not change the catalog tree or which links the page is
allowed to offer.
A set is complete when no field it needs is absent or blank: a word needs its
heading and every plural form of the set's own tag, a counted phrase every
such form, a simple string its text, a page only its heading. The result keeps
the key, the winner and each candidate passed over before it, with its source,
its tag and the reason: the tag is undeclared, or the set lacks named fields.

Assume a reader on `ru-RU`, default `en`, and only the candidates listed in
each row. All are complete unless a gap is shown.

| Candidates for one key | Winner and reason |
|---|---|
| Project `ru-RU` and `ru`, framework `ru-RU` | Project `ru-RU` wins within the first source |
| Project `ru`, framework `ru-RU` | Project `ru` wins before the search reaches the framework |
| Project `en`, framework `ru-RU` and `ru` | Framework `ru-RU` wins over its base while project `en` waits for fallback |
| Project `ru` has `Активны {count} сессии` for 2 but no form for 5. Framework `ru` has all forms | Framework `ru` supplies the entire phrase even for 2 because the project set is incomplete |
| Only project `en` and framework `en` | Project `en` wins after both sources miss Russian |
| Neither language has a complete translation of the declared key `sessions` | No winner because both searches failed. Show `sessions` verbatim |

With `HilosFeature::I18N`, startup checks that the declarations are well
formed and agree, not how complete the translation is. Without the feature
there is no catalog: `Hilos::translationCatalog()` answers null and asks no
provider.

- A malformed or contradictory declaration, or a provider class that cannot
  be read, refuses the start. Topology validation lists it with its other
  errors, naming `TRANSLATION_CATALOG`, the source (`framework` or `project`)
  and the place.
- A text that loses a declared name, uses an undeclared one or leaves a `[[:`
  unclosed refuses the start too. Each plural form is checked on its own, for
  the counted name as well; a blank text is a gap and is not checked.
- Give a new group a `purpose`, a note for the translator. A project adding
  to a framework group may leave it out; each source keeps its own note, and
  the two are not compared.
- Each text stays under its source and its tag as written. A field or plural
  form left out is not filled from another tag or source, and an empty
  breadcrumb differs from an absent one.
- Declaring a text switches nothing on: it registers no page and no
  subscription and puts nothing on a screen. The catalog picks no winner
  between sources or tags; that is the lookup order above.

A project that words the built-in sign-out its own way and adds a counted
phrase to the same group:

```php
final class ShopTranslationCatalog implements CatalogProviderInterface
{
    public static function getCatalog(): array
    {
        return [
            TranslationKey::GROUPS => [
                'layout' => [
                    TranslationKey::STRINGS => [
                        'menu_logout' => [TranslationKey::TEXT => ['en' => 'Log out']],
                        'unread_total' => [
                            TranslationKey::PARAMS => ['count'],
                            TranslationKey::NUMBER => 'count',
                            TranslationKey::TEXT => ['en' => [
                                TranslationKey::ONE => '[[:count]] unread message',
                                TranslationKey::OTHER => '[[:count]] unread messages',
                            ]],
                        ],
                    ],
                ],
            ],
        ];
    }
}
```

The catalog stores a substitution such as `[[:count]]` as written; `{count}`
in the examples on this page stands in its place.

### Words And Whole Phrases

Ship the same CLDR rules for integer counts in PHP and the browser, with no
separate forms for fractions or millions.
Choose the form by the **winning tag**, including a regional or fallback tag.

| Input and complete set | Form or text |
|---|---|
| 0, framework `pt-BR` variant | Same form as 1 |
| 0, framework `pt-PT` variant | Same form as 2 |
| Same count, winning tag changes from `pt-BR` to `pt-PT` | `0 sessão` → `0 sessões` |
| Russian reader, 21, fallback to project `en` | `21 sessions` by English rules |
| Framework `ru` word in a heading or before a count | Heading form in both `Сессии` and `Сессии (2)` |
| Same word for one item without a number | Form for 1, `сессия` |
| Same word after the count in a cell | `0 сессий`, `1 сессия`, `2 сессии`, `5 сессий`, `21 сессия` |

- Give a simple string one value and a counted phrase one declared numeric
  parameter and **complete text for each form**.
- In the row [missing the form for 5](#which-set-wins), the framework `ru`
  phrase for 2 is `Открыты {count} сессии` → `Открыты 2 сессии`, and the one
  for 5 changes the verb too — `Открыто {count} сессий` → `Открыто 5 сессий`.
- Preserve the declared substitution names in any order and insert values
  as plain text.
- For `From {name} to {team}` translated as `Для {team} от {name}`,
  `name` = `<Ada>` and `team` = `Core` give the literal text `Для Core от <Ada>`.
- Refuse a translation that drops a declared name such as `{name}` or adds
  an undeclared one such as `{role}`; [startup](#which-set-wins) does.

`TranslationReader` refuses an address no catalog declares and answers with a
record for the browser. Without a translation all of it but `key`, `params` and
`number` is null; a counted phrase has a map of forms as its `text`:

```json
{"key": "blocked_since", "tag": "ru", "params": ["date"], "number": null, "text": "Заблокирован с [[:date]]"}
{"key": "session", "tag": "ru", "title": "Сессии", "forms": {"one": "сессия", "few": "сессии", "many": "сессий"}}
```

Both sides show a record alike, through its own methods in PHP and through
[`translatedText.ts`](../../../framework/frontend/core/src/language/translatedText.ts)
in the browser, where
[`pageTranslations.ts`](../../../framework/frontend/core/src/language/pageTranslations.ts)
(`pageTranslations(scopes)`, exported from `@hilos/core/base`) now calls it
while concrete screens have not connected it yet (first screen in HIL-3001).
Pass values as ready text and the count apart: `1 234` is shown, 1234 picks the
form. Names that differ from `params`, a counted phrase without a count and a
simple string with one are refused, translated or not.

### From Users To Profile

The [page head](page-head.md#catalog-and-breadcrumb) already follows the
catalog tree. In an adopted breadcrumb, an absent translated caption uses the
selected title and an explicitly empty caption omits the link. An absent or
explicitly empty lead is carried as an empty string.

- For an existing catalog entry with a declared translation and a reader,
  choose one page record by the [lookup order](#which-set-wins). Its heading
  must be nonempty; its heading, breadcrumb caption and lead all come from
  that same source and tag. Missing fields are not filled from another
  candidate. With no reader or no declaration, the catalog's static text
  remains. If declarations exist but no candidate has a usable heading, the
  heading falls back to the page key, the breadcrumb caption is absent and
  the lead is empty.
- The same reader supplies the existing page label and lead, breadcrumb,
  adopted owner and tabs, child cards, and already selected Dashboard or
  Profile sign-in cards. An absent breadcrumb caption falls back to the
  selected heading in the shared breadcrumb; an explicit empty caption omits
  that crumb. A child tab uses its own selected heading when its breadcrumb
  caption is absent, empty, or whitespace-only. The first tab contributed by
  a served owner uses `layout.tab_overview` in the same lookup order, including
  project overrides. Without a reader or a selected translation, it uses the
  static `Overview` label.
  Catalog membership, card selection, ordering and link eligibility stay as
  they are, and the reader does not replace a permitted
  [live instance name](page-head.md#one-reply-and-live-name).
- In every full `page_response`, `AbstractPage::withPageIdentity()` uses that
  same single reader from `TabTranslations::forConnection()` to send only the
  strings and words declared directly on the page alongside its permitted
  navigation and data, following the
  [one-reply rule](../signals/subscriptions.md#one-subscription-answers-everything-the-page-renders)
  with no second request, signal, payload section or subscription. When the
  page's translation-catalog entry declares at least one string or word,
  `payload.data.pageTranslations`
  ([`PageTranslations`](../../../framework/backend/I18n/DTO/PageTranslations.php))
  carries `{"strings": [...], "nouns": [...]}` in catalog order — both lists
  always present, `[]` when one side is empty — or `null` when the translation
  context is unavailable, including for an accepted null language. An
  explicit null tells the receiver to clear the earlier set
  ([wire-protocol.md](../frontend/wire-protocol.md#page-subscriptions-01)).
  Every declared key remains in its list even without a complete translation
  (`tag` and `text` are `null` with `params` and `number` preserved on a
  string; `tag`, `title` and `forms` are `null` on a word, leaving `key` to
  display), and the wire carries no catalog source, skipped candidates,
  language IDs or substituted values.
- Omit `payload.data.pageTranslations` when I18N is off, the page has no entry
  in the translation catalog, or its entry declares no strings and no words of
  its own (including a navigation-only entry), as well as on partial
  data-only `page_response` updates. Page body text without translation
  declarations keeps its existing text and requires no translation data to
  render.
- `pageTranslations` ships uninterpolated catalog templates, and
  `AbstractPage::withPageIdentity()` applies `hideForViewer()` to the page's
  own sections for an admin view-mode viewer before adding the shell and
  `pageTranslations`. Apply the reader's visibility rules **before**
  substituting values into a template so a hidden name cannot reappear in a
  sentence.
- Read and release page translations with the page scope in the client core
  through `pageTranslations(scopes)`
  ([`pageTranslations.ts`](../../../framework/frontend/core/src/language/pageTranslations.ts),
  exported from `@hilos/core/base`), which tracks
  `scopes.pageDataSignal('pageTranslations')` via a lazy `computedSignal`. It
  validates the payload structure (`translatedStringSchema`,
  `translatedNounSchema`), canonical tag and required plural forms via
  `integerFormsFor`, and key uniqueness within each list; an absent or
  unreadable bundle returns `undefined` without mixing in the previous set, a
  partial `page_response` omitting the key keeps the current bundle, and
  explicit `null` clears it. Together with the page scope managed by
  [`bindPageScope.ts`](../../../framework/frontend/core/src/subscription/bindPageScope.ts),
  `PageSubscription`, and `ScopeManager`, the bundle is released when leaving
  the page, on repeat `subscribe` (including to the same key), on
  `awaitPageAnswer`, on subscription refusal, and on `unsubscribe`. Navigation
  (`pageIdentity` and `dashboardSections` in
  [`hilosPageIdentity.ts`](../../../framework/frontend/core/src/routing/hilosPageIdentity.ts))
  and live-name binding
  ([`hilosPageInstanceName.ts`](../../../framework/frontend/core/src/routing/hilosPageInstanceName.ts)
  and [`profileHead.ts`](../../../framework/frontend/core/src/profile/profileHead.ts))
  read the already-translated captions from the same response, preserving
  `page` keys, arrival order, and translated `pageTabs` labels without renaming
  tabs by the live instance name; concrete screens have not connected
  `pageTranslations(scopes)` yet (first screen in HIL-3001).

In an I18N project, guests and signed-in tabs can join the public group
[`hilos_strings:<key>`](../signals/subscriptions.md#group-subscription)
independently of a page. The entire case-sensitive suffix must name a group in
the merged catalog. A missing or empty suffix returns
`400 group_address_mismatch`. An unknown key returns `404 group_not_served`
before membership. The request params have no effect on the catalog key,
language, or parameter values.

After `Applied` the first answer uses the current accepted decision, as
described under [Group subscription](../signals/subscriptions.md#group-subscription).
The group's `group_response` carries a `payload.strings` list
in catalog order. Each entry carries `key`, `tag`, `params`, `number`, and
`text`. The params and number carry parameter names; the response carries no
identity, connection, or parameter values. A phrase missed by the normal
lookup keeps its key and parameter declarations with null tag and text.

In the browser `groupTranslations(group)` from `@hilos/core/base`
([`groupTranslations.ts`](../../../framework/frontend/core/src/language/groupTranslations.ts))
opens `hilos_strings:<group>` and reads its latest answer with
`string(key, values?, count?)`. The first call for a group opens it for the life
of the document, and every later handle shares its one join and its strings, so
a navigation neither drops them nor asks again. Until the first answer, after an
empty or unreadable one and for a key the answer does not hold, `string()`
returns `undefined`; a string without a translation shows its key. Each answer
replaces the whole set, and a change of person or a lost socket leaves the words
in place until the next one. No screen opens a group yet
(first screen in HIL-3003).

The library marks the catalog key as used after it assembles a complete
successful answer, including an empty one, and before returning it for delivery.
The mark is recorded once per key and lives until a clean start. Catalog reads,
pending or stale attempts, refusals before entry, failed content assembly,
parameter updates and [addressed refreshes](browser-source-fanout.md#addressed-group-refresh)
create no mark.

For Users → Profile on `ru-RU`, suppose the complete catalog sets for the
Profile entry are project `ru` (title `Профиль`, explicit empty breadcrumb
caption, lead `Управление аккаунтом`) and framework `ru-RU` (title
`Личный кабинет`, caption `Кабинет`, lead `Настройки аккаунта`). The
reader's permitted Profile data supplies the live name `Анна`. For the shared
sign-out string, the sole candidate is the complete framework `ru` entry
`Выйти`.

- Leaving Users drops its page scope and releases its `pageTranslations` set
  (including the `session` word) through `bindPageScope` / `ScopeManager`, so
  `pageTranslations(scopes)` returns `undefined` until Profile's answer
  arrives (concrete screens are not connected yet — HIL-3001).
- Profile's first `page_response` brings its own
  `payload.data.pageTranslations` (`{strings, nouns}`) with the Profile data
  whenever the Profile catalog entry declares strings or words of its own (or
  `null` if the translation context is unavailable), and omits
  `pageTranslations` when Profile declares only catalog navigation.
- The Profile catalog identity uses `Профиль`, the empty caption and
  `Управление аккаунтом`, all from project `ru` by the
  [lookup order](#which-set-wins). The empty caption omits the crumb. The
  existing catalog tree and applicability checks determine the available
  tabs, whose captions use the same reader; if the owner is served, its first
  tab uses the translated `layout.tab_overview` string.
- A `hilos_strings:layout` join for an accepted `ru-RU` decision returns
  `menu_logout` with text `Выйти`, followed by `tab_overview` with text
  `Обзор`, both tagged `ru`. The server keeps this group membership across
  page navigation.

On the connected Profile surface, the owner heading reads `Анна` from the
permitted instance data. The Shared header will use the group response to
show `Выйти` on both pages
(not in the code yet — HIL-3003, HIL-3010, HIL-3017).
See the Profile and Shared header rows of
[First Screens In Each SDK](#first-screens-in-each-sdk) for the corresponding
rendering.

### Switching In Place

For the sequence **en → ru → he → en**, assume all three languages are
available, with complete framework base entries and no project or variant
overrides. The examples leave each project's language selection unchanged.
The [lookup](#which-set-wins) is the same for any available language.

For each decision the server rebuilds the
[current page answer](browser-source-fanout.md#page-translation-refresh) and
[repeats the content of confirmed joins](browser-source-fanout.md#addressed-group-refresh)
of the strings groups and of the language list.
These deliveries use the existing page opening and group memberships.
The browser gathers them under the number of the decision and applies the
language, its formats, `lang`, `dir`, the page with its navigation, the
language list and the shared strings in one step. What it waits for, in which
order it applies the parts and where the wait ends are in
[Another language reaches the screen whole](../frontend/core-and-connection.md#another-language-reaches-the-screen-whole).

The table shows what the framework base set holds for Users. The navigation
title and the direction already change on the screen. The sessions column will
take its heading from the word of the page
(not in the code yet — HIL-3001), and the Shared header its sign-out from the
`layout` group (not in the code yet — HIL-3003, HIL-3010, HIL-3017).
The Users and Shared header rows in
[First Screens In Each SDK](#first-screens-in-each-sdk) cover the visible
text and arrow.

| Decision applied on Users | Navigation title and direction | Sessions heading and sign-out in the base set |
|---|---|---|
| `en` | `Users` · LTR | `Sessions` · `Sign out` |
| `ru` | `Пользователи` · LTR | `Сессии` · `Выйти` |
| `he` | `משתמשים` · RTL | `הפעלות` · `התנתקות` |
| Back to `en` | `Users` · LTR | `Sessions` · `Sign out` |

- For Users, prepare cell text with the word for every known count,
  including zero, and `—` only for an unknown count
  (not in the code yet — HIL-3001).
- Preserve numeric sorting, the search query, filters and the current page
  through the switch (not in the code yet — HIL-3001).
- If an account on the main address chooses `ru` with Users and Profile open
  in two tabs, each tab receives its own current page answer and the shared
  set on its confirmed layout group. With the base catalog assumed above,
  both use framework `ru`. The same addressed delivery applies across nodes.
  An independent reader whose decision stays on `en` retains its English sets.
- With `en` as default and `ru` chosen, [switching Russian off](#switching-off)
  supplies framework base `en` sets and restoring it supplies framework base
  `ru` sets again without another choice.
- A reconnect ends the previous socket's delivery. A change of identity
  retires the previous generation. The server answers newly admitted pages
  and groups from their current decision. On a new socket the client opens its
  page and joins its translated groups again, each once.
- On the same socket the client joins a translated group again after a change of
  person, when protected mode lifts, after a refusal, when the wait for its
  answer runs out, and under a new number over an unchanged language and region,
  which tells that the server began a new generation and dropped the joins.
  Causes that come with one `handshake_response` send one join, and after a
  refusal the join goes out with the next such response that names a language.
  Navigation sends no join.
- The current page, its navigation, the joined groups, `lang` and `dir` change
  together, without a reload. The agreed exception is the limit of the wait:
  after it the screen can show two languages until the late part comes.
- If the reader opens Profile during the switch, the wait for Users ends, and the
  current decision is applied to Profile and the remaining groups.
- A refusal ends the wait for its own part. An answer to an earlier page opening,
  connection or choice is ignored, even a late answer to the **first** `en`
  in `en → ru → en`. A change of person is a new decision, so an answer for the
  person before is ignored by its number.

### Country Names

The language list and the country card name a country for the tab that reads
them: [`Countries::namesForReader()` and `nameForReader()`](../../../framework/backend/Database/View/Collection/Countries.php)
take its [reader](#interface-translations), and a tab without one reads base
names in the default language. The
[countries table](../../../framework/backend/Tables/I18n/HilosI18nCountriesTable.php)
reads base names in the default language for everybody.

The language window shows native language names, puts the countryless locale
first and keeps the supplied order for the other variants. The server sorts
them by the name or code that reader sees, comparing bytes and ignoring the
case of ASCII letters only. With the built-in names and `en`, `en-GB` and
`en-US` all available, an English reader sees `English` and under it `en`
first, then `en-GB` (`United Kingdom`) and `en-US` (`United States`). A
Russian reader sees `Великобритания` at `en-GB`.

- The server reads one country's name or a map of names by country primary ID
  using the tab's recorded language. The locale counts as a variant when it
  exists, belongs to that language and has a country.
- In the [reference](languages-and-countries.md), an override row for that
  exact variant takes precedence whenever it exists. Only the absence of an
  exact override allows the base row in the tab's language to supply the name.
  The lookup stays within that language. A missing row or selected text of
  `''` yields no name. Any other text is returned verbatim, including
  whitespace and `'0'`.
- Suppose `gb` has the `ru` base name `Великобритания`. A `ru-UA` reader
  looking at `en-GB` gets that name when there is no `ru-UA` override.
  Saving `''` as the `ru-UA` override leaves `gb` unnamed for that reader
  until someone enters new text or deletes the override.
- An open country card and the language list follow both the tab and the
  reference. A new language or variant rebuilds the card with its
  [page answer](browser-source-fanout.md#page-translation-refresh) and the
  list with an [addressed refresh](browser-source-fanout.md#addressed-group-refresh).
  A committed change reaches each open card as that tab's own summary and each
  member of the group as [its own list](browser-source-fanout.md#updates-written-for-each-reader).
- Without a name for the reader the list carries the country code in capitals,
  so the chooser shows the code, and the card's `summary.name` is null.
- Order the chooser's country variants by the name or code supplied for that
  reader under the rules of the reader's language
  (not in the code yet — HIL-3000).
- When the reader's selected name is missing or empty, display the country
  code in the table. On the card, pair the code with a localized
  “Unnamed country” label. Preserve the stored value and its origin
  (not in the code yet — HIL-3000).
- Search and sort the name column by the displayed name or substitute
  code, recomputing the row's text, membership and position for that
  reader whenever the displayed value changes
  (not in the code yet — HIL-3002).

### An Open Date Picker

Today the [controller](../../../framework/frontend/core/src/primitives/dateTimePicker.ts)
resolves control labels at creation. `setFactors()` changes display factors
and leaves those labels in place. The
[Status work window](../../../framework/frontend/core/src/admin/status/hilosStatusWorkActions.ts)
takes the zone and [regional factors](#the-formats-a-reader-sees) on opening.

Suppose March is open, the reader has typed `04` for the day in `DD.MM.YYYY`
and the year is still empty. The picker uses a 24-hour clock and starts the
week on Monday. Assume the framework has complete base texts for the date
words and controls, with no overrides.

- **Language alone** — when another tab of the account switches from English
  to Russian, supply the open picker with month and weekday names and control
  labels from framework `ru` (`March` → `Март`, `Monday` → `Понедельник`,
  `Today` → `Сегодня`) immediately, preserving the typed parts, focus and
  open month (not in the code yet — HIL-2999).
- **Region changes too** — even if the new region uses `MM/DD/YYYY`, a
  12-hour clock and Sunday first, keep the order, separators, clock, week
  start and zone captured at opening so `04` still means day four
  (not in the code yet — HIL-2999).
- **Next opening** — take the current zone and the new region's factors,
  with the month first and `/` between the parts in this example
  (not in the code yet — HIL-2999).

For the words visible in a connected picker, see the Open calendar row in
[First Screens In Each SDK](#first-screens-in-each-sdk).

### First Screens In Each SDK

| Visible result | Vue | React | Angular |
|---|---|---|---|
| Localized sign-out hint, only the sign-out arrow mirrored in RTL | Shared header (not in the code yet — HIL-3003) | Shared header (not in the code yet — HIL-3010) | Shared header (not in the code yet — HIL-3017) |
| Translated controls and reader-specific country names | Language window (not in the code yet — HIL-3004) | Language window (not in the code yet — HIL-3011) | Language window (not in the code yet — HIL-3018) |
| Translated headings, search prompt and session counts | Users (not in the code yet — HIL-3005) | Users (not in the code yet — HIL-3012) | Users (not in the code yet — HIL-3019) |
| Localized navigation and page text | Profile (not in the code yet — HIL-3006) | Profile (not in the code yet — HIL-3013) | Profile (not in the code yet — HIL-3020) |
| Names or codes in the reader's search results and sort order | Countries (not in the code yet — HIL-3007) | Countries (not in the code yet — HIL-3014) | Countries (not in the code yet — HIL-3021) |
| Name in the reader's language or code with a localized label | Country card (not in the code yet — HIL-3008) | Country card (not in the code yet — HIL-3015) | Country card (not in the code yet — HIL-3022) |
| Translated names and controls with the draft intact | Open calendar (not in the code yet — HIL-3009) | Open calendar (not in the code yet — HIL-3016) | Open calendar (not in the code yet — HIL-3023) |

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

The region supplies the numeric templates. Today the formatter and the
picker share English month and weekday names and `AM` and `PM` from
[`readerWords.ts`](../../../framework/frontend/core/src/format/readerWords.ts),
which also supplies the formatter's `today`, `yesterday` and `tomorrow`.
Take those words from [interface translations](#interface-translations) and
update them with the language, including in
[an open picker](#an-open-date-picker) (not in the code yet — HIL-2999).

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

- **A language.** Every open tab where it is active moves with no click from
  the person: a tab whose person chose it moves to the default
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
  country is treated as a switched-off variant, and the open tabs move the
  same way; when the country is switched on again, they return.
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
which restates the sessions of those tabs; the shared owner of the project's
connection rows (`AbstractSessionConnectionsAgent`) answers each of them with a
new `handshake_response` and writes the row in it. A write that moves nobody
sends nothing, and several writes before one tick send one frame.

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
answers under `HILOS_TRUSTED_PROXIES`.

- The IP country comes from an IP-to-country database file in the MMDB format —
  DB-IP Lite Country or GeoLite2 Country. The lookup is `countryOf()` of
  [`IpCountryFile`](../../../framework/backend/I18n/Country/IpCountryFile.php):
  an uppercase ISO 3166-1 alpha-2 code, or `null` when the country is unknown.
- The operator puts that file, named `country.mmdb`, into the installation's
  country directory: the logical `$fs` directory `ip_country`
  (`FsContext::IP_COUNTRY`) registered `CLUSTER` (see
  [Node Or Cluster](filesystem.md#node-or-cluster)), whose path the environment
  value `HILOS_IP_COUNTRY_DIR` can override.
- With no file, or with no such address in the file, the IP country is unknown
  and nothing fails.

The stand has no file. An end-to-end test names the IP country the stand's new
connections arrive from with `test:i18n:connection-country <country|none>`: the
lookup answers that command past the file, and `none` clears the substitute.
The command is test-only; the browser time-zone check below still runs against
that substituted IP country.

- A file that cannot be read leaves one line in the log, and the IP country is
  unknown until the daemon restarts.
- By the owner's decision of 2026-11-26, a new file is seen after the daemon
  restarts and is not picked up on the fly.
- At every handshake, for a guest and a signed-in person alike,
  `connectionCountryForHandshake()` in
  [`AbstractSessionsLibraryAgent`](../../../framework/backend/Auth/Library/AbstractSessionsLibraryAgent.php)
  compares the IP country with the country of the browser time zone reported on
  that connection (`browserTimeZone`, normalized by
  [`BrowserTimeZone`](../../../framework/backend/Auth/Session/BrowserTimeZone.php)).
  When both countries are known ISO 3166-1 alpha-2 codes and differ, it drops
  the IP country to `null`, silently skipping the country rung on both the
  language ladder and the region ladder (owner's decision, 2026-12-12).
- When the two countries match, or when the browser time zone is absent,
  unusable, or has no single country — countryless zones such as `UTC`, `GMT`,
  and `Etc/*`, and multi-country POSIX or legacy names such as `CET`, `EET`,
  `EST`, `GB-Eire`, and `W-SU` — the IP country stands; an unknown IP country
  stays `null`.
- `BrowserTimeZone::countryCode()` reads canonical single-country identifiers
  from PHP's tzdb location metadata and resolves unambiguous single-country
  historical IANA names (`BACKWARD_CANONICAL`, such as `Asia/Calcutta`,
  `Europe/Kiev`, `Asia/Saigon`, `US/Pacific`) to the country of their canonical
  zone without rewriting the time-zone name stored on the session or person
  ([What The Browser Reports And The Person Keeps](time-zones.md#what-the-browser-reports-and-the-person-keeps)).
- Compare only ISO 3166-1 alpha-2 country codes, never UTC offsets. Do not
  derive a connection country from the browser time zone when the IP country is
  unknown, do not assign or store a VPN flag, and do not substitute the
  account's `time_zone`, `last_browser_time_zone`, `HILOS_PROJECT_TIME_ZONE`,
  or a previous session's zone for the zone of the connecting socket. Storing
  `hilos_session.browser_time_zone`, `hilos_user.last_browser_time_zone`, and
  the connection address does not change, and neither a time zone nor a country
  ever refuses a handshake.
- A mismatch without a VPN — traveling while the device keeps its home time
  zone, or using a neighboring country's zone — skips the IP country the same
  way; that is the accepted price.
- A rung takes `connectionCountry` as given and does not know where it came
  from. `null` — whether the IP country is unknown or was dropped on a
  time-zone mismatch — silently skips the country rung on both ladders; the
  order of the other rungs, manual choices, and suggestions do not change, and
  the country never feeds a suggestion.

The sessions library computes that filtered country once at the handshake — from
`WebSocketHandshakeSignalDTO::$clientIp` and this socket's normalized
`browserTimeZone` — remembers it for the still-connecting tab in
[`ConnectingTabs`](../../../framework/backend/Auth/Library/ConnectingTabs.php),
and sends it as a code (or `null`) in
[`SessionStateSignalData::$connectionCountry`](../../../framework/backend/Auth/Session/DTO/SessionStateSignalData.php)
for the one socket that connected; the address never leaves the library. Until
that tab's connection row has reached the library, its later frames to the tab
repeat the same already-filtered `connectionCountry` from `ConnectingTabs`
(`null` included), so whichever action-less frame
[`AbstractSessionConnectionsAgent`](../../../framework/backend/Auth/Session/AbstractSessionConnectionsAgent.php)
registers the row from records that value. Once registered, the tab's connection
row remembers it as `connectionCountry`, and every later frame takes it from
there; every new connection or reconnection gets a fresh `acceptKey` and row and
checks the IP country against the new socket's `browserTimeZone` again, so a
move, a VPN, or a changed browser time zone reaches an open tab when that tab
reconnects. The default locale of the country gives its language even when that
locale is itself switched off.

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

For reading interface text see [Interface Translations](#interface-translations).
The following keys point to separate work.

- Manual catalog changes and their delivery — HIL-2920.
- Translation editors — HIL-2679.
- Audit and preview of a switched-off language — HIL-2680.
- Action results, messages and the region and translation of letters — HIL-2281.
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
