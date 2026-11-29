import { expect, test } from '../test.js'

import { registerGuestLanguageScenarios } from '../../../../../framework/frontend/e2e/languageMenuScenarios.js'

registerGuestLanguageScenarios(test, expect, (languageTest, cases) => {
  languageTest(...cases.guest)
})
