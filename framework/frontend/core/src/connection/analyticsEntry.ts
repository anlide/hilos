// The checks of a browser arrival's source fields, shared by the automatic
// collector (bootstrap/browserEntry.ts), which keeps their result for the whole
// document, and HilosConnection.sendAnalyticsEntry(), which also takes fields
// from a caller. A normalized value passes them again unchanged.

/** Normalize a standalone DNS name. The server compares it with the Upgrade Origin. */
export function normalizeReferrerDomain(value: unknown): string | null {
  if (typeof value !== 'string') return null
  const domain = value.endsWith('.') ? value.slice(0, -1) : value
  if (domain.length > 253) return null
  const labels = domain.split('.')
  if (
    !labels.every((label) =>
      /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i.test(label),
    )
  )
    return null
  if (
    labels.length === 4 &&
    labels.every(
      (label) => /^(?:0|[1-9][0-9]{0,2})$/.test(label) && Number(label) <= 255,
    )
  ) {
    return null
  }
  return domain.toLowerCase()
}

/** Match the individual campaign label checks in PHP AnalyticsBrowserEntry. */
export function normalizeCampaignLabel(value: unknown): string | null {
  if (typeof value !== 'string' || /[\p{Cc}\p{Cs}\p{Zl}\p{Zp}]/u.test(value))
    return null
  const label = value.replace(/^\p{Zs}+|\p{Zs}+$/gu, '')
  if (label === '' || Array.from(label).length > 255) return null
  if (
    /[/\\?#]|\b[a-z][a-z0-9+.-]*:[^\s]|[&;]\s*[^\s&;=]+\s*=|%(?:23|26|2f|3a|3b|3d|3f|40|5b|5c|5d)/iu.test(
      label,
    )
  ) {
    return null
  }
  return label
}
