import { afterEach, beforeEach, expect, it, vi } from 'vitest'

import * as commands from './i18n.mjs'
import {
  createI18nFixtureScope,
  i18nFixtures,
  I18N_EXAMPLE_INSTALLATION,
  type I18nFixtureScope,
} from './i18nFixtures.mjs'

beforeEach(() => {
  vi.spyOn(commands, 'clearLanguage').mockImplementation(async (code) => ({
    code,
  }))
  vi.spyOn(commands, 'clearCountry').mockImplementation(async (code) => ({
    code,
  }))
  vi.spyOn(commands, 'clearLocale').mockImplementation(async (code) => ({
    code,
  }))
  vi.spyOn(commands, 'clearLanguageNamesFixture').mockResolvedValue()
  vi.spyOn(commands, 'seedLanguageNamesFixture').mockResolvedValue()
  vi.spyOn(commands, 'clearCountryNamesFixture').mockResolvedValue()
  vi.spyOn(commands, 'seedCountryNamesFixture').mockResolvedValue()
})

afterEach(() => vi.restoreAllMocks())

it('does not claim a failed create, but cleans earlier successful setup', async () => {
  const foreign = { id: 4, code: 'qx', enabled: false }
  const country = { id: 5, code: 'QX', enabled: true }
  const conflict = new Error('Language code already exists')
  vi.spyOn(commands, 'createLanguage').mockRejectedValue(conflict)
  vi.spyOn(commands, 'createCountry').mockResolvedValue(country)

  await expect(
    i18nFixtures({}, async (scope) => {
      await expect(
        scope.country({ code: 'QX', currencySymbol: '¤', currencyCode: 'XXX' }),
      ).resolves.toBe(country)
      await scope.language({ code: foreign.code, nativeName: 'Occupied' })
    }),
  ).rejects.toBe(conflict)

  expect(commands.clearLanguage).not.toHaveBeenCalled()
  expect(commands.clearCountry).toHaveBeenCalledExactlyOnceWith(country.code)
})

it.each([
  {
    subject: 'country',
    create: () => vi.spyOn(commands, 'createCountry'),
    setup: (scope: I18nFixtureScope) =>
      scope.country({ code: 'QX', currencySymbol: '¤', currencyCode: 'XXX' }),
    clear: () => commands.clearCountry,
  },
  {
    subject: 'locale',
    create: () => vi.spyOn(commands, 'createLocale'),
    setup: (scope: I18nFixtureScope) => scope.locale({ languageId: 4 }),
    clear: () => commands.clearLocale,
  },
])('failed $subject creation never authorizes cleanup', async (c) => {
  const conflict = new Error('Occupied address')
  c.create().mockRejectedValue(conflict)

  await expect(
    i18nFixtures({}, async (scope) => {
      await c.setup(scope)
    }),
  ).rejects.toBe(conflict)
  expect(c.clear()).not.toHaveBeenCalled()
})

it('uses committed addresses and clears dependents before their roots', async () => {
  const events: string[] = []
  const language = { id: 41, code: 'qx', enabled: true }
  const country = { id: 42, code: 'QX', enabled: false }
  const locale = { id: 43, code: 'qx_QX', enabled: true }
  vi.spyOn(commands, 'createLanguage').mockResolvedValue(language)
  vi.spyOn(commands, 'createCountry').mockResolvedValue(country)
  vi.spyOn(commands, 'createLocale').mockResolvedValue(locale)
  vi.mocked(commands.clearLanguage).mockImplementation(async (code) => {
    events.push(`language:${code}`)
    return { code }
  })
  vi.mocked(commands.clearCountry).mockImplementation(async (code) => {
    events.push(`country:${code}`)
    return { code }
  })
  vi.mocked(commands.clearLocale).mockImplementation(async (code) => {
    events.push(`locale:${code}`)
    return { code }
  })

  await i18nFixtures({}, async (scope) => {
    expect(await scope.language({ code: 'qx', nativeName: 'Test' })).toBe(
      language,
    )
    expect(
      await scope.country({
        code: 'QX',
        currencySymbol: '¤',
        currencyCode: 'XXX',
      }),
    ).toBe(country)
    expect(
      await scope.locale({ languageId: language.id, countryId: country.id }),
    ).toBe(locale)
    expect(commands.clearLanguage).not.toHaveBeenCalled()
    expect(commands.clearCountry).not.toHaveBeenCalled()
    expect(commands.createLocale).toHaveBeenCalledExactlyOnceWith({
      languageId: 41,
      countryId: 42,
    })
  })

  expect(events).toEqual(['locale:qx_QX', 'country:QX', 'language:qx'])
})

