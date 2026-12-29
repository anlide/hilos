import type {
  FullConfig,
  FullResult,
  Reporter,
  Suite,
} from '@playwright/test/reporter'
import process from 'node:process'

export default class NonemptySelectionReporter implements Reporter {
  #empty = false

  printsToStdio(): boolean {
    return false
  }

  onBegin(_config: FullConfig, suite: Suite): void {
    this.#empty = suite.allTests().length === 0
  }

  async onEnd(result: FullResult): Promise<{ status: 'failed' } | void> {
    if (
      result.status === 'passed' &&
      this.#empty &&
      process.env.HILOS_E2E_PHASE !== 'quarantine'
    ) {
      process.stderr.write(
        'No tests selected for component stands after filtering and sharding.\n',
      )
      return { status: 'failed' }
    }
  }
}
