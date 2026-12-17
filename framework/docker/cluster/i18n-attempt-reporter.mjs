import { writeFileSync } from 'node:fs'
import process from 'node:process'

import { plannedTest } from '../../frontend/scripts/quarantine.mjs'

// Inspect the TestCase produced by native --list, including suite overrides.
export default class I18nAttemptReporter {
  onBegin(config, suite) {
    const tests = suite.allTests().map((test) => ({
      ...plannedTest(test, config.rootDir),
      retries: test.retries,
      expectedStatus: test.expectedStatus,
    }))
    writeFileSync(
      process.env.HILOS_I18N_LOSS_ATTEMPTS_FILE,
      JSON.stringify({ version: 1, tests }),
    )
  }
}
