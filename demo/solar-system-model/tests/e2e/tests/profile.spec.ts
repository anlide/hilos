import { expect, test } from '../test.js'

import { registerProfileScenarios } from '../../../../../framework/frontend/e2e/profileScenarios.js'

registerProfileScenarios(
  test,
  expect,
  (profileTest, cases) => {
    profileTest(...cases.navigation)
    profileTest(...cases.nameModeration)
    profileTest(...cases.nameDraft)
    profileTest(...cases.emailChange)
  },
  {
    sections: ['sign-in', 'security', 'data'],
    emailChange: 'retry-password',
  },
)
