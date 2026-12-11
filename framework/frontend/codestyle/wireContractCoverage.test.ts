import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { expect, it } from 'vitest'
import { Baseline, type ReportedViolations } from './baseline.js'
import { checkTree } from './wireContractCoverage.js'

const DOC = '(see docs/agents/testing/wire-contracts.md)'

const FIXTURES = join(
  dirname(fileURLToPath(import.meta.url)),
  'fixtures/wireContractCoverage',
)

/** The rule file, where a line about an anchor that is gone stands. */
const ANCHOR =
  'WIRE-CONTRACT framework/frontend/codestyle/wireContractCoverage.ts:1'

/** The head of a report line, read back the way guard.test.ts keys the baseline. */
const REPORT_LINE = /^(\S+) ([^\s:]+):\d+ /

const TREE_REPORT = [
  `WIRE-CONTRACT demo/garden/frontend/src/bootstrap/watch.ts:8 — an unknownSignal listener is not an inline function of one named parameter (logSignal): the guard reads the frame types it accepts only from <parameter>.type === CONSTANT ${DOC}`,
  `WIRE-CONTRACT demo/garden/frontend/src/bootstrap/watch.ts:10 — an unknownSignal listener never compares signal.type with a constant: the guard cannot read the frame types it accepts ${DOC}`,
  `WIRE-CONTRACT demo/garden/tests/wire-contracts/frame/garden_weeded.json:1 — frame 'garden_weeded' accepted by GARDEN_SIGNAL_SCHEMAS at demo/garden/frontend/src/bootstrap/garden.ts:9 is not covered: no sample file; no PHP test names 'frame/garden_weeded.json'; no browser test names 'frame/garden_weeded.json' ${DOC}`,
  `WIRE-CONTRACT framework/frontend/core/src/connection/createHilosConnection.ts:20 — the projectSchemas of new HilosConnection in createHilosConnection hold an entry that is not a spread registry (...SPARE_REGISTRIES.kettle): the guard reads registries only from { ...REGISTRY } ${DOC}`,
  `WIRE-CONTRACT framework/frontend/core/src/kettle/kettleSignals.ts:22 — KETTLE_MERGED_SIGNAL_SCHEMAS is neither an object literal keyed by constants nor settingPresetsSignalSchemas(CONSTANT) (mergedSchemas(KETTLE_BOILED_SIGNAL)): the guard cannot read its frame types ${DOC}`,
  `WIRE-CONTRACT framework/frontend/core/src/protocol/parseSignal.ts:16 — a case label of parseSignalValue is not a constant ('lamp_raw'): the guard reads a frame type only from an identifier of a const holding a string literal ${DOC}`,
  `WIRE-CONTRACT framework/tests/wire-contracts/frame/kettle_boiled.json:1 — frame 'kettle_boiled' accepted by KETTLE_SIGNAL_SCHEMAS at framework/frontend/core/src/kettle/kettleSignals.ts:13 is not covered: no browser test names 'frame/kettle_boiled.json' ${DOC}`,
  `WIRE-CONTRACT framework/tests/wire-contracts/frame/kettle_poured.json:1 — frame 'kettle_poured' accepted by KETTLE_SIGNAL_SCHEMAS at framework/frontend/core/src/kettle/kettleSignals.ts:14 is not covered: no PHP test names 'frame/kettle_poured.json'; no browser test names 'frame/kettle_poured.json' ${DOC}`,
  `WIRE-CONTRACT framework/tests/wire-contracts/frame/kettle_presets.json:1 — frame 'kettle_presets' accepted by KETTLE_PRESETS_SIGNAL_SCHEMAS at framework/frontend/core/src/kettle/kettleSignals.ts:18 is not covered: no PHP test names 'frame/kettle_presets.json' ${DOC}`,
  `WIRE-CONTRACT framework/tests/wire-contracts/frame/kettle_refused.json:1 — frame 'kettle_refused' accepted by an unknownSignal listener at framework/frontend/core/src/kettle/kettleRefusal.ts:11 is not covered: no sample file; no PHP test names 'frame/kettle_refused.json'; no browser test names 'frame/kettle_refused.json' ${DOC}`,
  `WIRE-CONTRACT framework/tests/wire-contracts/frame/lamp_dimmed.json:1 — frame 'lamp_dimmed' accepted by parseSignalValue at framework/frontend/core/src/protocol/parseSignal.ts:12 is not covered: no sample file; no PHP test names 'frame/lamp_dimmed.json'; no browser test names 'frame/lamp_dimmed.json' ${DOC}`,
  `WIRE-CONTRACT framework/tests/wire-contracts/frame/lamp_flickered.json:1 — frame 'lamp_flickered' accepted by an unknownSignal listener at framework/frontend/vue/src/LampPanel.vue:11 is not covered: no vue test names 'frame/lamp_flickered.json' ${DOC}`,
]

