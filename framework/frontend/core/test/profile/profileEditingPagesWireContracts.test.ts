import { describe, expect, it } from 'vitest'

import { ActionLifecycle } from '../../src/connection/actionLifecycle.js'
import { type HilosConnection } from '../../src/connection/HilosConnection.js'
import { HILOS_DEFAULT_READER_FORMATS } from '../../src/format/readerDisplay.js'
import { hilosAvailableLanguages } from '../../src/language/availableLanguages.js'
import {
  bindLanguageChoiceState,
  type HilosLanguageChoice,
} from '../../src/language/languageChoiceState.js'
import {
  bindTabLanguageState,
  type HilosTabLanguage,
} from '../../src/language/tabLanguageState.js'
import { createHilosAccountDeletionStore } from '../../src/profile/accountDeletion.js'
import {
  PROFILE_SECOND_FACTOR_SECTION,
  secondFactorStateSchema,
} from '../../src/profile/secondFactor.js'
import { SIGNAL_HANDSHAKE_RESPONSE } from '../../src/protocol/constants.js'
import { type ProjectSignal } from '../../src/protocol/parseSignal.js'
import { pageIdentity } from '../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { type ScopeManager } from '../../src/state/ScopeManager.js'
import { createHilosTimeZonePicker } from '../../src/timeZone/timeZonePicker.js'
import {
  readWireContract,
  type WireContractCase,
} from '../wireContract/wireContract.js'
import { openWirePage } from '../wireContract/wireSocket.js'

const profileLead = 'Your account and everything that belongs to it.'

function languageFrameConnection() {
  const listeners = new Set<(signal: ProjectSignal) => void>()

  return {
    on(event: string, listener: (payload: never) => void): () => void {
      if (event === 'projectSignal') {
        listeners.add(listener as (signal: ProjectSignal) => void)
      }

      return () => {
        listeners.delete(listener as (signal: ProjectSignal) => void)
      }
    },
    emit(
      languageChoice: HilosLanguageChoice | null,
      tabLanguage: HilosTabLanguage | null,
    ): void {
      const signal = {
        type: SIGNAL_HANDSHAKE_RESPONSE,
        data: {
          entities: { currentUser: null },
          data: { languageChoice, tabLanguage },
        },
      } as ProjectSignal
      for (const listener of listeners) {
        listener(signal)
      }
    },
  }
}

function assertPageAnswer(
  { text }: WireContractCase,
  page: string,
  label: string,
  lead: string,
  hasAuthenticator: boolean,
  assertRootData?: (connection: HilosConnection, scopes: ScopeManager) => void,
): void {
  const { connection, scopes, deliver, close } = openWirePage(
    page,
    {},
    { kind: 'page' },
  )

  try {
    deliver(text)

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
    close()
  }
}

function assertProfileRootData(
  connection: HilosConnection,
  scopes: ScopeManager,
): void {
  const deletion = createHilosAccountDeletionStore({ connection, scopes })
  const actions = new ActionLifecycle(connection)
  const picker = createHilosTimeZonePicker({
    connection,
    scopes,
    actions,
  })
  const languageSource = languageFrameConnection()
  const languageConnection = languageSource as unknown as HilosConnection
  const releaseChoice = bindLanguageChoiceState(languageConnection, actions)
  const releaseTab = bindTabLanguageState(languageConnection)
  hilosAvailableLanguages.clear()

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

    picker.setQuery('')
    expect(picker.region.get()).toBeNull()

    hilosAvailableLanguages.ingest([
      {
        id: 1,
        code: 'en',
        nativeName: 'English',
        locales: [
          {
            id: 11,
            code: 'en-GB',
            countryCode: 'gb',
            countryName: 'United Kingdom',
          },
        ],
      },
      {
        id: 2,
        code: 'uk',
        nativeName: 'Українська',
        locales: [
          {
            id: 21,
            code: 'uk-UA',
            countryCode: 'ua',
            countryName: 'Ukraine',
          },
        ],
      },
    ])
    languageSource.emit(
      { languageId: 1, localeId: 11 },
      {
        languageId: 1,
        languageCode: 'en',
        rtl: false,
        localeId: 11,
        localeCode: 'en-GB',
        formats: HILOS_DEFAULT_READER_FORMATS,
      },
    )
    expect(picker.region.get()?.countryName).toBe('United Kingdom')
    expect(picker.region.get()?.rows.map((row) => row.timeZone)).toStrictEqual([
      'Europe/London',
    ])

    languageSource.emit(
      { languageId: 2, localeId: 21 },
      {
        languageId: 2,
        languageCode: 'uk',
        rtl: false,
        localeId: 21,
        localeCode: 'uk-UA',
        formats: HILOS_DEFAULT_READER_FORMATS,
      },
    )
    expect(picker.region.get()?.countryName).toBe('Ukraine')
    expect(picker.region.get()?.rows.map((row) => row.timeZone)).toStrictEqual([
      'Europe/Kyiv',
      'Europe/Simferopol',
    ])
  } finally {
    languageSource.emit(null, null)
    releaseChoice()
    releaseTab()
    hilosAvailableLanguages.clear()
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
