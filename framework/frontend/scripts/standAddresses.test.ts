import { afterEach, describe, expect, it, vi } from 'vitest'

import { standAddresses } from './standAddresses.mjs'

function declareStand(primary?: string, additional?: string): void {
  vi.stubEnv('BASE_URL', primary)
  vi.stubEnv('STAND_ADDITIONAL_ORIGINS', additional)
}

afterEach(() => {
  vi.unstubAllEnvs()
})

describe('standAddresses', () => {
  it('reads the primary address and the additional ones in the declared order', () => {
    declareStand(
      'https://nginx.example.test',
      'https://site.example.test,https://ws.site.example.test:8443',
    )

    expect(standAddresses()).toEqual({
      primary: 'https://nginx.example.test',
      additional: [
        'https://site.example.test',
        'https://ws.site.example.test:8443',
      ],
    })
  })

  it('drops a trailing slash from every address', () => {
    declareStand(
      'https://nginx.example.test/',
      'https://site.example.test/, https://other.example.test/',
    )

    expect(standAddresses()).toEqual({
      primary: 'https://nginx.example.test',
      additional: ['https://site.example.test', 'https://other.example.test'],
    })
  })

  it.each([undefined, '', '  '])(
    'has no additional address when the runner declares none (%s)',
    (additional) => {
      declareStand('https://nginx.example.test', additional)

      expect(standAddresses().additional).toEqual([])
    },
  )

  it.each([undefined, '', '  '])(
    'requires the primary address (%s)',
    (primary) => {
      declareStand(primary, 'https://site.example.test')

      expect(() => standAddresses()).toThrow('BASE_URL is not set')
    },
  )

  it.each([
    'site.example.test',
    'https://site.example.test/profile',
    'https://site.example.test?tab=1',
    'https://site.example.test:port',
  ])('refuses an address that is not an origin: %s', (entry) => {
    const refusal = (name: string) =>
      `${name} holds "${entry}", which is not an origin`

    declareStand(entry)
    expect(() => standAddresses()).toThrow(refusal('BASE_URL'))

    declareStand(
      'https://nginx.example.test',
      `https://other.example.test,${entry}`,
    )
    expect(() => standAddresses()).toThrow(refusal('STAND_ADDITIONAL_ORIGINS'))
  })

  it('refuses an empty entry in the list', () => {
    declareStand('https://nginx.example.test', 'https://site.example.test,')

    expect(() => standAddresses()).toThrow('STAND_ADDITIONAL_ORIGINS holds ""')
  })

  it('reads the environment afresh on every call', () => {
    declareStand('https://first.example.test')
    expect(standAddresses().primary).toBe('https://first.example.test')

    declareStand('https://second.example.test')
    expect(standAddresses().primary).toBe('https://second.example.test')
  })
})
