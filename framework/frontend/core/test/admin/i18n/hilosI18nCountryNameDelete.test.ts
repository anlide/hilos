import { describe, expect, it } from 'vitest'

import {
  createHilosI18nCountryNameDelete,
  type HilosI18nCountryNameDeleteTarget,
} from '../../../src/admin/i18n/hilosI18nCountryNameDelete.js'
import { type HilosI18nCountryContext } from '../../../src/admin/i18n/hilosI18nCountry.js'
import { type ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import { readWireContract } from '../../wireContract/wireContract.js'
import { countryActionProofs } from './countryActionWireContract.js'

const coordinates = {
  inLanguageId: 51,
  nameId: 301,
  countryId: 149,
  countryCode: 'qj',
  countryName: 'Target',
  inLanguageCode: 'qk',
  inLanguageNativeName: 'Writing',
  expectedName: '',
}

describe('country name deletion', () => {
  it.each([
    { kind: 'base', expectedName: '' },
    { kind: 'base', expectedName: '  Saved base  ' },
    { kind: 'override', expectedName: '' },
    { kind: 'override', expectedName: 'Saved correction' },
  ] as const)(
    'dispatches $kind with the literal value [$expectedName]',
    ({ kind, expectedName }) => {
      const sent: Array<{ action: string; payload: unknown }> = []
      const handle = { requestId: 'delete-name' }
      const actions = {
        dispatch: (action: string, payload: unknown) => {
          sent.push({ action, payload })
          return handle
        },
      } as unknown as ActionLifecycle
      // No store or connection is available to mutate: deletion only dispatches.
      const context = { actions } as HilosI18nCountryContext
      const target: HilosI18nCountryNameDeleteTarget =
        kind === 'base'
          ? { ...coordinates, kind, expectedName }
          : {
              ...coordinates,
              kind,
              expectedName,
              localeId: 502,
              nameId: 402,
              localeCode: 'qk-US',
            }
      const before = { ...target }
      expect(createHilosI18nCountryNameDelete(context).deleteName(target)).toBe(
        handle,
      )
      expect(sent).toEqual([
        {
          action:
            kind === 'base'
              ? 'hilos_i18n_country_name_delete'
              : 'hilos_i18n_country_name_override_delete',
          payload: {
            countryId: 149,
            inLanguageId: 51,
            nameId: kind === 'override' ? 402 : 301,
            expectedName,
            ...(kind === 'override' ? { localeId: 502 } : {}),
          },
        },
      ])
      expect(target).toEqual(before)
    },
  )
})

it.each([
  ['action/hilos_i18n_country_name_delete.json', 'base'],
  ['action/hilos_i18n_country_name_override_delete.json', 'override'],
] as const)('exchanges %s and its replies', async (address, kind) => {
  const target = { ...coordinates, countryId: 141, inLanguageId: 47 }
  await readWireContract(address).prove(
    countryActionProofs((context) =>
      createHilosI18nCountryNameDelete(context).deleteName(
        kind === 'base'
          ? { ...target, kind, nameId: 301, expectedName: 'Original' }
          : {
              ...target,
              kind,
              nameId: 302,
              localeId: 501,
              localeCode: 'qw-QX',
              expectedName: 'Correction',
            },
      ),
    ),
  )
})
