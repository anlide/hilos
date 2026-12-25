import { defineConfig } from '@playwright/test'
import base from './playwright.config.js'

// The scenario that moves the stand's primary address. It recreates the daemon
// under every other browser, so it is outside the ordinary testDir and runs on its
// own, after the main run: scripts/stand-address-move.php starts it. Its output is
// a directory of its own and it writes no HTML report, so the main run's stay.
export default defineConfig({
  ...base,
  testDir: './address-move',
  outputDir: 'test-results/address-move',
  fullyParallel: false,
  retries: 0,
  workers: 1,
  reporter: [['list']],
})
