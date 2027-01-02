# Vendor CLI Launch

Read this before writing code that starts a process — a PHP script, a Node or
Python helper, a shell script, a composer or npm script — and whenever the
`VENDOR-CLI-LAUNCH` guard fails.

## Core Rule

No code in this repository starts the command-line client of an AI vendor:
`claude`, `codex`, `agy`, `gemini`, `cursor-agent`, `grok`, or the packages
`@anthropic-ai/claude-code`, `@openai/codex` and `@google/gemini-cli` through a
runner such as `npx` or `bunx`. There is no exception, no baseline and no
allow-list.

## Why

Automation runs this code — the test suites, `scripts/run-test-suite.php`,
composer and npm scripts, demo scripts — on branches an agent wrote and nobody has
read yet. A subscription session with a vendor is legitimate only when the person
who holds it starts it by hand; a launch written into the code would start one on
its own.

## What the guard reads

A closed set of forms, read lexically, never a trace of where a value flows. A
name counts in lower case and as a word of its own, so the product name
"Claude Code", `.claude/skills` or `GEMINI.md` is not a hit.

| Where | Form | A name counts |
|---|---|---|
| PHP | a call of `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, `popen`, `pcntl_exec`; `new Process(…)`; `Process::fromShellCommandline(…)`; a backtick command | anywhere in a string inside it |
| TS/JS, in a file that names `child_process` | a call of `exec`, `execSync`, `spawn`, `spawnSync`, `execFile`, `execFileSync`, `fork` | anywhere in a string inside it |
| Python | `subprocess.*`, `os.system`, `os.popen`, `os.exec*`, `os.spawn*`, `create_subprocess_*` | anywhere in a string inside it |
| PHP, TS/JS, Python | the value of a `command` entry — a test-suite step, Playwright's `webServer` | anywhere in a string inside it |
| PHP, TS/JS, Python, in a file with any launch above | every string | where a shell would run it |
| `*.sh`, or a file whose `#!` line names a shell | every line, and every `NAME=value` | where a shell would run it |
| every `composer.json` and `package.json` | each entry of `scripts` | anywhere in it |

"Where a shell would run it" is the first word of a line or after `;`, `&&`, `|`,
`$(`; after a word that runs the next one (`exec`, `env`, `timeout 60`, `npx -y`,
`npm exec`, `bash -c`); and the value of an assignment.

The walk skips `vendor/`, `node_modules/`, every dot-directory, generated output,
a demo's `data/`, and the checker's fixtures. The rule is
`framework/tests/CodeStyle/VendorCli/VendorCliLaunchRule.php`; the planted cases
and the look-alikes it must leave alone are pinned in
`framework/tests/Unit/CodeStyle/VendorCliLaunchFixtureTest.php`.

## Blind spots

A green run means "no launch written head-on". Not read: a name assembled from
parts or carried in from another file, an aliased launch function, a command run
through `docker exec`, `ssh` or `sudo -u` in a shell script, Dockerfiles and
compose files, `.vue` files, and PowerShell.

Checked automatically: `VENDOR-CLI-LAUNCH`, see [automated-checks.md](automated-checks.md).
