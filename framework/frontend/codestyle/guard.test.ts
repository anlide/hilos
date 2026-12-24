// The one guard of the codestyle project: every frontend rule is run over the
// real SDK and demo sources here, and everything the baseline does not already
// own fails this test.
//
// One test rather than one per rule, and the reason is the baseline itself: it is
// a single file, and the update button edits it in place against the violations
// of the run that pressed it, removing every record that run does not report, so
// a second guard would erase the other's records every time either one was run.
// The PHP half cuts its guard into pieces instead, each owning its own records of
// the baseline (framework/tests/Unit/CodeStyle/CodeStyleGuardTest.php).
//
// Each rule's fixture test proves that the checker still reports violations
// when they occur.
import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

import { expect, it } from 'vitest'

import { checkRepository as checkAngularSelectOption } from './angularSelectOption.js'
import {
  Baseline,
  BASELINE_PATH,
  BASELINE_UPDATE_FLAG,
  type ReportedViolations,
} from './baseline.js'
import {
  checkRepository as checkE2eBoxMeasure,
  E2E_BOX_MEASURE_RULE_ID,
} from './boxMeasure.js'
import {
  BROWSER_VALUE_DECLARED_RULE_ID,
  checkRepository as checkBrowserValueDeclared,
} from './browserValueDeclared.js'
import {
  checkRepository as checkCommentLanguage,
  COMMENT_LANGUAGE_RULE_ID,
} from './commentLanguage.js'
import {
  checkRepository as checkDisabledTitle,
  DISABLED_TITLE_RULE_ID,
} from './disabledTitle.js'
import {
  checkRepository as checkE2eLightDesktop,
  E2E_LIGHT_DESKTOP_RULE_ID,
} from './e2eDisplay.js'
import {
  checkRepository as checkE2ePageGoto,
  E2E_PAGE_GOTO_RULE_ID,
} from './e2eGoto.js'
import {
  describeGuardRun,
  GUARD_CEILING_MAX_SCALE,
  GuardCeilingRun,
} from './guardCeiling.js'
import {
  checkRepository as checkIconNameExists,
  ICON_NAME_EXISTS_RULE_ID,
} from './iconNameExists.js'
import {
  checkRepository as checkModalErrorRoom,
  MODAL_ERROR_ROOM_RULE_ID,
} from './modalErrorRoom.js'
import {
  checkRepository as checkModalFocus,
  MODAL_FOCUS_RULE_ID,
} from './modalFocus.js'
import {
  checkRepository as checkMomentFormat,
  MOMENT_FORMAT_RULE_ID,
} from './momentFormat.js'
import {
  checkRepository as checkNumberFormat,
  NUMBER_FORMAT_RULE_ID,
} from './numberFormat.js'
import {
  checkRepository as checkPage404BreadcrumbCatalog,
  PAGE_404_BREADCRUMB_CATALOG_RULE_ID,
} from './page404BreadcrumbCatalog.js'
import {
  checkRepository as checkShellParity,
  SHELL_PARITY_RULE_ID,
} from './shellParity.js'
import {
  checkRepository as checkUnbuiltPages,
  UNBUILT_PAGE_RULE_ID,
} from './unbuiltPages.js'
import {
  checkRepository as checkSpelling,
  SPELLING_RULE_ID,
} from './spelling.js'
import {
  checkRepository as checkStyleInline,
  STYLE_INLINE_RULE_ID,
} from './inlineStyle.js'
import {
  checkRepository as checkStyleSheetHome,
  STYLE_SHEET_HOME_RULE_ID,
} from './styleSheetHome.js'
import {
  checkRepository as checkStyleThemePinned,
  STYLE_THEME_PINNED_RULE_ID,
} from './themePinned.js'
import { checkRepository as checkTableLiveRoom } from './tableLiveRoom.js'
import {
  checkRepository as checkTestTableWindowFake,
  TEST_TABLE_WINDOW_FAKE_RULE_ID,
} from './tableWindowFake.js'
import {
  checkRepository as checkTypeCheck,
  TYPE_CHECK_RULE_ID,
} from './typeCheck.js'
import {
  checkRepository as checkVueTemplateRef,
  VUE_TEMPLATE_REF_RULE_ID,
} from './vueTemplateRef.js'
import {
  checkRepository as checkWireContractCoverage,
  WIRE_CONTRACT_RULE_ID,
} from './wireContractCoverage.js'
import {
  checkRepository as checkWireKeyCase,
  WIRE_KEY_CASE_RULE_ID,
} from './wireKeyCase.js'