it('captures its owned address even if the caller edits the returned row', async () => {
  vi.spyOn(commands, 'createLanguage').mockResolvedValue({
    id: 41,
    code: 'qx',
    enabled: false,
  })

  await i18nFixtures({}, async (scope) => {
    const row = await scope.language({ code: 'qx', nativeName: 'Test' })
    row.code = 'foreign'
  })

  expect(commands.clearLanguage).toHaveBeenCalledExactlyOnceWith('qx')
})

const subjects = [
  { own: 'ownLanguage', clear: 'clearLanguage', code: 'qx' },
  { own: 'ownCountry', clear: 'clearCountry', code: 'QX' },
  { own: 'ownLocale', clear: 'clearLocale', code: 'qx_QX' },
] as const

it.each(subjects)(
  '$own arms cleanup before a failing UI submit is read',
  async (c) => {
    const events: string[] = []
    vi.mocked(commands[c.clear]).mockImplementation(async (code) => {
      events.push(`clear:${code}`)
      return { code }
    })
    const failure = new Error('Assertion after UI submit')

    await expect(
      i18nFixtures({}, async (scope) => {
        expect(await scope[c.own](c.code)).toBe(c.code)
        events.push('UI submit')
        throw failure
      }),
    ).rejects.toBe(failure)

    expect(events).toEqual([`clear:${c.code}`, 'UI submit', `clear:${c.code}`])
  },
)

it.each(subjects)(
  '$own permits idempotent cleanup after UI deletion',
  async (c) => {
    let exists = false
    vi.mocked(commands[c.clear]).mockImplementation(async (code) => {
      exists = false
      return { code }
    })

    await i18nFixtures({}, async (scope) => {
      await scope[c.own](c.code)
      exists = true // UI-add
      exists = false // UI-delete
    })

    expect(exists).toBe(false)
    expect(commands[c.clear]).toHaveBeenCalledTimes(2)
  },
)

it.each(subjects)(
  '$own preserves the initial owner guard refusal',
  async (c) => {
    const refusal = new Error('Protected address')
    vi.mocked(commands[c.clear]).mockRejectedValue(refusal)

    await expect(
      i18nFixtures({}, async (scope) => {
        await scope[c.own](c.code)
        throw new Error('Must not reach UI-add')
      }),
    ).rejects.toBe(refusal)
    expect(commands[c.clear]).toHaveBeenCalledTimes(1)
  },
)

const nameFixtures = [
  {
    setup: 'languageNames',
    clear: 'clearLanguageNamesFixture',
    seed: 'seedLanguageNamesFixture',
  },
  {
    setup: 'countryNames',
    clear: 'clearCountryNamesFixture',
    seed: 'seedCountryNamesFixture',
  },
] as const

it.each(nameFixtures)(
  '$setup reuses the fixed guarded commands without arguments',
  async (c) => {
    const events: string[] = []
    vi.mocked(commands[c.clear]).mockImplementation(async () => {
      events.push('clear')
    })
    vi.mocked(commands[c.seed]).mockImplementation(async () => {
      events.push('seed')
    })

    await i18nFixtures({}, async (scope) => {
      await scope[c.setup]()
      events.push('test')
    })

    expect(events).toEqual(['clear', 'seed', 'test', 'clear'])
    expect(commands[c.clear]).toHaveBeenNthCalledWith(1)
    expect(commands[c.clear]).toHaveBeenNthCalledWith(2)
    expect(commands[c.seed]).toHaveBeenCalledExactlyOnceWith()
  },
)

