import { describe, expect, it } from 'vitest'

import { ActionLifecycle } from '../../src/connection/actionLifecycle.js'
import { HilosConnection } from '../../src/connection/HilosConnection.js'
import { createHilosAccountDeletionStore } from '../../src/profile/accountDeletion.js'
import {
  PROFILE_SECOND_FACTOR_SECTION,
  secondFactorStateSchema,
} from '../../src/profile/secondFactor.js'
import { pageIdentity } from '../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../src/subscription/bindPageScope.js'
import { createHilosTimeZonePicker } from '../../src/timeZone/timeZonePicker.js'
import { Socket } from '../status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
} from '../wireContract/wireContract.js'

const profileLead = 'Your account and everything that belongs to it.'

function assertPageAnswer(
  { text }: WireContractCase,
  page: string,
  label: string,
  lead: string,
  hasAuthenticator: boolean,
  assertRootData?: (connection: HilosConnection, scopes: ScopeManager) => void,
): void {
  const socket = new Socket()
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
    projectSchemas: PAGE_SIGNAL_SCHEMAS,
  })
  const scopes = new ScopeManager()
  const pages = bindPageScope(connection, scopes)

  try {
    connection.connect()
    socket.emit('open')
    pages.releaseOnSession()
    pages.subscribe(page)
    socket.emit('message', { data: text })

    expect(scopes.page()?.key).toBe(page)
    expect(pageIdentity(scopes).get()).toStrictEqual({
      label,
      lead,
      breadcrumb: [{ page: HilosPages.PROFILE, label: 'Profile' }],
      children: [],
      pageHeadOwner: {
        page: HilosPages.PROFILE,
        label: 'Profile',
        lead: profileLead,
        icon: null,
      },
      pageTabs: [
        { page: HilosPages.PROFILE, label: 'Overview' },
        { page: HilosPages.PROFILE_SIGN_IN, label: 'Ways to sign in' },
        { page: HilosPages.PROFILE_SECURITY, label: 'Security' },
      ],
    })
    expect(scopes.pageDataSignal('profilePhoto').get()).toBe(true)
    expect(
      secondFactorStateSchema.parse(
        scopes.pageDataSignal(PROFILE_SECOND_FACTOR_SECTION).get(),
      ),
    ).toStrictEqual({
      enabled: true,
      authenticators: hasAuthenticator
        ? [
            {
              id: 1,
              label: 'Phone',
              createdAt: 1735689600000,
              lastUsedAt: null,
            },
          ]
        : [],
      backupCodesLeft: hasAuthenticator ? 1 : 0,
      backupCodesTotal: hasAuthenticator ? 1 : 0,
      required: false,
      resetWait: {
        days: 8,
        pendingDays: null,
        pendingFrom: null,
        defaultDays: 8,
        minDays: 1,
        maxDays: 30,
      },
      reset: null,
    })

    assertRootData?.(connection, scopes)
  } finally {
    pages.unsubscribe()
    connection.close()
  }
}

function assertProfileRootData(
  connection: HilosConnection,
  scopes: ScopeManager,
): void {
  const deletion = createHilosAccountDeletionStore({ connection, scopes })
  const picker = createHilosTimeZonePicker({
    connection,
    scopes,
    actions: new ActionLifecycle(connection),
  })
  try {
    deletion.start()
    expect(deletion.state.get()).toStrictEqual({
      deletion: { requestedAt: 1735689600000, effectiveAt: 2040681600000 },
    })

    picker.setQuery('europe/warsaw')
    expect(picker.rows.get().map((row) => row.timeZone)).toStrictEqual([
      'Europe/Warsaw',
    ])
    picker.setQuery('utc')
    expect(picker.rows.get().map((row) => row.timeZone)).toStrictEqual(['UTC'])
  } finally {
    picker.dispose()
    deletion.dispose()
  }
}

describe('profile editing page wire contracts', () => {
  it('applies the profile page answer with scheduled deletion and time zones', async () => {
    await readWireContract('page/hilos_profile.json').prove({
      'scheduled-deletion': (example) =>
        assertPageAnswer(
          example,
          HilosPages.PROFILE,
          'Profile',
          profileLead,
          false,
          assertProfileRootData,
        ),
    })
  })

  it('applies the security page answer with an enrolled authenticator', async () => {
    await readWireContract('page/hilos_profile_security.json').prove({
      'enrolled-authenticator': (example) =>
        assertPageAnswer(
          example,
          HilosPages.PROFILE_SECURITY,
          'Security',
          'Two-step verification, and what happens if you lose it.',
          true,
        ),
    })
  })

  it('applies the ways to sign in page answer', async () => {
    await readWireContract('page/hilos_profile_sign_in.json').prove({
      'signed-in': (example) =>
        assertPageAnswer(
          example,
          HilosPages.PROFILE_SIGN_IN,
          'Ways to sign in',
          'Password, phone, providers and device keys — every way into this account.',
          false,
        ),
    })
  })
})
