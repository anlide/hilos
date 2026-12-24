// The ceiling rule of the code-style guard on synthetic host readings: what an
// unloaded, a blind, a loaded and a starved host do to the number written in
// the guard's file, and which reading of a run decides. The host is never read
// here — the rule takes its readings as an argument, and a run takes its reader.
import { afterEach, expect, it, vi } from 'vitest'

import {
  describeGuardRun,
  GUARD_CEILING_MAX_SCALE,
  GuardCeilingRun,
  guardCeilingUnder,
  type HostPressure,
} from './guardCeiling.js'

/** The number in the guard's file, as the ceiling of an unloaded box. */
const BASE_MS = 720_000

/** Memory to spare, so only the load decides. */
const ROOMY_GIB = 8

/**
 * @param loadPerCpu One-minute load average per CPU
 * @returns Readings of a host under that load with memory to spare
 */
function loaded(loadPerCpu: number): HostPressure {
  return { loadPerCpu, availableGib: ROOMY_GIB }
}

/**
 * @param loads Load per CPU of every reading, in the order the host is read
 * @returns A reader that hands them out one by one and counts its calls
 */
function readerOf(loads: number[]): {
  read: () => HostPressure
  reads: () => number
} {
  let calls = 0

  return {
    read: () => loaded(loads[calls++]),
    reads: () => calls,
  }
}

afterEach(() => {
  vi.unstubAllEnvs()
})

it('leaves the number alone on an unloaded box', () => {
  expect(guardCeilingUnder(BASE_MS, loaded(0.75))).toMatchObject({
    ceilingMs: 720_000,
    scale: 1,
  })
})

it('leaves the number alone on a host it cannot measure', () => {
  const blind = { loadPerCpu: null, availableGib: null }

  expect(guardCeilingUnder(BASE_MS, blind)).toMatchObject({
    ceilingMs: 720_000,
    scale: 1,
  })
})

it('raises the ceiling by the load above the threshold', () => {
  expect(guardCeilingUnder(BASE_MS, loaded(1.75)).ceilingMs).toBe(1_440_000)
  expect(guardCeilingUnder(BASE_MS, loaded(2.25)).ceilingMs).toBe(1_800_000)
})

it('hands out whole milliseconds where the product is not whole', () => {
  // 720000 * 2.2 is 1584000.0000000002 in floating point.
  expect(guardCeilingUnder(BASE_MS, loaded(1.95)).ceilingMs).toBe(1_584_000)
})

it('never jumps between neighboring load readings', () => {
  // The factor is rounded to hundredths, so a hundredth of a core of load may
  // move the ceiling by a hundredth of the number and by no more.
  const jumps: string[] = []
  for (let hundredths = 50; hundredths < 450; hundredths++) {
    const below = guardCeilingUnder(BASE_MS, loaded(hundredths / 100))
    const above = guardCeilingUnder(BASE_MS, loaded((hundredths + 1) / 100))
    const step = above.ceilingMs - below.ceilingMs
    if (step > 7_200) jumps.push(`${below.loadPerCpu}: +${step} ms`)
  }

  expect(jumps).toEqual([])
})

it('never lowers the ceiling as the load grows', () => {
  const drops: string[] = []
  for (let hundredths = 0; hundredths < 800; hundredths++) {
    const below = guardCeilingUnder(BASE_MS, loaded(hundredths / 100))
    const above = guardCeilingUnder(BASE_MS, loaded((hundredths + 1) / 100))
    if (above.ceilingMs < below.ceilingMs) drops.push(`${above.loadPerCpu}`)
  }

  expect(drops).toEqual([])
})

it('stops growing at the limit, however starved the host', () => {
  const runaway = { loadPerCpu: 400, availableGib: 0.1 }

  const { ceilingMs, scale } = guardCeilingUnder(BASE_MS, runaway)

  expect(ceilingMs).toBe(2_880_000)
  expect(scale).toBe(GUARD_CEILING_MAX_SCALE)
})

it('raises the ceiling on a box short on memory whatever its load', () => {
  const swapping = { loadPerCpu: 0.2, availableGib: 1.5 }

  expect(guardCeilingUnder(BASE_MS, swapping)).toMatchObject({
    ceilingMs: 1_440_000,
    reason: '1.5 GiB available',
  })
})

it('keeps growing when the e2e factor is pinned by hand', () => {
  vi.stubEnv('HILOS_E2E_TIMEOUT_SCALE', '1')

  expect(guardCeilingUnder(BASE_MS, loaded(2.25)).scale).toBe(2.5)
})

it('carries what a log line and a failure message are built from', () => {
  expect(
    guardCeilingUnder(BASE_MS, { loadPerCpu: 2.25, availableGib: 17.4 }),
  ).toEqual({
    ceilingMs: 1_800_000,
    baseMs: 720_000,
    scale: 2.5,
    reason: 'load per cpu 2.25',
    loadPerCpu: 2.25,
    availableGib: 17.4,
  })
})

it('puts the ceiling, its origin, the readings and the time in one line', () => {
  const ceiling = guardCeilingUnder(BASE_MS, {
    loadPerCpu: 2.254,
    availableGib: 17.396,
  })

  expect(describeGuardRun(ceiling, 352_345.6789)).toBe(
    '1800000 ms (720000 ms x 2.5, load per cpu 2.25; ' +
      'load/cpu 2.25, 17.4 GiB available), guard took 352345.679 ms',
  )
})

it('says unknown for a reading the host did not report', () => {
  const blind = { loadPerCpu: null, availableGib: null }

  expect(describeGuardRun(guardCeilingUnder(BASE_MS, blind), 200_000)).toBe(
    '720000 ms (720000 ms x 1, host is not contended; ' +
      'load/cpu unknown, unknown GiB available), guard took 200000.000 ms',
  )
})

it('takes its first reading as the run starts', () => {
  const host = readerOf([3])

  const run = new GuardCeilingRun(BASE_MS, host.read)

  expect(host.reads()).toBe(1)
  expect(run.reached).toMatchObject({ scale: 3.25, loadPerCpu: 3 })
})

it('keeps the highest reading of the run, not the first or the last', () => {
  const host = readerOf([1, 3, 2])
  const run = new GuardCeilingRun(BASE_MS, host.read)

  run.sample()
  run.sample()

  expect(host.reads()).toBe(3)
  expect(run.reached).toMatchObject({
    ceilingMs: 2_340_000,
    scale: 3.25,
    reason: 'load per cpu 3',
    loadPerCpu: 3,
  })
})
