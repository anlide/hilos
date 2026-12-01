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

it('creates roots before dependents and tears down in reverse order', async () => {
  const langIds: Record<string, number> = Object.fromEntries(
    I18N_EXAMPLE_INSTALLATION.languages.map((l, i) => [l.code, 10 + i]),
  )
  const countryIds: Record<string, number> = Object.fromEntries(
    I18N_EXAMPLE_INSTALLATION.countries
      .filter((c) => c.own)
      .map((c, i) => [c.code, 20 + i]),
  )
  const localeIds: Record<string, number> = Object.fromEntries(
    I18N_EXAMPLE_INSTALLATION.locales
      .filter((l) => 'manual' in l && l.manual)
      .map((l, i) => [l.code, 30 + i]),
  )

  const events: string[] = []
  let inTeardown = false

  const createLanguageCalls: unknown[] = []
  vi.spyOn(commands, 'createLanguage').mockImplementation(async (options) => {
    createLanguageCalls.push(options)
    events.push(`create:language:${options.code}`)
    return {
      id: langIds[options.code],
      code: options.code,
      enabled: options.enabled ?? false,
    }
  })

  const createCountryCalls: unknown[] = []
  vi.spyOn(commands, 'createCountry').mockImplementation(async (options) => {
    createCountryCalls.push(options)
    events.push(`create:country:${options.code}`)
    return {
      id: countryIds[options.code],
      code: options.code,
      enabled: options.enabled ?? false,
    }
  })

  const createLocaleCalls: unknown[] = []
  vi.spyOn(commands, 'createLocale').mockImplementation(async (options) => {
    createLocaleCalls.push(options)
    const code = options.countryId ? 'ru-KZ' : 'de'
    events.push(`create:locale:${code}`)
    return {
      id: localeIds[code],
      code,
      enabled: options.enabled ?? false,
    }
  })

  const switchLocaleOnCalls: string[] = []
  vi.spyOn(commands, 'switchLocaleOn').mockImplementation(async (code) => {
    switchLocaleOnCalls.push(code)
    events.push(`switch:locale:${code}`)
  })

  vi.mocked(commands.clearLocale).mockImplementation(async (code) => {
    events.push(
      inTeardown ? `teardown:locale:${code}` : `reserve-clear:locale:${code}`,
    )
    return { code }
  })
  vi.mocked(commands.clearCountry).mockImplementation(async (code) => {
    events.push(
      inTeardown ? `teardown:country:${code}` : `reserve-clear:country:${code}`,
    )
    return { code }
  })
  vi.mocked(commands.clearLanguage).mockImplementation(async (code) => {
    events.push(
      inTeardown
        ? `teardown:language:${code}`
        : `reserve-clear:language:${code}`,
    )
    return { code }
  })

  await i18nFixtures({}, async (scope) => {
    await scope.exampleInstallation()
    inTeardown = true
  })

  expect(createLanguageCalls).toEqual(
    I18N_EXAMPLE_INSTALLATION.languages.map((l) => ({
      code: l.code,
      nativeName: l.nativeName,
      enabled: l.enabled,
    })),
  )

  expect(createCountryCalls).toEqual(
    I18N_EXAMPLE_INSTALLATION.countries
      .filter((c) => c.own)
      .map((c) => ({
        code: c.code,
        currencySymbol: c.currencySymbol,
        currencyCode: c.currencyCode,
        enabled: c.enabled,
      })),
  )

  expect(createLocaleCalls).toEqual(
    I18N_EXAMPLE_INSTALLATION.locales
      .filter((l) => 'manual' in l && l.manual)
      .map((l) => {
        const [langCode, countryPart] = l.code.split('-')
        return {
          languageId: langIds[langCode],
          countryId: countryPart ? countryIds[countryPart.toLowerCase()] : null,
          enabled: l.enabled,
        }
      }),
  )

  expect(switchLocaleOnCalls).toEqual(
    I18N_EXAMPLE_INSTALLATION.locales
      .filter((l) => !('manual' in l && l.manual) && l.enabled)
      .map((l) => l.code),
  )

  const expectedSetup: string[] = []
  for (const lang of I18N_EXAMPLE_INSTALLATION.languages) {
    expectedSetup.push(`create:language:${lang.code}`)
  }
  for (const country of I18N_EXAMPLE_INSTALLATION.countries) {
    if (country.own) {
      expectedSetup.push(`create:country:${country.code}`)
    }
  }
  for (const loc of I18N_EXAMPLE_INSTALLATION.locales) {
    if ('manual' in loc && loc.manual) {
      expectedSetup.push(`create:locale:${loc.code}`)
    } else {
      if ('reserved' in loc && loc.reserved) {
        expectedSetup.push(`reserve-clear:locale:${loc.code}`)
      }
      if (loc.enabled) {
        expectedSetup.push(`switch:locale:${loc.code}`)
      }
    }
  }

  const expectedTeardown: string[] = []
  for (const lang of I18N_EXAMPLE_INSTALLATION.languages) {
    expectedTeardown.push(`teardown:language:${lang.code}`)
  }
  for (const country of I18N_EXAMPLE_INSTALLATION.countries) {
    if (country.own) {
      expectedTeardown.push(`teardown:country:${country.code}`)
    }
  }
  for (const loc of I18N_EXAMPLE_INSTALLATION.locales) {
    if ('manual' in loc && loc.manual) {
      expectedTeardown.push(`teardown:locale:${loc.code}`)
    } else {
      if ('reserved' in loc && loc.reserved) {
        expectedTeardown.push(`teardown:locale:${loc.code}`)
      }
      if (loc.enabled && !('reserved' in loc && loc.reserved)) {
        expectedTeardown.push(`teardown:locale:${loc.code}`)
      }
    }
  }
  expectedTeardown.reverse()

  const setupEvents = events.filter(
    (e) =>
      e.startsWith('create:') ||
      e.startsWith('switch:') ||
      e.startsWith('reserve-clear:'),
  )
  const teardownEvents = events.filter((e) => e.startsWith('teardown:'))

  expect(setupEvents).toEqual(expectedSetup)
  expect(teardownEvents).toEqual(expectedTeardown)
})

