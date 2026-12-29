import { expect, test } from '../test.js'
import { registerProfileDataScenarios } from '../../../../../framework/frontend/e2e/profileDataScenarios.js'

registerProfileDataScenarios(test, expect, (profileDataTest, cases) => {
  profileDataTest(...cases.exportCopy)
})
