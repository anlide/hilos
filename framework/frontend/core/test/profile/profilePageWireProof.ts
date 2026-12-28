import { expect } from 'vitest'

import {
  PROFILE_SECOND_FACTOR_SECTION,
  secondFactorStateSchema,
} from '../../src/profile/secondFactor.js'
import { pageIdentity } from '../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { type ScopeManager } from '../../src/state/ScopeManager.js'
import { type WireContractCase } from '../wireContract/wireContract.js'
import { openWirePage } from '../wireContract/wireSocket.js'

/**
 * Read the shared profile data and page identity through a fresh subscription.
 *
 * @param page Page to subscribe to.
 * @param label Expected heading after the response.
 * @param lead Expected description after the response.
 * @param hasFactor Whether the answer carries an enrolled app and a backup code.
 * @param readOwnSections Reads what the page's answer carries beyond the shared data.
 * @returns Browser proof for one server response.
 */
export function profilePageWireProof(
  page: string,
  label: string,
  lead: string,
  hasFactor: boolean,
  readOwnSections: (scopes: ScopeManager) => void = () => undefined,
): (contractCase: WireContractCase) => void {
  return ({ text }) => {
    const { scopes, deliver, close } = openWirePage(page, {}, { kind: 'page' })

    try {
      deliver(text)

      expect(scopes.page()?.key).toBe(page)
      expect(scopes.pageDataSignal('profilePhoto').get()).toBe(true)
      expect(
        secondFactorStateSchema.parse(
          scopes.pageDataSignal(PROFILE_SECOND_FACTOR_SECTION).get(),
        ),
      ).toStrictEqual({
        enabled: true,
        authenticators: hasFactor
          ? [
              {
                id: expect.any(Number),
                label: 'Phone',
                createdAt: expect.any(Number),
                lastUsedAt: null,
              },
            ]
          : [],
        backupCodesLeft: hasFactor ? 1 : 0,
        backupCodesTotal: hasFactor ? 1 : 0,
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
      expect(scopes.pageDataSignal('pageChildren').get()).toStrictEqual([])
      expect(pageIdentity(scopes).get()).toStrictEqual({
        label,
        lead,
        breadcrumb: [{ page: HilosPages.PROFILE, label: 'Profile' }],
        children: [],
        pageHeadOwner: {
          page: HilosPages.PROFILE,
          label: 'Profile',
          lead: 'Your account and everything that belongs to it.',
          icon: null,
        },
        pageTabs: [
          { page: HilosPages.PROFILE_SESSIONS, label: 'Sessions' },
          { page: HilosPages.PROFILE_DEVICES, label: 'Devices' },
        ],
      })
      readOwnSections(scopes)
    } finally {
      close()
    }
  }
}
