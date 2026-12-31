# Rule Authoring

Read this before creating, moving, or restructuring Hilos agent rules, AI-facing
documentation, Codex skill wrappers, Claude adapters, or Cursor rules.

## Source Of Truth

- `docs/agents/*` contains the canonical task-specific rules.
- `agents.md` is the repository index plus global hard stops and always-on
  rules.
- `skills/hilos-*` contains Codex skill wrappers. Wrappers route Codex to the
  right canonical docs; they must not become a second source of truth.
- `.cursor/rules/hilos-framework.mdc` and `CLAUDE.md` are thin tool adapters.
  They should point to `agents.md` and `docs/agents/*` instead of duplicating
  detailed rules.
- All repository rule, skill, and adapter files must be written in English.
- All of them are public, and so is their history. A machine, a host's
  directory, or a private pipeline named by a task, a plan, or a tool output is
  read, never copied in — see
  [public-repository-hygiene.md](public-repository-hygiene.md) for what stays
  out and the public shapes that keep the meaning.

## Per-Demo Documentation

A demo documents itself; it never documents the framework.

- `<demo>/agents.md` is that demo's index for AI agents: a link table plus the
  demo's own always-on facts. It points up to `/agents.md` first.
- `<demo>/spec/**` holds the demo's own documentation — how *this* demo works
  (its agents, pages, data flows, runtime state). Name it `spec`, not `agents`:
  a folder called `agents` next to `backend/` reads as the demo's agent classes,
  which is a different thing that already exists in `<demo>/backend/Agents`.
- A demo doc describes behavior; it must not restate or override a framework
  rule. When a demo file starts prescribing how to build things in general, the
  rule belongs in `docs/agents/*` instead.
- Link every new demo index from the *Demo docs* table in `/agents.md`. An
  unlinked demo index is unreachable: an agent that never opens the demo folder
  never learns it exists.

## What Counts As A Rule

A rule is an actionable constraint that changes how an agent implements,
reviews, validates, or refuses a change.

A good rule says:

- when it applies;
- what the agent must do;
- what the agent must not do;
- where exceptions are allowed;
- which related docs or validation steps are required.

Background explanation, architecture overview, and rationale may support a rule,
but they are not rules by themselves.

## Rule File Shape

Use the smallest file that matches the task. Prefer this shape for new or
substantially rewritten rule files:

```md
# Area: Rule Name

Read this before changing ...

## Core Rule

One direct rule that changes agent behavior.

## Workflow

1. Concrete steps the agent should follow.
2. Keep this short and operational.

## Preferred Shape

Small correct examples, when examples clarify the rule.

## Anti-Patterns

Small wrong examples and the replacement shape.

## Exceptions

Explicit cases where the rule does not apply.

## Contract Gate

Only include this section when the rule touches DB entity shape, RT item shape,
signal DTO payloads, declarative routing, or page/worker routes.

## Validation

Which composer scripts, checks, or narrower rules should be used.
```

Omit sections that do not add actionable value. Do not add long background
sections unless they prevent a recurring mistake.

## Extraction Workflow

1. Read the source text and mark each sentence as hard rule, workflow step,
   preference, rationale, example, or adapter instruction.
2. Keep canonical behavior in `docs/agents/*`.
3. Put global hard stops and navigation in `agents.md`, not inside every
   narrower file.
4. Put tool-specific activation text in the matching adapter or skill wrapper.
5. Update a Codex skill wrapper only when the trigger description, required
   read order, workflow, or hard-rule summary changes.
6. Update `.cursor/rules/hilos-framework.mdc` or `CLAUDE.md` only when tool
   routing changes.
7. Add examples only when they make the rule easier to apply correctly.
8. If the extracted rule touches a contract-gated surface, keep the gate in the
   rule text and stop before any implementation that changes that surface.
9. Before handing over, read the added text as the public tree will show it,
   and replace a private name or path that came with the task by a public
   shape ([public-repository-hygiene.md](public-repository-hygiene.md)).

## Language And Tone

- Use direct imperatives: `Use`, `Prefer`, `Do not`, `Never`, `Stop and ask`.
- Use `Never` only for hard rules with no local exception.
- Pair prohibitions with the replacement shape: `Do not use X; use Y`.
- Name the owner precisely: page, agent, DB collection, RT collection, DTO,
  signal router, table, or framework subsystem.
