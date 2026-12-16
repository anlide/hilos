import {
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { expect, it } from 'vitest'
import { Baseline, type ReportedViolations } from './baseline.js'
import { checkTree, readDeclaredSamples } from './wireContractCoverage.js'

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

it('allows a mixed-direction sample of a frame declared only by the PHP reader', () => {
  withTree(
    {
      parseSignal: `const ACTION_SUCCESS = 'action_success'
export function parseSignalValue(type: string): string {
  switch (type) {
    case ACTION_SUCCESS: return type
    default: return 'unknown'
  }
}
`,
      createHilosConnection: `export function createHilosConnection(): object {
  return new HilosConnection({ projectSchemas: {} })
}
`,
    },
    (root) => {
      writeTreeFile(
        root,
        'framework/backend/FrameReader.php',
        `<?php
class FrameReader {
  const PING = 'ping';
  function onFrame(string $type): void {
    switch ($type) { case self::PING: break; }
  }
}
`,
      )
      writeTreeFile(
        root,
        'framework/tests/wire-contracts/frame/ping.json',
        '{"cases":{"request":{"from":"browser","text":"ping"},"reply":{"from":"server","text":"ping"}}}',
      )
      expect(checkTree(root)).toEqual([])
    },
  )
})

it('requires a sample for a new frame and refreshes the declared addresses after the frame is removed', () => {
  const parser = 'framework/frontend/core/src/protocol/parseSignal.ts'
  const sample = 'framework/tests/wire-contracts/frame/lamp_dimmed.json'
  const acknowledgement =
    'framework/tests/wire-contracts/frame/action_success.json'
  const parserWithFrame = `const ACTION_SUCCESS = 'action_success'
const LAMP_DIMMED = 'lamp_dimmed'
export function parseSignalValue(type: string): string {
  switch (type) {
    case ACTION_SUCCESS: return type
    case LAMP_DIMMED: return type
    default: return 'unknown'
  }
}
`

  withTree(
    {
      parseSignal: parserWithFrame,
      createHilosConnection: `export function createHilosConnection(): object {
  return new HilosConnection({ projectSchemas: {} })
}
`,
    },
    (root) => {
      writeTreeFile(
        root,
        'framework/tests/Unit/LampTest.php',
        `<?php\nread('frame/lamp_dimmed.json');`,
      )
      writeTreeFile(
        root,
        'framework/frontend/core/test/lamp.test.ts',
        `read('frame/lamp_dimmed.json')`,
      )
      expect(checkTree(root)).toEqual([
        `WIRE-CONTRACT ${sample}:1 — frame 'lamp_dimmed' accepted by parseSignalValue at ${parser}:6 is not covered: no sample file ${DOC}`,
      ])
      expect(readDeclaredSamples(root)).toEqual({
        addresses: [acknowledgement, sample],
        findings: [],
      })

      writeTreeFile(
        root,
        sample,
        '{"cases":{"dimmed":{"from":"server","frame":{"type":"lamp_dimmed"}}}}',
      )
      expect(checkTree(root)).toEqual([])

      writeTreeFile(
        root,
        parser,
        parserWithFrame.replace('    case LAMP_DIMMED: return type\n', ''),
      )
      expect(checkTree(root)).toEqual([])
      expect(readDeclaredSamples(root)).toEqual({
        addresses: [acknowledgement],
        findings: [],
      })
    },
  )
})

it('rejects a baseline record and reports every contract finding', () => {
  const record =
    'WIRE-CONTRACT framework/tests/wire-contracts/frame/lamp_dimmed.json 1 # HIL-1'
  const reported: ReportedViolations = {}
  for (const line of checkTree(join(FIXTURES, 'tree'))) {
    const head = REPORT_LINE.exec(line)!
    const key = `${head[1]} ${head[2]}`
    reported[key] = [...(reported[key] ?? []), line]
  }

  expect(Baseline.fromText('').reconcile(reported)).toEqual(TREE_REPORT)
  expect(Baseline.fromText(`${record}\n`).reconcile(reported)).toEqual([
    `baseline line 1 cannot record WIRE-CONTRACT — delete the line: ${record}`,
    ...TREE_REPORT,
  ])
})

const PAGE_UPDATE =
  'framework/tests/wire-contracts/frame/page_update_subscription.json'
const GROUP_UPDATE =
  'framework/tests/wire-contracts/frame/group_update_subscription.json'
const START =
  'demo/chat/tests/wire-contracts/action/superfan_agent_run_start.json'
const STOP =
  'demo/chat/tests/wire-contracts/action/superfan_agent_run_stop.json'
const UNBUILT_REGISTRY =
  'framework/frontend/core/src/routing/hilosUnbuiltPages.ts'
const ENVELOPE = 'framework/tests/wire-contracts/frame/action_success.json'

function unbuiltRegistry(singlePageLayers: string): string {
  return `export const HILOS_UNBUILT_PAGES = {
  [HilosPages.SUPERFANS]: ['vue', 'react', 'angular'],
  [HilosPages.SUPERFAN]: ${singlePageLayers},
}`
}

function missingBrowserProof(sample: string): string {
  const address = sample.split('/wire-contracts/')[1]
  return `WIRE-CONTRACT ${sample}:1 — no browser test names '${address}' ${DOC}`
}

function unconfirmed(path: string, line: number, sample: string): string {
  return `WIRE-CONTRACT ${path}:${line} — cannot tie the name for '${sample}' to an SDK send: put the static name in the send argument or a local string constant in the same module ${DOC}`
}

function withBrowserTree(
  sources: Record<string, string>,
  check: (root: string) => void,
): void {
  withTree(
    {
      parseSignal: `const ACTION_SUCCESS = 'action_success'
export function parseSignalValue(type: string) {
  switch (type) { case ACTION_SUCCESS: return type }
}`,
      createHilosConnection: `import { HilosConnection } from './HilosConnection.js'
import { ActionLifecycle } from './actionLifecycle.js'
export function createHilosConnection() {
  const connection = new HilosConnection({ projectSchemas: {} })
  return { connection, actions: new ActionLifecycle() }
}`,
    },
    (root) => {
      const defaults = {
        [UNBUILT_REGISTRY]: unbuiltRegistry("['vue', 'react', 'angular']"),
        'framework/frontend/core/src/connection/HilosConnection.ts': `export class HilosConnection {
  constructor(options: object) {}
  send(text: string): boolean { return true }
  sendAction(name: string, data: object): boolean { return true }
}`,
        'framework/frontend/core/src/connection/actionLifecycle.ts': `export class ActionLifecycle {
  dispatch(name: string, data: object): void {}
}`,
        'framework/frontend/core/src/base/index.ts': `export { HilosConnection } from '../connection/HilosConnection.js'
export { createHilosConnection } from '../connection/createHilosConnection.js'`,
        'demo/chat/frontend/src/bootstrap/connection.ts': `import { createHilosConnection } from '@hilos/core/base'
export const { connection, actions } = createHilosConnection({})`,
        ...Object.fromEntries(
          [PAGE_UPDATE, GROUP_UPDATE, START, STOP].map((sample) => [
            sample,
            '{}',
          ]),
        ),
      }
      for (const [path, content] of Object.entries({ ...defaults, ...sources }))
        writeTreeFile(root, path, content)
      check(root)
    },
  )
}

const browserCases: Array<{
  title: string
  sources: Record<string, string>
  expected: string[]
}> = [
  {
    title: 'test files comments and runtime names leave the allowance',
    sources: {
      'framework/frontend/e2e/traffic.ts':
        "connection.send(JSON.stringify({ type: 'page_update_subscription' }))",
      'framework/frontend/core/src/connection.test.ts':
        "connection.send(JSON.stringify({ type: 'group_update_subscription' }))",
      'demo/chat/frontend/src/actions.spec.ts':
        "actions.dispatch('superfan_agent_run_start', {})",
      'demo/chat/frontend/src/tests/actions.ts':
        "actions.dispatch('superfan_agent_run_stop', {})",
      'demo/chat/frontend/src/traffic.ts': `/* An upcoming action is 'superfan_agent_run_stop'. */
// connection.send(JSON.stringify({ type: 'page_update_subscription' }))
export function sendAction(name: string) { actions.dispatch(name, {}) }
export function sendFrame(type: string) { connection.send(JSON.stringify({ type, page, params })) }`,
    },
    expected: [],
  },
  {
    title: 'a demo sends the framework page update first',
    sources: {
      'demo/alpha/frontend/src/pageUpdate.ts': `import type { HilosConnection } from '@hilos/core/base'
export function updatePage(connection: HilosConnection, page: string, params: object) {
  connection.send(JSON.stringify({ type: 'page_update_subscription', page, params }))
}`,
    },
    expected: [missingBrowserProof(PAGE_UPDATE)],
  },
  {
    title: 'a demo sends the framework group update first',
    sources: {
      'demo/alpha/frontend/src/groupUpdate.ts': `import type { HilosConnection } from '@hilos/core/base'
export function updateGroup(connection: HilosConnection, group: string, params: object) {
  connection.send(JSON.stringify({ type: 'group_update_subscription', group, params }))
}`,
    },
    expected: [missingBrowserProof(GROUP_UPDATE)],
  },
  {
    title: 'an imported context type identifies the connection property',
    sources: {
      'framework/frontend/core/src/legal/context.ts': `import type { HilosConnection } from '@hilos/core/base'
export interface LegalContext { readonly connection: HilosConnection }`,
      'framework/frontend/core/src/legal/groupUpdate.ts': `import { type LegalContext } from './context.js'
export function update(context: LegalContext, group: string) {
  context.connection.send(JSON.stringify({ type: 'group_update_subscription', group }))
}`,
    },
    expected: [missingBrowserProof(GROUP_UPDATE)],
  },
  {
    title: 'the subscription constructor identifies the connection property',
    sources: {
      'framework/frontend/core/src/subscription/PageSubscription.ts': `export interface PageSubscriptionConnection { send(text: string): boolean }
class PageSubscription {
  constructor(private readonly connection: PageSubscriptionConnection) {}
  update(page: string) {
    this.connection.send(JSON.stringify({ type: 'page_update_subscription', page }))
  }
}`,
    },
    expected: [missingBrowserProof(PAGE_UPDATE)],
  },
  {
    title: 'a nullable connection binding sends when present',
    sources: {
      'framework/frontend/core/src/uploads/hilosUploads.ts': `import type { HilosConnection } from '@hilos/core/base'
let boundConnection: HilosConnection | null = null
export function bindUploads(connection: HilosConnection) { boundConnection = connection }
export function update(group: string) {
  boundConnection?.send(JSON.stringify({ type: 'group_update_subscription', group }))
}`,
    },
    expected: [missingBrowserProof(GROUP_UPDATE)],
  },
  {
    title: 'a separate named type export follows its local import to the SDK',
    sources: {
      'framework/frontend/core/src/connections.ts': `import type { HilosConnection as Connection } from '@hilos/core/base'
export type { Connection as LiveConnection }`,
      'framework/frontend/core/src/update.ts': `import type { LiveConnection } from './connections.js'
export function update(connection: LiveConnection, group: string) {
  connection.send(JSON.stringify({ type: 'group_update_subscription', group }))
}`,
    },
    expected: [missingBrowserProof(GROUP_UPDATE)],
  },
  {
    title: 'another demo dispatches its own same-named action',
    sources: {
      'demo/alpha/frontend/src/superfan.ts': `const START = 'superfan_agent_run_start'
export const start = (data) => actions.dispatch(START, data)`,
    },
    expected: [],
  },
  {
    title:
      'a local string constant names an inline frame on the SDK connection',
    sources: {
      'framework/frontend/core/src/connection/HilosConnection.ts': `export class HilosConnection {
  updateGroup(group: string, params: object) {
    const type: string = 'group_update_subscription'
    return this.send(JSON.stringify({ type, group, params }))
  }
  send(text: string): boolean { return true }
}`,
    },
    expected: [missingBrowserProof(GROUP_UPDATE)],
  },
  {
    title: 'a delayed serialization leaves the name at the frame construction',
    sources: {
      'framework/frontend/core/src/update.ts': `import type { HilosConnection } from '@hilos/core/base'
const PAGE = 'page_update_subscription'
export function update(connection: HilosConnection, page: string, params: object) {
  const frame = { type: PAGE, page, params }
  const text = JSON.stringify(frame)
  connection.send(text)
}`,
    },
    expected: [
      unconfirmed('framework/frontend/core/src/update.ts', 4, PAGE_UPDATE),
    ],
  },
  {
    title: 'an imported name needs to move to the sending module',
    sources: {
      'framework/frontend/core/src/protocol/constants.ts':
        "export const GROUP_UPDATE = 'group_update_subscription'",
      'framework/frontend/core/src/update.ts': `import { GROUP_UPDATE as UPDATE } from './protocol/constants.js'
import type { HilosConnection } from '@hilos/core/base'
export function update(connection: HilosConnection, group: string, params: object) {
  connection.send(JSON.stringify({ type: UPDATE, group, params }))
}`,
    },
    expected: [
      unconfirmed('framework/frontend/core/src/update.ts', 4, GROUP_UPDATE),
    ],
  },
  {
    title:
      'an imported forwarder receives the name next to a named preview expression',
    sources: {
      'framework/frontend/core/src/sendFrame.ts': `import type { HilosConnection } from '@hilos/core/base'
export function sendFrame(connection: HilosConnection, frame: object) {
  connection.send(JSON.stringify(frame))
}`,
      'framework/frontend/core/src/update.ts': `import { sendFrame as sendUpdate } from './sendFrame.js'
import type { HilosConnection } from '@hilos/core/base'
export function update(connection: HilosConnection, preview: { render(frame: object): object }) {
  const render = function sendUpdate(frame: object): { rendered: object } | null {
    return { rendered: preview.render(frame) }
  }
  const GROUP = 'group_update_subscription'
  sendUpdate(connection, { type: GROUP })
}`,
    },
    expected: [
      unconfirmed('framework/frontend/core/src/update.ts', 8, GROUP_UPDATE),
    ],
  },
  {
    title: 'a named function expression can send a fully named frame',
    sources: {
      'framework/frontend/core/src/update.ts': `import type { HilosConnection } from '@hilos/core/base'
export const update = function sendUpdate(connection: HilosConnection, group: string, params: object): { sent: boolean } | null {
  const GROUP = 'group_update_subscription'
  render({ type: GROUP })
  const sent = connection.send(JSON.stringify({ type: GROUP, group, params }))
  return { sent }
}`,
    },
    expected: [
      unconfirmed('framework/frontend/core/src/update.ts', 4, GROUP_UPDATE),
      missingBrowserProof(GROUP_UPDATE),
    ],
  },
  {
    title:
      'a named class expression identifies only the preview inside its body',
    sources: {
      'framework/frontend/core/src/update.ts': `import type { HilosConnection } from '@hilos/core/base'
const Preview = class HilosConnection {
  send(text: string) { render(text) }
  show(target: HilosConnection, group: string, params: object) {
    target.send(JSON.stringify({ type: 'group_update_subscription', group, params }))
  }
}
export function update(connection: HilosConnection, group: string, params: object) {
  connection.send(JSON.stringify({ type: 'group_update_subscription', group, params }))
}`,
    },
    expected: [
      unconfirmed('framework/frontend/core/src/update.ts', 5, GROUP_UPDATE),
      missingBrowserProof(GROUP_UPDATE),
    ],
  },
  {
    title: 'a preview interface shadows the SDK type only in its block',
    sources: {
      'framework/frontend/core/src/update.ts': `import type { HilosConnection } from '@hilos/core/base'
export function update(connection: HilosConnection, preview: { send(text: string): void }) {
  {
    interface HilosConnection { send(text: string): void }
    function render(connection: HilosConnection) {
      connection.send(JSON.stringify({ type: 'page_update_subscription' }))
    }
    render(preview)
    connection.send(JSON.stringify({ type: 'group_update_subscription' }))
  }
}`,
    },
    expected: [
      unconfirmed('framework/frontend/core/src/update.ts', 6, PAGE_UPDATE),
      missingBrowserProof(GROUP_UPDATE),
    ],
  },
  {
    title:
      'a preview type parameter shadows the SDK type only in its own function',
    sources: {
      'framework/frontend/core/src/update.ts': `import type { HilosConnection } from '@hilos/core/base'
interface Preview { send(text: string): void }
function render<HilosConnection extends Preview>(connection: HilosConnection, group: string, params: object) {
  connection.send(JSON.stringify({ type: 'group_update_subscription', group, params }))
}
export function update(connection: HilosConnection, group: string, params: object) {
  connection.send(JSON.stringify({ type: 'group_update_subscription', group, params }))
}`,
    },
    expected: [
      unconfirmed('framework/frontend/core/src/update.ts', 4, GROUP_UPDATE),
      missingBrowserProof(GROUP_UPDATE),
    ],
  },
  {
    title: 'an object key can share the name of a wire constant',
    sources: {
      'framework/frontend/core/src/update.ts': `import type { HilosConnection } from '@hilos/core/base'
const GROUP = 'group_update_subscription'
const labels = { GROUP: 'Group' }
preview.render(GROUP)
export function update(connection: HilosConnection, group: string, params: object) {
  connection.send(JSON.stringify({ type: GROUP, group, params }))
}`,
    },
    expected: [
      unconfirmed('framework/frontend/core/src/update.ts', 4, GROUP_UPDATE),
      missingBrowserProof(GROUP_UPDATE),
    ],
  },
  {
    title: 'a demo connection retains the origin of the SDK factory field',
    sources: {
      'demo/alpha/frontend/src/bootstrap/connection.ts': `import { createHilosConnection } from '@hilos/core/base'
export const { connection, actions } = createHilosConnection({ pageDefinitions })`,
      'demo/alpha/frontend/src/update.ts': `import { connection as live } from './bootstrap/connection.js'
live.send(JSON.stringify({ type: 'group_update_subscription' }))`,
      'demo/beta/frontend/src/bootstrap/connection.ts': `function createHilosConnection() { return { connection: preview } }
export const { connection } = createHilosConnection()`,
      'demo/beta/frontend/src/update.ts': `import { connection } from './bootstrap/connection.js'
connection.send(JSON.stringify({ type: 'page_update_subscription' }))`,
    },
    expected: [
      unconfirmed('demo/beta/frontend/src/update.ts', 2, PAGE_UPDATE),
      missingBrowserProof(GROUP_UPDATE),
    ],
  },
  {
    title: 'production action dispatch before a view opens',
    sources: {
      'demo/chat/frontend/src/superfan.ts': `import { actions } from './bootstrap/connection.js'
const START = 'superfan_agent_run_start'
export const start = (data) => actions.dispatch(START, data)`,
    },
    expected: [missingBrowserProof(START)],
  },
  {
    title: 'production sendAction before a view opens',
    sources: {
      'demo/chat/frontend/src/superfan.ts': `import type { HilosConnection } from '@hilos/core/base'
export const stop = (connection: HilosConnection, data) => connection.sendAction('superfan_agent_run_stop', data)`,
    },
    expected: [missingBrowserProof(STOP)],
  },
  {
    title: 'Chat uses a Superfan name imported from the SDK',
    sources: {
      'framework/frontend/core/src/protocol/actions.ts':
        "export const STOP = 'superfan_agent_run_stop'",
      'demo/chat/frontend/src/superfan.ts': `import { STOP } from '@hilos/core/protocol/actions.js'
import { connection } from './bootstrap/connection.js'
connection.sendAction(STOP, {})`,
      'demo/alpha/frontend/src/actions.ts': `import type { HilosConnection } from '@hilos/core/base'
export const stop = (connection: HilosConnection) => connection.sendAction('superfan_agent_run_stop', {})`,
    },
    expected: [unconfirmed('demo/chat/frontend/src/superfan.ts', 3, STOP)],
  },
  {
    title:
      'Vue sends an action from a live handler and leaves the commented handler alone',
    sources: {
      'demo/chat/frontend/src/superfan.vue': `<template>
  <!--
  <button @click="actions.dispatch('superfan_agent_run_stop', {})">Stop</button>
  -->
  <button v-on:click="actions.dispatch('superfan_agent_run_start', {})">Start</button>
</template>
<script setup lang="ts">
import { actions } from './bootstrap/connection.js'
</script>`,
    },
    expected: [missingBrowserProof(START)],
  },
  {
    title:
      'the same action name in a preview dispatch keeps its source address',
    sources: {
      'demo/chat/frontend/src/superfan.vue': `<template><button @click="actions.dispatch('superfan_agent_run_stop', {})">Preview</button></template>
<script setup lang="ts">
const actions = { dispatch(name: string, data: object) { render(name, data) } }
</script>`,
    },
    expected: [unconfirmed('demo/chat/frontend/src/superfan.vue', 1, STOP)],
  },
  {
    title: 'Vue script and setup bind actions in their own scopes',
    sources: {
      'demo/chat/frontend/src/Superfan.vue': `<script lang="ts">
import { actions as sdkActions } from './bootstrap/connection.js'
const actions = sdkActions
export function start() {
  actions.dispatch('superfan_agent_run_start', {})
}
</script>
<script setup lang="ts">
const actions = { dispatch(name: string, data: object) {} }
</script>
<template>
  <button @click="actions.dispatch('superfan_agent_run_stop', {})">Preview</button>
</template>`,
    },
    expected: [
      unconfirmed('demo/chat/frontend/src/Superfan.vue', 12, STOP),
      missingBrowserProof(START),
    ],
  },
  {
    title: 'Vue template sees the preview returned from ordinary setup',
    sources: {
      'demo/chat/frontend/src/OptionsPanel.vue': `<script lang="ts">
import { actions } from './bootstrap/connection.js'
export function start() {
  actions.dispatch('superfan_agent_run_start', {})
}
export default {
  setup() {
    const preview = { dispatch(name: string, data: object) { return { name, data } } }
    return { actions: preview }
  },
}
</script>
<template>
  <button @click="actions.dispatch('superfan_agent_run_stop', {})">Preview</button>
</template>`,
    },
    expected: [
      unconfirmed('demo/chat/frontend/src/OptionsPanel.vue', 14, STOP),
      missingBrowserProof(START),
    ],
  },
  {
    title: 'Vue template sees the preview returned from async setup',
    sources: {
      'demo/chat/frontend/src/AsyncOptionsPreview.vue': `<script lang="ts">
import { actions } from './bootstrap/connection.js'
export default {
  async setup() {
    const preview = { dispatch(name: string, data: object) { return { name, data } } }
    return { actions: preview }
  },
}
</script>
<template>
  <button @click="actions.dispatch('superfan_agent_run_stop', {})">Preview</button>
</template>`,
      'demo/chat/frontend/src/asyncOptionsPreview.test.ts':
        "read('action/superfan_agent_run_stop.json')",
    },
    expected: [
      unconfirmed('demo/chat/frontend/src/AsyncOptionsPreview.vue', 11, STOP),
    ],
  },
  {
    title: 'Vue script setup generic shadows the imported SDK type',
    sources: {
      'demo/chat/frontend/src/GenericPreview.vue': `<script lang="ts">
import type { HilosConnection } from '@hilos/core/base'
export type LiveConnection = HilosConnection
</script>
<script setup lang="ts" generic="HilosConnection extends { send(text: string): void }">
const props = defineProps<{ connection: HilosConnection; page: string }>()
function update(connection: HilosConnection, page: string) {
  connection.send(JSON.stringify({ type: 'page_update_subscription', page, params: {} }))
}
</script>
<template><button @click="update(props.connection, props.page)">Preview</button></template>`,
    },
    expected: [
      unconfirmed('demo/chat/frontend/src/GenericPreview.vue', 8, PAGE_UPDATE),
    ],
  },
  {
    title: 'an encoded newline in a live Vue event keeps the physical line',
    sources: {
      'demo/chat/frontend/src/EncodedPreview.vue': `<script setup lang="ts">
const actions = { dispatch(name: string, data: object) { return { name, data } } }
function prepare() { return 'preview' }
</script>
<template>
  <button @click="prepare();&#10;actions.dispatch('superfan_agent_run_stop', {})">Preview</button>
</template>`,
    },
    expected: [
      unconfirmed('demo/chat/frontend/src/EncodedPreview.vue', 6, STOP),
    ],
  },
  {
    title:
      'physical Vue lines survive an event newline and multiline setup import',
    sources: {
      'demo/chat/frontend/src/PhysicalPreview.vue': `<script setup lang="ts">
import {
  actions as sdkActions,
} from './bootstrap/connection.js'
const actions = { dispatch(name: string, data: object) { return { name, data } } }
function prepare() { return { sdkActions } }
actions.dispatch('superfan_agent_run_stop', {})
</script>
<template>
  <button @click="prepare();&#10;
    actions.dispatch('superfan_agent_run_stop', {})">Preview</button>
</template>`,
    },
    expected: [
      unconfirmed('demo/chat/frontend/src/PhysicalPreview.vue', 7, STOP),
      unconfirmed('demo/chat/frontend/src/PhysicalPreview.vue', 11, STOP),
    ],
  },
  {
    title: 'SDK view opens',
    sources: {
      [UNBUILT_REGISTRY]: unbuiltRegistry("['react', 'angular']"),
    },
    expected: [missingBrowserProof(START), missingBrowserProof(STOP)],
  },
  {
    title: 'Chat mounts its own view',
    sources: {
      'demo/chat/frontend/src/App.vue': `<script setup lang="ts">
const pages: Record<string, PageView<Component>> = {
  ...hilosAdminViews(),
  [HilosPages.SUPERFAN]: lazyPage(() => import('./Superfan.vue')),
}
</script>
<template><HilosView :pages="pages" /></template>`,
    },
    expected: [missingBrowserProof(START), missingBrowserProof(STOP)],
  },
  {
    title: 'Chat supplies its own project views',
    sources: {
      'demo/chat/frontend/src/bootstrap/main.ts': `const projectViews = [HilosPages.SUPERFANS]
bootHilos({ viewLayer: 'vue', projectViews })`,
    },
    expected: [missingBrowserProof(START), missingBrowserProof(STOP)],
  },
  {
    title: 'Chat spreads a named page map and passes its keys as project views',
    sources: {
      'demo/chat/frontend/src/superfanViews.ts': `export const superfanViews = {
  [HilosPages.SUPERFAN]: lazyPage(() => import('./Superfan.vue')),
}`,
      'demo/chat/frontend/src/App.vue': `<script setup lang="ts">
import { superfanViews } from './superfanViews.js'
const pages = { ...hilosAdminViews(), ...superfanViews }
</script>
<template><HilosView :pages="pages" /></template>`,
      'demo/chat/frontend/src/bootstrap/main.ts': `import { superfanViews } from '../superfanViews.js'
const projectViews = Object.keys(superfanViews)
bootHilos({ viewLayer: 'vue', projectViews })`,
    },
    expected: [missingBrowserProof(START), missingBrowserProof(STOP)],
  },
  {
    title: 'Chat spreads a page map into the mounted pages',
    sources: {
      'demo/chat/frontend/src/App.vue': `<script setup lang="ts">
const superfanViews = { [HilosPages.SUPERFAN]: lazyPage(() => import('./Superfan.vue')) }
const pages = { ...hilosAdminViews(), ...superfanViews }
</script>
<template><HilosView :pages="pages" /></template>`,
    },
    expected: [missingBrowserProof(START), missingBrowserProof(STOP)],
  },
  {
    title: 'Chat supplies a page map through Object.keys',
    sources: {
      'demo/chat/frontend/src/bootstrap/main.ts': `const superfanViews = { [HilosPages.SUPERFANS]: lazyPage(() => import('./Superfans.vue')) }
const projectViews = Object.keys(superfanViews)
bootHilos({ viewLayer: 'vue', projectViews })`,
    },
    expected: [missingBrowserProof(START), missingBrowserProof(STOP)],
  },
  {
    title: 'Chat reads Object.keys through a shorthand projectViews property',
    sources: {
      'demo/chat/frontend/src/bootstrap/main.ts': `const pages = { [HilosPages.SUPERFANS]: lazyPage(() => import('./Superfans.vue')) }
const projectViews = Object.keys(pages)
const overrides = { projectViews }
bootHilos({ viewLayer: 'vue', projectViews: overrides.projectViews })`,
    },
    expected: [missingBrowserProof(START), missingBrowserProof(STOP)],
  },
  {
    title: 'browser test satisfies the restored requirement',
    sources: {
      'demo/chat/frontend/src/superfan.ts':
        "import { connection } from './bootstrap/connection.js'\nconnection.sendAction('superfan_agent_run_stop', {})",
      'demo/chat/frontend/src/superfan.test.ts':
        "read('action/superfan_agent_run_stop.json')",
    },
    expected: [],
  },
  {
    title: 'CSS text leaves the live Vue handler visible',
    sources: {
      'demo/chat/frontend/src/superfan.vue': `<style scoped>
.note::before { content: "<!--"; }
</style>
<template>
  <button class="note" @click="actions.dispatch('superfan_agent_run_stop', {})">Stop</button>
  <!-- <button @click="actions.dispatch('superfan_agent_run_start', {})">Start</button> -->
</template>
<script setup lang="ts">
import { actions } from './bootstrap/connection.js'
</script>`,
    },
    expected: [missingBrowserProof(STOP)],
  },
  {
    title: 'a named SDK re-export supplies the static action name',
    sources: {
      'framework/frontend/core/src/protocol/actions.ts':
        "export const STOP = 'superfan_agent_run_stop'",
      'framework/frontend/core/src/base/index.ts': `export { STOP } from '../protocol/actions.js'
export { HilosConnection } from '../connection/HilosConnection.js'
export { createHilosConnection } from '../connection/createHilosConnection.js'`,
      'demo/chat/frontend/src/superfan.ts': `import { STOP } from '@hilos/core/base'
import { connection } from './bootstrap/connection.js'
connection.sendAction(STOP, {})`,
    },
    expected: [unconfirmed('demo/chat/frontend/src/superfan.ts', 3, STOP)],
  },
  {
    title: 'a class type parameter survives a type literal in extends',
    sources: {
      'framework/frontend/core/src/update.ts': `import type { HilosConnection } from '@hilos/core/base'
interface Preview { send(text: string): void }
class Base<T> {}
class Panel<HilosConnection extends Preview> extends Base<{ label: string }> {
  render(connection: HilosConnection, group: string, params: object) {
    connection.send(JSON.stringify({ type: 'group_update_subscription', group, params }))
  }
}
new Panel<Preview>().render({ send: renderPreview }, group, params)`,
    },
    expected: [
      unconfirmed('framework/frontend/core/src/update.ts', 6, GROUP_UPDATE),
    ],
  },
  {
    title: 'an object method name does not read a string constant',
    sources: {
      'framework/frontend/core/src/update.ts': `import type { HilosConnection } from '@hilos/core/base'
const GROUP = 'group_update_subscription'
const labels = { GROUP() { return 'Group' } }
export function update(connection: HilosConnection, group: string, params: object) {
  connection.send(JSON.stringify({ type: GROUP, group, params }))
}`,
      'framework/frontend/core/test/update.test.ts':
        "read('frame/group_update_subscription.json')",
    },
    expected: [],
  },
  {
    title: 'a shorthand preview reads the name even when an SDK send has proof',
    sources: {
      'framework/frontend/core/src/update.ts': `import type { HilosConnection } from '@hilos/core/base'
const GROUP = 'group_update_subscription'
preview.render({ GROUP })
export function update(connection: HilosConnection, group: string, params: object) {
  connection.send(JSON.stringify({ type: GROUP, group, params }))
}`,
      'framework/frontend/core/test/update.test.ts':
        "read('frame/group_update_subscription.json')",
    },
    expected: [
      unconfirmed('framework/frontend/core/src/update.ts', 3, GROUP_UPDATE),
    ],
  },
  {
    title: 'the SDK socket can send the update frame directly',
    sources: {
      'framework/frontend/core/src/connection/HilosConnection.ts': `export class HilosConnection {
  private socket: { send(text: string): void } | null = null
  update(page: string) {
    this.socket?.send(JSON.stringify({ type: 'page_update_subscription', page }))
  }
}`,
      'demo/alpha/frontend/src/update.test.ts':
        "read('frame/page_update_subscription.json')",
    },
    expected: [missingBrowserProof(PAGE_UPDATE)],
  },
  {
    title: 'a JSX handler uses a connection imported through JavaScript',
    sources: {
      'demo/chat/frontend/src/live.js':
        "export { actions as lifecycle } from './bootstrap/connection.js'",
      'demo/chat/frontend/src/superfan.jsx': `import { lifecycle } from './live.js'
export const Start = () => <button onClick={() => lifecycle.dispatch('superfan_agent_run_start', {})}>Start</button>`,
    },
    expected: [missingBrowserProof(START)],
  },
  {
    title: 'an imported default string needs to move to the action send',
    sources: {
      'framework/frontend/core/src/protocol/stop.ts':
        "export default 'superfan_agent_run_stop'",
      'demo/chat/frontend/src/superfan.ts': `import stop from '@hilos/core/protocol/stop.js'
import { connection } from './bootstrap/connection.js'
connection.sendAction(stop, {})`,
    },
    expected: [unconfirmed('demo/chat/frontend/src/superfan.ts', 3, STOP)],
  },
  {
    title: 'Vue setup cannot make an imported name local by publishing it',
    sources: {
      'framework/frontend/core/src/protocol/stop.ts':
        "export const STOP = 'superfan_agent_run_stop'",
      'demo/chat/frontend/src/OptionsImportedStop.vue': `<script lang="ts">
import { STOP } from '@hilos/core/protocol/stop.js'
import { actions } from './bootstrap/connection.js'
export default {
  setup() { return { actions, stop: STOP } },
}
</script>
<template>
  <button @click="actions.dispatch(stop, {})">Stop</button>
</template>`,
    },
    expected: [
      unconfirmed('demo/chat/frontend/src/OptionsImportedStop.vue', 5, STOP),
      unconfirmed('demo/chat/frontend/src/OptionsImportedStop.vue', 9, STOP),
    ],
  },
  {
    title: 'Vue assignment replaces the name published by ordinary setup',
    sources: {
      'demo/chat/frontend/src/OptionsSwitch.vue': `<script lang="ts">
import { actions } from './bootstrap/connection.js'
const STOP = 'superfan_agent_run_stop'
export default {
  setup() { return { actions, actionName: STOP } },
}
</script>
<template>
  <button @click="actionName = 'superfan_agent_run_start';
    actions.dispatch(actionName, {})">Start</button>
</template>`,
    },
    expected: [
      unconfirmed('demo/chat/frontend/src/OptionsSwitch.vue', 5, STOP),
      unconfirmed('demo/chat/frontend/src/OptionsSwitch.vue', 9, START),
    ],
  },
  {
    title: 'Chat supplies a built view through hilosUnbuiltPages',
    sources: {
      'demo/chat/frontend/src/bootstrap/main.ts': `import { hilosUnbuiltPages as unbuilt } from '@hilos/core/routing/hilosUnbuiltPages.js'
unbuilt('vue', ['hilos_superfan'])`,
      [UNBUILT_REGISTRY]: `${unbuiltRegistry("['vue', 'react', 'angular']")}
export function hilosUnbuiltPages(layer, projectViews) { return new Set() }`,
    },
    expected: [missingBrowserProof(START), missingBrowserProof(STOP)],
  },
]

function expectBrowserReport(root: string, expected: string[]): void {
  expect(checkTree(root)).toEqual(expected)
  expect(readDeclaredSamples(root)).toEqual({
    addresses: [ENVELOPE],
    findings: [],
  })
}

it.each(browserCases)('$title', ({ sources, expected }) => {
  withBrowserTree(sources, (root) => expectBrowserReport(root, expected))
})

it('keeps the origin of a Vue constant published by ordinary setup', () => {
  const component = 'demo/chat/frontend/src/OptionsStop.vue'
  withBrowserTree(
    {
      [component]: `<script lang="ts">
import { actions } from './bootstrap/connection.js'
const STOP = 'superfan_agent_run_stop'
export default {
  setup() { return { actions, STOP } },
}
</script>
<template>
  <button @click="actions.dispatch(STOP, {})">Stop</button>
  <button @click="let STOP = $event.type; STOP = STOP.trim(); console.log(STOP)">Preview</button>
</template>`,
    },
    (root) => {
      const returnUse = unconfirmed(component, 5, STOP)
      expectBrowserReport(root, [returnUse, missingBrowserProof(STOP)])
      writeTreeFile(
        root,
        'demo/chat/frontend/src/optionsStop.test.ts',
        "read('action/superfan_agent_run_stop.json')",
      )
      expectBrowserReport(root, [returnUse])
    },
  )
})

it('reads SDK actions from the resolved result of async Vue setup', () => {
  const component = 'demo/chat/frontend/src/AsyncOptionsStop.vue'
  withBrowserTree(
    {
      [component]: `<script lang="ts">
import { actions } from './bootstrap/connection.js'
export default {
  async setup() { return { actions } },
}
</script>
<template>
  <button @click="actions.dispatch('superfan_agent_run_stop', {})">Stop</button>
</template>`,
    },
    (root) => {
      expectBrowserReport(root, [missingBrowserProof(STOP)])
      writeTreeFile(
        root,
        'demo/chat/frontend/src/asyncOptionsStop.test.ts',
        "read('action/superfan_agent_run_stop.json')",
      )
      expectBrowserReport(root, [])
    },
  )
})

const connectionContext = `import type { HilosConnection } from '@hilos/core/base'
export interface ConnectionContext { readonly connection: HilosConnection }`

it.each([
  ['ordinary script', `<script lang="ts">\n${connectionContext}\n</script>`],
  [
    'setup interface',
    `<script setup lang="ts">\n${connectionContext}\n</script>`,
  ],
  [
    'setup type alias',
    `<script setup lang="ts">
import type { HilosConnection } from '@hilos/core/base'
export type ConnectionContext = { readonly connection: HilosConnection }
</script>`,
  ],
  [
    'setup named type export',
    `<script setup lang="ts">
import type { ConnectionContext } from './connectionContext.js'
export type { ConnectionContext }
</script>`,
  ],
  [
    'setup type re-export',
    `<script setup lang="ts">
export type { ConnectionContext } from './connectionContext.js'
</script>`,
  ],
])('resolves an SDK field through a Vue %s', (_form, component) => {
  const update = 'demo/alpha/frontend/src/pageUpdate.ts'
  const send = `export function update(context: ConnectionContext, page: string, params: object) {
  context.connection.send(JSON.stringify({ type: 'page_update_subscription', page, params }))
}`
  withBrowserTree(
    {
      'demo/alpha/frontend/src/ConnectionContext.vue': component,
      'demo/alpha/frontend/src/connectionContext.ts': connectionContext,
      [update]: `import type { ConnectionContext } from './ConnectionContext.vue'

${send}`,
    },
    (root) => {
      expectBrowserReport(root, [missingBrowserProof(PAGE_UPDATE)])
      writeTreeFile(
        root,
        'framework/frontend/core/test/pageUpdate.test.ts',
        "read('frame/page_update_subscription.json')",
      )
      expectBrowserReport(root, [])
      writeTreeFile(
        root,
        update,
        `interface ConnectionContext { connection: { send(text: string): void } }
${send}`,
      )
      expectBrowserReport(root, [unconfirmed(update, 3, PAGE_UPDATE)])
    },
  )
})

it('resolves a published core context type to its source barrel', () => {
  const update = 'demo/alpha/frontend/src/pageUpdate.ts'
  const send = `export function update(context: HilosChangeLogContext, page: string, params: object) {
  context.connection.send(JSON.stringify({ type: 'page_update_subscription', page, params }))
}`
  withBrowserTree(
    {
      'framework/frontend/core/package.json': readFileSync(
        new URL('../core/package.json', import.meta.url),
        'utf8',
      ),
      'framework/frontend/core/src/admin/changeLog/index.ts':
        "export type { HilosChangeLogContext } from './hilosChangeLog.js'",
      'framework/frontend/core/src/admin/changeLog/hilosChangeLog.ts': `import type { HilosConnection } from '../../connection/HilosConnection.js'
export interface HilosChangeLogContext { connection: HilosConnection }`,
      [update]: `import type { HilosChangeLogContext } from '@hilos/core/admin/change-log'
${send}`,
    },
    (root) => {
      expect(checkTree(root)).toEqual([missingBrowserProof(PAGE_UPDATE)])
      expect(readDeclaredSamples(root)).toEqual({
        addresses: [ENVELOPE],
        findings: [],
      })

      writeTreeFile(
        root,
        'framework/frontend/core/test/pageUpdate.test.ts',
        "read('frame/page_update_subscription.json')",
      )
      expect(checkTree(root)).toEqual([])

      writeTreeFile(
        root,
        update,
        `interface HilosChangeLogContext { connection: { send(text: string): void } }
${send}`,
      )
      expect(checkTree(root)).toEqual([unconfirmed(update, 3, PAGE_UPDATE)])
      expect(readDeclaredSamples(root)).toEqual({
        addresses: [ENVELOPE],
        findings: [],
      })
    },
  )
})

it('reports a syntax error in a source even when it yields no readable sender', () => {
  const path = 'demo/chat/frontend/src/Broken.vue'
  withBrowserTree(
    {
      [path]: `<script setup lang="ts">
const name =
</script>`,
    },
    (root) => {
      expect(checkTree(root)).toEqual([
        `WIRE-CONTRACT ${path}:3 — cannot parse browser source: Expression expected. ${DOC}`,
      ])
      expect(readDeclaredSamples(root)).toEqual({
        addresses: [ENVELOPE],
        findings: [],
      })
    },
  )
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
function withTree<T>(
  sources: { parseSignal: string; createHilosConnection: string },
  check: (root: string) => T,
): T {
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
      writeTreeFile(root, path, text)
    }
    return check(root)
  } finally {
    rmSync(root, { recursive: true, force: true })
  }
}

function writeTreeFile(root: string, path: string, text: string): void {
  const file = join(root, path)
  mkdirSync(dirname(file), { recursive: true })
  writeFileSync(file, text)
}
