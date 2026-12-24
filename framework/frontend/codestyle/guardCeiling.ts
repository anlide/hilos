// The time ceiling of the code-style guard, tied to what the host is under: a
// busy box makes the guard slower, and its ceiling grows with the load instead
// of turning a clean scan red.
//
// The number written in the guard's file stays the ceiling of an unloaded box.
// Under load it is multiplied by the factor the Playwright timeouts are
// stretched by (scripts/timeout-scale.mjs), taken by import rather than copied:
// one plus the load per CPU above three quarters of a core, with that module's
// floor for a box short on memory. The factor is never pinned by hand here —
// the override variable of the e2e suites is not read, since a factor pinned
// at one would bring the false red back.
//
// The rule is pure and takes the host readings as an argument; only
// GuardCeilingRun reads the host, through readHostPressure.
//
// Replayed on the 76 full runs 3881 to 4067 of the test box (16 to 23 December
// 2026), reading at the start of the guard and after every rule: the guard ran
// 167 to 602 seconds, its ceiling was 1,678 to 2,880 seconds, and the ceiling
// stood 4.8 to 11 times above the time the guard took, 8.6 at the median. The
// guard took 82 to 147 seconds per unit of load per CPU, 100 at the median, so
// at one unit of load the number in the file stands about seven times above
// it: the rule keeps under load the room the number gives without it. In 66 of
// those runs a reading after the start gave a higher factor than the reading
// at the start, which is why one reading before the scan is not enough.

import {
  deriveTimeoutScale,
  readHostPressure,
} from '../scripts/timeout-scale.mjs'

/** What the host reports about itself; a field it cannot report is null. */
export type HostPressure = ReturnType<typeof readHostPressure>

/**
 * The most the number in the guard's file is ever multiplied by, and so what
 * the guard multiplies its vitest timeout by.
 *
 * It equals the cap the e2e factor carries inside its own module, which stays
 * private there; the limit of the guard is this constant. A lower one would
 * stop following the load on the test box: in the replay named above 21 runs
 * of 76 reached 4, 69 would have reached 3 and every one would have reached 2,
 * which is a fixed raise of the number under another name.
 */
export const GUARD_CEILING_MAX_SCALE = 4

/**
 * A ceiling the rule handed out, with everything a log line or a failure
 * message says about it, so neither has to read the host again.
 */
export interface GuardCeiling {
  /** The ceiling under these readings, in whole milliseconds. */
  ceilingMs: number
  /** The ceiling of an unloaded box: the number written in the guard's file. */
  baseMs: number
  /** What the base was multiplied by, from 1 to GUARD_CEILING_MAX_SCALE. */
  scale: number
  /** What decided the multiplier, in the words of the e2e factor. */
  reason: string
  /** One-minute load average per CPU, or null when the host reports none. */
  loadPerCpu: number | null
  /** Available memory in GiB, or null when the host does not report it. */
  availableGib: number | null
}

/**
 * The rule itself: the ceiling of the guard under the given host readings.
 *
 * @param baseMs Ceiling of an unloaded box, in milliseconds
 * @param pressure Host readings, in the shape readHostPressure returns
 * @returns The ceiling with its multiplier, the reason and the readings
 */
export function guardCeilingUnder(
  baseMs: number,
  pressure: HostPressure,
): GuardCeiling {
  const { loadPerCpu, availableGib } = pressure
  const { factor, reason } = deriveTimeoutScale({
    override: undefined,
    loadPerCpu,
    availableGib,
  })
  const scale = Math.min(factor, GUARD_CEILING_MAX_SCALE)

  return {
    ceilingMs: Math.round(baseMs * scale),
    baseMs,
    scale,
    reason,
    loadPerCpu,
    availableGib,
  }
}

/**
 * One guard run against its ceiling, in words. The log line and the failure
 * message of the guard both carry this text, so the two cannot name different
 * numbers.
 *
 * @param ceiling The ceiling the run reached
 * @param elapsedMs Time the guard took, in milliseconds
 * @returns The ceiling, the number it was made from, the multiplier and its
 *   reason, the host readings and the time the guard took
 */
export function describeGuardRun(
  ceiling: GuardCeiling,
  elapsedMs: number,
): string {
  const { ceilingMs, baseMs, scale, reason, loadPerCpu, availableGib } = ceiling

  return (
    `${ceilingMs} ms (${baseMs} ms x ${scale}, ${reason}; ` +
    `load/cpu ${describeReading(loadPerCpu)}, ` +
    `${describeReading(availableGib)} GiB available), ` +
    `guard took ${elapsedMs.toFixed(3)} ms`
  )
}

/**
 * @param value A host reading, or null when the host did not report it
 * @returns The reading rounded to hundredths, or `unknown`
 */
function describeReading(value: number | null): string {
  return value === null ? 'unknown' : String(Math.round(value * 100) / 100)
}

/**
 * The ceiling of one guard run: the host is read when the run starts and at
 * every sample() after it, and the highest ceiling reached is the one kept. A
 * scan that began on a calm box and ended on a starved one is judged by the
 * starved reading, the way a running e2e test is stretched
 * (e2e/adaptiveTimeouts.ts).
 */
export class GuardCeilingRun {
  private readonly baseMs: number
  private readonly readPressure: () => HostPressure
  private highest: GuardCeiling

  /**
   * @param baseMs Ceiling of an unloaded box, in milliseconds
   * @param readPressure Source of host readings; a test hands in its own
   */
  constructor(
    baseMs: number,
    readPressure: () => HostPressure = readHostPressure,
  ) {
    this.baseMs = baseMs
    this.readPressure = readPressure
    this.highest = guardCeilingUnder(baseMs, readPressure())
  }

  /** Reads the host again; a higher multiplier replaces the one kept. */
  sample(): void {
    const ceiling = guardCeilingUnder(this.baseMs, this.readPressure())
    if (ceiling.scale > this.highest.scale) this.highest = ceiling
  }

  /**
   * @returns The highest ceiling of the run so far, with the readings it was taken under
   */
  get reached(): GuardCeiling {
    return this.highest
  }
}
