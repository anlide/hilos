import type { Expect, TestType } from '@playwright/test'
import { appendFileSync } from 'node:fs'

// spec-owner: stand — synthetic CLI fixtures without an application or browser.
/**
 * Declare two tests from outside the fixture's test directory, the way a demo's
 * shared registrar does: each test's own location is this file, not the spec.
 *
 * @param test The spec's test function.
 * @param expect The spec's expect function.
 */
export function registerSharedScenarios(
  test: TestType<object, object>,
  expect: Expect<object>,
): void {
  for (const name of ['shared-main-ok', 'shared-flaky-ok']) {
    test(
      name,
      { tag: name === 'shared-flaky-ok' ? '@quarantine:F-023' : [] },
      () => {
        appendFileSync(
          process.env.HILOS_FIXTURE_COUNTER!,
          JSON.stringify({
            name,
            project: test.info().project.name,
            phase: process.env.HILOS_E2E_PHASE,
          }) + '\n',
        )
        // The premise of this fixture: the test is located here, not in the spec.
        expect(test.info().file).toBe(__filename)
      },
    )
  }
}
