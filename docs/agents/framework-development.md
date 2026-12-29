# Framework Development

Read this before changing shared Hilos framework APIs, facade globals, base
classes, framework settings access, subsystem exceptions, or cross-project
frontend components.

## Core rule

Framework code should make the global Hilos facade contract explicit instead of
threading it through incidental parameters. If code needs `Hilos::$db`,
`Hilos::$rt`, `Hilos::$setting`, `Hilos::$table`, `Hilos::$browser`,
`Hilos::$fs`, `Hilos::$sr`, or another facade singleton, read it through the
facade at the point where the current process-global instance is needed.

Do not pass those globals through constructors, helper parameters, or nested
value objects just to make them reachable. That creates a second dependency
contract, can capture stale instances before initialization changes, and hides
the fact that the framework source of truth is the active facade.

Framework files are public, and their history with them. A machine name, a
host's directory, or a line's private tooling that arrived with the task stays
out of the code, its comments, and the commit message; the one rule for that is
[public-repository-hygiene.md](public-repository-hygiene.md).

## Dependencies

Keep third-party dependencies deliberately low — most of all on the **backend**.
Hilos is a framework, so every dependency it takes is inherited by every project
built on it; each one is supply-chain and maintenance risk passed downstream.

- Before adding a library, prefer a hand-rolled or standard-library solution and
  justify why the dependency earns its place. On the backend, lean hand-rolled.
- A dependency is more acceptable on the **frontend** when it sits behind the SDK
  boundary and stays reversible: hidden behind a parse/adapter seam and swappable
  through a standard interface, so a consuming project never couples to it
  directly. The SDK's runtime schema-validation library is the precedent — it
  lives behind the SDK parse-boundary and a standard-schema interface.
- "It is convenient" is not a justification. Weigh the maintenance cost, the
  transitive tree, and whether the real need is one function or a whole library.
- An `@angular/*` package carries a version rule of its own: in
  `dependencies` / `devDependencies` every npm root declares exact versions
  within two families — framework and tooling — with the corresponding family
  equal across roots and one common major. Framework peers require exact
  versions; tooling accepts compatible framework ranges. A caret on a direct
  Angular entry can still lift the framework — see
  `docs/agents/frontend/sdk-packaging.md`, "Angular versions".

## Heavy data files

Put heavy framework data — lists, dictionaries, and datasets — in
`framework/data/`. The entire directory is tracked by Git LFS through the root
`.gitattributes`; add that rule before adding data so the ordinary Git history
receives pointers. Project data is outside this framework directory's scope.

Read a file through `Hilos\Fs\FrameworkData::path($name)`, then through the
`Hilos\Fs\FsPath` primitives. The locator refuses an absent file and a Git LFS
pointer instead of letting a reader mistake the pointer for data.

`EntrypointPrelude::run()` checks the whole directory before env initialization
on daemon, worker, and docker watchdog startup. A pointer names the file and
the remedy: install git-lfs and run `git lfs pull`; a package archive must
include its LFS objects. The CLI skips the startup check so it stays available
for repair; the locator still checks every file it reads.

`FrameworkDataTest` checks materialization and the `.gitattributes` rule, and
enforces file-size limits through `FrameworkSourceSizeRegistry` across regular
files under `framework/**` outside `framework/data/`, the excluded directories
`node_modules`, `dist`, `.angular`, `vendor`, and `.phpunit.cache`, and the
exact paths `framework/frontend/stands/e2e/playwright-report` and
`framework/frontend/stands/e2e/test-results` (symbolic links are skipped). The
default limit is 1 MiB (`1,048,576` bytes) inclusive. Reviewed framework source
files listed by exact repository-relative path in
`framework/tests/large-source-files.json` — a `path`-sorted JSON list of
`{"path", "purpose"}` entries — share one ceiling of 3 MiB (`3,145,728` bytes)
inclusive, with no per-file byte limits. Oversize failures report the relative
path, actual byte size, and active byte limit: put heavy datasets in
`framework/data/` under Git LFS, and keep source files within their active limit
instead of moving code into `framework/data/`.

Do not use wildcards, directories, extension rules, or automatic population in
`framework/tests/large-source-files.json`, and do not register datasets,
third-party libraries or assets, generated or minified files, or lockfiles
there; `demo/**` lives outside `framework/` and outside the registry. Every
entry must point to an existing regular file in the checked scope: update or
remove the entry in the same commit when moving, renaming, or deleting a
registered file.

Attribute third-party data and its license in the root `THIRD_PARTY_NOTICES.md`,
which remains ordinary text in Git. **git-lfs is a base installation
requirement** wherever a framework checkout is used.

