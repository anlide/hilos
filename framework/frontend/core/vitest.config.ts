// The @hilos/core test project: framework-free logic, tested with no browser
// environment at all.
import { defineConfig } from 'vitest/config'

export default defineConfig({
  test: {
    name: 'core',
    // The first case of a file that loads its modules afresh pays for the cold
    // import; on a loaded host it went past the default 5 s (5034 ms in a full
    // run on 2026-12-25).
    testTimeout: 10_000,
  },
})