/** framework/frontend/codestyle → framework/frontend → framework → the repository. */
const REPOSITORY_ROOT = join(
  dirname(fileURLToPath(import.meta.url)),
  '..',
  '..',
  '..',
)

/**
 * Every rule under the guard, in report order. The registered ID labels its
 * timing. The baseline reads IDs from the report lines each checker returns.
 */
const RULES: { id: string; check: (root: string) => string[] }[] = [
  { id: 'ANGULAR-SELECT-OPTION', check: checkAngularSelectOption },
  { id: BROWSER_VALUE_DECLARED_RULE_ID, check: checkBrowserValueDeclared },
  { id: COMMENT_LANGUAGE_RULE_ID, check: checkCommentLanguage },
  { id: DISABLED_TITLE_RULE_ID, check: checkDisabledTitle },
  { id: E2E_BOX_MEASURE_RULE_ID, check: checkE2eBoxMeasure },
  { id: E2E_LIGHT_DESKTOP_RULE_ID, check: checkE2eLightDesktop },
  { id: E2E_PAGE_GOTO_RULE_ID, check: checkE2ePageGoto },
  { id: ICON_NAME_EXISTS_RULE_ID, check: checkIconNameExists },
  { id: MODAL_ERROR_ROOM_RULE_ID, check: modalErrorRoomViolations },
  { id: MODAL_FOCUS_RULE_ID, check: checkModalFocus },
  { id: MOMENT_FORMAT_RULE_ID, check: checkMomentFormat },
  { id: NUMBER_FORMAT_RULE_ID, check: checkNumberFormat },
  {
    id: PAGE_404_BREADCRUMB_CATALOG_RULE_ID,
    check: checkPage404BreadcrumbCatalog,
  },
  { id: SHELL_PARITY_RULE_ID, check: checkShellParity },
  { id: UNBUILT_PAGE_RULE_ID, check: checkUnbuiltPages },
  { id: SPELLING_RULE_ID, check: checkSpelling },
  { id: STYLE_INLINE_RULE_ID, check: checkStyleInline },
  { id: STYLE_SHEET_HOME_RULE_ID, check: checkStyleSheetHome },
  { id: STYLE_THEME_PINNED_RULE_ID, check: checkStyleThemePinned },
  {
    id: 'TABLE-LIVE-ROOM',
    check: (root) => checkTableLiveRoom(root, (line) => console.warn(line)),
  },
  { id: TEST_TABLE_WINDOW_FAKE_RULE_ID, check: checkTestTableWindowFake },
  { id: TYPE_CHECK_RULE_ID, check: checkTypeCheck },
  { id: VUE_TEMPLATE_REF_RULE_ID, check: checkVueTemplateRef },
  { id: WIRE_CONTRACT_RULE_ID, check: checkWireContractCoverage },
  { id: WIRE_KEY_CASE_RULE_ID, check: checkWireKeyCase },
]

/**
 * The head of a report line, whose shape automated-checks.md pins for both
 * suites: `<RULE-ID> <path>:<line> — ...`. It is read back here because the
 * baseline is keyed by rule and file, and the checkers hand over finished lines.
 */
const REPORT_LINE = /^(\S+) ([^\s:]+):\d+ /

/** What the guard says when a rule is right and the tree is not. */
const EXPLANATION =
  'Code-style rules are checked by machine. Fix the lines below, or — if the debt is old' +
  ` and owned by a leaf — record it in ${BASELINE_PATH} (regenerate with` +
  ` ${BASELINE_UPDATE_FLAG}=1).`