it.each(nameFixtures)(
  '$setup does not seed past an initial marker refusal',
  async (c) => {
    const refusal = new Error('Foreign marker')
    vi.mocked(commands[c.clear]).mockRejectedValue(refusal)

    await expect(
      i18nFixtures({}, async (scope) => scope[c.setup]()),
    ).rejects.toBe(refusal)
    expect(commands[c.clear]).toHaveBeenCalledTimes(1)
    expect(commands[c.seed]).not.toHaveBeenCalled()
  },
)

it.each(nameFixtures)(
  '$setup does not claim cleanup after a failed seed',
  async (c) => {
    const refusal = new Error('Occupied name fixture')
    vi.mocked(commands[c.seed]).mockRejectedValue(refusal)

    await expect(
      i18nFixtures({}, async (scope) => scope[c.setup]()),
    ).rejects.toBe(refusal)
    expect(commands[c.clear]).toHaveBeenCalledTimes(1)
  },
)

it('awaits teardown after a callback assertion failure', async () => {
  const events: string[] = []
  const failure = new Error('Assertion')

  await expect(
    i18nFixtures({}, async (scope) => {
      scope.defer(async () => {
        await Promise.resolve()
        events.push('teardown complete')
      })
      throw failure
    }),
  ).rejects.toBe(failure)
  expect(events).toEqual(['teardown complete'])
})

it('cleans up when a callback rejects after its timeout', async () => {
  vi.useFakeTimers()
  try {
    const teardown = vi.fn(async () => {})
    const timeout = new Error('Callback timed out')
    const result = i18nFixtures({}, async (scope) => {
      scope.defer(teardown)
      await new Promise((_, reject) => {
        setTimeout(() => reject(timeout), 100)
      })
    })
    const assertion = expect(result).rejects.toBe(timeout)

    expect(teardown).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(100)
    await assertion
    expect(teardown).toHaveBeenCalledTimes(1)
  } finally {
    vi.useRealTimers()
  }
})

it('restores a borrowed known country with off after clearing its own locale', async () => {
  const events: string[] = []
  vi.spyOn(commands, 'switchCountryOff').mockImplementation(async (code) => {
    events.push(`off:${code}`)
  })
  vi.spyOn(commands, 'createLocale').mockResolvedValue({
    id: 43,
    code: 'qx_DE',
    enabled: true,
  })
  vi.mocked(commands.clearLocale).mockImplementation(async (code) => {
    events.push(`clear:${code}`)
    return { code }
  })

  await i18nFixtures({}, async (scope) => {
    scope.defer(() => commands.switchCountryOff('DE'))
    await scope.locale({ languageId: 41, countryId: 42, enabled: true })
  })

  expect(events).toEqual(['clear:qx_DE', 'off:DE'])
  expect(commands.clearCountry).not.toHaveBeenCalled()
})

it('restores borrowed country state and connection country before a locale created first', async () => {
  const events: string[] = []
  vi.spyOn(commands, 'createLocale').mockResolvedValue({
    id: 43,
    code: 'qx_DE',
    enabled: true,
  })
  vi.mocked(commands.clearLocale).mockImplementation(async (code) => {
    events.push(`clear:${code}`)
    return { code }
  })
  vi.spyOn(commands, 'setCountry').mockImplementation(async (options) => {
    events.push(
      `country:${options.code}:${options.enabled}:${options.defaultLocale ?? 'null'}`,
    )
    return {
      code: options.code,
      enabled: options.enabled,
      defaultLocale: options.defaultLocale,
      previous: { enabled: false, defaultLocale: null },
    }
  })
  vi.spyOn(commands, 'setConnectionCountry').mockImplementation(
    async (country) => {
      events.push(`connection:${country ?? 'null'}`)
      return { country, previous: null }
    },
  )

  await i18nFixtures({}, async (scope) => {
    await scope.locale({ languageId: 41, countryId: 42, enabled: true })
    await expect(
      scope.countryState('at', { enabled: true, defaultLocale: 'de-AT' }),
    ).resolves.toEqual({
      code: 'at',
      enabled: true,
      defaultLocale: 'de-AT',
      previous: { enabled: false, defaultLocale: null },
    })
    await expect(scope.connectionCountry('AT')).resolves.toEqual({
      country: 'AT',
      previous: null,
    })
  })

  expect(events).toEqual([
    'country:at:true:de-AT',
    'connection:AT',
    'connection:null',
    'country:at:false:null',
    'clear:qx_DE',
  ])
  expect(commands.setCountry).toHaveBeenNthCalledWith(2, {
    code: 'at',
    enabled: false,
    defaultLocale: null,
  })
  expect(commands.setConnectionCountry).toHaveBeenNthCalledWith(2, null)
  expect(commands.clearCountry).not.toHaveBeenCalled()
})

