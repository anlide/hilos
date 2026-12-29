// A person's own account deletion (HIL-302) at the bottom of /profile:
// the password first, since a password account has something stronger than its
// address, then a code to the address, the warning with the date, and "Keep my
// account" in one press. The code is read from the stand mailbox, never a
// backdoor. The erasure case drives test:account:force-purge through the live daemon.
import { expect, test } from '../test.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'
import { resolveHilosPath } from '../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import {
  registerAccountDeletionScenarios,
  scheduleDeletion,
} from '../../../../../framework/frontend/e2e/accountDeletionScenarios.js'
import {
  createTestUser,
  nameFromEmail,
  openSignInOnPage,
  uniqueEmail,
  typeInto,
  gotoPage,
} from '../../../../../framework/frontend/e2e/index.js'

import { forceAccountPurge } from '../../../../../framework/frontend/scripts/accountDeletion.mjs'

registerAccountDeletionScenarios(test, expect, (deletionTest, cases) => {
  deletionTest(...cases.keepAccount)
})

test('an account whose moment came is erased: every tab turns guest and the address is new again', async ({
  context,
  page,
}) => {
  const email = uniqueEmail()
  await createTestUser(expect, page, { email })
  await expect(page.getByTestId('self-user')).toHaveText(nameFromEmail(email))
  const userId = Number(await page.getByTestId('self-user-id').textContent())
  const other = await context.newPage()
  await gotoPage(expect, other, '/')

  await scheduleDeletion(expect, page, email)
  await forceAccountPurge(userId)

  await expect(page.getByTestId('nav-profile-name')).toHaveCount(0)
  await expect(other.getByTestId('nav-profile-name')).toHaveCount(0)
  await openSignInOnPage(expect, page, resolveHilosPath(HilosPages.DASHBOARD))
  await openSignInOnPage(expect, other, resolveHilosPath(HilosPages.DASHBOARD))
  await typeInto(page.getByTestId('auth-identifier'), email)
  await expect(page.getByTestId('auth-heading')).toHaveText(
    'Create your account',
  )
})