- Avoid vague advice such as "handle carefully" or "keep clean" unless the text
  also says what action that requires.
- Keep examples short, project-shaped, and focused on the disputed decision.

## When a rule keeps getting missed

A rule living only in `docs/agents/*` does not reliably bind at code time — an
agent can write past it without ever opening the file. When a committed rule is
violated, or is easy to miss, the fix is a **trigger skill**, not a one-off
correction: author or extend a `hilos-*` skill whose `description` fires on the
task shape ("when implementing or changing X …") and routes to the canonical
doc. The rule stays canonical in `docs/agents/*`; the skill is the thin trigger
that makes the agent read it at the right moment. A rule that is hard to enforce
without a matching trigger skill is incomplete.

A trigger skill does not exhaust enforcement. It improves the odds that the rule
is read; it cannot tell whether the rule was followed. When a rule is decidable
from the source — a forbidden shape, a name that may appear only under a given
path — it must also get a machine check, and the trigger skill stops being the
last line of defence. See
[code-style/automated-checks.md](code-style/automated-checks.md) for what is
checked today and how to add a rule to the guard.

## A Sentence Is Checked Against Its Code

This holds for every sentence a change adds or edits under `docs/agents/`, and
equally for a PHPDoc summary, a TSDoc block, the text of a refusal and a plain
comment in any file — a `//` file header, a `#` line in YAML or an env file.
It holds for a sentence a task or a plan handed over word for word: a plan is
written before the code and proves nothing about it. The checks below are
keyed to what a sentence claims, so a comment that only labels the lines
under it owes nothing.

Before the commit, open the code that decides each sentence and compare:

1. **A word that covers everything** — *every*, *only*, *the one*, *never*, a
   number, a list of callers, fields or cases. Search the tree for what it
   covers. When something is missing, or another file can extend the list, write
   the criterion instead of the list.
2. **A condition.** Trace the claim from the caller through the deciding
   branch to the recipient. Include any prerequisite the caller must supply
   and any later check that can change the outcome. Vary one condition.
   Would the sentence predict the right result in both cases? For “first” or
   “once”, name what starts the count again. For example, a row can be created
   again after a reset that deletes it. Check copied text against its new
   context just as you would a new sentence.
3. **Present or planned?** Use the present tense for what the code does today.
   When another leaf will land the behavior, start from the agreed contract
   and check each example against the parts already in place. Carry the
   deciding conditions into the example. For instance, distinguish a new
   arrival from another delivery of the same arrival and say which keeps the
   key. Mark future behavior as described below, even in an anti-pattern,
   example or table row. If the plan names no implementing leaf, report the
   gap in the hand-over instead of dropping the marker.

