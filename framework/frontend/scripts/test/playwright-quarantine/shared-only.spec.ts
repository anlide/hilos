import { expect, test } from '@playwright/test'

import { registerSharedScenarios } from '../playwright-quarantine-shared.js'

// spec-owner: stand — synthetic CLI fixtures without an application or browser.
registerSharedScenarios(test, expect)