it('awaits each LIFO action before starting the next and drains the stack once', async () => {
  const scope = createI18nFixtureScope()
  const events: string[] = []
  let finish!: () => void
  const pending = new Promise<void>((resolve) => {
    finish = resolve
  })
  scope.defer(async () => {
    events.push('root')
  })
  scope.defer(async () => {
    events.push('dependent:start')
    await pending
    events.push('dependent:end')
  })

  const cleanup = scope.cleanup()
  expect(events).toEqual(['dependent:start'])
  finish()
  await cleanup
  await scope.cleanup()
  expect(events).toEqual(['dependent:start', 'dependent:end', 'root'])
})

it('runs all teardown actions and preserves original and cleanup error identities', async () => {
  const original = new Error('Original assertion')
  const restore = new Error('View mode restore refused')
  const close = new Error('Observer close refused')
  const events: string[] = []

  const result = i18nFixtures({}, async (scope) => {
    scope.defer(async () => {
      events.push('root cleared')
    })
    scope.defer(async () => {
      events.push('restore view mode')
      throw restore
    })
    scope.defer(async () => {
      events.push('close observer')
      throw close
    })
    throw original
  })

  const error = await result.catch((error: AggregateError) => error)
  expect(error).toBeInstanceOf(AggregateError)
  const aggregate = error as AggregateError
  expect(aggregate.errors).toHaveLength(3)
  expect(aggregate.errors[0]).toBe(original)
  expect(aggregate.errors[1]).toBe(close)
  expect(aggregate.errors[2]).toBe(restore)
  expect(aggregate.cause).toBe(original)
  expect(events).toEqual([
    'close observer',
    'restore view mode',
    'root cleared',
  ])
})

it('waits for Playwright use to resolve, then reports cleanup failures separately', async () => {
  const failure = new Error('Cleanup refused after test finished')
  const teardown = vi.fn(async () => {
    throw failure
  })
  let release!: () => void
  const useFinished = new Promise<void>((resolve) => {
    release = resolve
  })
  const result = i18nFixtures({}, async (scope) => {
    scope.defer(teardown)
    // The runner records a failed/timed-out test itself, then releases use.
    await useFinished
  })

  expect(teardown).not.toHaveBeenCalled()
  release()
  await expect(result).rejects.toMatchObject({ errors: [failure] })
  expect(teardown).toHaveBeenCalledTimes(1)
})

it('keeps scopes independent even when tests overlap', async () => {
  const events: string[] = []
  let firstScope: I18nFixtureScope | undefined
  let finish!: () => void
  const pending = new Promise<void>((resolve) => {
    finish = resolve
  })

  const first = i18nFixtures({}, async (scope) => {
    firstScope = scope
    scope.defer(async () => {
      events.push('first')
    })
    await pending
  })
  await i18nFixtures({}, async (scope) => {
    expect(scope).not.toBe(firstScope)
    scope.defer(async () => {
      events.push('second')
    })
  })
  expect(events).toEqual(['second'])
  finish()
  await first
  expect(events).toEqual(['second', 'first'])
})

