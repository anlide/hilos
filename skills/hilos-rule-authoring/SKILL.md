---
name: hilos-rule-authoring
description: Author and maintain Hilos agent rules, AI-facing docs, Codex skill wrappers, Cursor rules, and Claude adapters. Use when creating, restructuring, or extracting rules into docs/agents, updating agents.md navigation, or changing skills/hilos-* trigger/workflow wrappers. Use it too when a code change adds or edits even one sentence under docs/agents, describes there behavior another ticket will land, or clears a "not in the code yet" marker. Use it when writing or editing instructions, examples or checklists in a project README or a guide under docs/new-project, enabling a feature, or changing how a project is installed, upgraded, run or checked.
---

# Hilos Rule Authoring

Use this skill before changing Hilos rule documents, AI-tool adapters, or Codex
skill wrappers. Start with `agents.md`, then read
`docs/agents/rule-authoring.md`.

## Read First

- Rule authoring guide: `docs/agents/rule-authoring.md`
- AI tool integration: `docs/agents/ai-tools.md`
- Repository index and global hard stops: `agents.md`
- What never enters a public rule file or its commit — a machine name, a host
  path, private tooling — and the public shapes that keep the meaning:
  `docs/agents/public-repository-hygiene.md`
- Skill creation/update mechanics: use `$skill-creator` when creating a new
  skill wrapper or substantially changing an existing one.

## Workflow

1. Decide whether the source text is a hard rule, workflow step, preference,
   rationale, example, or tool adapter instruction.
2. Keep canonical task-specific behavior in `docs/agents/*`.
3. Keep `agents.md` as navigation plus global hard stops and always-on rules.
4. Keep `skills/hilos-*` as Codex trigger and workflow wrappers, not duplicate
   canonical docs.
5. Keep `.cursor/rules/hilos-framework.mdc` and `CLAUDE.md` as thin adapters
   that point to `agents.md` and `docs/agents/*`.
6. Write all repository rule, skill, and adapter files in English.
7. When adding a new rule file, add it to `agents.md` under the smallest
   matching section.
8. When changing triggers or read order, update the matching `SKILL.md` and
   `agents/openai.yaml`.
9. When a rule should stop depending on memory, follow "Adding a rule" in
   `docs/agents/code-style/automated-checks.md`. A rule whose subject crosses the
   PHP↔TypeScript boundary is written twice under one rule id — `WIRE-KEY-CASE`
   is the worked example, with its TypeScript half in
   `framework/frontend/codestyle/`.
10. When a rule touches DB entity shape, RT item shape, signal DTO payloads, or
    routes, preserve the contract approval gate and stop before implementation
    changes to those surfaces.
11. When drafting a claim or example, use “A Sentence Is Checked Against Its
    Code” in `docs/agents/rule-authoring.md` for current and planned behavior.
    Follow “Project READMEs and guides” there when writing instructions, in
    a README or in a guide under `docs/new-project/`, or changing what a
    project offers or how it runs. Before committing, recheck every
    added or edited sentence and any affected instructions against the code,
    including wording from the task. Check future claims against the agreed
    contract as well.
12. When a change lands behavior a doc marks `(not in the code yet — HIL-<n>)`,
    grep `docs/` for that key, correct the sentence and clear the marker in the
    same commit; see "A Rule Written Ahead Of Its Code" in
    `docs/agents/rule-authoring.md`.

## Hard Rules

- Do not make a skill wrapper the only place where a Hilos rule exists.
- Do not duplicate detailed canonical rules in Cursor or Claude adapters.
- Do not bury actionable constraints inside long rationale-only prose.
- Do not use `Never` unless the rule has no local exception.
- Do not hand a marker removal to another leaf: the leaf that lands the behavior
  clears it, in the same commit.
- Do not add `#L<n>` line-number fragments to code or test links under
  `docs/agents/`; link to the file and name the symbol in prose, and when
  editing a sentence with an existing `#L<n>`, open the target and replace the
  fragment with the symbol name (`docs/agents/rule-authoring.md`, "A Sentence
  Is Checked Against Its Code").
- Do not leave `: ` in an unquoted header value: Cursor parses a SKILL.md
  header strictly and silently drops the skill.
