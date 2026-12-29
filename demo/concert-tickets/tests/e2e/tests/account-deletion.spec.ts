// A person's own account deletion (HIL-302) at the bottom of /profile:
// the password first, since a password account has something stronger than its
// address, then a code to the address, the warning with the date, and "Keep my
// account" in one press. The code is read from the stand mailbox, never a
// backdoor. Live erasure and loss of gated access in both tabs are covered by
// demo/solar-system-model/tests/e2e/tests/account-deletion.spec.ts.
import { expect, test } from '../test.js'
import { registerAccountDeletionScenarios } from '../../../../../framework/frontend/e2e/accountDeletionScenarios.js'

registerAccountDeletionScenarios(test, expect, (deletionTest, cases) => {
  deletionTest(...cases.keepAccount)
})