/**
 * This whole-tree scan runs every rule over SDK and demo sources, including
 * typed roots, so it needs a ceiling above the 5s default.
 *
 * The number is the ceiling of an unloaded box. Under load guardCeiling.ts
 * multiplies it by the factor the e2e timeouts are stretched by, up to
 * GUARD_CEILING_MAX_SCALE; the header of that module keeps the runs the rule
 * was replayed on. Vitest takes a timeout before the test starts, so it is
 * handed the number times that limit, and the test itself compares the time it
 * took with the ceiling its run reached.
 *
 * A seven-lane full run on the test box (run 3188, e4b058a91) measured the
 * optimized guard at 271,122 ms, with 90,208.357 ms in the shared modal check.
 * Under peak load (one-minute load average 74 to 85) the same guard ran
 * 395,514 ms (run 3356), 397,023 ms (run 3361) and 415,444 ms (run 3365),
 * with no rule reporting a violation, and timed out against the former
 * 390-second ceiling. On 22 December 2026 it timed out three more times:
 * after 485,002 ms (run 3993) and 522,861 ms (run 4017) against the former
 * 480-second ceiling, and after 602,322 ms (run 4018) against the 540-second
 * ceiling of a branch. The 720-second ceiling leaves 117,678 ms above the
 * slowest of them.
 */
const GUARD_TIMEOUT_MS = 720_000

it(
  'carries no code-style violation the baseline does not already own',
  () => {
    const startedAt = performance.now()
    const ceilingRun = new GuardCeilingRun(GUARD_TIMEOUT_MS)
    let reported: ReportedViolations
    let elapsedMs: number
    try {
      reported = reportedViolations(ceilingRun)
    } finally {
      elapsedMs = performance.now() - startedAt
      console.info(
        `Code style guard ceiling: ${describeGuardRun(ceilingRun.reached, elapsedMs)}`,
      )
    }
    const baseline = Baseline.fromText(baselineText())

    if (process.env[BASELINE_UPDATE_FLAG] === '1') {
      const update = baseline.update(reported)
      const text = update.text()
      if (text !== null) {
        writeFileSync(join(REPOSITORY_ROOT, BASELINE_PATH), text)
      }
      throw new Error(update.message())
    }

    expect(baseline.reconcile(reported), EXPLANATION).toEqual([])
    expect(
      elapsedMs,
      'No code-style violation was found; the guard ran longer than its ceiling: ' +
        describeGuardRun(ceilingRun.reached, elapsedMs),
    ).toBeLessThanOrEqual(ceilingRun.reached.ceilingMs)
  },
  GUARD_TIMEOUT_MS * GUARD_CEILING_MAX_SCALE,
)

/**
 * @param ceilingRun Ceiling of this run; the host is read again after every rule
 * @returns Violation lines of every rule, keyed by `<rule id> <path>`
 */
function reportedViolations(ceilingRun: GuardCeilingRun): ReportedViolations {
  const reported: ReportedViolations = {}

  for (const { id, check } of RULES) {
    let lines: string[]
    const startedAt = performance.now()
    try {
      lines = check(REPOSITORY_ROOT)
    } finally {
      const elapsedMs = performance.now() - startedAt
      console.info(`Code style timing ${id}: ${elapsedMs.toFixed(3)} ms`)
      ceilingRun.sample()
    }

    for (const line of lines) {
      const key = keyOf(line)
      reported[key] = [...(reported[key] ?? []), line]
    }
  }

  return reported
}

/** Prints candidates for review and hands the baseline only proven violations. */
function modalErrorRoomViolations(repositoryRoot: string): string[] {
  const { violations, manualReview } = checkModalErrorRoom(repositoryRoot)
  if (manualReview.length)
    console.info(`Manual review\n${manualReview.join('\n')}`)
  return violations
}

/**
 * @param line One finished report line
 * @returns The baseline key it belongs to
 * @throws Error When the line does not carry the report shape both suites print
 */
function keyOf(line: string): string {
  const head = REPORT_LINE.exec(line)
  if (head === null) {
    throw new Error(`report line carries no rule id and path: ${line}`)
  }

  return `${head[1]} ${head[2]}`
}

/**
 * @returns Baseline contents, empty when the file does not exist yet
 */
function baselineText(): string {
  const path = join(REPOSITORY_ROOT, BASELINE_PATH)

  return existsSync(path) ? readFileSync(path, 'utf8') : ''
}
