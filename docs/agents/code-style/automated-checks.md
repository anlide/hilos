# Automated Rule Checks

Read this when a rule in `docs/agents/*` should stop depending on memory, when a
guard test fails on your change, or when you are about to add a machine-checkable
rule.

## What is checked by machine

| Rule id | Enforces | Canonical rule |
|---|---|---|
| `AGENT-SIGNAL-PAYLOAD` | In `onSignalAgent(AgentSignalData $anyName, ...)`, a whole inner payload or one simple local alias passed as a positional call argument needs a preceding `instanceof` of the same expression in that case. Grouped labels share a body; strings, comments, other functions and cases do not count. A second check under the same id: every `instanceof` of the payload or an alias, in those cases and in the body outside the switches, refuses a mismatch — `if (!… instanceof X) {` whose block, or a positive `if`/`elseif` chain whose final `else {`, opens with `throw new InvalidAgentSignalPayloadException(`; another exception, a `return` or a skip is reported. Production roots only. Limited token walk: no callee types, field-read checks, expected DTO or throw-argument validation, import resolution of the exception, or control-flow proof; the canonical rule lists the unsupported forms. | [signal-handlers.md](signal-handlers.md#inner-payload-narrowing) |
| `INTEGRATION-TEST` | A concrete class opts into the rollback test lifecycle only with its own `#[Hilos\Testing\IntegrationTest]`, resolved through imports and aliases, and must extend `RollbackIntegrationTestCase` through its parent chain. The obligation runs both ways: a concrete descendant of that base must declare the marker on itself, and a marker on an ancestor does not. `Hilos\Testing\BreaksOrmState` is an interface the class implements; a class or method attribute of that name is refused, and a class that implements the interface needs that same class-level marker. Runtime reads the opt-in with `instanceof`. The guard checks lifecycle overrides, explicit test-local commits and scope entry, native PDO/mysqli bypasses, and known unsafe SQL reached through indexed test-local calls. Its call-graph and SQL extraction limits are described in the canonical rule. | [integration-tests.md](../testing/integration-tests.md) |
| `TEST-ROLLBACK-SCOPE` | A literal member call to `Database::beginRollbackScopeForTest()` is allowed only in the shared framework rollback harness and technical suite roots. Declarations, strings, and comments are not calls; marked test bodies and resolved helpers are also checked by `INTEGRATION-TEST`. | [integration-tests.md](../testing/integration-tests.md) |
| `COLLECTION-OBJECT-LIST` | Raw object lists in named method `@param`/`@return` tags under `Database/{Object,View}/Collection/` in `framework/backend` and `demo/*/backend`, all visibilities, static and abstract included. Only `fromArray` parameters and `toArray` returns are exempt (exact names, case-insensitive). One hit per violating tag, bound to a real parameter for `@param`. Reads raw list/array generics and array suffixes with direct object elements, nullable/union/intersection wrappers and local object-bounded templates; keys and scalar pseudo-types are not elements. Lexical only: no body inference, structured array shapes, inter-file aliases, class-level `@method` or other layers. Production roots only. | [internal-backend-api.md](internal-backend-api.md) |
| `COLLECTION-SQL-READ` | Direct `static` / `self` / `parent` `entityClass()::get()` / `count()` calls within a whole `Database/Object/Collection/` path segment, including nested project namespaces, only in production roots `framework/backend` and `demo/<name>/backend`. Case-insensitive PHP names and whitespace are accepted; one hit per call on the chain's first line. A real `T_COMMENT` of the form `// fresh-sql: <nonempty reason>` on that physical line is the only local exception, including for a multiline chain. Empty or displaced markers do not cover it; review judges the reason. No class loading or inheritance analysis. View collections, `CollectionExtra`, Entity, Actions, base `Objects.php`, tests and scripts are outside scope. Lexical only: aliases, arbitrary Entity names, raw SQL/PDO/reflection and inter-file helper calls are not detected; bypassing the same rule through them remains a review violation. Production roots only. | [object.md](../orm/object.md) |
| `COLLECTION-ITEM-NARROWING` | A concrete collection names its own item in the readers it inherits, under `Database/View/Collection/`, `Database/Object/Collection/` and `Runtime/State/Collection/` in `framework/backend` and `demo/*/backend`. The judged class is the one that itself writes its element constant as `Name::class` — `DB_ITEM_CLASS` and `OBJECT_COLLECTION_CLASS` on a View collection, `OBJECT_CLASS` on an Object collection, `STATE_CLASS` on a state collection; a base with no constant or an empty one, and a subclass that does not redeclare it, are not judged. The set by layer: View `getObjectCollection()`, `first()`, `last()`, `offsetGet()`; Object `first()`, `last()`, `get()`, `offsetGet()`; RT `get()`, `offsetGet()`. A View or Object collection narrows with a class-level `@method` tag or a real method with a native return type; a state collection only with a real method, since a tag cannot make `offsetGet()` throw. The type is compared with the class the constant names, both as written in this file: a leading `?` and a `null` branch are dropped, and a base class, a foreign class or an extra branch is a hit. One hit per missing or wrong reader, on the line of the class declaration, naming the line that cures it. Lexical only: no inheritance walk, no generic substitution, `current()` not judged. Production roots only. | [db-collection.md](../orm/db-collection.md) |
| `CODE-FQN` | Executable code names a class by its imported short name, and a short name written there resolves to a class. Two halves under one id: a `T_NAME_FULLY_QUALIFIED` token anywhere in code, and a short name that resolves nowhere — judged in the positions where a miss is silent or distant: `catch`, `new`, `instanceof`, `extends`, `implements`, a static access, and a parameter, property or return type. A name resolves when it is imported, declared in this file, declared by a neighbour of the same directory, or known to the autoloader under this file's namespace. A backslash inside a string or a comment is out of scope by construction: neither tokenizes as a name. | [qualified-names.md](qualified-names.md) |
| `PHPDOC-FQN` | A docblock names a class by an imported short name. Three classes of message under one id: a leading-backslash fully qualified name, a name partially qualified against the current namespace, and a short name that is neither imported nor declared in this namespace. The first covers the type position of `@throws`, `@param`, `@return`, `@var`, `@property`, `@property-read`, `@method`, `@extends`, `@implements` (generic arguments and array shapes included, read whole), and the `{@see ...}` / `{@link ...}` cross-references; the other two are read in the cross-references only, where a head is unambiguously a symbol rather than a type expression. A file's own constants and enum cases, a neighbour of its namespace, and a constant of the global namespace resolve without an import. | [phpdoc.md](phpdoc.md) rules 9 and 12 |
| `RT-STATE-REACH` | `getStateCollection()`, `getStateItem()`, and `$this->stateCollection` are used only in files under `Database/` or `Runtime/`, whatever the caller's role. | [rt-state.md](../runtime/rt-state.md) |
| `RT-STATE-MUTATE` | Which rows a backing RT state collection holds is changed only through the base actions. Six spellings are read on a recognized receiver — `add()`, `remove()`, `clear()`, `unset($collection[$id])`, `$collection[$id] = $state` and `$collection[$id] ??= $state`, the last three because the store routes them into `add()` and `remove()` — and they are legal only in the four files the rule lists: the two base `RtActions`, the sync applicator and the snapshot. The store's own row array is the second road to the same place, so `$this->states` is written only by `RtStates`, and reading it is not judged. A receiver is recognized as `getStateCollection()` called on anything, `$this->stateCollection`, `$this->_stateCollection`, or a variable one of those is assigned to directly, `??=` counting as such an assignment; `$this->states` is judged by that same pair of operators, and `??` alone is a read on either road. No baseline and no in-comment marker: a fifth legal writer is a line in the rule, with its reason. Every root. | [rt-state.md](../runtime/rt-state.md) |
| `DB-OBJECT-MUTATE` | Which rows a DB object store holds is changed only through the ArrayAccess door of `Objects`, which announces: `$this[$id] = $object` for a row that is born and `unset($this[$id])` for one that goes. The store's own row array is the road that bypasses the announcement, so `$this->objects` is written by two files only — `Objects`, which owns the door and the silent `hydrate()` seam, and `ObjectCollection`, which is no subclass of it and keeps a private array of its own under the same name. Five spellings are judged: a key write, an append, a replacement of the whole array, `unset()`, and a coalescing assignment of either a key or the whole array. Reading is not judged at all — `??` on its own stays a read — and neither is writing a field of a row already there. The receiver is read lexically as `$this->objects`, so a class that is no store but keeps an `$objects` property of its own is reported too — the way out of such a hit is to rename that property. No baseline and no in-comment marker: a third legal writer is a line in the rule, with its reason. Every root, tests included. | [object.md](../orm/object.md) |
| `VIEW-WRAPPER-BIND` | A view wrapper holds the row it was built from, never the variable that row was handed over in. Two halves under one id: `$this-><name> = &$variable`, the binding itself, and a parameter declared by reference, the signature that makes a caller produce the variable to bind to. The first is judged on every root — the `readonly` on `DbItem::$_object` and `RtItem::$_state` already refuses it at runtime, but a new wrapper hierarchy has no such field yet; the second only under `Database/View/`, `Database/Actions/`, `Runtime/View/` and `Runtime/View/Actions/`, since outside the wrapper layer a reference parameter is an ordinary accumulator or out-parameter. A closure's `use (&$captured)` clause is out of scope by construction: the walk reads parameter lists, and a capture list is not one. No baseline and no in-comment marker: there is no legitimate case to admit. Every root for the property write; the View zones for the parameter. | [collection-iteration.md](../orm/collection-iteration.md) |
| `ORM-CHAIN-OPEN` | The framework's ORM chain stays open and builds its own rows through the link constants. Two halves under one id, judged in the eight namespaces of the chain — the `Item` and `Collection` layers of `Entity`, `Object`, `View` and `Actions` under `Hilos\Database` — which the rule reads off the base class of each layer rather than writing down: a class there declared `final`, and a class there building a row of the chain by naming a framework class — `create()` / `fromEntity()` on an Object item, `get()` / `getById()` / `getAll()` / `getEmpty()` / `fromRow()` on an Entity, or `new` of either — where the road is `static::OBJECT_CLASS` and `static::entityClass()`. A name is resolved through the file's imports, else against its namespace; `self`, `static` and `parent` are not names of a class; a constant read off an Entity — `_table`, a column — builds nothing, and `countUpTo()` answers a number. Only the framework is judged, and by namespace rather than by root: a demo's chain lives in the demo's namespace, where its lowest classes may be `final` and are built by name as the demo likes; a fixture earns the judgment by declaring one of the eight namespaces. No baseline and no in-comment marker: there is nothing left to admit. Every root. | [inheritance.md](../orm/inheritance.md) |
| `ERROR-SUPPRESSION` | `@` silences a warning only under a `// warning-suppressed: <reason>` marker on the line directly above the call. Production roots only. | [error-suppression.md](error-suppression.md) |
| `FS-SEAM` | A file primitive that owes an exception is called through `Hilos\Fs\FsPath`, the one file the rule exempts, matched by the tail of its path. Three signs, at most one hit per call: a file opened under `@`, whatever the next line does; a suppressed primitive addressed by a path whose checked failure reaches a `throw` — either the call stands in the condition of an `if`, or it is assigned and the next statement is such an `if` over that same variable; and a path primitive called without `@` whose `false` result is tested — negated, compared to `false` on either side, the left of `?:`, a ternary's condition, the bare condition of an `if`, `elseif` or `while` alone or in a chain, or a variable whose first read after the assignment, within the enclosing block, is such a test — a branch no Hilos process reaches, since the managers' handler ends the process on the warning first. The first two signs judge the call the `@` covers, an assignment target standing in between included, so `@$h = fopen(...)` reads as `$h = @fopen(...)` does, and the third reads such a call as suppressed; list destructuring under `@` is not read at all. `realpath()` and `glob()` fail silently and are outside the third sign; a root declared standalone is outside it too. A result nobody examines is class D and stays silent; stream and socket primitives are not judged, since class B lives there. Production roots only. | [error-suppression.md](error-suppression.md) |
| `RANDOM-SOURCE` | A secret is drawn from `RandomHelper::secureBytes()` / `secureHex()`, which throw when the entropy source refuses. The tolerant `bytes()`, `hex()` and `integer()`, which fall back to `mt_rand()`, are callable only from a file the rule itself lists — an inventory of every caller, not a guess at which zones hold secrets. Production roots only. | [random-source.md](random-source.md) |
| `BLOCKING-RESOLUTION` | A host name is never turned into an address by a call that blocks the process: `gethostbyname`, `gethostbynamel`, `gethostbyaddr`, `dns_get_record`, `dns_get_mx`, `checkdnsrr`. Read in call position only, so one of these names in a string, in a comment, or worn by a method is not a hit; `gethostname()` is not in the family, being a `uname(2)` read with no resolver behind it. The list of allowed files is empty and is meant to stay so. Every root, tests included. | [blocking-resolution.md](blocking-resolution.md) |
| `PROCESS-FORK` | The PHP process is never forked by a call to `pcntl_fork` or `pcntl_rfork`. Read in call position only, so one of these names in a string, in a comment, or worn by a method is not a hit; `pcntl_exec` is not in the family, replacing the image rather than forking, and `proc_open` is the canonical isolated-process primitive. The list of allowed files is empty and is meant to stay so: adding an entry owes a leaf ticket key and a reason, with no baseline and no in-comment marker. Every root, tests included. | [process-fork.md](process-fork.md) |
| `VENDOR-CLI-LAUNCH` | No code in the repository starts a vendor's AI CLI — `claude`, `codex`, `agy`, `gemini`, `cursor-agent`, or their packages through a runner. A closed set of launch forms is read lexically across the whole tree, PHP by tokens, TS/JS and Python by a small lexer that drops comments and regular expressions, shell scripts and the `scripts` of every `composer.json` and `package.json` as command lines. Inside a launch — a launching call, a backtick command, a `command` entry, a package script — a name counts anywhere as a word of its own; in a shell script, and in every string of a file that launches anything, it counts where a shell would run it. A name counts in lower case only, so prose and `.claude/` paths are silent. Its own walk rather than the PHP roots, its own guard test, finished report lines like the markdown rules, no baseline and no allow-list. | [vendor-cli-launch.md](vendor-cli-launch.md) |
| `NESTABLE-TRANSACTION` | The framework never marks a transaction nestable: a call of `Database::transactionStartNestable()` under `framework/backend` is a hit, read in call position only — `::`, `->` or `?->` before the name and `(` after it — so the declaration of the method itself, and the name in a string or a comment, are not. Judged by root rather than by kind: a demo may mark its own transactions, and the framework suite has to call the mark to pin the mechanism, so `demo/*/backend` and `framework/tests` are handed an empty report. No baseline, no in-comment marker and no list of allowed files: there is nothing a framework transaction may nest. | [transactions.md](../orm/transactions.md) |
| `MAGIC-REPEAT` | The same number is written twice or more in one file. Numbers inside a `const` declaration, inside the value of a keyed array entry — which is what takes a data catalog out of the rule, entry by entry — and the structural `0`, `1`, `2` are not counted. Production roots only. | [magic-values.md](magic-values.md) |
| `EMPTY-STRING-SENTINEL` | An empty string literal is minted where a value is absent: `??` falls back to it, a ternary branch hands it back, or a `match` `default` arm does. Inside the checked zone only, and unless a `// external-boundary: <reason>` marker on the line directly above names the outside source the value comes from. | [method-contracts.md](method-contracts.md) |
| `PAYLOAD-SENTINEL` | A judged reader reads an absent key as a value. Eight method names are judged, by name wherever they stand, in two groups: `fromArray()`, `fromJson()`, `fromRow()`, `hydrateBase()` and `hydrateOwn()` are handed a whole frame or row, `applyDiff()`, `applyBaseDiff()` and `applyOwnDiff()` a partial one. Two findings. A minted stub — `''`, `0` or `0.0` fallen back to with `??`, handed back by a ternary branch, or returned by a `match` `default` arm — is reported in either group, and the group picks the cure the report names: refuse the payload or let the field be null, against read it with `patch*`. A call of the `optional*` family, matched by the prefix of the name, is reported in a diff body only: it answers null to a key the diff does not carry and clears a field it never touched. `?? null` and `?? []` are legal in both groups, and a `// external-boundary: <reason>` marker on the line directly above legalizes one minted stub — the misread diff key has no legitimate case and no marker. Every root. | [method-contracts.md](method-contracts.md) |
| `WIRING-REFUSAL-SWALLOWED` | A broad `catch` around a read of `Hilos::$db` or `Hilos::$rt` turns a wiring defect into an ordinary answer. Broad is `Throwable`, `Exception` and `HilosException`, the three that stand above both refusal species; a narrower family that happens to contain one, such as `RtBaseException`, is not judged. A read is a collection named after the arrow — `Hilos::$db->users`, `Hilos::$rt?->connections`, and the dynamic `->{$key}` — because that is what reaches the read guard in `__get()`, plus the one method of the context that reaches the same guard, `Hilos::$db->getObjectCollection()`; every other method of the context is not, including `reHydrateDbBackedCollections()` and the object layer's own unjudged entrance `mountedObjectCollection()`. Three ways out: narrow the catch, name the refusal in a clause of its own above the broad one (usually to rethrow it), or write `// read-refusal-swallowed: <reason>` on the line directly above the catch — an empty reason is a hit of its own, as it is for `@`. One hit per `try`. Production roots only. | [wiring-refusals.md](wiring-refusals.md) |
| `WIRE-KEY-CASE` | A field key that crosses PHP → wire → TS is spelled camelCase. Two halves under one id: PHP judges a constant named in camelCase, TypeScript a constant named `<NAME>_FIELD` and the entries of an `as const` `*RowKey` map. A value that is a reference to another constant is judged where the key is spelled out. | [cross-layer-field-names.md](cross-layer-field-names.md) |
| `LINE-LENGTH` | A PHP line is wider than 150 characters. Width is counted in characters and not in bytes, so a multi-byte dash costs one column. A line inside a heredoc or nowdoc body is not checked: a break there would land in the string itself. | [line-length.md](line-length.md) |
| `MEMBER-INDENT` | A member of a class, interface, trait, enum, or anonymous class body — visibility, abstract, final, static, readonly, var, function, const, enum case, trait use, attribute, docblock — is indented by exactly four spaces relative to the line that opened the body; a tab is a violation. | [code-style.md](../../code-style.md) |
| `THROWS-PROPAGATION` | An exception a callee documents is named by the caller's own `@throws` too, unless an enclosing `catch` swallows it; and an implementation does not document an exception the declaration it overrides is silent about. A `throw new X` is judged as its own callee. Only calls whose target is known without inferring a type; an index on such a receiver counts as the call it is, reaching one of the four `ArrayAccess` methods; a magic property's class may be named by a constant on its receiver or by a class-level `@property-read` or `@property` tag, the record on the class itself outranking the one it inherits; a static tag only narrows a real static declaration; a private helper is walked through rather than trusted. Production backend and script roots are judged, including `demo/*/backend`; suite roots stay outside the cross-file index by decision — a test owes no `@throws` ([phpdoc.md](phpdoc.md)). | [phpdoc.md](phpdoc.md) |
| `THROWS-ORPHAN` | A method does not document an exception its body cannot throw: every `@throws` tag is related, through the exception hierarchy in either direction, to something the body lets out — a callee's contract, a `throw new`, a private helper walked through. The claim is made only where the body was read whole, so the rule is silent on four grounds, and the row names them because a green run is otherwise read as coverage: a call that did not resolve, which includes every entry the index sees and cannot follow — a function, a closure, a call on what an expression returned, a callee, member or class held in a variable, a `throw` of anything but `new` — as well as a magic step whose class declares no `__get()`, and an undeclared static step; a body with no call, `new` or `throw`, which is an extension point; a tag the inherited contract declares; a tag that covers the tag of an override. A magic reader's `@throws`, inherited or declared locally, joins the reachable exceptions before the enclosing `catch` is subtracted, including through a private helper. A tag covered by a wide `__get()` contract counts as alive — `HilosException` can back any tag in its hierarchy — without asking callers to propagate that contract. A constructor and a private method get the first two grounds only: nothing inherits a constructor's contract, and nothing overrides a private method. A trait method is judged in each class using it and reported where its tag is written; a trait no class uses is not recognized as one and is judged on its own body. Every production root. | [phpdoc.md](phpdoc.md) |
| `PAGE-404-FACTORY` | In `framework/backend` and `demo/*/backend`, only the page refusal DTO’s own `forStatus()` and `fromArray()` may construct it. For every HTTP status, `SUBSCRIPTION_PAGE_ERROR` must name a `queueAddressedTableSignal()`, `queueSignal()` or `SignalDTO` send. Its payload is `PageSubscriptionErrorSignalData::forStatus()`, optionally wrapped in `new WebSocketSignalData(...)`. A sender may use either expression directly or assign it once to a local, including one captured by value. | [page-head.md#page-refusal-breadcrumbs](../architecture/page-head.md#page-refusal-breadcrumbs) |
| `PAGE-404-BREADCRUMB-CATALOG` | Vue, React and Angular page sources: resolves a registered page's own key against the framework catalog and project provider. It reports page declarations it cannot parse and registered pages whose own key is absent. Its supported readers include trails drawn by child components, `lazyPage`, and external Angular templates. | [page-head.md#manual-breadcrumbs](../architecture/page-head.md#manual-breadcrumbs) |
| `PAGE-REACH` | Every concrete page says whether the browser navigates to it, and a page that says it does not may not lean on `READS_DB` or `READS_RT`. The answer is the `REACH` constant, resolved up the parent chain, so a base answers for its whole branch. Four findings: a page for which nothing resolves, an `ACTION_HOST` whose `READS_DB` resolves to a non-empty list — that list is taken up on a page subscription only, so those reads belong in `DbContext::processWideReadCollections()` — an `ACTION_HOST` whose `READS_RT` resolves to a non-empty list, which is taken up on the same subscription that never comes and has nowhere else to go, since the frozen-replica mark it exists for has no screen to mark — and one of the two common roots carrying anything but `UNDECLARED`, which would declare the whole repository at once. Abstract classes are never required to answer. No baseline and no in-comment marker: the two roots are a line in the rule, with their reason. Every production root. | [subscriptions.md](../signals/subscriptions.md) |
| `CLI-OPTIONS-DECLARED` | A concrete command names in `OPTIONS` every option it reads. `OPTIONS` is resolved up the parent chain, and `...parent::OPTIONS` is expanded. Three findings: a name that is read and not declared, compared by value; a key that is neither a literal nor a constant; and `$options` handed whole to a foreign call. Abstract classes are never required to answer. Not judged: an option that is declared and never read, and an options variable under another name. No baseline. Every production root. | [commands.md](../cli/commands.md) |
| `WIRE-CONTRACT` | Missing wire-contract evidence fails the guard. The PHP half reads actions from a page's own `ACTIONS` or an agent's own `AGENT_ACTIONS`, page replies from a page's own `BROWSER` signal key and its resolved `PAGE`, and frames from the `WebSocketClient::onFrame` cases, whole-payload comparisons with class constants in `handleFrame`, or the binary dispatch to `onFrameBinary` and its queued signal type. An unsupported payload discriminator is a finding, while passing the payload to a handler or assembling fragments is ordinary processing. TypeScript reads frame types from `parseSignalValue` cases, registries spread into `projectSchemas` by `createHilosConnection` or supplied by a demo, and `unknownSignal` listener comparisons. Action acknowledgements and page replies belong to the PHP half. Each declaration needs its owner's `<kind>/<name>.json` sample and tests on both sides naming that address. A view package's frame needs browser proof from that package. The PHP half always requires the sample and PHP proof for the subscription updates and Chat Superfan run actions. The frontend half judges browser proof for these four exact addresses by production SDK sends and, for Superfan, by SDK or Chat view registrations. Both halves report unreadable declarations and missing anchors. The required `wire-contract-samples` suite step checks existing samples against the union of both readers' declarations at each owner, kind and name. Both baseline parsers reject this rule ID at any path, including in update mode. | [wire-contracts.md](../testing/wire-contracts.md) |
| `E2E-BOX-MEASURE` | A demo spec takes geometry bookmarks from the shared toolbox. Every direct `boundingBox()` or `getBoundingClientRect()` call in `demo/*/tests/e2e` is reported, helpers included, once per call in source order. TypeScript only; there are no allowed files. Names in strings, comments or member reads are not calls. Three boundaries remain: indexed or aliased method calls are not read; scroll measurements and document height are outside the box rule; `framework/frontend/e2e` is outside the scan because it owns the measurements. | [testing-strategy.md](../frontend/testing-strategy.md) |
| `E2E-PAGE-GOTO` | An e2e spec opens a page through `gotoPage()`, never through Playwright's `goto`, which waits for the document and not for the subscription's answer. TypeScript only; the `helpers/page.ts` that owns the wrappers is the one place the call is allowed, and the one address it may carry elsewhere is a stand resident's screen, written from the `STAND_GATEWAY_URL` imported from `framework/frontend/scripts/standGateway.mjs`. | [testing-strategy.md](../frontend/testing-strategy.md) |
| `E2E-LIGHT-DESKTOP` | An e2e spec runs in the light theme at a desktop width. Every `.ts` file under `demo/*/tests/e2e` is read — specs, helpers, the cluster suites and the Playwright configs — `node_modules` aside, along with the exact shared scenario path `framework/frontend/e2e/themeGuestScenarios.ts`; other toolbox files are not scanned. The screen is judged where it is set and nowhere else: `setViewportSize()`; the `viewport` and `colorScheme` of `newContext()`, `newPage()` and `test.use()`, and of a `defineConfig()` config's `use` and each of its `projects`' `use`; the `colorScheme` of `emulateMedia()`; the mode handed to `emulateSystemTheme()`, `chooseHeaderTheme()` and `chooseProfileTheme()` of `framework/frontend/e2e/theme.ts`. One line per site, naming every reason found there: `width below 1024`, where 1024 itself is the desktop and allowed and height is not judged; `width loop`, a viewport width taken from a loop's variable whatever its numbers, 1024 and up included; `dark outside theme specs`. Dark is allowed only in the theme feature's own specs and shared guest scenario, seventeen exact paths listed in the checker — a file of the same name in another demo or directory is not one of them — and those are still judged for width. The specs of a component's geometry stand, exact paths listed in the checker too (`demo/pmd/tests/e2e/tests/modal-geometry.spec.ts`, `demo/solar-system-model/tests/e2e/tests/modal-geometry.spec.ts`, `demo/online-testing/tests/e2e/tests/modal-geometry.spec.ts`, `demo/pmd/tests/e2e/tests/popup-geometry.spec.ts`, `demo/ecommerce-shop/tests/e2e/tests/popup-geometry.spec.ts` and `demo/online-testing/tests/e2e/tests/popup-geometry.spec.ts`), may set 768 and 375 and loop over widths when every width the loop proves is 1440, 768 or 375; any other narrow width, a loop with another or an unknown width, and dark are refused there as anywhere. A value is judged only when the file proves it: number and string literals, a sign, parentheses, `as` and `satisfies`, a const found by its lexical scope, array and object literals with their shorthands, and the spreads of local literals in the order they override each other. A loop's variable is that of a `for` or `for…of` head, or the first parameter of a callback handed to `forEach()` or `map()`; its mark rides those constructs, a member read by name, a pattern in the loop's head and the element its index picks out of a local array, and walking a local array it takes every element, so a phone or the dark palette among them is refused too. The rule is wider than this proof, and the rest stays silent rather than guessed: an import, a call, a property read, a parameter, a `let`, a Playwright device descriptor, arithmetic — `1024 + i * 256` on a loop's variable included — and a ternary are unknown; no reading follows a value across files or into and out of a function; an aliased or computed call is not read. A `width` or a `colorScheme` anywhere else is data, not a screen — so is the `'dark'` the privacy sweep seeds into `localStorage` (`demo/polls/tests/e2e/tests/privacy-erase.spec.ts`), a file judged like any other spec where it does set a screen. TypeScript only. | [testing-strategy.md](../frontend/testing-strategy.md) |
| `TEST-TABLE-WINDOW-FAKE` | A test's fake connection does not answer a table's window request itself; the window server, `createTableWindowServer()` from `@hilos/core/testing`, does. What is judged is every value a file gives a `sendTableViewport`: a member of an object literal or of a class, an assignment to that member, and the function handed to `mockImplementation()` or `mockImplementationOnce()` of a mock that takes the requests — a `….sendTableViewport`, bare or under `vi.mocked()`, `vi.spyOn(…, 'sendTableViewport')`, and a `const` of the file that holds one of these or is itself handed to a `sendTableViewport` — one line per site. The value passes in a closed set of forms: a function whose body, nested functions included, calls nothing but `push()`, a record of the request, and a `sendTableViewport` member, which hands the request on to the server; `vi.fn()`, bare, handed such a value or given one by `mockImplementation()`, and with `mockReturnValue()`, which answers the call and sends nothing; a read of another object's `sendTableViewport` member, bare or under `vi.mocked()`; `vi.spyOn(…, 'sendTableViewport')`; and a `const` or a declared function of the same file holding one of these, found through the enclosing blocks and hidden by a parameter of an enclosing function. A function that makes any other call is reported with the name of that call; a value in any other form — the result of a call, an import, a parameter, a `let`, a destructured name — is reported as unread rather than guessed at. Every `.ts` and `.tsx` file under `framework/frontend` and `demo/*/frontend` is read, dependencies, build output, Playwright reports and generated copies aside; `framework/frontend/e2e` and the checkers' fixtures are left out by exact path, and the two files that own an answering `sendTableViewport` — `framework/frontend/core/src/connection/HilosConnection.ts` and `framework/frontend/core/src/testing/tableWindowServer.ts` — are the only ones allowed to write one. No test file is exempt and there is no marker. The rule is narrower than the norm, and the rest stays silent: a window a test sends by itself — to its own listeners or as a frame, with a copied `requestId` or with none — is not judged, because the same text is right where the page asks for no window; a handler that only records is not asked who answers afterwards; a mock replaced through a name that is no `const` of the same file — a member of what a fixture returned, for one — is not read. TypeScript only. | [testing-strategy.md](../frontend/testing-strategy.md) |
| `SPELLING` | The seven pairs of `spelling.md` are written in American English wherever a file writes English — a name, a string, a comment, a doc block, a template. The word list is the table of that document and nothing else: `licence`, `colour`, `behaviour`, `serialise`, `organise`, `cancelled`, `grey`, each taken together with its own forms (`behavioural`, `colours`, `serialises`), with no eighth pair and no rule of endings behind it. The boundary is an identifier boundary, not a whitespace one: a match opens on a non-letter or on a camelCase hump — a lowercase letter, a digit or an underscore before a capital — so `PASSKEY_CANCELLED_*` is a hit where `\b` would be silent, and it closes after the trailing lowercase letters; it does not open inside a word, so `discolouration` is silent, and `neighbour`, having no pair in the table, is silent by construction. Two halves under one id: PHP reads every text-bearing token of every root, suites included; TypeScript reads the source text of `framework/frontend`, `demo/*/frontend/src` and `demo/*/tests/e2e` (`.ts`, `.tsx`, `.vue`, `.html`), tests included. Left out: the checkers' fixtures; the two files of each half that hold the table and pin the report — the rule's own source and its fixture test; and, beside the dependency and build directories every checker skips, the `playwright-report` and `test-results` an e2e root carries after a run, since this is the first checker to read `.html` there and a generated report is not authored text. The rule document itself is markdown and outside both halves by construction. One record per occurrence, and the report names the American form in the case and with the tail of the one found. | [spelling.md](spelling.md) |
| <a id="comment-language"></a>`COMMENT-LANGUAGE` | One finding per physical comment line containing Cyrillic. A `FIXME(F-<k>, <date>)` label exempts only its own comment line if its date (`YYYY-MM-DD` or `DD.MM.YYYY`) is before 2026-11-21. Labels dated on or after the cutoff and labels without a readable date must be in English. Both halves report `COMMENT-LANGUAGE <path>:<line> — write this comment in English (see docs/agents/code-style/comment-language.md)`. **PHP/SQL** uses the roots in `framework/tests/CodeStyle/ScannedRoots.php`: it reads `T_COMMENT` and `T_DOC_COMMENT` in PHP, and every `.sql` file under those roots, not only migration files. In each SQL file it judges loader comment lines whose trimmed text starts with `--` or `#`. It applies the same date rule to a PHP string literal starting with `FIXME(F-` and all literals joined to it by `.`, read as one label. A finding there reads `COMMENT-LANGUAGE <path>:<line> — write this parking label in English (see docs/agents/code-style/comment-language.md)`. It skips the exact fixture directory `framework/tests/CodeStyle/Fixtures`. **TypeScript** scans `framework/frontend`, `demo/*/frontend/src` and `demo/*/tests/e2e` for `.ts`, `.mts`, `.tsx`, `.vue` and `.html`, following `framework/frontend/codestyle/textRoots.ts`. It skips dependency/build and generated directories, `playwright-report`, `test-results` and the exact fixture path `framework/frontend/codestyle/fixtures`. It reads `//` and `/* */` comments in `.ts`, `.mts` and `.tsx` and in `<script>` bodies in `.vue` and `.html`, including JSX `{/* */}`. It reads `<!-- -->` comments in `.vue` and `.html` and in `.ts`/`.tsx` template literals. The guard selects Angular grammar only for a template literal written directly as the `template` of `@Component({…})`, without resolving indirect templates. A label in a TypeScript string is outside the check. | [comment-language.md](comment-language.md) |
| `STYLE-SHEET-HOME` | The Bootstrap Sass layer is the only home a custom style declaration has. Three faces under one id: a `.css` / `.scss` / `.sass` / `.less` file outside the sanctioned list — one `hilos-styles.scss` per view package — a `<style>` block in a Vue SFC, and `styles:` or `styleUrls:` on an `@Component`. A stylesheet is judged by its path alone, whether or not anything imports it. The guard skips the Bootstrap copies listed in `GENERATED_STYLE_SHEETS` and stylesheet references in `angular.json` `styles` and `index.html` `<link>` tags. TypeScript only. | [styling-rules.md](../frontend/styling-rules.md) |
| `STYLE-INLINE` | An element carries no hand-authored declaration. What is judged is the **name** of every property a site sets, not static versus dynamic: the site is legal only when every one of them is a CSS custom property (`--*`), the one channel a computed value has. Read in every spelling the three view frameworks offer — Vue's `style` / `:style` / `v-bind:style`, Angular's `style` / `[style]` / `[style.prop]` / `[style.prop.unit]` / `[ngStyle]` / `ngStyle`, React's `style={…}` — and in the imperative forms `el.style.<prop> = …`, `el.style.setProperty()` and `el.style.cssText`. A set of names that cannot be read where it is written — an identifier instead of an object literal — is a violation with a message of its own, since passing it would make the ban one indirection deep. A cast (`as`, `satisfies`) or parentheses around an object literal leave its names readable and are judged as if they were not there — React needs the cast, since its `CSSProperties` types no custom property. Reading `.style` is not judged. One violation per site, not per declaration. TypeScript only. | [styling-rules.md](../frontend/styling-rules.md) |
| `STYLE-THEME-PINNED` | Three findings on the complete source text, comments included: a complete class token pinned to light, dark, white or black (including `dropdown-menu-dark` and `btn-close-white`); a color written by hand — a quoted hex or color function, a static SVG paint attribute, or a canvas `fillStyle`, `strokeStyle` or `shadowColor` write; and `data-bs-theme` outside `framework/frontend/core/src`, which alone owns the attribute on `<html>`. Reads `.vue`, `.ts`, `.tsx` and `.html` under `framework/frontend/{core,vue,react,angular}/src` and `demo/*/frontend/src`. Exact path exceptions exempt only the color finding: `framework/frontend/vue/src/HilosQrCode.vue`, `framework/frontend/react/src/HilosQrCode.tsx`, `framework/frontend/angular/src/HilosQrCode.ts`, and `framework/frontend/core/src/profile/photoPick.ts`, whose colors are content. Inherited SVG paint (`currentColor`, `none`, `transparent`, `inherit`, `context-fill`, `context-stroke`, `url(...)`) is allowed. Not read: tests (`*.test.ts`, `*.test.tsx`, `*.spec.ts`), dependencies and build directories (`node_modules`, `dist`, `dist-pack`, `dist-prerender`, `.angular`), Sass, or the exact fixture path `framework/frontend/codestyle/fixtures`. Frontend only. | [styling-rules.md](../frontend/styling-rules.md) |
| `TABLE-LIVE-ROOM` | The three SDK viewport tables each mount the shared room once with a direct tag in their common markup. The guard checks reserved IDs lexically, the three owners' empty state, and refusal reserves in native table markup or declared SDK table content. A concrete candidate whose rendering needs investigation is printed as `Manual review` with its source location, separately from violations and baseline counts. | [styling-rules.md](../frontend/styling-rules.md#the-room-a-live-message-takes) |
| `ICON-NAME-EXISTS` | Every Bootstrap Icon class name exists in the installed icon set, and the declared dependency floor matches the installed version. Two findings under one id: (1) an icon name `bi-*` not present in the installed `bootstrap-icons` set, and (2) a `bootstrap-icons` range in `package.json` whose declared lower bound does not match the version installed on disk. Scans `.ts`, `.tsx`, `.vue`, `.html`, `.php` across `framework/frontend`, `framework/backend`, `framework/tests` and `demo/*/{frontend,backend,tests}`, test suites included. Three declared blind spots: dynamically concatenated icon names (`'bi-' . $x`, `bi-${x}`) are invisible to lexical matching; the rule runs in frontend suites rather than PHP runs, so remaining PHP/test icon literals are still checked there, without implying backend ownership of the removed page/channel icon fields; and the installed icon set is what names are judged against, while version divergence is caught by the declaration check. | [styling-rules.md](../frontend/styling-rules.md) |
| `DISABLED-TITLE` | A control that can be disabled carries no `title` other than its accessible name. What is judged is not the pair but the gap between them: the element carries `disabled` or `loading` — a loading `LoadingButton` takes no press, whatever it looks like before its spinner comes — and a `title` whose text, runs of whitespace collapsed, differs from the text of its `aria-label`, or it has no `aria-label` at all. Both sides are compared as written: a static value and a quoted string by their text, any other expression by its source, so `row.keep ? 'Unpin' : 'Pin'` written on both is one name and a ternary differing in one branch is a hit. Read in every spelling — Vue's `x` / `:x` / `v-bind:x`, Angular's `x` / `[x]` / `[attr.x]`, React's `x={…}` — in SFC templates, Angular component templates, `.html` files and JSX. One violation per element, on the line of its `title`. TypeScript only. | [accessibility.md](../frontend/accessibility.md) |
| `MODAL-FOCUS` | Every `HilosModal` / `hilos-modal` mount names where focus lands: a `data-autofocus` mark in that mount's own subtree in the same file, or a static `initialFocus` / `initial-focus` of `"dialog"` or `"inner"`. Bound forms — Vue's `:initial-focus` / `v-bind:initial-focus`, Angular's `[initialFocus]`, React's `initialFocus={…}` — are reported, not honoured. `'inner'` is trusted: nothing checks that the component drawing the body carries a mark. Production roots only (the SDK packages' `src` and each demo's `frontend/src`), which is what leaves the suites out without listing them. One violation per undeclared mount, on the line of its opening tag. TypeScript only. | [accessibility.md](../frontend/accessibility.md) |
| `MODAL-ERROR-ROOM` | A local sizing reserve for an error or refusal in a modal delegates to `HilosFormError` or `HilosActionError`. Each shared `HilosActionError` delegates to `HilosFormError`. The scanner pairs a reserve with a message or branch tied to a statically traceable source, such as a tracked action error, failed validation, or local refusal state set through a click or submit handler. Availability reasons and table subtrees are outside the modal rule. A nested modal establishes its own scope. Reads statically resolved views and projections in the Vue, React, and Angular SDK and demo production roots, including linked Angular templates. Reports each local reserve at its declaration. | [styling-rules.md](../frontend/styling-rules.md#the-room-a-live-message-takes) |
| `MODAL-ERROR-EMPTY` | Checks the empty modal branch of each canonical `HilosFormError` and the unoccupied branch of each statically recognized local modal error reserve. A visible wrapper carries `bg-body-tertiary` around a hidden, inert twin that remains in flow. The empty branch is free of visible border, text, icon, or action, and the fill is exclusive to that branch. Simple equivalent conditions, reordered classes, and inert hidden markup are allowed. Runtime-generated markup and classes, arbitrary CSS, rendered theme colors, and pixel geometry are outside the static check. Reports at the canonical row or local reserve declaration. | [styling-rules.md](../frontend/styling-rules.md#the-room-a-live-message-takes) |
| `BROWSER-VALUE-DECLARED` | A file that leaves a value in the visitor's browser declares it there. What is judged is the write: a `setItem()` call, on whatever receiver — the two framework files that keep a value today both write through a local variable holding the store, and `setItem` is a name the browser gave to storage alone — and an assignment to a `cookie` property, `=` and `+=` alike. The declaring form is a `browserValue(` call, and a declaration written any other way is invisible here, the way it is for `WIRE-KEY-CASE`. File-level, reported once at the first write, because that is the granularity of the rule itself: declared beside the write. TypeScript only, so a `.vue` SFC is a blind spot, and production roots only — the SDK packages' `src` and each demo's `frontend/src`, which is what leaves tests and e2e specs out without listing them. One file is excluded by path: the sweep in `browser/browserValues.ts`, which expires a cookie by writing it back and declares nothing because it is what spends the declarations. | [core-and-connection.md](../frontend/core-and-connection.md) |
| `ANGULAR-SELECT-OPTION` | A value binding on a native `select`; a native `option` with a value binding but no selected binding. `[value]` / `bind-value` and `[selected]` / `bind-selected` are equivalent; static `selected` does not satisfy a bound value. Reads literal inline `@Component` templates in `.ts` and external `.html` under the Angular SDK `src` and `demo/*/frontend/src` whose package declares `@angular/core` or `@hilos/angular`. Skips dependencies, build output and test fixtures. The shared scanner handles multiline tags, quoted `>` and HTML comments, including tags in `@if` / `@for`. Inputs, custom components, static options and unrelated TS strings are silent. Aliased decorators, computed metadata, assembled/interpolated JS templates, escaped/generated markup and other binding forms are not resolved; predicate correctness belongs to TestBed DOM assertions. | [angular-select-options.md](angular-select-options.md) |
| `VUE-TEMPLATE-REF` | Inside the `<template>` block of a `.vue` file, a field of a ref-bearing value is read through `.value` and never bare: Vue unwraps a ref that is a top-level binding of `<script setup>` and unwraps nothing a level below it, so a ref held as a field of a plain object stays an object — and an object is always truthy. Ref-bearing is named, not inferred: a value assigned from a composable the rule lists (`useTrackedAction`), and a prop declared with a type it lists (`TrackedAction`); widening the rule is one line in one of those two lists. A call is not a read, so `action.run(handle)` is silent. The whole template is judged, interpolations included, where Vue would have unwrapped by itself — the exception is real and a rule saying "bare in the moustaches, `.value` in an attribute" is one nobody holds in their head. Two blind spots the rule declares: a value that reached the file any other way — destructured, imported, injected — and a composable or type nobody listed. Frontend only, `.vue` only; neither other view layer has the shape. | [vue-template-refs.md](vue-template-refs.md) |
| `SHELL-PARITY` | A surface represented in Vue has a counterpart in React and Angular. One traversal of each framework SDK `src` reads `.vue`, `.ts`, `.tsx` and `.html`, excluding tests, specs, dependency/build directories and the checker's exact fixture path; demos are outside the scan. It compares static `data-id`, Vue `:data-id` / `v-bind:data-id`, Angular `[attr.data-id]` and React `data-id={…}` sites, and the `dataId` prop through which React and Angular hand a name to an SDK component that Vue passes as a `data-id` attribute — static `dataId="…"`, Angular `[dataId]="…"`, React `dataId={…}` — preserving exact literals and reducing a template or Angular concatenation with a literal prefix to `prefix-*`; opaque expressions and a template beginning with interpolation are skipped. It also compares UpperCamelCase value exports from each package's root `index.ts`, ignoring type and lowercase exports. Vue is the one-way reference, so a surface first added outside Vue is invisible, and every unmatched Vue occurrence is reported separately. A page's own files — its Vue view, every file under `vue/src/admin/` that view reaches by relative import without leaving `admin/`, and a root export resolving to one of them — are not compared in a layer where `HILOS_UNBUILT_PAGES` lists every page reaching them; the registry and page keys are read from `core/src/routing`, and views are recognized the way `UNBUILT-PAGE` recognizes them. Everything outside `vue/src/admin/` is always compared. Other declared blind spots are Angular `templateUrl`, opaque handles, behavioral drift behind equal handles, a dynamic `import()`, which is not followed and so leaves the file compared, an SDK file placed under `vue/src/admin/`, which is judged as a page file, and a name handed over as a `dataId` prop, which is taken on trust: nothing checks that the component renders it. TypeScript only. | [multiframework-core.md](../frontend/multiframework-core.md) |
| `UNBUILT-PAGE` | Unbuilt admin pages are listed per view layer: a listed page has no built view, an absent view or bare leaf/section with only unbuilt children is listed, and every child of a listed section is listed; entries name admin keys and nonempty, distinct Vue/React/Angular layers. A built child stays under an unbuilt parent only through a row of `STAGED_CHILDREN` (`framework/frontend/codestyle/stagedChildren.ts`) naming its layer, parent, child and leaf; a row excusing nothing — the parent built in that layer, or the child listed unbuilt again — is reported as spent, and a row naming no catalog child of an admin page, an unknown layer or no `HIL-<n>` leaf is reported as malformed. Reads the registry and view sources of all three SDK layers, `STAGED_CHILDREN`, and the PHP catalog text as tree data; the built `HilosSettingPresetsPage` wrapper counts as content. The Angular reader also recognizes the exact `hilos-legal-document-page-shell`, `hilos-legal-revision-page-shell` and `hilos-change-log-table-shell` tags; each counts only when `[page]` binds a component field initialized from a literal `HilosPages.<key>`. Commented tags, arbitrary wrapper names, dynamic page values and static `page` attributes remain outside this recognition. Views outside the recognized shell-template shapes and project views/`projectViews` are not judged. | [page-module-structure.md](../frontend/page-module-structure.md) |
| `TYPE-CHECK` | Type errors in the roots of `framework/frontend/codestyle`. The config `framework/frontend/codestyle/tsconfig.json` extends `../tsconfig.base.json`, sets `noEmit` and `types: ['node']`, includes the `*.ts` and `*.mts` files of the `codestyle` directory itself, and excludes `fixtures`. A new file in that directory is included by those globs. `framework/frontend/scripts`, the SDK sources and the demos are outside these roots. One `ts.Program` per run, the compiler's syntactic and semantic diagnostics, and no emit. `transpileModule` is not the mechanism, and neither is a parse that only calls `createSourceFile`. A setup refusal — a missing or unreadable tsconfig, an empty root set, an unresolved required type, or a diagnostic with no checked file — is thrown and never becomes a baseline record. `skipLibCheck` is inherited from the base config, and this config does not relax `strict`. The report line is `TYPE-CHECK <path>:<line> — TS<code>: <message> (see docs/agents/code-style/automated-checks.md)`. The ordinary entry is the `fe-checks` step, `composer run test:framework:frontend`: its unit half is `npm run test`, which runs `framework/frontend/codestyle/guard.test.ts`. The check has no target of its own, and `npm run check` of the other SDK packages is unchanged. | [automated-checks.md](automated-checks.md) |
| `MOMENT-FORMAT` | A moment is displayed through `formatMoment()` and never through a printer of the engine's own. Reported: `toLocaleDateString`, `toLocaleTimeString`, `toDateString`, `toTimeString` and `toUTCString` on any receiver; `toLocaleString` unless the receiver is proven `number` or `bigint`; `toString` on a proven `Date`; an `Intl.DateTimeFormat` call or `new`, and `format`, `formatToParts`, `formatRange` and `formatRangeToParts` on a typed `DateTimeFormat`; text built from `Date` getters; the Angular `date` pipe. Judged by type through the compiler, not by name: `any`, `unknown` and a type that did not resolve prove nothing and are reported, and in a Vue or Angular template every name is unknown, so only a literal, `Number(…)` or `BigInt(…)` passes as a number. A proven number prints no moment and passes this rule, and its `toLocaleString` is reported by `NUMBER-FORMAT` — print a number with `formatNumber()`. The chain `….resolvedOptions().timeZone` is allowed. Exceptions are four addresses, each letting one site of its own form through. Reads the five SDK `src` roots and every demo's `frontend/src`; interprocedural paths and the template forms it does not read stay with review. The subsection below lists roots, forms, exceptions and limits. Frontend only. | [time-zones.md](../architecture/time-zones.md#guard-the-display-boundary) |
| `NUMBER-FORMAT` | A number is displayed through `formatNumber()`, in the formats of the tab's region, and never through a printer of the engine's own. Reported: an `Intl.NumberFormat` call or `new`, a chain finished by a printing method counting as the one site; `format`, `formatToParts`, `formatRange` and `formatRangeToParts` on a typed `NumberFormat` held elsewhere; `toLocaleString` on a receiver proven `number` or `bigint`. The roots, the walk, the program and the proof of a type are `MOMENT-FORMAT`'s, taken from `momentFormat.ts` by export, so in a template only a literal, `Number(…)` or `BigInt(…)` is a number. A receiver whose type proves no number is not this rule's: its `toLocaleString` is reported by `MOMENT-FORMAT`, so between the two rules it never passes. The engine `framework/frontend/core/src/format/number.ts` is left out whole, and there is no other exception. A detached method, a computed member name, a number carried into a helper that prints it and Angular's `number`, `percent` and `currency` pipes stay with review; `String()`, a template literal and `toFixed()` write a number in no locale and are not read. Frontend only. | [language-and-region.md](../architecture/language-and-region.md#the-formats-a-reader-sees) |
| `MOMENT-WRITE` | The framework unit suite checks proven direct second-based or SQL-datetime writes to catalogued moment sinks. Token-based PHP analysis recognizes Entity/Object assignment and magic-property writes plus direct, statically resolved `Database::sql()` / `sqlRun()` INSERT/UPDATE templates with inline parameters. It is bounded: arbitrary integer dataflow and unknown or dynamic writers remain for review. | [time-zones.md](../architecture/time-zones.md#database-moment-storage) |
| `DOC-ROUTE` | Every file of this catalog, at any depth, is mentioned by at least one `skills/*/SKILL.md`, or declines a route in itself and says why. A file that is both routed and declining is reported the same way. | [rule-authoring.md](../rule-authoring.md) |
| `DOC-LINK` | A local reference in the agent docs names something that exists. In a skill wrapper both a markdown link and a backticked path count as one; in a document only a markdown link does. A `#fragment` on a reference to a `.md` file names an anchor of that file, and `](#fragment)` one of the file it sits in. | [rule-authoring.md](../rule-authoring.md) |
| `SKILL-HEADER` | Only the header of `skills/*/SKILL.md` is judged. Non-empty `name` and `description` are required. An unquoted value must not carry `: ` or ` #`, must not end with a colon, and must not open with a YAML indicator. Quoted values and block scalars are legal and are not judged inside. Extra keys are not forbidden. No baseline. | [rule-authoring.md](../rule-authoring.md) |
| `SECRET-IN-QUERY` | A query parameter is read only under a name the rule lists. It reads the by-key readers of `RequestQueryParams` — `getString()`, `requireString()`, `requireStringMatching()`, `has()` — and matches the text of the argument as written at the call site, because a token walk cannot resolve another class's constant. Two names are listed today, each with its reason; `toArray()` is out of scope. Every root. | [secret-in-query.md](../antipatterns/secret-in-query.md) |
| `TRUTH-SOURCE-CLAIM` | Ownership of a collection is declared on the class, in `OWNS_DB` or `OWNS_RT`, never claimed in a call. The direct road into the ownership registry is what is read: `register()` reached on one of five names — `TruthSourceRegistry`, `RtTruthSourceRegistry`, `AbstractTruthSourceRegistry`, and the `self` / `static` of a class extending one, which is how a subclass of the registry would otherwise walk past. Four files may reach it, matched by the tail of their path so that the fixture proving the resolver silent is judged the way the resolver is: `OwnershipDeclaration`, under the reason that it lays the claim down having read the constant off the class, and the three registries, under the reason that `register()` is their own method. Not caught, each a different mechanism: `registerCreate()` / `unregisterCreate()`, the right to bring a row into being; `registerDaemon()` / `unregisterDaemon()`, a daemon's claim rather than an agent's; `unregister()` / `unregisterAgent()`, giving a claim back. Production roots only. | [truth-source.md](../architecture/truth-source.md) |
| `CRON-NAMESPACE` | A cron declaration names who owns the name. Two policies, judged by root. Under `framework/backend` every `new CronRule` passes `CronRuleOrigin::FRAMEWORK` explicitly, except three bridges declared in the rule with their reason: `DaemonManager::addCronRule` builds a project rule (the origin omitted or `CronRuleOrigin::PROJECT`), and `DaemonManager::registerBackupCronRules` and `BackupAgent::buildAgentCronRules` pass `$entry->origin`. Under `demo/*/backend` and `scripts`, `new CronRule` and `new BackupScheduleEntry` omit the origin or pass `CronRuleOrigin::PROJECT`; `FRAMEWORK` and a computed origin are hits. The fifth argument of `BackupScheduleEntry` is that origin, positional or named; the framework backend does not judge the entry, because its default is the framework one and a raw catalog row stays project. Names are resolved through imports, aliases and fully qualified spellings, and named arguments are read by the parameter name. `self`, `static` and `parent` are not the framework classes; a grouped `use` is not followed; a string, a comment and another class of the same short name are not calls. The bridge is the declared class and method: a closure inside the method stays there, an anonymous class does not, and a subclass that copies the call under another name is an ordinary framework construction. A root outside that set is handed an empty report. No call stack, no Reflection, and no reading of origin off the name prefix. No baseline and no in-comment marker. Production roots only, so a suite may build both origins. | [daemon-lifecycle.md](../architecture/daemon-lifecycle.md) |

`RT-STATE-MUTATE` recognizes its receiver lexically, and three narrownesses
follow from that. A collection that reaches the code some other way — as a method
parameter, or out of a getter named something else — is invisible to the rule,
and the aliases it does read are collected over the whole file rather than per
scope, because `RtSnapshot` mutates its alias from inside a closure declared
below the assignment; a file where one variable name means the collection in one
method and something else in another is therefore judged by the name. The
allowed places are paths relative to the scanned root, so a demo that gave itself
a `Runtime/View/Actions/Collection/RtActions.php` would earn the same permission
the framework's base actions have — no demo carries such a file today. And the
rule judges membership only: writing a field of a row that is already in the
collection is legal and is not read at all.

The second road is recognized by the property name alone, which is where the rule
reaches past its document: a class that is no state collection but keeps a
`$this->states` of its own — a list of anything — is reported with the same
sentence about `RtStates`. No such site exists in the scanned roots today, and
the way out of a hit is either to rename that property, which the same convention
asks for anyway, or to argue with the document.

`MAGIC-REPEAT` is deliberately narrower than the document it enforces, and its
green run must not be read as "the magic-value rule is satisfied". It counts
numbers and no strings, because tokens cannot tell a wire key or a fragment of
SQL from a magic value; and it reads one file at a time, so the same value
declared independently by two classes is invisible to it. Both of those stay a
matter for review. A rule may be narrower than its document — it may never be
wider.

That last sentence is a requirement, not an observation, and `MAGIC-REPEAT` has
one place where it is not yet met: a minus is a token of its own, so a symmetric
pair such as `max(-1500, min(1500, $n))` reaches the rule as one value written
twice and is reported. No such site exists in the scanned roots today. It is
written down here rather than left to be rediscovered, because the way out of a
hit is to argue with the document, and an argument needs to know what the rule
actually does.

`EMPTY-STRING-SENTINEL` is narrower than its document in the same way, and on
purpose. It reads the three spellings that mint the literal — `??`, the branch of
a ternary after the colon, and a `match` `default` arm — and stops there. It says
nothing about `=== ''`: those comparisons are how legitimate input is checked, and
a machine ban on them would report the very code the document calls correct. It
also cannot see a bare `return '';`, which mints the same value out of a method
whose caller cannot tell it from data.

Reading a colon costs bookkeeping, because four other constructs spell one: a
named argument, a return type, the alternative syntax, and a `case` label. The
rule counts a colon as a ternary branch only while a `?` of the same bracket depth
is still open, and it tells that `?` from the one of a nullable type by what
stands before it — only a ternary follows something an expression can end with. A
`match` arm is told from a `switch` label the same way: by the double arrow, never
by the arrow alone, which is also how an array element is written.

`PAYLOAD-SENTINEL` overlaps `EMPTY-STRING-SENTINEL` on purpose and is not a
widening of it. It reads two more literals but only eight method bodies, and the
scope is the point: the same `?? 0` is a decision about this object's own state
in a constructor and a decision about somebody else's frame in a payload reader.
Zero was deliberately left out of the empty-string rule for that reason — `?? 0`
occurs 66 times in the framework zone and 89 in the demos and suites, of which
only a quarter sit in a reader, so widening the older rule would have frozen
about 130 records that name no owed work. A line spelled `?? ''` inside a reader
is reported by both rules, which reads as two lines about one site and is the
honest report: both are owed, and both go away with the same edit.

The narrowness is the same kind the rules above have. It cannot see a bare
`return 0;` out of a reader, it does not follow a call into a helper the reader
delegates to, and it judges a method by its name, so a payload read in a method
called something else is invisible to it. That last one is why the name list
carries the helpers of the runtime row and not only the readers themselves: the
`fromRow()` and `applyDiff()` a state declares are `final` and only delegate, so
the reading lives in `hydrateBase()`, `hydrateOwn()` and their diff twins, and a
rule that judged the two entry names alone would see none of it. The rule also
asks nothing about agreement between fields — that check belongs in the
constructor and no token walk can make it.

It needs no zone, unlike the empty-string rule below: eight method bodies across
every root is a small enough subject that its debt fits one baseline and stays
readable as a list of owed work.

`WIRE-KEY-CASE` judges the case of a key and nothing else — not the words, not
whether the two sides agree on them — and it sees only the keys declared in a
form it can recognize. Three blind spots follow from that, and a green run must
not be read as "the convention is kept":

1. **`FIELD_*` constants are outside the rule.** The form carries two meanings at
   once: `FIELD_REQUEST_ID = 'requestId'` names a key of the signal envelope,
   while `FIELD_ENDPOINT_URL = 'endpoint_url'` travels as the *value* of a field
   named `field`. Judging the form would report nineteen legitimate sites across
   the mail, SMS and push channels. The lexical test stays free of exceptions,
   and what it leaves out is a static set of envelope keys rather than anything
   that grows.
2. **A key written as a literal at the place it is used is invisible.** That is
   ownership, not case — [wire-key-ownership.md](wire-key-ownership.md) — and a
   key nobody declared has no declaration to judge.
3. **A `.vue` SFC is not read.** The TypeScript half parses `.ts` files, and no
   SFC declares a row-payload key today; a key that appears in one is a violation
   of ownership before it is ever a question of case.

The PHP half has the opposite gap, and the same sentence governs it: a rule may
never be wider than its document. It reads a camelCase constant name as the
declaration of a field key, which is what that name means in this repository —
but a camelCase constant holding a string that was never a key (`dateFormat =
'Y-m-d H:i:s'`, a URL, a format template) is reported all the same. No such site
exists in the scanned roots today, and the way out of a hit is to argue with the
document, so the argument needs to know what the rule actually does. The rename
that settles it is usually the honest one: a constant that names no wire key is
`UPPER_SNAKE` by the same convention that makes the camelCase name meaningful.

`LINE-LENGTH` reaches one step past what its exemption suggests, and the step is
worth knowing before you argue with a hit. The exemption is syntactic — a heredoc
or nowdoc body — because that syntax is what declares a long line to be content.
An ordinary multi-line quoted string declares nothing of the kind, so a long line
inside one is reported, and the only way out is to edit the string. Where the
whitespace is insignificant that is harmless: the analytics INSERT wraps its
column list and MySQL never notices. Where the newlines are data it is not, and
the cure is to move that text into a heredoc rather than to break it where it
stands.

`MEMBER-INDENT` is narrower than the general PSR-12 indentation rule it points at:
it judges member declaration lines and only them. Method and closure bodies, multiline
expressions, member braces, ordinary comments, and top-level file declarations are
not judged, so mis-indented code inside a method body passes through (an accepted
compromise: adopting php-cs-fixer or enforcing full PSR-12 was rejected on the
2026-09-18 triage to avoid a new dependency and mass reformatting across active
branches). The expected indentation is counted from the line containing the opening
brace rather than four spaces per nesting depth, so anonymous classes passed as call
arguments are judged correctly. Neither `Foo::class` nor named argument `class:`
opens a class body.

`THROWS-PROPAGATION` is the first rule that reads the tree instead of a file, and
its narrowness is declared rather than discovered. It judges a call only when the
target is known without inferring a single type: `$this->m()`, `self::m()`,
`static::m()`, `parent::m()`, `new Bar()` (the contract is the constructor), a
call by class name, and a call through a parameter, a property, a static property
or a `foreach` variable whose type is declared — in the signature, or in a `@var`
when the signature can only say `array`. A chain resolves while every link is
declared and stops at the first one that is not. The declaration is repeated in
the guard's failure message, because a reader of a green run has to know why it
is empty.

An index on such a receiver is one of those calls, not a syntax of its own:
`Hilos::$env[KEY]` is `EnvAccessor::offsetGet()` written shorter, and the guard
asks the whole contract of it. Which of the four `ArrayAccess` methods a pair of
brackets reaches is decided by what surrounds them — `isset()` and `empty()`
reach `offsetExists()`, `unset()` reaches `offsetUnset()`, an assignment into
the index reaches `offsetSet()`, and everything else reads. `empty()` also reads
when the key is there and is counted as a test anyway, on the same principle
that keeps the rule narrower than the code and never wider. An ordinary array
needs no clause to stay silent: a type with the array suffix ends the chain
already, a string offset resolves no `offsetGet()`, and an undeclared receiver
has no type to look one up on.

Five things are outside it on purpose:

1. **An unnamed magic member.** A chain through `__get()` stops when neither a
   class-level `@property-read`/`@property` tag nor a constant on the receiver
   names the member's type. A tag on the concrete project facade can narrow its
   inherited real static property, such as `Hilos::$db`, and the project's DB
   context tag can then name a collection such as `bots`. Both steps resolve, so
   explicit calls on that collection are judged. A tag alone cannot create a
   static property: `Hilos::$missing` remains outside the rule without a real
   declaration in the class, a trait or an ancestor. The property read itself
   does not ask its caller to propagate `__get()` exceptions; only explicit
   methods and array access beyond it are judged.
2. **Vendor and built-in classes.** They are not indexed, so a call into one
   requires nothing. The roots of the PHP exception hierarchy are written into
   the rule as a table instead, which is what lets `@throws Throwable` cover a
   `JsonException` and `@throws RuntimeException` cover a `PDOException`.
3. **A surplus tag.** The rule judges what is missing and never what is extra. A
   `@throws` whose source it cannot see is not a hit, because that source is
   usually the magic above, and reporting it would make the rule wider than its
   document.
4. **Every `throw` but `throw new X`.** A rethrown `throw $e` carries the type of
   whatever was caught, and a `throw SomeException::forErrors(...)` carries the
   type that factory decided to return — following either is type inference under
   another name, and assuming the factory returns its own class would let the rule
   demand a base where the code throws a subclass. Nineteen sites of the factory
   form sit in the indexed roots today and go unreported, ten of them in
   `Cluster`, where a configuration error is raised through a named constructor
   rather than a plain `new`.
5. **The body of a property hook.** A `get`/`set` block is a second shape of
   method body, and the walk does not enter it, so a call made there is checked by
   nobody. The property it belongs to is indexed normally; only the hook's own
   body is dark.

A private helper is walked through rather than asked for a tag, and that is not a
narrowing but the only reading under which this file and
[phpdoc.md](phpdoc.md) agree: that document asks for *no* `@throws` on a private
helper unless it carries a local contract, so a tag there cannot be the answer
and its absence cannot be permission. The exceptions are taken out of the
helper's body and demanded of the public caller, and the report names the whole
chain — `Foo::bar() -> private Foo::helper() -> SocketException` — so the fix is
findable from the line the hit sits on. The walk is memoized and guards against
a cycle.

Coverage by a base class is legal in one direction only, which is the same
asymmetry [phpdoc.md](phpdoc.md) states: `@throws HilosException` answers for a
callee's `ValidationException`, and a narrow tag over a wider thrown type is a
hit, because it says something untrue. A `catch` absorbs on the same terms, and
`catch (Throwable)` absorbs everything; a `catch` body sits outside the `try`
block, so an exception converted and rethrown there is judged as a fresh
`throw new`.

The rule has no zone of its own any more: it judges every production root the
index is built over — `framework/backend`, each demo's backend and `scripts/`.
It was phased in behind one, because judged across every root at once it reported
779 lines in 234 files, which is a mute list and not a list of owed work. The
phases went daemon spine first, then the subsystems of state and data, then the
rest of the framework whole, and `framework/backend/Backup` last, because it
calls through all of them and its own count could only be read once their
contracts were declared. Every one of them is paid, and none owns a baseline
record.

The remaining demo backend debt is paid: the THROWS-PROPAGATION baseline now has
zero records. The rule judges `demo/*/backend` alongside framework backend and
scripts, including project facade tags on real static properties. Suite roots —
`framework/tests` and every `demo/*/tests` — stay outside this index by decision,
not as pending work: a test method's only caller is PHPUnit, which catches
everything, so a tag there has no reader and a suite owes none
([phpdoc.md](phpdoc.md)). Including the demo suites was measured once (P-504):
4,819 report lines — chat 4,285, tasks 181, polls 175, online-testing 60,
ecommerce-shop 59, binance-btc-tracker 59. The count did not decide it; the
missing reader did.

The two markdown rules are narrower than their document as well, and each in a
way worth knowing before you argue with a hit.

`DOC-ROUTE` reads reachability as a direct mention and never expands it: a
wrapper that routes to another wrapper does not inherit that wrapper's files, and
a file reachable only through such a hop is still reported. A route an agent has
to derive is not a route it takes. The rule also judges this catalog alone, and
all of it: a subdirectory of the style catalog is still the style catalog, so a
file put one level down owes a route exactly as a flat one does. That is the
catalog read whole and not a wider scope — the rest of `docs/agents/` has no
owning mechanism to route from, and requiring one there would decide the fate of
documents this check does not own.

`DOC-LINK` judges the file part of a reference and, when the target is a `.md`
file, its fragment: `page.md#section` needs `page.md` to exist and to carry the
anchor `section` — a heading outside a code block, lowercased, inline code and
link text kept, every character other than a letter, a digit, `_`, `-` or a
space dropped and each space turned into `-`, a repeat suffixed `-1`, `-2` in
order; or an `<a id>` / `<a name>` with that value. A fragment on any other
target, a directory included, is not judged. It also stays silent on a bare path
inside a document, however broken. A document names
files inside other roots constantly — `pages/keys.ts`, `Bootstrap/daemon.php` —
and reading those as addresses reported 46 legitimate mentions the day it was
tried. In a wrapper the same path *is* an address, because a wrapper exists to be
followed; that difference is the rule, not an oversight.

### Which roots are read, and how each earns its rules

`framework/tests/CodeStyle/ScannedRoots.php` names them, each with the kind that
decides its rule set:

| Root | Kind |
|---|---|
| `framework/backend` | production |
| `scripts` | standalone |
| `framework/tests` | suite |
| `demo/*/backend` | production |
| `demo/*/tests` | suite |

A root is read when it holds PHP this repository runs, or PHP that decides a run —
which is what puts `scripts/` in the list: it carries the runner every Verify
verdict comes out of, and the host-side installers, and it is the one root declared
standalone (below). A demo contributes its two
source directories rather than its whole tree, because `demo/<name>/data/` sits
beside them and holds the root-owned MariaDB files no walk may descend into; a new
demo arrives through the glob with no activation step, and a root that is not there
is skipped in silence, since the framework also ships without the demos. One PHP
file of the repository stays outside every root on purpose:
`framework/Stubs/event.php`, a type stub for an IDE that is never executed.

The kind states a property of the code and not the name of the directory holding it.
A production root is judged by every rule; a suite is judged by every single-file
rule except the PHP rules marked *Production roots only* in the table above — the
ones `RootKind::PRODUCTION_ONLY_RULES` lists. `AGENT-SIGNAL-PAYLOAD` is withheld
because test handlers may deliberately break the payload protocol to arrange a
refusal. `TRUTH-SOURCE-CLAIM` is among them
because a suite legitimately lays a claim down in a
call: an agent a test starts outside `WorkerManager` gets nothing from the
declaration on its class, since the resolver runs on the worker's start path.
`CRON-NAMESPACE` is among them because a suite builds both origins on purpose,
to pin the reserved-name refusal and the framework declaration. A
rule cannot draw that line for itself: it is handed the path relative to the
scanned root, so `framework/tests/Unit/X.php` arrives as `Unit/X.php` and reads
exactly like a backend file. The rules that read the tree through the cross-file
index — `THROWS-PROPAGATION`, `THROWS-ORPHAN`, `PAGE-REACH`,
`CLI-OPTIONS-DECLARED` and `WIRE-CONTRACT` — do not index a suite at all: their
index is built over the production and standalone roots
(`CodeStyleGuardTest::indexedRoots()`), by the decision recorded in the
`THROWS-PROPAGATION` row above, and `WIRE-CONTRACT` reads a suite's tests only as
text, for the address of a sample.

The integration source guard uses a separate index over production and suite
roots, excluding standalone roots and the exact fixture path
`framework/tests/CodeStyle/Fixtures`. It feeds the same guard report and
baseline. This does not widen the `THROWS-PROPAGATION`, `THROWS-ORPHAN`,
`PAGE-REACH`, `CLI-OPTIONS-DECLARED`, or `WIRE-CONTRACT` index: integration tests
still do not owe cross-file `@throws` declarations.

A standalone root is judged as production is, by every rule, and withholds exactly
one thing: the third sign of `FS-SEAM`, nothing else. The kind names production code
that runs as a PHP process of its own, outside every Hilos manager — it loads no
framework class and installs no warning handler, so the `false` a failing path
primitive returns reaches the code that checks it, and `Hilos\Fs` is not there to
call. `scripts/` is that root. The withholding is the rule's own: `FsSeamRule` is
handed the kind and skips the sign, so the list in `RootKind` of what a suite may
break stays what it is.

Reading the kind off the directory name instead — a root ending in `/backend` is
production, everything else a suite — is what this replaced, and `scripts/` is why:
it ends in no such suffix, so it would have arrived carrying a suite's rule set and
let the suppressed call this catalog's own rule exists for pass unseen.

### Why the rule reads a zone and not the whole tree

`EMPTY-STRING-SENTINEL` is the one rule whose reach depends on the root it is
handed, and the choice is made in `CodeStyleGuardTest`, which is the only place
that knows which root is being scanned.

Inside `framework/backend` it fires only within a path zone — the signal spine
(`Core/Router`, `Core/Page`, `Core/Sync`, `Core/Agent`, `Core/Daemon`,
`Core/Table/DTO`, `Core/Source`), the whole of `Socket` and `Cluster/Peer/DTO`,
the operator and browser layers (`Core/Analytics`, `Core/Browser`, `Core/CLI`,
`Core/Feature`), the application subsystems (`API`, `Auth`, `Backup`,
`Database`, `LLM`, `Log`, `Mail`, `Notification`, `Pages`, `ProtectedMode`,
`Push`, `Runtime`, `Sms`, `Tables`, `Utils`) and `Hilos.php`. The framework is
cleaned one subsystem at a time: turned on across the root at once, its baseline
would become a list of exceptions rather than a list of owed work.

A zone entry matches a whole path segment wherever it sits, not a prefix, which
is what lets `Socket` be taken entire: `Socket/WebSocket/WebSocketFrameDTO.php`
and `Socket/Worker/WorkerDTO.php` sit BESIDE the `DTO` subdirectories the earlier
phases named, and no `Socket/Client`-shaped segment reaches them. The fixture
tree carries a file directly in a segment for exactly this reason — were the
match ever narrowed to a prefix, the fixture report would break before any
production file did.

Every other root — `scripts`, `demo/*/backend`, `framework/tests`, `demo/*/tests` —
is judged entire. A demo is an application on the framework and has no subsystem
outside the mechanism to phase, `scripts/` has no subsystem at all, and a new demo
root arrives through the glob with no activation step, so a segment list would be
forever chasing directories that already exist. The zone is read relative to the
scanned root, so the fixtures repeat the segments of the framework zone to be
judged by the same code, and a fixture root of their own carries what the
whole-root mode has to prove.

Inside the zone, a legal reading of outside input is named in place with a
`// external-boundary: <reason>` marker rather than frozen in the baseline: the
baseline records owed work, and a legal site owes none. The marker covers one
occurrence and its reason is mandatory; see
[method-contracts.md](method-contracts.md) for the convention and its cost.

The zone grows one phase at a time, and each phase pays off the records its
predecessor froze. Turned on everywhere at once, the rule would have reported
several hundred sites in one go: the baseline would then hold more exceptions
than the tree holds clean code, and a list that large is read as a mute list
rather than as owed work — which is the one thing the baseline must never become.

`STYLE-INLINE` reads what the template writes down, and two ways of styling an
element reach the DOM without being written down there. An attribute spread —
Vue's `v-bind="attributes"`, JSX's `{...props}` — can carry a `style` the checker
never sees, and so can a style handed to a third-party component through a prop
of its own. The tree has neither today, and both stay a matter for review. Its
sibling `STYLE-SHEET-HOME` has no blind spot of that kind: it judges a file list,
and a file cannot hide.

`STYLE-THEME-PINNED` reads lexically: a class assembled from parts
(`text-bg-${x}`) and a color carried by a variable are not resolved by the guard.
A comment naming a pinned class literally is a finding, because the complete
source text is read. Attribute spreads remain a matter for review.

`TABLE-LIVE-ROOM` reads Vue SFCs, JSX, and inline and external Angular templates in the three SDK and demo production roots. For local reserves it reads table rows and cells, named Vue table slots, directly declared React renderers and Angular table templates. A direct Angular outlet can pass a Boolean field or its negation to a local template. A nested table in a modal starts its own table scope, including in a directly declared modal slot. The guard reads simple class bindings, conditions, and directly resolvable immutable strings. Review covers generated markup or classes, mutation history, ambiguous modal queries, unknown callback results, CSS, and DOM geometry. Read each printed candidate at its reported line during review. An unknown renderer alone is silent.

`DISABLED-TITLE` reads the same markup and inherits the spread blind spot: an
attribute spread can carry a `title`, a `disabled` or an `aria-label` the checker
never sees. A component that takes a title or an off state under a prop of
another name and puts it on its own button is judged in its own template, not at
the place it is used. And the comparison is textual, so two expressions that
evaluate to the same string but are written differently — a constant on one side,
its text on the other — read as a hit. That is the side to err on: the cure is to
write the name the same way twice.

`MODAL-FOCUS` reads the same markup and inherits that spread blind spot for
`initialFocus` and `data-autofocus`. `'inner'` is trusted: nothing checks that
the component drawing the body carries a mark.

The checker is not a second source of truth. Each rule points back at the
document that owns it, and the failure line carries that path. Change the rule in
the document first; the check follows.

### MOMENT-FORMAT: what it reads, and what it leaves to review

The rule lives in `framework/frontend/codestyle/momentFormat.ts`, with the
template reader beside it in `momentTemplateExpressions.ts`; the header of each
module is the exact statement of what it reads. The owning document is
[time-zones.md](../architecture/time-zones.md#guard-the-display-boundary), and
every report line ends with `(see docs/agents/architecture/time-zones.md)`.

**Roots.** The source roots of `framework/frontend/{core,vue,react,angular,prerender}`
and the `frontend/src` of every demo the walk of `demo/` finds, so a new demo
arrives with no list to extend and a demo without one is skipped without an
error. Each root is one `ts.Program` with one checker, built with the options of
the config that owns it: the `tsconfig.json` beside the root when the files it
compiles reach into the root, otherwise the first config in its `references` that
does, which is how an Angular demo's solution config hands its app over. A root
no config owns is a setup failure, not a skip. Inside a root the walk skips
`node_modules`, `.angular`, `dist`, `dist-pack`, `dist-prerender`, `__tests__`
and `__fixtures__`, and the files `*.test.*`, `*.spec.*` and `*.d.ts`. It reads
`.ts`, `.tsx`, `.vue` and `.html`; an `.html` file is read as an Angular
template wherever it stands. A config, the standard library, a source or a
template that does not parse is thrown, never returned as an empty report.

**Forms.** A receiver is judged by its type. The five methods that only `Date`
has in the standard library — `toLocaleDateString`, `toLocaleTimeString`,
`toDateString`, `toTimeString`, `toUTCString` — are reported on any receiver.
`toLocaleString` prints a number as well as a date, so it passes only on a
receiver proven `number` or `bigint`, whose print `NUMBER-FORMAT` reports instead;
`any`, `unknown` and an unresolved name are reported, with a hint to print a
number with `formatNumber()`. `toString` is
reported on a proven `Date` only. `Intl.DateTimeFormat` is reported as a call or
`new`, a chain finished by `.format()` counting as the one site; `format`,
`formatToParts`, `formatRange` and `formatRangeToParts` are reported on a typed
`DateTimeFormat` held elsewhere. The chain `….resolvedOptions().timeZone` is
metadata and passes wherever it is written.

Text built by hand is read from `Date` getters, `getFullYear()` down to
`getMilliseconds()` and their UTC twins. The getter is read off a `Date` or off a
receiver whose type proves nothing; a type of one's own that declares one, a
duration say, is not a `Date`. A component shifted by a literal, as
`getMonth() + 1`, is still a component; other arithmetic gives a plain number. A
component becomes text in a template literal, a string `+`, `String()`,
`toString()`, `padStart()`, `padEnd()`, `join()` over an array literal, or among
the children of one JSX element. One finished text is one site: `${year}-${month}`
over getters is one hit at the template, and `<time>{hours}:{minutes}</time>` one
at the element. A conditional hands on both branches. The one alias followed is a
`const` of the same function or the top level.

**Templates.** The expressions of a Vue or Angular template are judged in a module
of their own with the standard library and nothing else; no template
type-checker is built, so every name a template reads is unknown. An
interpolation prints text, and the interpolations of one run of text or one
attribute value are one site. A bound attribute hands its value over, like a JSX
attribute. Angular's built-in `date` pipe is a site at its name; any other pipe
is a helper — its arguments are judged and its result proves nothing. The script
blocks of a single-file component are judged as TypeScript of the same program,
at the file's own offsets.

**Exceptions.** The engine file is left out whole, by exact path. Every other
exception is an address — file, function, form — and lets one site of that form
through, so a second formatter beside it is reported.

| File | Function | Form allowed |
|---|---|---|
| `framework/frontend/core/src/format/moment.ts` | the engine, whole file | its `Intl` and `getUTC*` calls |
| `framework/frontend/core/src/timeZone/timeZoneRule.ts` | `usableTimeZone` | a bare construction with a `timeZone` option, only to validate the name |
| `framework/frontend/core/src/timeZone/calendarPeriods.ts` | `calendarFormatter` | the construction, handed out without printing |
| `framework/frontend/core/src/timeZone/calendarPeriods.ts` | `localCoordinate` | `formatToParts`, read as a numeric coordinate |

A second site beside an allowed one, or a site of another form at the same
address, is reported. Text built from `Date` getters has no exception. The
revision day of a legal document has none either: `formatHilosLegalDate` writes
it through the core's calendar-day formatter, and the acceptance moment beside
it goes through `formatMoment()`.

**Limits, left to review.** A green run does not mean no way around the rule is
left. Not followed: a detached method, a helper chain, a moment carried through a
`let`, a parameter, a destructured name, a field or a closure; a computed member
name or reflection; a call of the constructor without `new` through an alias.
In a template: event handlers, conditions and loops, two-way bindings, slots,
custom directives, Vue's `:id` shorthand, a date component handed through a bound
attribute or another pipe, and an inline template that is not a literal — that
one is a limit of the file, neither a site nor an error. A `@Component` under
another name, custom Vue delimiters, ICU messages, and `v-pre` or `ngNonBindable`
subtrees, which are read as if executable, are blind spots too.

The rule builds a program per root and so costs more than the lexical checks. A
declaration file the roots share — the standard library, a dependency's types —
is parsed once per scan and handed to every program that reads it, and a call is
resolved only when its callee carries a standard `Intl.DateTimeFormat`
signature. The rule runs inside the shared guard test. `GUARD_TIMEOUT_MS` in
`guard.test.ts` is that test's ceiling on an unloaded box, with the measurements
behind it in the comment above; `guardCeiling.ts` multiplies it by the factor
the e2e timeouts take from the host, up to 4. The guard's log line
`Code style guard ceiling:` names the ceiling the run reached, the readings
behind it and the time the guard took.

`NUMBER-FORMAT` is judged by the same walk: `momentFormat.ts` exports it as
`judgeSource()`, `judgeSourceRoot()` and `judgeRepository()` over a rule — its
id, the document its report line ends with, the engine it leaves out and the
sites it finds in one program — together with the proof of a number and the
reading of an `Intl` formatter. A third rule over these roots joins the same way
and copies none of it. Each rule's scan builds its own programs, so a rule added
this way adds a scan of its own to the guard's time.

## How to run it

The guard lives in the ordinary framework unit suite, so it runs in the coding
loop and inside the `framework-unit` step of every full run without a target of its own:

```bash
composer run test:framework:unit
```

Frontend rules run in the frontend unit suite, including the TypeScript half of
a rule shared with PHP:

```bash
composer run test:framework:frontend:unit
```

A failure lists every unbaselined hit as
`<RULE-ID> <path>:<line> — <what is wrong> (see <doc>)`, whichever of the two
suites produced it.

## Why guard tests and not PHPStan

- **No new dependency.** The rules are lexical, and `token_get_all()` already
  ships with PHP. PHPStan or a fixer would add a toolchain to install, pin, and
  keep green.
- **A precedent already exists.** `framework/tests/Unit/PageSubscriptionContractTest.php`
  guards a contract the same way.
- **It lands in both loops for free.** A PHPUnit test is already run by the
  coding loop and by the full run; a separate tool would need a new composer
  target and a place in every pipeline.

The one check this section used to send away — propagating documented `@throws`
through call chains, PHPStan's `missingCheckedExceptionInThrows` — is
`THROWS-PROPAGATION` above. The premise for sending it away was that it needs
type resolution; what it actually needs is an index of the tree, which the same
`token_get_all()` builds, and the receiver forms an index cannot resolve it
declines out loud instead of inferring. The dependency would have bought less
than it looked: the Hilos magic is where the interesting contracts live, and no
off-the-shelf analyzer reads it without an extension of our own.

## The baseline

Existing debt is recorded in `framework/tests/CodeStyle/baseline.txt`, one record
per rule and file:

```text
RT-STATE-REACH framework/backend/Core/Daemon/DaemonManager.php 1 # HIL-508
```

- **The anchor is the file and a count, not a line number.** Any edit above a
  violation shifts its line; the count survives.
- **The ticket is mandatory.** A record names the leaf that will remove it, so
  the file reads as a list of owed work instead of a mute list. A record without
  a `HIL-nnn` fails the guard.
- **The baseline can only shrink**, and both halves of the tool hold that line.
  The check fails on more hits than recorded, asks you to lower a count that has
  fewer hits left, and asks you to delete a record with nothing left to cover.
  The update mode below writes the same way round: it lowers counts and drops
  records, and it never raises or adds one.

For `COLLECTION-OBJECT-LIST`, the owner authorized a one-time initial freeze of
the full detector report in HIL-1531. Its records carry `# HIL-1531` as the
source of that freeze, not a promise that this leaf rewrites the collections.
The next leaf changing a recorded collection file pays off its debt and lowers
or removes the record. The count is violating annotations, not methods or
lines, and the legal conversion directions are never frozen. Subsequent
updates remain shrink-only. Replacing one violation with another in the same
file at the same count is invisible to this baseline; review must refuse that
substitution and enforce payoff when a file is touched.

For `COLLECTION-SQL-READ`, HIL-1533 authorized a one-time initial freeze of the
actual detector report after correcting the six full Object collections. Its
records carry `# HIL-1533` as the source of the freeze, not a promise to rewrite
the remaining lazy collections in that leaf; the six corrected files carry no
records for this rule. The count is direct `get()` / `count()` calls without a
valid local reason, not methods or lines. The next leaf touching a recorded
file pays off its debt and lowers or removes the record. New paths and growing
counts are forbidden, and updates remain shrink-only:
`CODESTYLE_BASELINE_UPDATE=1` cannot create the initial records or grow them.
A replacement at the same file/count is invisible to the baseline and must be
refused in review. The lexical detector's limits in the table above still
apply; a green report does not prove the absence of every SQL bypass.

For `COLLECTION-ITEM-NARROWING`, the owner authorized the same one-time initial
freeze of the rule's report in HIL-1549 (review R-001, 2026-10-15). Its records
carry `# HIL-1550` through `# HIL-1553` — each the leaf of debt that narrows
that collection and removes the record, not the leaf that wrote the rule. The
count is the file's missing or wrong readers, not classes or lines: 40 files
and 146 readers at the freeze, every one of them in `framework/backend`.
Subsequent updates remain shrink-only.

Regenerate it after paying debt off — the update mode rewrites the file and then
fails on purpose, so the diff is reviewed rather than committed blind. The PHP
guard runs one piece per source root and one shared piece for all cross-file
rules. The index of the integration contracts is read in portions by consecutive
tests and judged by the last of them, the piece that owns their records; it
reads whatever portion is still unread, so it gives a verdict when run alone
too. A root too large for one test under the PHPUnit time limit
(`docs/agents/testing/phpunit-gates.md`) — `framework/backend` and
`framework/tests` — is cut by path at one of its directories: the files directly
in it, the files in its subdirectories, and everything else. In
`framework/backend` named groups of the root's directories are pieces of their
own in front of that last one. Every file of the root falls into exactly one
piece — a directory new to the root into the last — and every rule is still
built for the root and handed paths relative to it. The cross-file piece builds
the complete production and standalone index once. `Baseline` limits each piece
to its records: scanning rule ids at the paths of that piece of its root, or the
piece's index rule ids at every path. Each piece reads the current file and
preserves all other source lines verbatim, including their counts and owing
tickets. The filter below runs every piece.

Pressing the button only ever shrinks the file: a known record is written at the
lower of its count and the tree, a record with nothing left disappears, and a key
the baseline does not already carry is not written at all.

```bash
docker compose -f framework/docker/docker-compose.yml run --rm \
  --user "$(id -u):$(id -g)" -e CODESTYLE_BASELINE_UPDATE=1 \
  hilos-cli-test php vendor/bin/phpunit -c framework/tests/phpunit.xml \
  --testsuite unit --filter CodeStyleGuardTest
```

Pass `--user` as shown: the test container otherwise runs as root and leaves a
root-owned `baseline.txt` behind. The run reports every record it refused to
write — a count that grew, a key that is new — and prints the lines those records
do not cover, so nothing it left out stays invisible. A baseline whose own
records do not parse is left untouched by every piece: they have to be readable
before the tree is written into them. A separate short guard piece reports those
parsing errors once and rejects records whose rule or path no piece owns.

### The frontend has a baseline of its own

The TypeScript rules record their debt in
`framework/frontend/codestyle/baseline.txt`, which is the same file in a second
copy: same record shape, same key, same four verdicts, same shrink-only update,
same `CODESTYLE_BASELINE_UPDATE=1` flag. The frontend update edits records in
place, as PHP does: comments, blank lines and the order of the file stay as they
were. It is a separate file because the two suites have separate owners, and the
frontend update has no ownership boundary — it removes every record its own
report does not hold, so in a shared file it would erase the PHP records.

Its guard is `framework/frontend/codestyle/guard.test.ts`, one test fed by every
frontend rule. Its baseline has no per-piece ownership boundary, so a second
guard updating the same file from a partial report would erase the first
guard's records. Each rule keeps its fixture test, which is the only thing
proving the checker still fires.

```bash
docker compose -f framework/docker/docker-compose.frontend.yml run --rm \
  -e CODESTYLE_BASELINE_UPDATE=1 hilos-frontend-cli npm run test
```

Pass no `--user` here, unlike the PHP command above: the workspace's
`node_modules` is installed by a root container, and Vite writes the bundled
config into it before a single test runs — as another user the run dies with
`EACCES` and never reaches the button. The file it rewrites is committed and
therefore always exists, so the root process writes into an inode that already
belongs to you and its ownership does not change.

**A count only grows by hand, written by a person, with a `HIL-nnn` on the
line.** Then the growth shows up in the diff as a decision instead of a side
effect of pressing a button. The same holds for a path the baseline has never
seen: a new record means the debt has spread into code that owed none, and that
is read and dealt with, not frozen. Cascading debt that a leaf induces elsewhere
is work the leaf answers for, which is exactly why the tool refuses to file it
away silently.

For `TYPE-CHECK`, the owner authorized a one-time initial freeze on 2026-10-19
under the label `# HIL-1513`. The measurement of the codestyle roots found no
errors, so `framework/frontend/codestyle/baseline.txt` carries no `TYPE-CHECK`
record and this paragraph is the policy, not a list of owed files. A record of
that freeze is paid off by the next change to its file, which lowers or
removes the record. Subsequent updates remain shrink-only, and
`CODESTYLE_BASELINE_UPDATE=1` still only lowers a count or drops a record. The
count is per file, so one error replaced by another in the same file at the
same count is invisible to this baseline; review must refuse that substitution
and enforce payoff when the file is touched.

For `MOMENT-FORMAT`, HIL-1576 allowed a one-time initial freeze of the rule's
report, to be labeled with the leaves that still owed screens when it landed,
`# HIL-1594` and `# HIL-1595`. Both had merged and removed their direct date
prints by then, so the full scan of the SDK and demo roots found no site,
`framework/frontend/codestyle/baseline.txt` carries no `MOMENT-FORMAT` record,
and this paragraph is the policy, not a list of owed files. Updates stay
shrink-only: `CODESTYLE_BASELINE_UPDATE=1` lowers a count or drops a record and
never adds one, so a site that appears later is fixed or argued, not frozen. The
count is per file, so one site replaced by another in the same file at the same
count is invisible to this baseline; review must refuse that substitution and
enforce payoff when the file is touched.

`NUMBER-FORMAT` landed with no initial freeze: once the core wrote its numbers
through `formatNumber()`, the scan of the SDK and demo roots found no site, so
`framework/frontend/codestyle/baseline.txt` carries no `NUMBER-FORMAT` record
and a site that appears later is fixed, not frozen.

HIL-2257 recorded three initial `MODAL-ERROR-ROOM` findings in the frontend
baseline, one per Angular, React, and Vue `HilosSupportModal`. Each covers the
existing refusal reserve at `hilos-about-refusal-idle`, where a hint occupies
the room before a refusal. The initial `MODAL-ERROR-EMPTY` report was clean, so
every finding under that ID is reported. The same shrink-only update applies.

For a concrete modal reserve whose source, mount, or empty branch needs a
dynamic wrapper, arbitrary computation, or unknown callback, the frontend
guard prints the declaration's path, line, and reason under `Manual review`.
Those entries are advisory and stay outside baseline reconciliation and
updates. The guard still checks proven neighboring reserves and reports their
violations under the existing IDs. Each advisory entry requires a concrete reserve.
Review every candidate in the affected sources during verification.

## Moment Storage Checks

[Database Moment Storage](../architecture/time-zones.md#database-moment-storage)
is the norm for new and changed moments. `MOMENT-FORMAT` above remains a display
formatting check; it does not prove database storage. The source guard runs with
the framework unit suite; live-schema checks have separate opt-in integration
entries. The ordinary integer-family schema audit remains unchanged and proves
neither signed `BIGINT` nor milliseconds.

### `MOMENT-WRITE`: source writers

The framework unit suite runs `MomentStorageGuardTest`, which applies the
token-based `MomentStorageSourceRule` to `framework/backend` and each available
`demo/*/backend`. It uses the real `MomentColumns::forEntity()` and
`MomentColumns::forProvider()` metadata: framework declarations, project Entity
discovery through each demo's production Composer PSR-4 map, and configured
non-Entity providers, including inherited framework ownership, mapped versus
DB-only moments, and explicit project storage. Metadata loading does not run a
demo bootstrap or execute arbitrary source bodies. The scan excludes tests and
fixtures, dependency and generated code, and immutable
`Database/Migration/Schema` and `Database/Migration/Change` sources. Standalone
scripts with no proven moment sink are not restricted merely for using `time()`
or `date()`.

The detector reports `MOMENT-WRITE` only at a sink it can prove:

- a direct property or array-entry write to a catalogued Entity moment, when
  the receiver follows from a native type, resolved `@var`, `new Entity`, or
  `$this->entity` on a known Object. Object receivers can also be a typed
  `$this->object`, a directly constructed Object, or a local value from a
  proven `OBJECT_CLASS` to `::create()` chain;
- an ORM Object magic-property write only when its `__set()` match arm proves
  the mapping to that Entity column; or
- a direct `Database::sql()` / `Database::sqlRun()` call whose static INSERT
  column list or UPDATE `SET` clause, SQL template, and inline parameter array
  unambiguously bind a value to a declared moment. Named and positional
  placeholders are read. An ambiguous table is not guessed.

At those sinks it rejects `time()`,
`DateTimeInterface::getTimestamp()`, `date()` / `gmdate()` with a SQL datetime
format, and a SQL-datetime string literal. A
direct SQL current-time expression or bare `UNIX_TIMESTAMP(...)` is also
rejected. Parentheses, explicit casts, import aliases, fully qualified names,
and split string literals do not make a bad value pass. One simple local alias
of the right-hand side is followed only when it is not reassigned before the
sink.

`TimeHelper::nowMs()`, `null`, signed integer values including zero, negatives
and sub-second values, and arithmetic without evidence of a wrong unit pass.
Calendar dates, durations, IDs, foreign keys and other non-moment columns are
outside the sink catalog. A project's explicit `projectStorage` choice exempts
its own moment from the standard writer check. A journal DB writer may use a
proven epoch-millisecond SQL formula such as
`UNIX_TIMESTAMP(CURRENT_TIMESTAMP(3)) * 1000` with its required integer
conversion; seconds and datetime results still fail. This is not a general unit
proof: arithmetic such as `TimeHelper::nowMs() * 1000`, arbitrary integer
dataflow, and unit conversion through helper chains remain unproved.

This is a bounded static check, not a census of every possible writer. Unknown
receivers, variable methods, dynamic columns, arbitrary SQL hidden behind
helpers, runtime values and inter-process behavior remain unproved. It does not
ban `time()` or `date()` outside a proven moment sink. Silence from this rule
does not prove that every writer was found; there are no annotations or blanket
suppressions.

### Physical schema axes

The pure `MomentStorageAudit::audit()` receives declared moment metadata and
raw live `information_schema.COLUMNS` rows; it does not query a database.
`EntitySchemaAxis` reports these physical axes:

| Axis | Finding |
|---|---|
| `moment_column_missing` | A declared moment column is absent. |
| `moment_type` | A standard moment is not signed `BIGINT` epoch milliseconds. |
| `moment_auto_write` | A standard moment has a SQL current-time `DEFAULT` or `ON UPDATE` writer. |

The type check uses `COLUMN_TYPE`, normalizes case and the `BIGINT` display
width, and requires the result to be exactly signed `bigint`; an integer-family
match or unsigned `BIGINT` does not pass. A `NULL` or numeric default is allowed.
`CURRENT_TIMESTAMP`, `NOW`, `LOCALTIME`, and `LOCALTIMESTAMP`, including their
fractional-precision forms, are reported in a default or `ON UPDATE` clause. An
explicit project storage exception skips the standard type and automatic
writer checks, but never excuses the column's presence.

The live entry points are deliberately separate from `audit()`:
`EntitySchemaAudit::auditMoments()` checks each Entity's declared moments,
including DB-only moments that are absent from `_columns`;
`EntitySchemaAudit::auditProviderMoments()` validates the provider declaration
and checks all of its moments in tables that exist on the selected schema
connection. An invalid declaration still fails even when a provider table is
absent. The caller separately proves that required activated tables exist,
using `FrameworkSchemaCatalog::selectedUnits()` where applicable. These opt-in
methods do not make the existing `audit()` start reporting moment findings.

The canonical framework integration pass audits framework Entities and
providers. Each of the six existing demo integration owners also reports its
own/mounted Entity and configured-provider findings separately per schema;
framework subjects are shared, not copied under each demo's name. A demo pass
does not claim coverage of another schema or an inactive optional table.

The unit source guard and every live schema pass fail on any finding and
report each diagnostic. There is no registry or allowance; an explicit project
storage choice (`projectStorage`) is the only exemption from the standard
storage checks for a project's own moments.

## Adding a rule

1. Write or extend the canonical rule in `docs/agents/*` first, and add
   *"Checked automatically: `<RULE-ID>`"* next to it.
2. Implement `Hilos\Tests\CodeStyle\CodeStyleRule` under
   `framework/tests/CodeStyle/Rule/`. `check()` receives the file path **relative
   to the scanned root** and the `token_get_all()` output. The rule defines
   the report unit: one `Violation` per occurrence by default;
   `COMMENT-LANGUAGE` reports once per physical comment line (see
   `framework/tests/Unit/CodeStyle/RuleFixtureTest.php:201`).
3. Read tokens, not raw text. Both current rules depend on it: a docblock rule
   that reads the file as a string would fire on line comments, and a call rule
   would fire on the same name quoted inside a string literal.
4. Seed `framework/tests/CodeStyle/Fixtures/` with both a case that must be
   caught and a look-alike that must not, and pin the exact report in
   `RuleFixtureTest`. The guard leaves that directory out of its scan — by exact
   path, never by directory name — so this test is the only thing proving the
   rule still fires.
5. Register the rule in `CodeStyleGuardTest`, regenerate the baseline, and give
   every new record an owing leaf.

A rule that judges production code only is listed in `RootKind`, beside the kinds it
is withheld by, and the section on which roots are read says why. It cannot decide
that for itself: `check()` receives the path relative to the
scanned root, so `framework/tests/Unit/X.php` arrives as `Unit/X.php` and is
indistinguishable from a backend file. The kind is declared next to the root.

### A rule with a second half in another language

A rule whose subject crosses the PHP↔TypeScript boundary is written twice, once
per side, under **one** rule id and one owning document — `WIRE-KEY-CASE` is the
first, `WIRE-CONTRACT` the second. Each half judges by the convention of its own
side, because what declares a field key or a contract is written down
differently there, and the two halves print a line of one shape so a report
reads the same whichever produced it.

The TypeScript half lives in `framework/frontend/codestyle/`, a vitest project of
its own like `framework/frontend/scripts/` and, like it, not an npm workspace: it
ships no package and does not join `npm run check`. Register it by
adding its directory to `projects` in `framework/frontend/vitest.config.mts`; from
then on it runs inside `test:framework:frontend:unit` with no target of its own.
Read sources through the TypeScript compiler API (`ts.createSourceFile`) for the
same reason the PHP half reads tokens — a name quoted inside a string or written
in a comment is not a declaration. The types of the codestyle roots are checked
by the shared guard, as `TYPE-CHECK`. `framework/frontend/scripts` is still
outside that mechanism.

The exception is a rule whose subject is the text itself — every comment, string
and name, the way `SPELLING` judges them. There is nothing for the parser to
narrow, and the compiler reads neither a `.vue` template nor an `.html` file,
both of which carry that text; such a half reads the source text, the way
`SHELL-PARITY` walks the tree. Its PHP half still reads tokens, because tokens
are the only door `CodeStyleRule::check()` has — there they supply the position
of a hit rather than a narrowing of the subject.

The one entry in the table above stays one entry. Two rows would let the halves
drift apart in the register that exists to show they have not.

### A rule that reads migration SQL

Implement `SqlTextRule` for the SQL part of the rule. Each guard piece of a
root also reads the `.sql` files of that piece and passes their text to the SQL
rules. Include the findings in the same `forPiece()` baseline comparison as the
PHP findings.

### A rule that reads the whole tree

A rule whose subject is a contract *between* two files has a third home. The
steps above cannot reach it: the contract a call has to honour is written in the
callee, and the callee almost never sits in the file being read.

1. Build it on `SourceIndex` in `framework/tests/CodeStyle/Throws/`, which
   tokenizes the production roots once and answers where a class stands, whether
   it is abstract, what it extends, uses and implements, which constants it
   declares with which raw value text, what each of its methods declares and with
   what visibility, and where inside a body a call or a `throw` sits. The rule
   file itself goes beside the single-file ones in
   `framework/tests/CodeStyle/Rule/` unless it belongs to the index's own subject,
   as `THROWS-PROPAGATION` does — the index serves more than one rule, and its
   directory is named after the first.
2. Implement `Hilos\Tests\CodeStyle\Throws\CrossFileRule`, not `CodeStyleRule`.
   That interface carries the tokens of one file by construction, and widening it
   would hand eight existing rules an index none of them reads. Do keep yielding
   `Violation` objects, unlike the markdown rules: a cross-file hit is baselined
   like any other, and the failure line has to read the same whichever kind
   produced it.
3. Build the index over **every** production root, and judge every root it spans.
   A demo calls the framework, and an index cut down to part of the tree answers
   "no contract" for half the calls inside it — a silent pass instead of a hit.
4. Seed `framework/tests/CodeStyle/Fixtures/ThrowsTree/` with a toy tree that
   carries its own exception hierarchy, so a fixture question is never answered
   with a production contract, and pin the exact report in
   `ThrowsPropagationFixtureTest`. Seed the look-alikes that must stay silent as
   carefully as the hits. These fixtures need no path exclusion: the index reads
   the production roots, and `framework/tests` is not one of them.
5. Register it in `CodeStyleGuardTest::crossFileRules()` so the shared cross-file
   piece checks it over the same complete index as the other rules. That piece's
   `BaselineScope` owns all its rule ids at every path; reconciliation checks
   only those records, and `CODESTYLE_BASELINE_UPDATE=1`
   preserves every other piece's source lines. Keep the class-wide update filter
   so regeneration visits all pieces. Markdown rules have no baseline to share.

### A rule that reads markdown

The steps above describe a rule over PHP tokens. A rule that judges the agent
docs has a second home, and shares nothing with the first but the failure-line
format:

1. Put it in `framework/tests/CodeStyle/Markdown/`, next to `MarkdownSources`,
   which lists the scanned files, tells a router from a document, and resolves
   the text of a reference into repository paths.
2. Do not implement `CodeStyleRule`. That interface takes the `token_get_all()`
   output of one PHP file, which markdown has none of. Do not invent a shared
   interface for the markdown rules either: `DOC-ROUTE` judges the tree as a
   whole and `DOC-LINK` a file at a time, and one signature over both would be a
   likeness rather than a contract.
3. Yield finished report lines, not `Violation` objects. A `Violation` exists to
   carry a baseline key, and these rules have no baseline: both halves land
   green, and a debt list here would read as permission to leave the next rule
   file unrouted.
4. Seed `framework/tests/CodeStyle/Fixtures/AgentDocs/` with a toy tree — its own
   catalog, its own wrapper — and pin the exact report in `AgentDocFixtureTest`.
   Seed the look-alikes that must stay silent as carefully as the hits. Those
   fixtures need no path exclusion, unlike the PHP ones: the live scan covers
   `docs/**`, `agents.md`, `CLAUDE.md`, `skills/*` and `demo/*`, and
   `framework/tests` is not among them.
5. Register the rule in `AgentDocGuardTest`, one test method per rule, so two
   unrelated failures do not arrive as one.