it('reports each uncovered frame at its sample and each unreadable declaration at its place, and passes the rest', () => {
  expect(checkTree(join(FIXTURES, 'tree'))).toEqual(TREE_REPORT)
})

it('names on the rule file each anchor the tree no longer declares', () => {
  expect(checkTree(join(FIXTURES, 'anchorless'))).toEqual([
    `${ANCHOR} — createHilosConnection is not declared in framework/frontend/core/src/connection/createHilosConnection.ts: the frame types of the registries every connection merges go unread — follow the anchor to its new name, or restore it ${DOC}`,
    `${ANCHOR} — parseSignalValue is not declared in framework/frontend/core/src/protocol/parseSignal.ts: the frame types the core parser reads itself go unread — follow the anchor to its new name, or restore it ${DOC}`,
  ])
})

it('names on the rule file a switch, a construction and their entries that are gone', () => {
  expect(
    withTree(
      {
        parseSignal: `export function parseSignalValue(): string {\n  return 'unknown'\n}\n`,
        createHilosConnection: `export function createHilosConnection(): object {\n  return {}\n}\n`,
      },
      checkTree,
    ),
  ).toEqual([
    `${ANCHOR} — createHilosConnection constructs no HilosConnection: the frame types of the registries every connection merges go unread — follow the anchor to its new name, or restore it ${DOC}`,
    `${ANCHOR} — parseSignalValue has no switch: the frame types the core parser reads itself go unread — follow the anchor to its new name, or restore it ${DOC}`,
  ])
  expect(
    withTree(
      {
        parseSignal: `export function parseSignalValue(type: string): string {\n  switch (type) {\n    default:\n      return type\n  }\n}\n`,
        createHilosConnection: `export function createHilosConnection(): object {\n  return new HilosConnection({ url: '/ws' })\n}\n`,
      },
      checkTree,
    ),
  ).toEqual([
    `${ANCHOR} — new HilosConnection in createHilosConnection is given no projectSchemas: the frame types of the registries every connection merges go unread — follow the anchor to its new name, or restore it ${DOC}`,
    `${ANCHOR} — the switch of parseSignalValue has no case label: the frame types the core parser reads itself go unread — follow the anchor to its new name, or restore it ${DOC}`,
  ])
})

it('lets a contract recorded in the baseline through and refuses every one nobody recorded', () => {
  const recorded =
    'WIRE-CONTRACT framework/tests/wire-contracts/frame/lamp_dimmed.json'
  const reported: ReportedViolations = {}
  for (const line of checkTree(join(FIXTURES, 'tree'))) {
    const head = REPORT_LINE.exec(line)!
    const key = `${head[1]} ${head[2]}`
    reported[key] = [...(reported[key] ?? []), line]
  }

  expect(
    Baseline.fromText(`${recorded} 1 # HIL-1\n`).reconcile(reported),
  ).toEqual(TREE_REPORT.filter((line) => !line.startsWith(`${recorded}:`)))
})

/**
 * Run the rule over a tree of the two anchor files alone, written for the case.
 *
 * @param sources Text of the parser file and of the factory file.
 * @param sources.parseSignal Text of the core parser file.
 * @param sources.createHilosConnection Text of the connection factory file.
 * @param check The rule over the written tree.
 * @returns What the rule reports.
 */
function withTree(
  sources: { parseSignal: string; createHilosConnection: string },
  check: (root: string) => string[],
): string[] {
  const root = mkdtempSync(join(tmpdir(), 'hilos-wire-contract-'))
  try {
    for (const [path, text] of [
      [
        'framework/frontend/core/src/protocol/parseSignal.ts',
        sources.parseSignal,
      ],
      [
        'framework/frontend/core/src/connection/createHilosConnection.ts',
        sources.createHilosConnection,
      ],
    ]) {
      mkdirSync(dirname(join(root, path)), { recursive: true })
      writeFileSync(join(root, path), text)
    }
    return check(root)
  } finally {
    rmSync(root, { recursive: true, force: true })
  }
}
