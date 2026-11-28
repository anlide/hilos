import { describe, expect, it } from 'vitest'
import { countryFlag } from '../../src/language/countryFlag.js'

describe('countryFlag', () => {
  it('converts two-letter country codes in any case to regional indicator flags', () => {
    expect(countryFlag('ua')).toBe('🇺🇦')
    expect(countryFlag('UA')).toBe('🇺🇦')
    expect(countryFlag('Ua')).toBe('🇺🇦')
    expect(countryFlag('uA')).toBe('🇺🇦')
    expect(countryFlag('gb')).toBe('🇬🇧')
    expect(countryFlag('GB')).toBe('🇬🇧')
    expect(countryFlag('us')).toBe('🇺🇸')
    expect(countryFlag('US')).toBe('🇺🇸')
    expect(countryFlag('de')).toBe('🇩🇪')
  })

  it('returns empty string for non-two-letter or non-alpha inputs', () => {
    expect(countryFlag('')).toBe('')
    expect(countryFlag('u')).toBe('')
    expect(countryFlag('usa')).toBe('')
    expect(countryFlag('1a')).toBe('')
    expect(countryFlag('12')).toBe('')
    expect(countryFlag('ua-UA')).toBe('')
  })
})
