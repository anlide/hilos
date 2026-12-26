// The code-style guard test project: every frontend rule, run over its seeded
// fixtures by a test of its own and over the real SDK and demo sources by the one
// guard test they share. No browser and no build — a checker reads sources
// through the compiler API. The toy *.test.ts files of a fixture tree are
// sources the rules read, never tests to run.
import { configDefaults, defineConfig } from 'vitest/config'

export default defineConfig({
  test: {
    name: 'codestyle',
    exclude: [...configDefaults.exclude, 'fixtures/**'],
    // On a loaded host (load 40 to 80 on 16 cores) the modalErrorRoom.test.ts
    // cases that parse real React SDK components ran 5.2 to 9.6 s against the
    // default 5 s (2026-12-01 to 2026-12-25); unloaded, the same cases take
    // about a second. The value matches the one of the react and vue projects.
    testTimeout: 15_000,
  },
})