it('reserves en-GB and en-US before switching them on', async () => {
  const events: string[] = []
  let inTeardown = false

  vi.spyOn(commands, 'createLanguage').mockResolvedValue({
    id: 1,
    code: 'ru',
    enabled: true,
  })
  vi.spyOn(commands, 'createCountry').mockResolvedValue({
    id: 1,
    code: 'by',
    enabled: false,
  })
  vi.spyOn(commands, 'createLocale').mockResolvedValue({
    id: 1,
    code: 'de',
    enabled: true,
  })
  vi.mocked(commands.clearLocale).mockImplementation(async (code) => {
    events.push(inTeardown ? `teardown:${code}` : `clear:${code}`)
    return { code }
  })
  vi.spyOn(commands, 'switchLocaleOn').mockImplementation(async (code) => {
    events.push(`switch:${code}`)
  })

  const scope = createI18nFixtureScope()
  await scope.exampleInstallation()
  inTeardown = true
  await scope.cleanup()

  const reservedLocales = I18N_EXAMPLE_INSTALLATION.locales.filter(
    (l) => 'reserved' in l && l.reserved,
  )

  for (const loc of reservedLocales) {
    const clearIndex = events.indexOf(`clear:${loc.code}`)
    const switchIndex = events.indexOf(`switch:${loc.code}`)
    const teardownIndex = events.indexOf(`teardown:${loc.code}`)

    expect(clearIndex).toBeGreaterThanOrEqual(0)
    expect(switchIndex).toBeGreaterThanOrEqual(0)
    expect(clearIndex).toBeLessThan(switchIndex)
    expect(teardownIndex).toBeGreaterThan(switchIndex)

    expect(events.filter((e) => e === `clear:${loc.code}`)).toHaveLength(1)
    expect(events.filter((e) => e === `teardown:${loc.code}`)).toHaveLength(1)
  }
})

it('cleans only successful setup and does not claim failed row when installation refuses', async () => {
  const refusal = new Error('Occupied country kz')
  vi.spyOn(commands, 'createLanguage').mockImplementation(async (options) => ({
    id: 1,
    code: options.code,
    enabled: options.enabled ?? false,
  }))
  vi.spyOn(commands, 'createCountry').mockImplementation(async (options) => {
    if (options.code === 'kz') {
      throw refusal
    }
    return { id: 2, code: options.code, enabled: options.enabled ?? false }
  })

  await expect(
    i18nFixtures({}, async (scope) => {
      await scope.exampleInstallation()
    }),
  ).rejects.toBe(refusal)

  expect(commands.clearCountry).toHaveBeenCalledExactlyOnceWith('by')
  expect(commands.clearCountry).not.toHaveBeenCalledWith('kz')
  expect(commands.clearLanguage).toHaveBeenCalledTimes(
    I18N_EXAMPLE_INSTALLATION.languages.length,
  )
  for (const lang of I18N_EXAMPLE_INSTALLATION.languages) {
    expect(commands.clearLanguage).toHaveBeenCalledWith(lang.code)
  }
  expect(commands.clearLocale).not.toHaveBeenCalled()
})

it('returns committed rows by code with example locales', async () => {
  const langRows: Record<
    string,
    { id: number; code: string; enabled: boolean }
  > = Object.fromEntries(
    I18N_EXAMPLE_INSTALLATION.languages.map((l, i) => [
      l.code,
      { id: 101 + i, code: l.code, enabled: l.enabled },
    ]),
  )
  const countryRows: Record<
    string,
    { id: number; code: string; enabled: boolean }
  > = Object.fromEntries(
    I18N_EXAMPLE_INSTALLATION.countries
      .filter((c) => c.own)
      .map((c, i) => [
        c.code,
        { id: 201 + i, code: c.code, enabled: c.enabled },
      ]),
  )

  vi.spyOn(commands, 'createLanguage').mockImplementation(
    async (options) => langRows[options.code],
  )
  vi.spyOn(commands, 'createCountry').mockImplementation(
    async (options) => countryRows[options.code],
  )
  vi.spyOn(commands, 'createLocale').mockImplementation(async (options) => {
    if (options.countryId === null) {
      expect(options.languageId).toBe(langRows.de.id)
    } else {
      expect(options.languageId).toBe(langRows.ru.id)
      expect(options.countryId).toBe(countryRows.kz.id)
    }
    const code = options.countryId ? 'ru-KZ' : 'de'
    return { id: 301, code, enabled: options.enabled ?? false }
  })
  vi.spyOn(commands, 'switchLocaleOn').mockResolvedValue()

  const scope = createI18nFixtureScope()
  const installation = await scope.exampleInstallation()

  expect(installation).toEqual({
    languages: langRows,
    countries: countryRows,
    locales: I18N_EXAMPLE_INSTALLATION.locales,
  })
})
