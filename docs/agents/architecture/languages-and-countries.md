# Architecture: Languages And Countries

Read this before changing languages, countries, locales or their names,
updating the reference, changing the default language or section addresses,
or switching the section on in a project.

Start with [The Reflow](#the-reflow) for the built-in catalog and
[External Updates](#external-updates) for the rules on outside sources.
In this architecture for HIL-70, each marker names the leaf responsible
for implementing that rule and clearing its marker in the same commit under
[A Rule Written Ahead Of Its Code](../rule-authoring.md).

## Words

- **The reference** — the five tables below.
- **The built-in catalog** — the reference data shipped in the framework sources.
- **The reflow** — applying that catalog at startup when its fingerprint differs.
- **An external attempt** — one run of an update from outside sources, under
  an ID of its own, from the moment the update agent accepts the request until
  the run ends.
- **A known row** — its code is in the built-in catalog.
- **An own row** — today, a row whose code is absent from the built-in catalog.
- **An imported country** — a country added by an external update, distinct
  from one added by a person (not in the code yet — HIL-2957).
- **Switched on / switched off** — the row's `enabled` value.
- **A locked name** — a name protected from reflow and CLDR updates by `locked`.
- **The i18n library** — the agent holding all five tables and the reflow record.

The epic calls these the language and country libraries; in Hilos terms they
are one reference held by one library. [Library](entity-libraries.md) names an
agent, not a dictionary of values.

## Core Rule

The reference belongs to the framework: one library owns the five `hilos_*`
tables, and a project activates the section without supplying its contents.

Language editions and other public product addresses resolve a language,
country or locale by its immutable code. The five i18n admin detail URLs use
the row's primary ID instead. Internal references and action targets carry the
captured primary ID, under [entity references](../orm/entity-references.md).

To edit a language, country or locale, **switch off → edit → switch on**.
The switch freezes that row for people and for reflow. A name is a separate
row with its own lock. See [The Lock On An Edited Name](#the-lock-on-an-edited-name)
for manual edits and [Which Base Name Wins](#which-base-name-wins) for source
priority.

The owner's reason (2026-09-12): a switched-on row is live — people have the
product open in that language, and it must not change underneath them.

## The Five Tables

Names follow [entity first, then purpose](../code-style/table-names.md), with
the framework prefix `hilos_`.

| Table | Columns and meaning |
|---|---|
| `hilos_language` | `id`; `code` — unique ISO 639-1 code; `native_name` — the language's own name; `rtl` — writing direction, a property of the language rather than the locale; `enabled`. |
| `hilos_country` | `id`; `code` — unique ISO 3166-1 alpha-2 code, in the catalog's case (`us`); `currency_symbol` — for display; `currency_code` — three-letter ISO 4217 code, for calculations; `default_locale_id` — a locale of this country, or empty to take formats from the language; `enabled`. A composite database key on (`id`, `default_locale_id`) holds the default to a locale of this country. |
| `hilos_locale` | `id`; `code` — composed by creation from the pair (`en-GB`), or the language code alone (`en`) without a country; `language_id`; `country_id` — empty for the language's countryless locale; `date_format`, `time_format`, `number_format`, `phone_format`, `address_format`, `measurement_system` (`metric` / `imperial`), `collation`; `enabled`. The pair is unique. |
| `hilos_language_name` | `id`; `language_id` — whose name; `in_language_id` — the language it is written in; `locale_id` — empty for the base name, otherwise an override for one locale of the writing language; `name`; `locked`; generated `locale_slot` for uniqueness. |
| `hilos_country_name` | `id`; `country_id` — whose name; `language_id` — the language it is written in; `locale_id` — the same base/override rule; `name`; `locked`; generated `locale_slot` for uniqueness. |

There is no `name`, `subdomain` or `sort_order` column on a language (owner's
decisions, 2026-09-11–12). There is no single name for a language: names are
written in other languages. A subdomain label can diverge from a code, while
an edition is addressed by code. Language ordering decides nothing.

A locale's formats are chosen from the closed lists in `LocaleTemplates`
(ported from hleb). The create and update write doors refuse any other template,
including writes made by reflow. Its first weekday is one of the seven days of
`Weekday`: an action naming another value is not read and is refused with
`Unknown first weekday: <value>`.

Environment values and language-edition URLs use language codes at their
external boundary. Catalog lookups use codes as definition keys. The five i18n
admin detail URLs use primary IDs. The entry boundary resolves each value;
internal relationships use primary IDs. Codes remain immutable in every row
state; this distinction introduces no rename operation.

For each pair of *what is named × the language it is written in*, allow one
base name and at most one override per locale. Both tables store a generated
`locale_slot = COALESCE(locale_id, 0)` and use a unique key on the named subject,
writing language and slot, so a second base name is refused by the database too.
The override's locale must belong to the language the name is written in — for
example, a country's English name may have `the United States` as its `en-GB`
override. An override needs an existing base name for that subject and writing
language; the actions check both conditions before inserting it.
A language's own name is `native_name`; its names table is for names in other
languages.

Every column of `hilos_language`, `hilos_country` and `hilos_locale` is
declared nonpersonal in `_piiNotPersonal`. Every column of the two names
tables, including generated `locale_slot`, has the same verdict. Under
[backup anonymization](backup-anonymization.md), a restore leaves such columns
unchanged; under [admin view mode](admin-view-mode.md), the viewer can see
them all.

A locale stores its first weekday in `first_weekday`: 0 = Sunday … 6 = Saturday,
the values of `Weekday`, carried as `firstWeekday` in `LocaleFormats` beside the
formats wherever the formats travel. A known locale takes the day of the catalog
(see [The Built-In Catalog](#the-built-in-catalog)); a locale the catalog does not
know starts on Monday. The day is edited in the locale window by the same freeze
as the formats: a switched-on locale is not edited, and reflow rewrites the day of
a switched-off known locale together with its formats. What a reader gets from it
is in [The Formats A Reader Sees](language-and-region.md#the-formats-a-reader-sees).
A locale does not store `timezone` (owner's decision, 2026-10-16). Time-zone
selection and application belong to HIL-1528; see [time-zones.md](time-zones.md).

## One Library Holds The Reference

One entity library, `hilos_i18n_library`, owns all five tables and the
single record in `hilos_i18n_reflow`. That table keeps only the last
committed fingerprint for the startup check. It holds no history.
The library also serves the section's pages.
Like every library, it has `SCOPE = CLUSTER` and `PLACEMENT = POLICY`.
See [entity libraries](entity-libraries.md) and [truth sources](truth-source.md).

This follows **one entity, one library**: the five tables are one entity for
that rule, because none of their rows can be written without reading the
others. Deleting a language carries away unlocked base country names written
in it and unlocked base translations that name it or are written in it. A
country's default locale is a language's locale, and a locale is a language ×
country pair. The reflow writes countries and their names in one pass.
Splitting the tables between agents would turn each such write into an
inter-agent operation, with no reason to place these small, cold tables apart.
The notifications library is the precedent:
`AbstractNotificationsLibraryAgent` holds the notification tables together,
three by claim and the channel preferences by reading.

The i18n library holds the **whole claim** — create, update and delete, the
default operation set.
Languages, countries and locales have no instance owner beside it: one
surface writes them, the section, and the startup reflow is the library's own
pass rather than a second writer. Their rows are few and cold. This is the
judgment called for by the [instance-owner rule](instance-owners.md).

For the handoff to this writer and the separate responsibility for recording
attempts, see [One Attempt At A Time](#one-attempt-at-a-time) and
[Progress And History](#progress-and-history).

The rule for a library beside instance owners, “A library never edits a row it
already wrote,” therefore does not apply here. `SettingsLibraryAgent`, the
only writer of its collection, is the same case; see
[entity libraries](entity-libraries.md). This ownership decision was made at
the epic's split with the owner on 2026-10-04.

Like settings, languages, locales and countries are read in every process —
`HilosDbContext::processWideReadCollections()` names them — because a tab's
language is decided by the agent that holds its socket, not by this library
(HIL-109); see [A Tab's Language And Region](language-and-region.md).

## Known And Own Rows

Today the built-in catalog alone decides membership by code. For example,
`Countries::cardSummary()` reports a country as own when the catalog lacks
its code, and `Country::deleteReason()` checks the same catalog first.
The reflow walks the catalog and cannot reach an own row. For how external
imports handle a code already entered by hand, see
[Countries, Currencies And Flags](#countries-currencies-and-flags).

- Adding a known language prefills `native_name` and `rtl` from the catalog;
  the person may edit them before adding it.
- Adding it also brings the catalog's base country names in that language,
  unlocked: `LanguagesActions::add()` creates the language and calls
  `CountryNamesActions::takeAllFromCatalog()` in one transaction — the piece the
  default language created at startup already uses.
- An unknown language code is allowed after confirmation that its own name
  and direction will not be refreshed, no country names will arrive for it,
  and framework updates will add nothing for it; the confirmation catches a
  typo such as `ez` instead of `es`.
- Phrases of the languages catalog callout regarding adding by code and custom
  languages appear together with "Add language".
- The add form tells known from own by the page data `builtInLanguages` of the
  languages list (the 50 catalog entries), with no request; the server picks
  the success text by the same catalog. A repeated code is refused by
  `LanguagesActions::create()`, so every door refuses it.
- A known locale pair arrives with all its formats and its first weekday from
  the catalog; the add window prefills them and allows each to be changed
  before saving.
- Reflow adds missing known countries. Once a code is present,
  `CountriesActions::create()` refuses a duplicate with
  `Country '<code>' already exists.`
- An unknown country is added after confirmation. The form distinguishes known
  and own codes without another request: the countries page response carries
  `builtInCountryCodes`, the 51 built-in codes. The server uses the same catalog
  to choose the success message.
- Phrases of the countries catalog callout regarding adding by code and custom
  countries appear together with "Add country".
- A newly added language starts switched off.
- A newly added locale starts switched off.
- A newly added country starts switched off.
- For a switched-off country with no default locale, the edit form prefills
  the catalog's default if that locale has been created, even when that locale
  is switched off; the person saves it. The table row and the card summary
  carry `locales` and `catalogDefaultLocaleCode`, so opening the window needs
  no extra request. The suggestion alone enables Save but does not ask to
  discard changes. Locale choices stay live; a vanished selection stays
  selected and marked as gone until the person changes it or the server
  refuses the save.

Creation thus never encounters the freeze. The startup default language has
its own rule below.

## The Switch That Freezes A Row

`enabled` belongs to a language, country or locale. Its code stays immutable
even while switched off. Switching on a country freezes its currency.
The lock on a name of that country is independent of the switch on either
the country or the writing language. See [External Updates](#external-updates)
for how the two protections apply to imported data.

The item actions of all three tables refuse edits of switched-on rows, whoever
calls them. The section and reflow use the same actions. Switching a row
on or off has its own checks below.

- The server refuses to edit a switched-on language (`LanguageActions::update()`);
  the language window shows its form disabled with the instruction to switch off,
  edit and switch on. The window opens from a row of the languages table and from
  the Main section of the language card. One action cannot belong to two pages,
  so the card sends `hilos_i18n_language_update` and the row
  `hilos_i18n_language_row_update`; both save through one page trait into the same
  door. For a known language the window says in one line that the reflow brings
  the catalog's values back while the language stays off; an own language is
  never refreshed.
- The same server refusal applies to a switched-on country. Its view window
  shows all four fields disabled and explains the freeze. Both the table row
  and the Main section of the card open the shared edit/view window; the mode
  is fixed on opening. One action belongs to one page: the card sends
  `hilos_i18n_country_update`, the row `hilos_i18n_country_row_update`.
  Both pass through `CountryUpdate::apply()` to `CountryActions::update()`.
  The edit window keeps its draft if the country is switched on or deleted
  elsewhere, blocks Save, and offers the shared conflict choices when the
  same field changed on both sides. A view stays a view after switch-off.
- The same server refusal and disabled form apply to a switched-on locale.
- The reflow skips a switched-on row: it checks the switch before it calls the
  item action, so the refusal never rolls a reflow back.

The accepted price: the default language can never be switched off, so its own
name is set once. There is also a narrow gap: a known row switched off, edited
and left off will be refreshed by the next reflow. The edit modal says so in
one line; no extra column protects that gap (owner's decision, 2026-09-12).

- The language item action refuses switching off the default language.
  The section's language card switches off another language through a confirmation
  window and reports success with the number of open tabs that leave the language —
  `Language <native name> (<code>) switched off. Tabs moved to <the default language's native name>: <n>`:
  every tab showing the language at that moment, zero included; a tab its browser
  chose for leaves by its ladder, not always for the default language; its locales
  and names stay in place.
  Tests create and enable a known language with `test:i18n:language:on <code>`.
  A test removes its language fixture in teardown with `test:i18n:language:delete <code>`:
  the library calls the existing item delete action, answers after commit, and accepts
  an already absent fixture. The action removes unlocked base country names written in
  the language and unlocked base translations in either direction. The default-language
  and database reference guards still apply.
  It does not count people's choices: it deletes a language a test person chose, and that
  person's choice then reads as the default language.
- The language card switches on a disabled language through a confirmation
  window. It shows the number of names and whether the countryless locale is
  missing, switched off or switched on. A missing or switched-off countryless
  locale raises a warning; neither state blocks switching on the language.
  Browser tests set the starting state with `test:i18n:language:off <code>` and
  `test:i18n:locale:on <code>` (or enable a language-COUNTRY pair with the same command).
- A country can be switched on without a default locale. The section's country
  card switches on a country through a confirmation window; no default locale
  is needed, and the window notes when it is missing or switched off without
  blocking the switch. Tests switch off a known country with
  `test:i18n:country:off <code>`.
- Switching a country off keeps its values: the button on the card opens a
  confirmation window with the count of locales and names, and they stay in
  place. Tests switch on a known country with `test:i18n:country:on <code>`.
  Tests set a known country's switch and default locale with
  `test:i18n:country:set <code> <on|off> <defaultLocale|none>`: the reply names
  what it found, and cleanup restores that with the same call.
- A switched-off locale is switched on from its edit window: Switch on next to
  Save turns the same modal into a confirmation step. Unsaved changes must be
  saved first; switching on an enabled locale succeeds without a write.
- A switched-on locale is switched off from its view window: Switch off next
  to Close turns the same modal into a confirmation step, and Back returns to
  the view without a request. The tracked `hilos_i18n_locale_switch_off` action
  takes `languageId`, required nullable `countryId` and `localeId`, keeps formats
  and names, and closes the window on success with `Locale <code> switched off.`.
  The table removes Enabled and replaces the eye with the edit control in
  every open tab without a reload; reopening the edit window unlocks the
  formats and the first weekday. Switching off an ordinary disabled locale succeeds without a write.
- Switching off the countryless locale of a switched-on language warns;
  while it is off, formats fall back to the default language. For the default
  language, the step explains the protection and disables confirmation. The
  item write door independently refuses with
  `Default language locale '{code}' cannot be switched off`, even if the locale
  is already disabled: this guard runs before the idempotent return.
- Switching off a country's default locale is allowed with a warning: while
  it is off, the country takes formats from the language, and the country's
  `default_locale_id` is kept. The warning applies whether the country is on
  or off. The table's computed `isCountryDefault` compares the locale id with
  that choice, is false without a country or locale, and follows country
  updates in every language window through the existing table source.

The switch-off step reads the live language card and focused locale row.
Another tab switching the locale off disables confirmation and says
`Switched off elsewhere just now.`; deletion of the locale, country or language
says `Deleted elsewhere — your text stays to copy.`. A pair whose locale vanished
can remain as a table row: a null locale code or formats still closes the write
door. The action's own source echo is not a foreign change, and its pending
request blocks the person's closing and another submit until acknowledgement;
a page change still closes the step. An admin-view reader can open the step,
with confirmation disabled. A known locale also warns that the next reflow can
replace its formats while it stays off.

What a switched-off language, locale or country hides from people is in
[What Is Available](language-and-region.md#what-is-available). The live list
every tab holds omits switched-off languages, switched-off locales, and locales
of switched-off countries. Every switch of a language, a locale or a country
reaches open tabs without a reload — see
[Switching Off](language-and-region.md#switching-off).

## The Lock On An Edited Name

Only the two names tables have `locked`. Creating or editing a name by hand
sets the lock, even for `""`. The lock protects the saved text from reflow
and CLDR updates and still lets a person edit or delete it. The catalog contains 2,550
country names. Reflow fills missing bases and refreshes unlocked bases for
the known languages present here.

The names pages apply these deletion rules today.

- Deleting a base language name removes it and its locale overrides in one
  transaction. The pair stays empty until a CLDR portion supplies its base
  translation again.
- Deleting a base country name removes it and its locale overrides. Only a
  pair available in the built-in catalog returns immediately, unlocked.
  If either code is absent from the catalog, the pair stays without a base.
- Deleting one override leaves the base and the other overrides alone.
  The built-in catalog supplies no overrides.

See [Which Base Name Wins](#which-base-name-wins) for the effect of an
external source on refresh and deletion.

The ADMIN language names page offers `hilos_i18n_language_name_add` and
`hilos_i18n_language_name_update`. Both carry `languageId`, `inLanguageId`, required nullable `localeId`
(`null` for the base), and the literal `name`. ADD also carries required nullable
`baseNameId`: null for a new base, the captured base ID for a correction.
UPDATE carries the existing row's `nameId`. Creation
and editing save `locked = true`, preserving empty strings and whitespace.
A saved empty base permits a locale correction; a saved empty correction is
its own value, not inheritance. The Vue table shows a pencil for either saved
value and a plus only for `null`. Clearing the field never deletes a name.

Update also carries `expectedName`: the latest committed text acknowledged by
the row-edit session, including after Keep mine or Take theirs. The i18n library
compares it and writes in one synchronous handler, refusing a missing or changed
name; ADD refuses an existing base or correction. A replacement with equal text is refused when its ID differs. The expected text
protects changes to the same row; the captured ID protects delete/recreate.

The Vue window takes the parent row into focus and fixes its base/correction
coordinates and ADD/EDIT mode on opening. A late creation leaves ADD open with
its draft and receives the duplicate refusal in the modal. EDIT follows the
live name through the shared row-edit session and offers Keep mine and Take
theirs on conflict. A missing source leaves the draft available to copy and
blocks Save as Deleted. Busy and admin-view guards close the write controls;
success closes the window, and committed names reach other open tabs without
Apply or reload. The language and locale switches do not gate these name writes.

The ADMIN country names page offers `hilos_i18n_country_name_add` and
`hilos_i18n_country_name_update`, with `countryId`, `inLanguageId`, required nullable
`localeId`, and literal `name`. ADD carries `baseNameId` and UPDATE `nameId`,
with the same contracts as language names. They follow the same creation, editing and
locked-value rules, including empty strings and whitespace. UPDATE carries the
latest `expectedName` acknowledged by the row-edit session; ADD refuses an
existing name. The country, language and locale switches do not gate these
writes. The Vue window fixes its coordinates and mode on opening, keeps its
draft on refusal or disappearance, and shares one table focus with deletion.
Committed names and the country header reach both open tabs without Apply.

The ADMIN language names page offers `hilos_i18n_language_name_delete` and
`hilos_i18n_language_name_override_delete`. Both carry `languageId`,
`inLanguageId`, `nameId` and the literal `expectedName` captured after focusing the row;
the override also carries a positive `localeId`. The library refuses a missing or changed
name before writing. An empty string is a saved value, while `null` means no
name or inheritance. Names have no `enabled` field: neither the language nor
the locale needs switching off, and `locked` does not forbid manual deletion.

The ADMIN country names page offers `hilos_i18n_country_name_delete` and
`hilos_i18n_country_name_override_delete`, with `countryId`, `inLanguageId`,
`nameId`, the literal `expectedName`, and `localeId` for the override. Its confirmation
freezes the fresh focused value, while the live source blocks confirmation if
the country, base name or correction disappears, another name takes its place or
its text changes. A changed name is refused by the library; an equal-text
replacement with another ID is refused too. The base confirmation warns
that all current corrections go, including those added after it opened.

`CountryNameActions::deleteAndRestoreCatalog()` deletes the base and its
corrections and calls `CountryNamesActions::takeFromCatalog()` inside one
transaction. A failed restoration rolls back the rows and their cached state
and releases no announcements. The existing `delete()` keeps deletion without
restoration for system calls and fixture cleanup. An override uses its own
`delete()` and never calls the catalog.

## The Built-In Catalog

The catalog is five private array constants in
[`BuiltInI18nCatalog`](../../../framework/backend/I18n/Catalog/BuiltInI18nCatalog.php),
shipped with the framework version so changes are visible in the upgrade diff.
The catalog is about 171 KB, below the 1 MiB heavy-file guard in
[framework development](../framework-development.md).

| Contents | Size and values |
|---|---|
| Languages | 50: code, own name, `rtl`. |
| Countries | 51: currency symbol and code. |
| Locales | 128, including 8 countryless locales, with their formats and first weekday. |
| Country defaults | 87 default locales for countries. |
| Country names | 2,550 (51 × 50). |

The catalog supplies no language names. Its fingerprint changes with every
catalog edit. The fingerprint hashes all five recursively sorted maps as JSON,
then SHA-256; `I18nCatalogFingerprint` fixes that representation for reflow.
The currency-code map uses current tender currencies from Unicode CLDR 48.2.
A locale's first weekday is the CLDR 48.2 `weekData` `firstDay` of its country
(`supplementalData.xml`); a countryless locale takes the world value `001`,
Monday. A locale's date, time and number come from Unicode CLDR 48.2 by the
rule of CLDR fields, code → CLDR locale, and nearest template. The CLDR fields
are gregorian `dateFormats.short`, `timeFormats.medium`, and the `latn`
decimal and group symbols. Code → CLDR locale is the code itself when it is
in `availableLocales.full`; otherwise language-script-country, the script taken
from the code's `likelySubtags`; otherwise language-script when the script is
not native to the language; otherwise the language. `zh-TW` → `zh-Hant`,
`zh-HK` → `zh-Hant-HK`, `zh-SG` → `zh-Hans-SG`, `sr-ME` → `sr-Latn-ME`,
`sr-BA` → `sr-Cyrl-BA`, `pa-PK` → `pa-Arab`. CLDR has no `hi-NP`, `hi-FJ` or
`fa-TJ`, so `hi-NP` and `hi-FJ` take `hi` and `fa-TJ` takes `fa`. A locale of
the language's native country is the language itself: `en-US` → `en`,
`ru-RU` → `ru`, `de-DE` → `de`. The remaining seven countryless locales
(`zh`, `es`, `hi`, `ar`, `ru`, `pt`, `fr`) take the CLDR of their own
language. The nearest
template follows the date order and separator; `h` or `K` means twelve hours;
the decimal sign decides the number, and a space of any kind or an apostrophe
becomes a space. `minimumGroupingDigits` and lakh grouping are not expressed.
Countryless English `en` keeps the neutral `DD.MM.YYYY`, `HH:mm:ss` and
`1,000.00` (owner, 2026-11-29). The symbols, the phone, the address, the
measurement system, the collation and the other groups come from the local
hleb catalog.
The 87 country defaults preserve source hints even when a country is outside
the 51 built-in countries or the suggested locale has no built-in row: 38
country keys are outside that set and 21 locale references are absent. A
consumer checks that the suggested locale row exists before offering it.

## The Reflow

After provisioning the default language at startup, the library compares
the built-in fingerprint with the one in the database. A match skips the
entire reflow. A missing or different fingerprint triggers it. The built-in
catalog has no update button or schedule. Reflow reads the framework's
own data and makes no external request. For the distinction between a
committed reflow and an external attempt, see [Progress And History](#progress-and-history).

The recorded fingerprint is the one row of `hilos_i18n_reflow` (`id` always 1,
held there by a `CHECK`), written by `I18nReflowsActions::record()` as the last
step of the reflow, inside its transaction. It lives in the database because a
restore rewrites the database and not a file: a restored archive with an older
catalog must be reflowed on the next start, and a file would also differ between
the nodes of a cluster. It is not a row of `hilos_setting` either: the settings
library holds that table whole, and a key its catalog does not know is shown as
an orphan with a delete button, which would quietly trigger a reflow. The
comparison is equality, not "newer": a fresh installation, a new framework, an
older one rolled back to and a restored archive all reflow the same way.

Today the library applies the built-in catalog as follows.

- Create missing known countries, switched off, with no default locale.
- For each installed known language, fill missing base country names and
  refresh unlocked ones even when the country or language is switched on.
  Leave locked bases and locale overrides intact.
- Refresh only switched-off known rows of the three parent tables. Restore
  a language's `native_name` and `rtl`, a country's currency and a locale's
  formats and first weekday. Keep the country's default locale.
- Leave own rows untouched and create neither languages nor locales.

The last rule is the owner's decision of 2026-10-04; hleb's reflow created
everything. A fresh installation opens with 51 switched-off countries and
their names in the default language.

The reflow is one transaction, in the order countries, languages, locales,
names, record. A value already equal to the catalog's is not written. Any
failure rolls the whole reflow back together with the record: the start hook
fails loudly, the library serves the section on the data it had, and the next
start runs the reflow again. The default language is provisioned before it, in
a transaction of its own, so a failed reflow does not take that back. A default
language created on this start gets the catalog's country names in it inside
that first transaction — on a fresh installation there are no countries yet and
the reflow brings both, while after an env change to a new language its 51 names
arrive at once.

On an ordinary shared startup, the existing POLICY placement gives
`hilos_i18n_library` one holder, so it takes the catalog once regardless of how
many nodes start. A restarted holder compares the database fingerprint and
skips the same catalog. After a successful commit, `reflowIfChanged()` writes
`I18n catalog reflow committed: <fingerprint>` at INFO, outside the rollback
catch. A matching fingerprint or a rolled-back reflow writes no such line.
`I18nCatalogReflowTest` in chat proves the transaction is closed and the data
and fingerprint recorded before INFO, along with skip, rollback and retry.
A crash between commit and logging can leave a committed reflow without that
line; restart idempotence comes from the database fingerprint.

HIL-1505's cluster proofs are scenarios **41/42** and the five live i18n browser
checks on binance-btc-tracker: one startup and committed reflow, no repeat after
holder restart, another default language refused on both ends, and edits
delivered between masters. Their checks and pointed commands are in
[the cluster testing guide](../testing/cluster-stands.md#the-cluster-stands--six-demos-six-shapes).

## External Updates

### Sources And Releases

The [third-party notices](../../../THIRD_PARTY_NOTICES.md#unicode-cldr-country-currencies)
cover the built-in currency codes derived from CLDR 48.2. The browser's
[`countryFlag()`](../../../framework/frontend/core/src/language/countryFlag.ts)
forms an emoji from a two-letter country code.

- Fetch one published [Unicode CLDR JSON](https://github.com/unicode-org/cldr-json)
  release per attempt for `cldr-core`, `cldr-localenames-full` and
  `cldr-numbers-full` through
  [`CldrReleaseFetcher`](../../../framework/backend/I18n/Cldr/CldrReleaseFetcher.php)
  and
  [`CldrRegistryEndpoint`](../../../framework/backend/I18n/Cldr/CldrRegistryEndpoint.php),
  using the fixed `https://registry.npmjs.org` endpoint (with the test stand
  gateway permitted only under `AppEnv::TEST`), with no operator choice of URL,
  no mixing of package versions and SHA-512 `dist.integrity` verification before
  unpacking.
- On each fetched release, record its `source`, `version`, `license`
  (`Unicode-3.0`) and all three unmodified `package/LICENSE` notices in
  [`CldrReleaseBundle`](../../../framework/backend/I18n/Cldr/CldrReleaseBundle.php),
  verify `Unicode-3.0` in both the registry manifest and `package/package.json`
  along with the [Unicode License v3](https://www.unicode.org/license.txt)
  notice in each package's `package/LICENSE` (allowing the synthetic stand notice
  only on the `AppEnv::TEST` stand gateway), and document external CLDR updates
  in the
  [third-party notices](../../../THIRD_PARTY_NOTICES.md#unicode-cldr-external-catalog-updates).
- Fetch [flag-icons](https://github.com/lipis/flag-icons) at its own version
  from provider-defined addresses outside the operator's control
  (not in the code yet — HIL-2951).
- Accept only verified flag images free of active content and external
  references (not in the code yet — HIL-2951).
- When adding or changing the flag distribution, record its source and
  version, check that release's [MIT license](https://github.com/lipis/flag-icons/blob/main/LICENSE)
  and keep its copyright and permission notice with the copies
  (not in the code yet — HIL-2951).

### Countries, Currencies And Flags

- [`CldrCatalogSelector`](../../../framework/backend/I18n/Cldr/CldrCatalogSelector.php)
  takes the codes in `supplemental.territoryContainment.UN._contains` plus
  `PS`, `VA`, `HK` and `TW`, returning unique lowercase codes sorted by code.
- The reference country count is 197 in both CLDR
  [48.2.0](https://github.com/unicode-org/cldr-json/tree/48.2.0) and
  [49.1.0](https://github.com/unicode-org/cldr-json/tree/49.1.0). Both exclude
  `GG` and `AQ`. Selection uses the supplied release's membership list.
- `CldrCatalogSelector::namesForLanguage()` reads one territories document and
  one languages document for a requested writing language. Under
  `main.<writingLanguageCode>.localeDisplayNames`, it selects base names for
  the country codes selected from that release and base translations for the
  other languages in the bundle. Country keys match case-insensitively and
  come out lowercase. Language keys match the bundle codes exactly.
- A missing base key counts as one missing pair in its own category. Alternate
  keys and names from other writing languages are outside the selection.
  A selected value must be a nonempty string, and country keys that normalize
  to the same code must agree. Either violation rejects the language's result
  as corrupt. The catalog update will use this selection when it is wired
  (not in the code yet — HIL-2962).
- The reference test covers 9,850 country names (197 × 50) and 2,450 directed
  language translations (50 × 49) with all 50 known languages and complete
  base dictionaries. An installation's coverage depends on the selected
  countries, the languages in the bundle and the base names available.
- `CldrCatalogSelector::flagCountryCodes()` takes a snapshot of two-letter codes
  from existing countries the caller has found eligible for flags. It returns
  unique lowercase codes sorted by code, including an empty list for an empty
  snapshot. The snapshot supplies the entire flag selection.

For each country take the first legal tender in CLDR order whose validity
period includes the run date, skipping `tender=false`
(not in the code yet — HIL-2950). Use one symbol across languages for that
same currency code, trying the English narrow symbol, the regular English
symbol and finally the code itself (`IS` → `ISK` / `kr`, `AE` → `AED` / `AED`)
(not in the code yet — HIL-2950). If no currency qualifies, report the
country code and write no incomplete currency pair (not in the code yet — HIL-2950).

- Add missing countries switched off, up to 146 additions to the 51 built-in
  countries on the reference set without conflicts (not in the code yet — HIL-2957).
- Update an existing currency only on a switched-off, source-managed country
  where the write is allowed (not in the code yet — HIL-2957).
- Preserve the country's ID, code, default locale and all its locales and
  formats (not in the code yet — HIL-2957).
- Keep imported countries distinct from own countries and refuse deletion
  of an imported country on the server (not in the code yet — HIL-2957).
- When a source code matches a manually added own country, keep that row's
  origin, fields and rights and create no duplicate
  (not in the code yet — HIL-2957).
- Respect row protections when saving a verified flag, serve it locally
  and retain the last usable image if its replacement fails
  (not in the code yet — HIL-2958).

For example, when importing `IS` with an eligible currency, keep an existing
manual `IS` as an own country with its fields and rights
(not in the code yet — HIL-2957). If the installation has no `IS` row, add it
as a switched-off imported country (not in the code yet — HIL-2957).

### Which Base Name Wins

**Country names.** To choose the base to store for each country × writing
language, take the first available value in this order — **manual value**
(including a locked `""`) →
**last successful CLDR value for this pair** → **built-in name**
(not in the code yet — HIL-2960).

Check the base lock at write time, independently of either parent's switch,
so an edit saved during the download wins (not in the code yet — HIL-2960).
Preserve locale overrides on ordinary updates (not in the code yet — HIL-2960).
Own rows have no guarantee of automatic coverage (not in the code yet — HIL-2960).
Apply the same priority when filling from the built-in catalog and when
its fingerprint changes (not in the code yet — HIL-2961).

On confirmed deletion of a base country name, release its lock and remove
all the pair's locale overrides (not in the code yet — HIL-2960).
Immediately restore an unlocked base from the last available CLDR name
for the pair or, failing that, from the built-in name
(not in the code yet — HIL-2960). If neither exists, leave the base absent
until the pair arrives (not in the code yet — HIL-2960).
A successful delivery fills that gap even from the same release, without
recreating deleted overrides
(not in the code yet — HIL-2960).

For display selection and fallback labels, see
[Country Names](language-and-region.md#country-names).

**Language names.** `LanguageNamesActions::takeFromCldr()` accepts one portion
of translations keyed by named language code for one writing language. Both
languages must be known, installed and distinct. The action creates missing
bases unlocked and updates changed unlocked bases in place. It leaves locked
names, locale overrides, pairs absent from the portion, and the language and
locale rows untouched. It checks the width of every text before the first
write and returns the number of bases created or updated.

After deletion of a base translation, the native name is used until the pair
arrives again. Delivery from the same release can restore the unlocked base.
Deleted overrides stay absent. The library's external update handler will call
the action in the transaction that records the accepted portion
(not in the code yet — HIL-2962).

### One Attempt At A Time

- Run an external update only through the update agent,
  [`I18nCatalogUpdateAgent`](../../../framework/backend/I18n/Update/I18nCatalogUpdateAgent.php).
  It gives each accepted attempt a random ID, holds at most one active attempt
  and requires a monopolistic worker.
- Register it in `Hilos::AGENTS` as an unindexed pair with `PLACEMENT = POLICY`
  and the default `SCOPE = CLUSTER`. The leader then places one instance for
  the whole installation; add no start of your own.
- Send it the manual updates (not in the code yet — HIL-2963) and the scheduled
  ones (not in the code yet — HIL-2967).
- Cut the work of an attempt into steps under 0.1 seconds that never wait. The
  agent takes at most one step per tick, without a child PHP process.
- Supply the work that fetches and applies the data
  (not in the code yet — HIL-2962).
- Leave the section's pages and their edits to the i18n library. The library
  and the update agent each require a monopolistic worker, so a step never holds
  the worker that serves the pages, and an edit goes through while an attempt
  runs.
- By default schedule all groups every 36 hours (not in the code yet — HIL-2967).
- By default refuse a repeat while busy, queue nothing and skip a missed
  scheduled run until the next due time (not in the code yet — HIL-2956).
- While busy with repeats enabled, keep one slot for a pending repeat and
  refuse another manual request when that slot is occupied
  (not in the code yet — HIL-2956).
- When a scheduled run is due while busy with repeats enabled, use the free
  slot for that run or fold the trigger into the pending repeat and keep its
  accepted parameters (not in the code yet — HIL-2956).
- Enable soft stops by default (not in the code yet — HIL-2956).
  Accept a stop only for the active attempt's ID, stop at a safe boundary
  and keep acknowledged work (not in the code yet — HIL-2956).
- Have the server check administrator rights and whether each command is
  valid now, refuse control to viewers and return acceptance or a reason for
  refusal (not in the code yet — HIL-2963).
- Require the server to validate a nonempty selection of supported groups
  before accepting a request to start an update
  (not in the code yet — HIL-2963).

Create countries and update currencies only when the accepted selection
includes **Countries with currencies** (not in the code yet — HIL-2957).
Without that group, apply country names only to existing countries
(not in the code yet — HIL-2960). When the selection includes flags without
**Countries with currencies**, the catalog update agent will pass a snapshot of
eligible existing country codes to `CldrCatalogSelector::flagCountryCodes()`
before downloading flags, including when names are also selected
(not in the code yet — HIL-2962). A flags-only update will skip fetching CLDR
and translations (not in the code yet — HIL-2962).

The external update agent sends bounded, validated batches to the i18n
library (not in the code yet — HIL-2962). Before writing, the library checks
that the batch belongs to the active attempt and rechecks the write conditions
(not in the code yet — HIL-2962). The library applies each batch once and
acknowledges it by attempt and batch (not in the code yet — HIL-2962).
The update agent discards late replies for an attempt that is no longer active
(not in the code yet — HIL-2962).

Report an outcome for each selected dataset (not in the code yet — HIL-2962).
Count an omitted pair in a valid dataset as a skip and keep the pair's
previous value (not in the code yet — HIL-2962). Reject an unavailable or
corrupt dataset with a distinct outcome for each cause and keep that dataset's
prior data (not in the code yet — HIL-2962). Finish with a partial result when
some selected work was applied and some failed, distinct from full success
(not in the code yet — HIL-2962).

### Progress And History

- `hilos_i18n_catalog_update` stores external attempts and has a separate shape
  for built-in catalog events. Its moments are Unix epoch milliseconds. An
  accepted external request gets one row before work starts, with its trigger,
  selected groups (`names`, `countries` including currencies, and `flags`),
  start moment, known source releases, finish moment, outcome and exit code.
  Requests made while busy or recovering leave no row. An opening that fails
  before commit leaves the request unaccepted. When the physical COMMIT reply
  is lost, the agent keeps admission closed while it settles the original
  witnesses. If the opening committed, the current holder closes the
  unaccepted attempt as interrupted before accepting another request.
- The update agent holds all operations on `i18nCatalogUpdates` and only
  `Add` on `i18nCatalogWrites`. The i18n library owns the five reference
  tables and `hilos_i18n_reflow`.
- `hilos_i18n_catalog_write` provides storage for write evidence. Its primary
  key is an explicit sequence number, and its operation ID is unique. The
  nullable history ID has an index with the sequence number and has no
  foreign key, so evidence can outlive its history row. The schema also
  stores the operation kind and a nullable holder ID. External writes require
  the instance's claimed holder to match the primary tail. A built-in event
  copies that tail's holder, including null before the first claim. The ORM
  mounts this collection by key and exposes its fields as read-only.
- The agent writes CLDR and Flag Icons releases into the row as it learns them,
  so they remain visible on an interrupted attempt; a source it never reaches
  stays empty. A single successful terminal write closes the attempt, and only
  a write that finds its row open can close it. A later close leaves that row
  unchanged.
- `succeeded` has exit code 0, `failed` has 1, and `interrupted` has 143. A
  human stop uses `stopped` and exit code 130 (not in the code yet — HIL-2956).
  The exit code is stored separately from the outcome, so distinct failure
  reasons can share `failed`.
  A daemon stop, agent transfer or freeze records an interruption when the
  active work has no result yet. If a worker disappears, its next start closes
  any open attempt before accepting work and records the recovery time as the
  finish moment.
  While the database is unavailable, the agent keeps admission closed and
  retries recovery on later ticks. The history operations use the database's
  reconnect scope with one connection attempt and without retry delays inside
  the tick.
- The standalone lookup by run ID reads the attempt through its unique key
  and refuses a conflicting lock immediately. The physical COMMIT outcome
  comes from the ordered witnesses for the original transaction. After a
  confirmed opening the agent uses the retained history item for the close.
- A ready agent with no run or pending history work leaves the database alone
  on a tick. The next start or active step checks the holder on the primary.
  The agent stores releases discovered on the last step, including a step that
  throws, before releasing the work and recording the final outcome. A failed
  history write holds the slot. The next tick retries that write without
  advancing the work. Release runs once.
- At terminal stop, the agent first tries to store known releases and releases
  the work once even if that write fails. The failure is reported and the next
  instance recovers any row still open. On the normal path the agent writes
  the final outcome after release. A release exception changes a successful
  outcome to failed and preserves any earlier failure of the work.
- A built-in event row has `kind=built_in`, its catalog fingerprint, matching
  start and finish moments, and outcome `succeeded`; its run id, trigger,
  selected groups, source releases and exit code are null. Record a built-in
  history event only when a fingerprint change commits, never on a match or
  rollback (not in the code yet — HIL-2961).
- Keep that event separate from external attempts so that a reflow neither
  counts as an attempt nor replaces the last external result
  (not in the code yet — HIL-2961).
- `lastFinishedAttempt` reads the most recent completed external attempt from
  the database. It excludes active attempts and built-in events.
- Report actual progress in RT by attempt, with the current stage and known
  counts from the first run, a fraction when the total is known and an estimate
  of time remaining based on comparable completed attempts
  (not in the code yet — HIL-2954).
- Rotate the live log separately from database history and exclude raw
  responses and secrets (not in the code yet — HIL-2955).
- Keep history indefinitely by default and, if a retention period is set,
  remove only expired completed records, preserving the active attempt and
  the built-in fingerprint (not in the code yet — HIL-2968).

### Controls On Both Lists

Make current and previous attempt parameters, progress, log and result
available according to access rights on both lists, including on return to
the page (not in the code yet — HIL-2969). Show a single history in which
built-in catalog events are distinguishable from external attempts
(not in the code yet — HIL-2970).

| Vue surface | Behavior |
|---|---|
| Languages list | Show update status and controls according to access rights (not in the code yet — HIL-2971) |
| Countries list | Show the same update status and controls, plus each country's origin and its flag or a fallback (not in the code yet — HIL-2972) |
| Start | Open the same window from either list with **Names**, **Countries with currencies** and **Flags** all selected and require at least one group in the form (not in the code yet — HIL-2973) |
| Repeat | Offer a repeat subject to the busy rule (not in the code yet — HIL-2974) |
| Stop | Offer a soft stop and show the part already applied (not in the code yet — HIL-2975) |
| Country name deletion confirmation | Explain the loss of overrides and which unlocked base returns immediately, if any, without promising recovery in 36 hours (not in the code yet — HIL-2976) |
| Language translation deletion confirmation | Explain the loss of overrides and the native name until delivery, without promising recovery in 36 hours (not in the code yet — HIL-2977) |

Match these behaviors in React (not in the code yet — HIL-2978).
Match them in Angular (not in the code yet — HIL-2979).

### Worked Examples

1. **Repeat a release.** A second pass over the same countries creates no
   duplicates (not in the code yet — HIL-2957). If a missing country name
   is now supplied, the same release fills it once (not in the code yet — HIL-2960).
2. **KR's stored Russian base.** The built-in name is “Южная Корея”. Save
   the CLDR value “Республика Корея” as the unlocked base
   (not in the code yet — HIL-2960). Changing the built-in entry and
   reflowing preserves the stored base “Республика Корея”
   (not in the code yet — HIL-2961). A manual `""` stays stored as a locked
   base through the next external update (not in the code yet — HIL-2960).
   The next fingerprint change also preserves that locked base
   (not in the code yet — HIL-2961). Confirming deletion removes its locale
   overrides and restores the available “Республика Корея” as an unlocked
   base (not in the code yet — HIL-2960).
3. **Switched-on country.** Its currency stays unchanged during import
   (not in the code yet — HIL-2957). Its unlocked base name can take a new
   translation in the same attempt (not in the code yet — HIL-2960).
4. **Incomplete delivery.** Apply the valid names dataset, count the one
   missing pair as a skip and keep its old value (not in the code yet — HIL-2962).
   Reject the corrupt countries and currencies dataset and keep its previous
   data (not in the code yet — HIL-2962). Reject the flags dataset as
   unavailable (not in the code yet — HIL-2962).
   A failed flag replacement leaves the last usable flag in service
   (not in the code yet — HIL-2958). Report the three dataset outcomes
   separately and finish the attempt with a partial result
   (not in the code yet — HIL-2962).

## The Default Language

`HILOS_DEFAULT_LANGUAGE` names the default language by its exact lowercase
built-in language code. It is neither a setting nor a column (owner's decision,
2026-09-11–12). Every project with `HilosFeature::I18N` supplies it; projects
without the feature need not set it. The daemon validates the code against the
static catalog after reading required env values, before booting or opening
servers. An empty or unknown code refuses startup with the key and original
value in the error; the library also resolves it from env when starting.

- On first startup, the i18n library creates that language with catalog values
  and switches it on. It does this in one transaction together with its
  countryless locale, if the catalog defines one.
- Nobody can switch it off or delete it, regardless of where the request
  originates: the language item actions refuse both writes, even if the row
  is already switched off.
- Its own name and direction are taken from the catalog only at creation;
  an existing row is switched on without replacing them. Reflow skips the
  switched-on row.
- An unknown code prevents the node from starting and names that code; an
  own default language is not allowed, catching `ez` instead of `es`.
- Changing env leaves the former default as an ordinary switched-on language,
  which can now be switched off; the new default is created and switched on
  at startup.
- Its countryless locale is created with it at startup if the catalog has
  one. The language card warns when the countryless locale is missing or off.
- A cluster handshake refuses a node whose env names a different default
  language, through the `default-language` marker.

The handshake follows the admin view mode precedent in
[daemon lifecycle](daemon-lifecycle.md). The language list cannot be empty:
the default language is always there.

## Deleting

The database refuses deletion while a locale references its language or country,
or while a country selects the locale as its default. The checks below describe
the current reference. For the deletion boundary between imported countries and
manually added own countries with a matching source code, see
[Countries, Currencies And Flags](#countries-currencies-and-flags).

- A language can be deleted only when it has no locales and no names written
  by a person, whether naming that language or written in it, and no account
  has chosen it. Locked country names written in it also refuse deletion. A
  guest's choice, kept on the browser session, does not hold deletion.
- Deletion removes the language, unlocked base country names written in it,
  and unlocked base translations that name it or are written in it in one
  transaction. Locale overrides stay subject to the reference guards. A
  refusal or failed write rolls back both the rows and their ORM memory.
- The language item action refuses deleting the default language and checks
  every dependency again inside that transaction. Both page actions —
  `hilos_i18n_language_delete` on the card and
  `hilos_i18n_language_row_delete` on the list — take only `languageId` and
  call that item action. They acknowledge success with `Language <native name> (<code>) deleted.`
- Both page actions ask the language's deletion verdict before calling the item
  action, outside its transaction. The default language is refused first, with
  its own text. A language chosen in an account is refused with
  `Language '<code>' cannot be deleted: 1 person has chosen it.` or
  `Language '<code>' cannot be deleted: <N> people have chosen it.`; the number
  counts accounts, folded ones included, through
  `Hilos::$db->users->countChoosingLanguage()` and never reaches the wire. The
  item action and the test cleanup commands do not count choices: a test person
  whose language was removed reads the default language, as any tab whose chosen
  language is not available does. A person who chooses the language between the
  verdict and the removal is left the same way. A new door that deletes a language
  must ask the verdict itself and refuse a chosen language.
- Deleting a locale is refused while it is switched on or selected as any
  country's default locale, even when that country is switched off. Any language
  or country name override referring to the locale also refuses deletion,
  including an empty or unlocked override. Remove those overrides first;
  deletion never cascades into names.
- The locale item action checks those three reasons again at write time, in
  that order. The ADMIN page action `hilos_i18n_locale_delete` takes only
  `languageId`, required nullable `countryId` and `localeId`, calls that item action,
  and acknowledges success with `Locale <code> deleted.`
- Deleting a locale removes its formats and first weekday and leaves its
  language/country pair in the table. For that pair, the region ladder decides
  — see [The Region Ladder](language-and-region.md#the-region-ladder).
- The server refuses to delete a country whose code is in the built-in
  catalog. Switch it off instead.
- An own country can be deleted only while no locale or name references it
  — any locale, on or off, and any name row, including an empty base name or
  a locale override. The country's enabled state does not block deletion.
- The country item action checks the built-in catalog and every dependency
  again at write time; it removes no referencing rows. A refusal leaves the
  country and its cached data intact, and foreign keys protect a late reference.
  Both page actions — `hilos_i18n_country_delete` on the card and
  `hilos_i18n_country_row_delete` on the list — take only `countryId` and
  call that item action. Success acknowledges `Country <name> (<code>) deleted.`
- The Vue list's last actions column and the card's State section open one
  shared confirmation dialog. The list focuses the fresh row on open and
  releases it on close or unmount. The row and card expose the live server
  hint `canDelete` / `deleteReason`, for a language ordered default, chosen,
  locales, names, and for a country ordered known, locales, names. Any locale
  or name change refreshes the row hint, including deletion of the last
  reference. People's choices do not redraw it: `chosen` is counted when the
  row or the card is built, and the server counts again on delete. The hint
  never replaces the server's write-time check.
- A late blocked hint leaves an open confirmation available for the server's
  refusal. An idle dialog whose source disappears stays open with
  `Deleted elsewhere.` and Cancel; a language or country renamed under it turns
  Delete off the same way and asks to confirm again. During its own request, the
  dialog keeps its chosen target and tracked handle through the deletion echo,
  closes only on success, and only then navigates from the card to the list. Any failure
  remains in the dialog. A viewer can open it, but cannot confirm deletion.

For names, see [The Lock On An Edited Name](#the-lock-on-an-edited-name)
and [Which Base Name Wins](#which-base-name-wins). For a chosen language, see
[Deleting A Chosen Language](language-and-region.md#deleting-a-chosen-language).
A language referenced by a translation string — HIL-2280.

## Addresses

The five language and country detail routes use the persisted primary ID as
their address: `languageId` or `countryId` is a canonical positive decimal
string (`[1-9][0-9]*`) on the wire and a typed PHP `int` in the subscribe params.
A route addresses that row, not its code: after deletion, the old URL does not
open a replacement row created with the same code. Codes remain immutable and
keep their existing roles in models, catalog lookups, environment values,
code-based language editions and language/country ADD actions; the cards and
tables keep displaying their code labels. HIL-1473 registered the Names and
Locales page keys; the table below lists their current routes alongside the
detail routes. The Vue main language card is built (HIL-1478) and opens by
direct URL with one subscribed `languageCard` snapshot and live updates; its
Names and Locales pages use the same datum (HIL-1479). The Language entity head
and Overview / Names / Locales row are adopted in Vue, React and Angular. The
shared breadcrumb passes through Languages and ends at the live native name;
the row links only pages whose route exists in that project. The Vue and Angular
language Overview has three route-aware summary tiles — Names, Locales, and the
locale without a country — followed by Main and State. The Locales tile shows total
and enabled counts. The Vue and Angular Names editors explain base names and
locale corrections. The React language Overview likewise has route-aware Names,
Locales, and locale-without-a-country tiles followed by Main and State; its
Locales tile shows total and enabled counts, and its Main section shows the
writing-direction checkbox disabled. Its Names editor explains base names and
locale corrections.

The Vue names page of a language is built (HIL-1477): its table opens on the
language named by the address, under the shared head and tabs fed by
`languageCard`. So is its Vue locales page (HIL-1476): the table has a row for
the language alone and one for every country, keyed by
`<languageId>:<countryId>` or `<languageId>:null`, whether the pair has a locale
or not, under the same head and tabs. The Vue main country card is built the
same way with `countryCard` (HIL-1482). The Vue section root (HIL-1474)
mounts a context-bound overview with live, read-only Languages and Countries
tiles; each tile follows the section tabs' route eligibility. The Vue languages
list is built whole with its table (HIL-1474), the catalog tally callout above it
(`builtInCatalog`), and the marks legend below it (HIL-112), kept live by the
table's own fan-out. The language-list marks legend has five entries and no
preview row. Its row actions in all three kits include a `?` opener that shows
the current reason from the existing delete verdict; the opener is not added to
the language card. On the Vue card, State keeps that read-only reason visible
as words. The language Names pages in all three kits use a primary button to
add a missing base name or correction and an outline-primary button to edit an
existing one. The Vue names page of a country is built too (HIL-1483):
the names table opened on that country, standing under the card's shared header
and tabs fed by the same `countryCard` datum. The Vue countries list is built
whole with its table (HIL-1475), the catalog tally callout above it
(`builtInCatalog`), and the marks legend below it (HIL-1481), kept live by the
table's own fan-out. It has an Add country main action with the own-country
confirmation (HIL-1495). The callout and legend are the shared components of
the languages and countries lists. React also serves all eight reference pages
(HIL-1502); its section root draws two live tiles and requires
`HilosI18nOverviewContext`. Tasks and ecommerce-shop mount thin wrappers, and
`hilosAdminViews()` does not supply the React section-root key. Angular serves
the same eight pages (HIL-1503); its section root draws two live tiles and
requires `HilosI18nOverviewContext`. Polls and online-testing mount thin
wrappers, and `hilosAdminViews()` does not supply the Angular section-root key.

| Page key | Route |
|---|---|
| `hilos_i18n` | `/hilos/i18n` |
| `hilos_i18n_languages` | `/hilos/i18n/languages` |
| `hilos_i18n_language` | `/hilos/i18n/language/{languageId}` |
| `hilos_i18n_language_names` | `/hilos/i18n/language/{languageId}/names` |
| `hilos_i18n_language_locales` | `/hilos/i18n/language/{languageId}/locales` |
| `hilos_i18n_countries` | `/hilos/i18n/countries` |
| `hilos_i18n_country` | `/hilos/i18n/country/{countryId}` |
| `hilos_i18n_country_names` | `/hilos/i18n/country/{countryId}/names` |

See the [page registry](../frontend/page-registry.md). The
`/hilos/i18n/translate/**` branch goes away with HIL-2280.

## Internal IDs On The Wire

IDs are positive integer JSON numbers, with required `null` for an absent
optional child; numeric strings, booleans, floats, zero and omitted nullable
keys are refused. Language and country ADD keep their code attributes. Their
other actions use `languageId` or `countryId`. Country UPDATE carries
`defaultLocaleId`, and each locale choice carries `localeId` beside its code
label. The catalog suggestion selects that existing choice's ID on opening.
Locale ADD carries the parent IDs; UPDATE, DELETE and both switches also carry
the captured `localeId` and check the parent pair before the item action.

The first page response carries `languageCard.languageId` or
`countryCard.countryId`. `languageCard.summary.enabledLocaleCount` is a required
nonnegative integer: the enabled locales of that language, including its
countryless locale. `localeCount` still counts every locale, enabled or not;
`nameCount`, `countrylessLocale`, `canDelete` and `deleteReason` remain in the
summary. `Hilos::$db->languages->cardSummary()` uses the typed
`Hilos::$db->locales->countEnabledForLanguage()` View API, and the existing
`languageCard` BrowserData flow carries it. The whole `summary` has the
nonpersonal verdict. This adds no SQL, cache, RT state or request.

Names and locales windows take their numeric parent
filters from that card; no invented zero or code is sent before it arrives.
Lists use decimal ID row keys. Names rows use `String(inLanguageId)` and carry
`nameId: null` for a missing base. Corrections carry `localeId`, `countryId`
and their own nullable `nameId`. ID and text come from the same typed View row.
All these fields retain their column-backed admin-view policies.

Open windows capture those identities after focus. Live text on the same name
merges normally; a different name, locale or subject ID leaves the draft
available and blocks the stale operation. There is no fallback to the code,
parent pair or equal text of a replacement. Vue, React and Angular share that
contract, preserve the code labels, and use the primary-ID admin URLs.

## Switching The Section On

i18n is a framework feature.
The project:

- lists it in `Hilos::FEATURES`;
- registers the library's agent pair in `Hilos::AGENTS`;
- registers the three thin section pages in the server topology;
- runs `db:framework:pull` and applies the project migrations for the eight
  required tables. The sequence for a fresh installation is `hilos_language`,
  `hilos_country`, `hilos_locale`, `hilos_language_name`, `hilos_country_name`,
  `hilos_i18n_reflow`, `hilos_i18n_catalog_update` and `hilos_i18n_catalog_write`;
- supplies `HILOS_DEFAULT_LANGUAGE` with an exact built-in code;
- registers the `ip_country` directory with `registerIpCountryDirectory()` in
  its `FsContext::configure()` (HIL-2310, [filesystem.md](filesystem.md#node-or-cluster));
- registers thin subclasses of `AbstractHilosLanguagesGroup` and
  `AbstractHilosStringsGroup` in `Hilos::GROUPS`, both with `I18nLibraryAgent`
  as their subscription owner.

`I18nFeature` requires both groups. At startup,
`FeatureActivationValidator` refuses I18N when either group is missing and
refuses either registered group when I18N is not declared. All eight demos that
activate I18N register both server groups. The feature also mounts
`hilosUsedStringGroups` in runtime state for the first-use records created
after a public string-group answer is fully built.

The update agent of [One Attempt At A Time](#one-attempt-at-a-time) is not a
requirement of `I18nFeature`: the section switches on without it. Of the demos,
only `chat` registers it.
I18N is enabled in eight demos. On a track that is adding both history units,
the pull installs history first and write evidence second. Down drops the
evidence table first. Keep that table when rolling back the application.
Apply its down migration only after stopping writers and resolving outstanding
operations.

On 2026-10-07, HIL-1470 activated the feature, library agent, server pages
and migrations in `chat`, `tasks`, `polls`, `ecommerce-shop`,
`binance-btc-tracker` and `online-testing`.
The names tables of a language and of a country (`hilosI18nLanguageNames`,
`hilosI18nCountryNames`) are registered and bound to their pages in all six
(HIL-1477), and so is the locales table of a language
(`hilosI18nLanguageLocales`, HIL-1476). The languages table
(`hilosI18nLanguages`) is registered and bound to the languages list in all six
(HIL-1474), and the countries table (`hilosI18nCountries`) is registered and
bound to the countries list in all six (HIL-1475). All six demos bind
`languageCard` to the names and locales pages as well as to the main language
page (HIL-1479), and `countryCard` to both country card pages (HIL-1483). Vue
serves the section root at `/hilos/i18n` and the languages list at
`/hilos/i18n/languages` (HIL-1474), the main language card at
`/hilos/i18n/language/{languageId}` (HIL-1478), its names at
`/hilos/i18n/language/{languageId}/names` (HIL-1477) and its locales at
`/hilos/i18n/language/{languageId}/locales` (HIL-1476). The Binance BTC
Tracker and Chat mount thin, lazy Vue wrappers for the section overview and both
lists outside `hilosAdminViews()`: the overview receives its current page scopes,
and each list receives its project context. Both lists draw the shared section
head with `head-kind="section"` and `tabs-label="Internationalization pages"`.
The adopted language head shows the code beside the live native name and keeps
writing direction in its description; the live name appears in its shared h1,
breadcrumb and document title. The Vue language Overview has the three summary tiles,
followed by Main and State. The main card has Switch off and Switch on controls
(HIL-1486/1487) and the edit or view control of its Main section, which also
carries the frozen mark (HIL-1485). A row of the languages table carries the
same edit or view control (HIL-1485), with a trash button beside it. The card
summary and live table fields `canDelete` / `deleteReason` are hints: the
server judges again after the window opens.
Both Vue entries open the same delete modal, fixing the primary ID and native name
on open; the list first takes the fresh row into focus and follows it live.
A dependency appearing under the open window leaves confirmation available
for a server refusal, drawn in the modal's reserved error row. Busy blocks
closing and another submit. A vanished idle source says `Deleted elsewhere.`,
a renamed one that the language changed, and either turns Delete off until the
window is opened again; an own deletion keeps its action alive until
acknowledgement. Success closes
the modal; the card then navigates to the languages list, and the list keeps
its address and the table's normal removal/Apply model. An admin-view reader
may open a free language's modal, with confirmation disabled.
The Vue locales page adds a locale from a pair without one, edits a switched-off
locale, and shows a switched-on locale in the same window (HIL-1491). Server
actions serve the active demos that declare I18N, including Preferans. Each
existing locale also has a trash button,
including a switched-on or country-default locale. Its separate confirmation
focuses the fresh row, freezes the parent IDs, locale ID, codes and labels, and releases focus on close
or unmount. A late switch or default selection leaves Delete available for the
server's refusal. An idle missing locale, country or language says
`Deleted elsewhere.`, and a changed language name or country label says that the
locale changed; the window stays open with Delete disabled. During its own
request it retains the target and tracked action through the deletion echo,
closing only on success or a page change.
Failures stay in the reserved error row; pending blocks the person's closing and
repeat sends.
A viewer can read the window with Delete disabled. The table keeps the same pair
in place, immediately shows `No locale` and the plus instead of its tick and
edit/view/delete controls in every tab, and lowers the card's locale count.
The edit window switches a locale on (HIL-1493); switching off from the view
window is HIL-1494.
Vue serves the countries list at `/hilos/i18n/countries` (HIL-1475), the main
country card at `/hilos/i18n/country/{countryId}` (HIL-1482) and its names
at `/hilos/i18n/country/{countryId}/names` (HIL-1483). The card shows the
name, code, currency, default locale, enabled state, the switch-on window's
default locale note, the switch-off window's locale and name counts, and
read-only delete verdict: a known country never, else locales, else any name
row, block deletion. The main card has Switch on and Switch off controls
(HIL-1498, HIL-1497). Its Main section and each row of the list open the shared
country window: a pencil edits a switched-off country, an eye views a frozen
one (HIL-1496). The list's legend explains Custom country, View and Edit,
followed by Deletion blocked. The table row's trash control and the card's
State section keep their live deletion verdict and open the shared delete
confirmation (HIL-1499). A viewer may open these windows and fill the edit
fields; Save and the delete confirmation are disabled by the admin view mode.
React exports `HilosI18nLanguagesPage`, `HilosI18nLanguagePage`,
`HilosI18nLanguageNamesPage`, `HilosI18nLanguageLocalesPage`,
`HilosI18nCountriesPage`, `HilosI18nCountryPage` and
`HilosI18nCountryNamesPage`, with their public props (HIL-1502). The tasks and
ecommerce-shop demos mount seven thin consumers over their own
`hilosI18nLanguageContext` and `hilosI18nCountryContext`, each bound to that
demo's connection, actions and scopes. These context-required pages stay outside
`hilosAdminViews()`; the section root remains its default shell.
Angular exports the same seven pages, each taking its `context` input
(HIL-1503), and draws the same windows over the same core sessions: a language's
add, view/edit, switch on and off, delete, name and locale windows, and a
country's add with the own-country confirmation, view/edit, switch on and off,
delete and name windows. The polls, online-testing and preferans demos mount
seven thin OnPush wrappers over their own `hilosI18nLanguageContext` and
`hilosI18nCountryContext`, each bound to that demo's connection, actions and
scopes. These pages too stay outside `hilosAdminViews()`; the section root
remains its default shell.

Startup refuses a missing page, agent, `AbstractHilosLanguagesGroup`,
`AbstractHilosStringsGroup` or `ip_country` directory registration. The feature
definition requires all eight tables. The migration adoption test checks
selection and both directions of the history and write evidence pairs in the
eight I18N demos.
The section's e2e are organized into five family specs in binance-btc-tracker
(Vue), file-gallery-manager (React) and preferans (Angular): language, country,
locale, language-names and country-names. `i18n-overview.spec.ts` also lives in
binance-btc-tracker, file-gallery-manager and preferans. Shared browser checks live in
`framework/frontend/e2e/i18n.ts`; test-scoped fixtures and command wrappers live
in `framework/frontend/scripts/i18nFixtures.mjs` and
`framework/frontend/scripts/i18n.mjs`. Setup and cleanup call the `test:i18n:*`
commands through these shared wrappers (HIL-1824); `exampleInstallation()` sets
up the mockup installation (`I18N_EXAMPLE_INSTALLATION`) for a single test with
one `test:i18n:example:install`, arms one `test:i18n:example:clear` as its
teardown, and refuses if any required address is already occupied.
Follow [Feature Declaration](../app-topology.md) and the
[activation recipe](admin-feature-scaffold.md).
Eight demos register `hilos_languages`. The browser joins when the current
socket's handshake response names a tab language.
They are `chat`, `binance-btc-tracker`, `ecommerce-shop`, `file-gallery-manager`,
`tasks`, `online-testing`, `polls` and `preferans`.

Once built, the section root shows only Languages and Countries. Translation
subsections have no registered server page: the existing rule hides their cards
and answers 404 for a page the project does not serve. Build no separate
mechanism for that (owner's decision, 2026-10-04).

Edits of the languages table reach every open tab through the ordinary
[browser table source fan-out](browser-source-fanout.md) (HIL-1474), and so do
edits of the countries table (HIL-1475).
The columns are nonpersonal, so [admin view mode](admin-view-mode.md) shows
the whole section without allowing the viewer to change anything.
The country list reads the base in the installation's default language
(HIL-1475). The card header reads the name for the tab that opened it: the
correction of its exact variant, even an empty one, otherwise the base in its
language, and the default language's base while the tab has no accepted
language. An empty selected text leaves either lookup without a label, and so
does the absence of any row to select. The list then shows the country code
and the card header shows “Unnamed country” alongside the code. A saved empty
manual base still exists as a locked row.
Every success message of the section names its object the same way — a language
by native name and code, a country by its default-language base name and code
(the code alone when the lookup yields no label), a name by whose and in which
language, a correction and a locale by the locale code (HIL-1538).
For lookup by the reader's language and region, see
[Country Names](language-and-region.md#country-names).

## What This Page Does Not Decide

The i18n library alone reads the reference to build the language lists the tabs
hold. The `hilos_languages` group delivers each tab
[the one in its language](../signals/subscriptions.md#the-language-list).

Related rules and work outside this page include the following.

- [Interface Translations](language-and-region.md#interface-translations).
- Multiple currencies per country — HIL-2915.
- Country lookup by IP address — HIL-2625.
- Time-zone selection and application — HIL-1528; see [time-zones.md](time-zones.md).
- A working preview — HIL-2280.
- Multilingual CMS content — HIL-129; SSG language editions — HIL-130.

## Anti-Patterns

- **Wrong:** edit a switched-on row because it is known or the change is small;
  the switch protects the live value for everyone. Switch off, edit, switch on.
- **Wrong:** reflow by iterating database rows; that reaches own rows. Walk the
  built-in catalog instead.
- **Wrong:** add a “pin” button or put a lock on a language, country or locale;
  editing locks names automatically, while the three root tables use `enabled`.
- **Wrong:** target an internal mutation by code after capturing a row. Carry
  its primary ID and refuse if it disappeared. Language and country admin
  detail URLs also use that ID; code-based language-edition URLs continue to
  resolve codes at their public entry boundary.
- **Wrong** — give the built-in catalog a timer or an update button.
  Compare fingerprints at startup as in [The Reflow](#the-reflow).
- **Wrong** — treat a saved empty string as a missing name. It holds a lock.
  Use deletion to release it.
- **Wrong** — let reflow replace [the last CLDR name for a pair](#which-base-name-wins)
  just because the base is unlocked (not in the code yet — HIL-2961).
- **Wrong** — give a second agent write access to the reference.
  The i18n library owns all five tables and the fingerprint.

## Related

- [entity-libraries.md](entity-libraries.md) — the unit, holder and placement axes.
- [truth-source.md](truth-source.md) — the whole write claim and its operations.
- [admin-features.md](admin-features.md) — framework ownership and project activation.
- [admin-feature-scaffold.md](admin-feature-scaffold.md) — the activation recipe.
- [admin-view-mode.md](admin-view-mode.md) — visible columns and refused mutations.
- [backup-anonymization.md](backup-anonymization.md) — the nonpersonal verdict.
- [browser-source-fanout.md](browser-source-fanout.md) — updates to open tables.
- [daemon-lifecycle.md](daemon-lifecycle.md) — cluster handshake markers.
- [../app-topology.md](../app-topology.md) — feature declaration and page visibility.
- [../code-style/table-names.md](../code-style/table-names.md) — entity before purpose.
- [../frontend/page-registry.md](../frontend/page-registry.md) — page keys and routes.
- [../rule-authoring.md](../rule-authoring.md) — clearing a marker when its code lands.
- [language-and-region.md](language-and-region.md) — what people see of the
  reference: the ladders, choices, switching off.
