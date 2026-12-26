// The build-guard test project: the staleness rules behind the SDK prebuild and
// npm-install guards, exercised against a real tmp dir — no browser, no npm.
import { defineConfig } from 'vitest/config'

export default defineConfig({
  test: {
    name: 'scripts',
    // Shared browser observers are tooling too; reuse this Node test runner.
    include: ['**/*.test.ts', '../e2e/test/**/*.test.ts'],
    // The first e2e-import-rules.test.ts case pays for the first ESLint call:
    // median 1.8 s, nine in ten up to 2.7 s over 525 runs, but 6.3 s
    // (2026-11-30) and 5.4 s (2026-12-24) on a loaded host against the default
    // 5 s; the latter was the only failure of a full run.
    testTimeout: 15_000,
  },
})
