const REGIONAL_INDICATOR_OFFSET = 0x1f1e6
const ASCII_A = 65

/**
 * Convert a two-letter ISO country code into its regional indicator flag emoji.
 *
 * @param countryCode Two Latin letters in any case ('ua', 'GB'), or null when there is no country.
 * @returns The two-letter regional indicator emoji, or an empty string if not a valid two-letter code.
 */
export function countryFlag(countryCode: string | null): string {
  if (countryCode === null || !/^[a-zA-Z]{2}$/.test(countryCode)) {
    return ''
  }

  const upper = countryCode.toUpperCase()
  const first = upper.charCodeAt(0) - ASCII_A
  const second = upper.charCodeAt(1) - ASCII_A

  return String.fromCodePoint(
    REGIONAL_INDICATOR_OFFSET + first,
    REGIONAL_INDICATOR_OFFSET + second,
  )
}