// Deliberately smaller than the constant: codes read from it would differ.
const installedExample = {
  languages: {
    ru: { id: 11, code: 'ru', enabled: true },
    uk: { id: 12, code: 'uk', enabled: false },
  },
  countries: { kz: { id: 21, code: 'kz', enabled: false } },
  locales: ['ru', 'ru-KZ', 'en-GB'],
}

it('installs the example with one command and clears it with the codes of the reply', async () => {
  const install = vi
    .spyOn(commands, 'installExampleInstallation')
    .mockResolvedValue(installedExample)
  const clear = vi
    .spyOn(commands, 'clearExampleInstallation')
    .mockImplementation(async (codes) => codes)

  await i18nFixtures({}, async (scope) => {
    await scope.exampleInstallation()
    expect(clear).not.toHaveBeenCalled()
  })

  expect(install).toHaveBeenCalledExactlyOnceWith(I18N_EXAMPLE_INSTALLATION)
  expect(clear).toHaveBeenCalledExactlyOnceWith({
    languages: ['ru', 'uk'],
    countries: ['kz'],
    locales: ['ru', 'ru-KZ', 'en-GB'],
  })
  expect(commands.clearLanguage).not.toHaveBeenCalled()
  expect(commands.clearCountry).not.toHaveBeenCalled()
  expect(commands.clearLocale).not.toHaveBeenCalled()
})

it('arms no teardown when the installation is refused', async () => {
  const refusal = new Error("Country 'kz' already exists.")
  vi.spyOn(commands, 'installExampleInstallation').mockRejectedValue(refusal)
  const clear = vi
    .spyOn(commands, 'clearExampleInstallation')
    .mockImplementation(async (codes) => codes)

  await expect(
    i18nFixtures({}, async (scope) => {
      await scope.exampleInstallation()
    }),
  ).rejects.toBe(refusal)

  expect(clear).not.toHaveBeenCalled()
})

it('clears what was deferred after the installation before the example', async () => {
  const events: string[] = []
  vi.spyOn(commands, 'installExampleInstallation').mockResolvedValue(
    installedExample,
  )
  vi.spyOn(commands, 'clearExampleInstallation').mockImplementation(
    async (codes) => {
      events.push('example')
      return codes
    },
  )

  await i18nFixtures({}, async (scope) => {
    scope.defer(async () => {
      events.push('deferred before')
    })
    await scope.exampleInstallation()
    scope.defer(async () => {
      events.push('deferred after')
    })
  })

  expect(events).toEqual(['deferred after', 'example', 'deferred before'])
})

it('returns committed rows by code with example locales', async () => {
  vi.spyOn(commands, 'installExampleInstallation').mockResolvedValue(
    installedExample,
  )

  const scope = createI18nFixtureScope()
  const installation = await scope.exampleInstallation()

  expect(installation).toEqual({
    languages: installedExample.languages,
    countries: installedExample.countries,
    locales: I18N_EXAMPLE_INSTALLATION.locales,
  })
  expect(installation.languages.ru.id).toBe(11)
})

const installedLiveTranslations = {
  languages: {
    ru: { id: 31, code: 'ru', enabled: true },
    he: { id: 32, code: 'he', enabled: true },
  },
  countries: {
    by: { id: 41, code: 'by', enabled: true },
    kz: { id: 42, code: 'kz', enabled: true },
  },
  locales: ['ru', 'he', 'ru-BY', 'ru-KZ'],
}

