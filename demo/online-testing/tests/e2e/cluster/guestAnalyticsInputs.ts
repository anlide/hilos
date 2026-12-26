// Keep input values out of the scenario source excerpt in failure reports.
export const guestSource = {
  referrerDomain: null,
  utmSource: null,
  utmMedium: 'email',
  utmCampaign: null,
  utmTerm: null,
  utmContent: null,
}

// Restoration can itself be journaled, so a retry measures a different key.
export const guestSettings = [
  {
    key: 'example_string',
    defaultValue: '',
    values: ['guest arrival', 'guest return'],
  },
  { key: 'example_integer', defaultValue: '0', values: ['1', '2'] },
  { key: 'example_boolean', defaultValue: '0', values: ['1', '0'] },
]

export function guestLandingUrl(baseURL: string): string {
  const landing = new URL('/', baseURL)
  landing.searchParams.set('utm_medium', guestSource.utmMedium)
  return landing.href
}
