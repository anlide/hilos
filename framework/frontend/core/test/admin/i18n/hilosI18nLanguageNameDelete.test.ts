import { describe, expect, it } from 'vitest'
import { readWireContract } from '../../wireContract/wireContract.js'
import { countryActionProofs as actionProofs } from './countryActionWireContract.js'

import {
  createHilosI18nLanguageNameDelete,
  type HilosI18nLanguageNameDeleteTarget,
} from '../../../src/admin/i18n/hilosI18nLanguageNameDelete.js'
import { type HilosI18nLanguageContext } from '../../../src/admin/i18n/hilosI18nLanguage.js'
import { type ActionLifecycle } from '../../../src/connection/actionLifecycle.js'

const coordinates = {
  inLanguageId: 47,
  nameId: 301,
  languageId: 54,
  languageCode: 'qv',
  languageNativeName: 'Target',
  inLanguageCode: 'qw',
  inLanguageNativeName: 'Writing',
  expectedName: '',
}

describe('language name deletion', () => {
  it.each(['base', 'override'] as const)(
    'dispatches the exact %s payload, including a saved empty string',
    (kind) => {
      const sent: Array<{ action: string; payload: unknown }> = []
      const handle = { requestId: 'delete-name' }
      const actions = {
        dispatch: (action: string, payload: unknown) => {
          sent.push({ action, payload })
          return handle
        },
      } as unknown as ActionLifecycle
      // No store or connection is available to mutate: deletion only dispatches.
      const context = { actions } as HilosI18nLanguageContext
      const target: HilosI18nLanguageNameDeleteTarget =
        kind === 'base'
          ? { ...coordinates, kind }
          : {
              ...coordinates,
              kind,
              localeId: 502,
              nameId: 402,
              localeCode: 'qw-US',
            }
      const before = { ...target }
      expect(
        createHilosI18nLanguageNameDelete(context).deleteName(target),
      ).toBe(handle)
      expect(sent).toEqual([
        {
          action:
            kind === 'base'
              ? 'hilos_i18n_language_name_delete'
              : 'hilos_i18n_language_name_override_delete',
          payload: {
            languageId: 54,
            inLanguageId: 47,
            nameId: kind === 'override' ? 402 : 301,
            expectedName: '',
            ...(kind === 'override' ? { localeId: 502 } : {}),
          },
        },
      ])
      expect(target).toEqual(before)
    },
  )
})

it.each([
  [
    'action/hilos_i18n_language_name_delete.json',
    'base',
    'hilos_i18n_language_name_delete',
    'Name of Subject (qx) in Writing (qw) deleted.',
  ],
  [
    'action/hilos_i18n_language_name_override_delete.json',
    'override',
    'hilos_i18n_language_name_override_delete',
    'Correction qw-GB of the name of Subject (qx) removed.',
  ],
] as const)(
  'exchanges %s and its replies',
  async (address, kind, action, message) => {
    const target = {
      ...coordinates,
      languageId: 19,
      languageCode: 'qx',
      languageNativeName: 'Subject',
      inLanguageId: 20,
    }
    await readWireContract(address).prove(
      actionProofs(
        (context) =>
          createHilosI18nLanguageNameDelete(context).deleteName(
            kind === 'base'
              ? { ...target, kind, nameId: 301, expectedName: 'Original' }
              : {
                  ...target,
                  kind,
                  nameId: 302,
                  localeId: 501,
                  localeCode: 'qw-GB',
                  expectedName: 'Correction',
                },
          ),
        '',
        { action, message, reason: 'The name no longer exists.' },
      ),
    )
  },
)
