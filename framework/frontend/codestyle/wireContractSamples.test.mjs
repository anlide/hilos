import {
  copyFileSync,
  mkdirSync,
  mkdtempSync,
  rmSync,
  writeFileSync,
} from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { URL } from 'node:url'
import { expect, it } from 'vitest'
import { checkSampleAddresses } from '../../../scripts/check-wire-contract-samples.mjs'

const PING = 'framework/tests/wire-contracts/frame/ping.json'
const BINARY = 'framework/tests/wire-contracts/frame/frame_binary.json'
const ACKNOWLEDGEMENT =
  'framework/tests/wire-contracts/frame/action_success.json'
const PHP_FIXTURE = new URL(
  '../../tests/CodeStyle/Fixtures/WireContractTree/',
  import.meta.url,
)
const BROWSER_FIXTURE = new URL(
  'fixtures/wireContractCoverage/tree/',
  import.meta.url,
)

it('keeps a mixed-direction sample with a declaration from either reader', () => {
  withSampleTree((root) => {
    writeSample(
      root,
      PING,
      '{"cases":{"request":{"from":"browser","text":"ping"},"reply":{"from":"server","text":"ping"}}}',
    )

    expect(
      checkSampleAddresses(root, [BINARY, PING], [ACKNOWLEDGEMENT]),
    ).toEqual([])
    expect(
      checkSampleAddresses(root, [BINARY], [ACKNOWLEDGEMENT, PING]),
    ).toEqual([])
    expect(
      checkSampleAddresses(root, [BINARY, PING], [ACKNOWLEDGEMENT, PING]),
    ).toEqual([])
    expect(checkSampleAddresses(root, [BINARY], [ACKNOWLEDGEMENT])).toEqual([
      orphan(PING),
    ])
  })
})

it('matches owner and kind at product addresses, including owners with no declarations', () => {
  withSampleTree((root) => {
    const fixtures = [
      [PHP_FIXTURE, 'demo/empty/tests/wire-contracts/action/alpha_post.json'],
      [
        BROWSER_FIXTURE,
        'demo/empty/tests/wire-contracts/frame/garden_watered.json',
      ],
      [PHP_FIXTURE, 'framework/tests/wire-contracts/action/orphan.json'],
      [PHP_FIXTURE, 'framework/tests/wire-contracts/frame/covered.json'],
      [
        BROWSER_FIXTURE,
        'framework/tests/wire-contracts/frame/garden_weeded.json',
      ],
      [
        BROWSER_FIXTURE,
        'framework/tests/wire-contracts/frame/lamp_retired.json',
      ],
    ]
    for (const [fixture, address] of fixtures) {
      const file = join(root, address)
      mkdirSync(dirname(file), { recursive: true })
      copyFileSync(new URL(address, fixture), file)
    }
    writeSample(
      root,
      'demo/garden/tests/wire-contracts/frame/garden_weeded.json',
    )
    writeSample(
      root,
      'demo/orchard/tests/wire-contracts/frame/garden_weeded.json',
    )
    writeSample(root, 'framework/tests/fixtures/tree/' + PING)

    expect(
      checkSampleAddresses(
        root,
        [
          'demo/alpha/tests/wire-contracts/action/alpha_post.json',
          'framework/tests/wire-contracts/action/covered.json',
        ],
        [
          'demo/garden/tests/wire-contracts/frame/garden_watered.json',
          'demo/garden/tests/wire-contracts/frame/garden_weeded.json',
          'demo/orchard/tests/wire-contracts/frame/garden_weeded.json',
        ],
      ),
    ).toEqual(fixtures.map(([, address]) => orphan(address)))
  })
})

it('requires a valid result from each reader even when there are no samples', () => {
  withSampleTree((root) => {
    expect(() =>
      checkSampleAddresses(root, undefined, [ACKNOWLEDGEMENT]),
    ).toThrow('PHP reader returned no valid sample address list')
    expect(() => checkSampleAddresses(root, [BINARY], [])).toThrow(
      'TypeScript reader returned no valid sample address list',
    )
    expect(() =>
      checkSampleAddresses(root, [BINARY], ['action_success']),
    ).toThrow('TypeScript reader returned no valid sample address list')
  })
})

function orphan(address) {
  return `WIRE-CONTRACT ${address}:1 — sample has no live wire declaration at this address (see docs/agents/testing/wire-contracts.md)`
}

function writeSample(root, address, contents = '{}') {
  const file = join(root, address)
  mkdirSync(dirname(file), { recursive: true })
  writeFileSync(file, contents)
}

function withSampleTree(check) {
  const root = mkdtempSync(join(tmpdir(), 'hilos-wire-sample-addresses-'))
  try {
    check(root)
  } finally {
    rmSync(root, { recursive: true, force: true })
  }
}