it('shares the live translation installation across overlapping and settled calls', async () => {
  const install = vi
    .spyOn(commands, 'installExampleInstallation')
    .mockResolvedValue(installedLiveTranslations)
  const clear = vi
    .spyOn(commands, 'clearExampleInstallation')
    .mockImplementation(async (codes) => codes)

  await i18nFixtures({}, async (scope) => {
    const [first, second] = await Promise.all([
      scope.liveTranslations(),
      scope.liveTranslations(),
    ])

    expect(first).toEqual(installedLiveTranslations)
    expect(second).toEqual(installedLiveTranslations)
    expect(await scope.liveTranslations()).toEqual(installedLiveTranslations)
    expect(clear).not.toHaveBeenCalled()
  })

  expect(install).toHaveBeenCalledExactlyOnceWith({
    languages: [
      { code: 'ru', nativeName: 'Русский', rtl: false, enabled: true },
      { code: 'he', nativeName: 'עברית', rtl: true, enabled: true },
    ],
    countries: [
      {
        code: 'by',
        own: true,
        currencySymbol: 'Br',
        currencyCode: 'BYN',
        enabled: true,
      },
      {
        code: 'kz',
        own: true,
        currencySymbol: '₸',
        currencyCode: 'KZT',
        enabled: true,
      },
    ],
    locales: [
      { code: 'ru', manual: true, enabled: true },
      { code: 'he', manual: true, enabled: true },
      { code: 'ru-BY', manual: true, enabled: true },
      { code: 'ru-KZ', manual: true, enabled: true },
    ],
  })
  expect(clear).toHaveBeenCalledTimes(1)
})

it('lets a refused scope retry after the owning scope clears its installation', async () => {
  const refusal = new Error("Language 'ru' already exists.")
  const install = vi
    .spyOn(commands, 'installExampleInstallation')
    .mockResolvedValueOnce(installedLiveTranslations)
    .mockRejectedValueOnce(refusal)
    .mockResolvedValueOnce(installedLiveTranslations)
  const clear = vi
    .spyOn(commands, 'clearExampleInstallation')
    .mockImplementation(async (codes) => codes)
  const owner = createI18nFixtureScope()
  const other = createI18nFixtureScope()

  await owner.liveTranslations()
  await expect(other.liveTranslations()).rejects.toBe(refusal)
  await other.cleanup()
  expect(clear).not.toHaveBeenCalled()

  await owner.cleanup()
  expect(clear).toHaveBeenCalledTimes(1)
  await expect(other.liveTranslations()).resolves.toEqual(
    installedLiveTranslations,
  )
  expect(install).toHaveBeenCalledTimes(3)
  await other.cleanup()
  expect(clear).toHaveBeenCalledTimes(2)
})

it('clears only copied reply codes after an interruption and installs afresh', async () => {
  const reply = {
    languages: { ru: { id: 33, code: 'ru', enabled: true } },
    countries: { kz: { id: 43, code: 'kz', enabled: true } },
    locales: ['ru-KZ'],
  }
  let finish!: (value: typeof installedLiveTranslations) => void
  const pending = new Promise<typeof installedLiveTranslations>((resolve) => {
    finish = resolve
  })
  const install = vi
    .spyOn(commands, 'installExampleInstallation')
    .mockResolvedValueOnce(reply)
    .mockReturnValueOnce(pending)
  const clear = vi
    .spyOn(commands, 'clearExampleInstallation')
    .mockImplementation(async (codes) => codes)
  const interruption = new Error('Interrupted while filling translation names')
  let scope!: I18nFixtureScope

  await expect(
    i18nFixtures({}, async (fixture) => {
      scope = fixture
      const installed = await fixture.liveTranslations()
      delete installed.languages.ru
      delete installed.countries.kz
      installed.locales.pop()
      throw interruption
    }),
  ).rejects.toBe(interruption)

  await scope.cleanup()
  expect(clear).toHaveBeenCalledExactlyOnceWith({
    languages: ['ru'],
    countries: ['kz'],
    locales: ['ru-KZ'],
  })

  const fresh = scope.liveTranslations()
  const cleanup = scope.cleanup()
  finish(installedLiveTranslations)
  await expect(fresh).resolves.toEqual(installedLiveTranslations)
  await cleanup
  expect(install).toHaveBeenCalledTimes(2)
  expect(clear).toHaveBeenCalledTimes(2)
  expect(clear).toHaveBeenLastCalledWith({
    languages: ['ru', 'he'],
    countries: ['by', 'kz'],
    locales: ['ru', 'he', 'ru-BY', 'ru-KZ'],
  })
})