The change that makes an old sentence false corrects it in the same commit,
wherever the sentence stands — under `docs/`, in a project README, a PHPDoc or
TSDoc block, a plain comment, an `.env.example` — even in files outside the
diff. Migration SQL is the exception, comments included: a file the merged
track carries and a published framework change part are never edited to
correct a sentence, and a framework stub takes the correction together with
its next change part ([Important rules](orm/migrations.md#important-rules),
[Schema units and immutable changes](orm/migrations.md#schema-units-and-immutable-changes)).
The old sentence seldom carries the name you changed. Search by:

- the old name or number, after removing a test, renaming a symbol or a
  heading, or changing a count;
- the previous outcome, after changing what code handles, sends, reports or
  refuses — the words the old text had for it, such as a status code. Enabling
  notifications can invalidate a claim that the delivery journal stays empty;
- an entry the old list already names, after registering a feature or page or
  adding one more reader of a setting — its neighbor finds each list that now
  misses yours.

Do not add `#L<n>` line-number fragments to links from `docs/agents/` to source
or test files: link to the file and name the class, method, constant or test in
the sentence instead. Any edit above the target shifts a line anchor silently —
`DOC-LINK` checks fragments only on `.md` files — and line anchors collide
across branches. When you edit a sentence that still carries an existing
`#L<n>` link, open the target to verify the claim and drop the `#L<n>` fragment
(naming the symbol in prose if the sentence does not already).

**Project READMEs and guides.** Apply the coverage and condition checks above
to claims, examples and instructions for installing, upgrading, running and
checking a project, including wording supplied by the task. They hold
wherever such an instruction stands: a project README, or a guide outside
`docs/agents/` such as those under `docs/new-project/`. Distinguish planned
steps from those that work today. Check planned steps against the agreed
contract and the code already in place.

Follow each route from its own prerequisites to the result the reader can
observe. For a command, check when its effects take hold and how it reports
failure, including the exit status. When a change affects what a project
offers or how it runs, find the affected summaries, lists and steps
throughout its README and those guides, even outside the diff. Look up a
list by an existing entry when the new name is missing. Check fresh installs
and upgrades separately where their starting conditions differ.

## A Rule Written Ahead Of Its Code

A rule may be written before the code that implements it — the specification
is graduated ahead of the code, and a doc that waited for the code would be
silent exactly while the code is being designed. Such a rule ends with a
literal marker naming the leaf that will land it:
`(not in the code yet — HIL-<n>)`. The doc's author sets the marker and knows
that clearing it is not theirs to do.

**The leaf that lands the behavior clears the marker, in the same commit.** At
the moment of that commit its executor is the only one who knows which lines of
the doc just became true; a commit that leaves the marker standing ships a doc
that lies about its own code. HIL-765 is the case this rule is written from:
the earlier wording named no owner, and the marker in
`frontend/accessibility.md` outlived the landing by two days.

1. **The trigger is "I landed behavior", not "I am editing a doc".** The
   marker is cleared by the leaf whose code made the sentence true, whether or
   not that leaf ever opened the doc — HIL-765 was missed exactly because at
   commit time nobody had the doc open.
2. **Search by key, over the whole `docs/` tree:** `grep -rn "HIL-<n>" docs/`.
   Not by the marker's text — a marker wrapped across two lines
   (`frontend/rules-and-violations.md` carried one reading `not in the code` /
   `yet — HIL-769` until that leaf landed) is invisible to a phrase grep. Not
   within the file you are editing — markers of one key live in several files
   (HIL-769 was in three, HIL-766 in four). Each of those two shortcuts has
   already lost a marker once.
3. **The grep yields candidates, not a removal list.** Clear only an
   occurrence in the marker's form. A plain mention of the key stays: the docs
   are full of history ("The Lock Does Not Travel With The Name (HIL-771)"),
   and a delegating reference without the marker form ("its shape and
   mechanics are HIL-736's") is a pointer, not a promise.
4. **Correct the sentence first, then decide about its marker.** The sentence
   was written before the code: compare it, and the sentences around it that
   lean on it, with what landed, and rewrite what differs. Landed all of what it
   describes — drop the marker. **Landed part of it — re-aim the marker, do not
   drop it:** split the sentence so that the landed part reads as fact and the
   remainder keeps a marker naming the leaf that will close it.
   Commit `95f39556` is the shape:
   five markers cleared, two re-aimed at HIL-766 / HIL-767.
5. **A leaf that absorbed another leaf greps for the absorbed keys too.**
   Otherwise the marker outlives the key it names and points at a leaf that
   will never land on its own.
6. **In the same commit that landed the behavior; in a multi-slice leaf, in
   that slice.** Not "before Ready": the squash merge folds the history, and
   no single commit's diff is left to check it in.
7. **Do not hand the clearing to another leaf.** "Not this leaf's to remove"
   is the exact sentence that made HIL-765's marker nobody's — the leaf it
   named was already merged.

A leaf closed without landing its behavior leaves its marker orphaned; that
case is not decided here. No such marker exists today, and the cure belongs to
the ticket-closing procedure of the line, not to the repository.

## Codex Skill Wrapper Shape

A Hilos skill wrapper should stay small:

- frontmatter `description` names the exact tasks that trigger the skill;
- `Read First` points to `agents.md` and the canonical docs;
- `Workflow` lists only the steps needed before and during the task;
- `Hard Rules` summarizes only the rules that are easy to miss without loading
  every canonical doc;
- examples are included only when they are needed for correct routing.

A `SKILL.md` header must parse as strict YAML. Cursor reads it strictly and
has no fallback parse: a crooked header prints `Failed to parse skill
frontmatter`, the skill is shown without a description, and the autotrigger
never picks it. Quote a value that carries a colon and a space. The check is
`SKILL-HEADER` in the unit suite, not the installer: an installer failure
stops the whole line, and one colon in a description must not cost every
executor a spawn.

Do not copy full canonical rule files into `SKILL.md`.

## Choosing The Wrapper: By Language, Then By Framework

Style wrappers are cut by language first and by view framework second, and the
trigger is the *shape of the task* — the file extension and the path — not a
judgment the agent has to make about which rules might apply. Editing a `.php`
file under `framework/backend/**` fires `$hilos-code-style-php`; editing a `.vue`
file under `demo/*/frontend/vue/**` fires `$hilos-code-style-vue`.

- A framework wrapper's first `Read First` route is its language wrapper
  (`$hilos-code-style-vue` → `$hilos-code-style-typescript`), and it carries only
  what is specific to its view layer.
- Cut a wrapper for a framework even when its slot is nearly empty. A thin
  wrapper costs a file; a missing one costs the route, and the agent silently
  edits with no style rules loaded at all.
- State an empty slot in words ("this framework has no code-shape rule of its
  own today"). Never fill it by routing to another framework's rules: those
  describe a different view layer, and following them produces code that matches
  no canon.
- A subject that has no language side — a field name crossing DB, wire, and view
  — stays one rule file, routed from both language wrappers. Split rule files by
  subject; express the language boundary with the *Applies to* column in
  [code-style/README.md](code-style/README.md), not with folders.

## Every Rule File Is Listed In The Index That Owns It

Every file under `docs/agents/` must be listed, with a "read when" line, in the
index that owns it — `agents.md`, or the catalog `README.md` of its directory.
That listing is what every executor receives: Claude through `CLAUDE.md`, Codex
and Cursor through `AGENTS.md`, Gemini through `GEMINI.md`. A route from at
least one `hilos-*` skill wrapper is mandatory only inside
`docs/agents/code-style/`, where `DOC-ROUTE` checks it. Outside `code-style` a
route from a wrapper is desirable when a skill covers the topic, and a refusal
line is not needed. The boundary sits there because `code-style` has an owning
mechanism — the language wrappers — so the route requirement holds without
exceptions; the rest of `docs/agents/` has no such mechanism, and a file's
subject is often already routed elsewhere. The subject of
[antipatterns/action-outside-its-lock.md](antipatterns/action-outside-its-lock.md)
lives as a section in
[architecture/entity-libraries.md](architecture/entity-libraries.md), which five
wrappers already reach (`hilos-signals`, `hilos-admin-features`,
`hilos-architecture`, `hilos-app-data-access`, `hilos-agent-system`); a sixth
pointer at the antipattern file itself would open nothing new.

Inside `docs/agents/code-style/`, a file that needs no route by design says so
in itself, on a line of its own reading `Routed from: none — <reason>`. The
reason is not optional: without it the line is a silent mute, and the next
reader — the one deciding whether to route the file or delete it — learns that
it stands apart but not why. The refusal lives in the file rather than in a
list inside the checker, because that is where the person weighing it is
already looking; and it is not a baseline record, because a baseline record
means "debt some leaf will pay", which a deliberate decision never becomes. A
file carrying both a route and the refusal is reported like an unrouted one: a
refusal that outlived its truth misleads the reader exactly as much as no
route at all.

When adding a rule file, walk the route the way an agent would — from the task
shape to the wrapper, from the wrapper to the file — and confirm no `.md` link on
that path is broken. Both halves of that walk are now machine-checked — the route
by `DOC-ROUTE`, the links by `DOC-LINK` — but only what a machine can judge:
see [code-style/automated-checks.md](code-style/automated-checks.md) for what
each of them deliberately leaves to you.

## Adapter Shape

Tool adapters should be thinner than skill wrappers. They should only establish
the repository entry point and source-of-truth order:

1. read `agents.md`;
2. choose the relevant `docs/agents/*` file;
3. follow the contract approval gate before contract-surface changes;
4. avoid duplicating detailed rules from canonical docs.