## Extension points

- Framework base classes expose project variation through protected factory or
  override methods.
- The default framework implementation should be simple, usually
  `return new FrameworkThing();`.
- Project subclasses customize catalog-backed accessors through protected
  catalog provider constants when only metadata changes.
- Project subclasses customize behavior by overriding the factory and returning
  `new ProjectThing();`.
- A framework ORM table is extended by subclassing its whole chain — see
  [orm/inheritance.md](orm/inheritance.md).
- Do not make project code initialize framework metadata by passing DB, catalog,
  or facade objects through constructors when the framework can resolve them
  from its own facade contract.

Example shape:

```php
protected const string SETTINGS_CATALOG = SettingsCatalogStub::class;
```

Project override:

```php
protected const string SETTINGS_CATALOG = SettingsCatalog::class;
```

## Settings and catalogs

- **A setting takes effect without a restart, through the ORM's DB sync.**
  Its row lives in the shared database. The writer sees its own write; other
  processes and nodes see it after normal DB sync delivery or a reread of
  their settings collection. `Hilos::$setting[$key]->string()` / `int()` /
  `float()` / `bool()` read the current full local ORM copy through the
  key-based `Hilos::$db->settings[$key]` contract, without a fresh SQL query
  on each read. An isolated peer may retain its old copy until communication
  recovers and the copy is reread; there is no promised small delay or read
  barrier. Actions that require a stronger security apply acknowledgement
  keep their separate apply-ACK mechanism.
  Every reader asks for the value at the moment it applies it — on each pass,
  request or check, never once at start into a field — and a schedule kept in
  a setting rebuilds its cron rule when the expression changes. A decision
  already taken keeps the value it was taken with: a deletion moment already
  set does not move. A value read once at start, or meant to differ from node
  to node, is an environment value (`EnvCatalogStub`), not a setting. So a
  knob a ticket calls a setting is a settings-catalog key, and which of the
  two it should be is not a question to put to the owner.
- Settings catalog definitions are allowed to be arrays because the catalog is a
  compact declarative map.
- Keep those arrays at the catalog boundary. Runtime readers and accessors
  should expose typed methods or typed value objects instead of accepting the
  whole catalog as constructor state.
- Use catalog provider class strings for project env/settings metadata; do not
  add empty accessor subclasses that only override `getCatalog()`.
- Catalog metadata and default values must not require DB initialization.
- Persisted values may require `Hilos::$db`; missing DB should fall back to
  catalog defaults only when the accessor contract explicitly supports that.
- If a reader method name encodes a type, such as `string()`, `int()`,
  `float()`, or `bool()`, it must reject catalog entries of another type.

## Exceptions

Framework subsystems should have their own caller-facing exception family when
the failure is not covered by an existing family.

- Use `DatabaseException` for SQL, connection, schema, migration, and DB
  infrastructure failures.
- Use `RtBaseException` and children for runtime state and runtime sync failures.
- Use `ValidationException` and children for user or business validation.
- Use `TableActionException` for table/page action validation returned to table
  UI.
- Use a subsystem base exception extending `HilosException` for framework
  subsystem contracts such as settings access, then add concrete child
  exceptions for key-not-found, type mismatch, unsupported mutation, and invalid
  values.
- Do not use a generic unrelated exception such as `UnsupportedOperationException`
  when the caller should understand a framework subsystem failure.

## PHPDoc

- Public and protected framework methods must document meaningful local
  contracts.
- Framework command methods should return `void` on success and throw
  subsystem exceptions on failure. Do not return `bool` as a success flag.
- `get*()` methods must not consume or clear state. Use names such as
  `consumeResult()` when retrieval intentionally changes future reads.
- Every `@throws` line needs a short reason.
- Add `@throws` only for exceptions thrown directly, documented by a callee, or
  deliberately exposed as the local caller-facing contract.
- Do not propagate broad assumptions like "DB might fail" through every private
  helper; document the failure at the boundary where it matters.

## Contract gate

The root `AGENTS.md` contract approval gate still applies before implementation.
Stop and ask for explicit confirmation before changing:

- DB entity persisted fields, mapping, migrations, or row contracts;
- RT item state fields and `create()`, `fromRow()`, `applyDiff()`, or
  `toArray()` shape;
- signal constants, DTO payloads, declarative routing, or page/worker routes.

## Validation

Use `$hilos-testing-cli` to choose composer scripts. Do not run PHPUnit or
frontend tooling directly when a composer script exists.
