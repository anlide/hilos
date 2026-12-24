// Types of timeout-scale.mjs, written from the JSDoc of its four exports. A
// TypeScript project that compiles without allowJs — the code-style roots are
// one — reads the module through this file; a project with allowJs reads this
// file instead of the JSDoc as well, so every export has to be declared here.

/**
 * What the host is currently under. Either field is null when this platform does
 * not report it.
 */
export function readHostPressure(): {
  loadPerCpu: number | null
  availableGib: number | null
}

/**
 * The factor every timeout is multiplied by, and the sentence explaining it.
 *
 * @param pressure Raw value of the override variable, the one-minute load
 *   average per CPU and the available memory in GiB
 */
export function deriveTimeoutScale(pressure: {
  override: string | undefined
  loadPerCpu: number | null
  availableGib: number | null
}): { factor: number; reason: string }

/**
 * Every Playwright cap, scaled for this host, after printing the factor and the
 * numbers behind it. Milliseconds, except `scale`.
 */
export function scaledTimeouts(): {
  scale: number
  test: number
  expect: number
  action: number
  navigation: number
}

/** The cap a wait on an intercepted letter gets on this host, in milliseconds. */
export function mailWaitTimeout(): number
