// The arrival this document was loaded by: the external domain it came from and
// its five UTM labels, sent to analytics without the application asking. The key
// and the fields live in the closure of one binding and go away with the document.
// No other tab or process needs them, so neither browser storage nor shared
// runtime state holds them (docs/agents/framework-first.md).
import {
  normalizeCampaignLabel,
  normalizeReferrerDomain,
} from '../connection/analyticsEntry.js'
import { type HilosConnection } from '../connection/HilosConnection.js'

/** Random bytes in an arrival key. */
const ENTRY_KEY_BYTES = 16

/** One arrival as the connection's sender takes it. */
type BrowserEntry = Parameters<HilosConnection['sendAnalyticsEntry']>[0]

/**
 * Mint an arrival key from the platform's secure random source.
 *
 * @returns {@link ENTRY_KEY_BYTES} random bytes encoded as lowercase hex.
 */
function mintEntryKey(): string {
  const bytes = crypto.getRandomValues(new Uint8Array(ENTRY_KEY_BYTES))

  return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join(
    '',
  )
}

/**
 * The host of an HTTP(S) address without its port and final dot.
 *
 * @param address The address to read.
 * @returns The host in the URL parser's lowercase form, or null for anything else.
 */
function httpHost(address: string): string | null {
  try {
    const { protocol, hostname } = new URL(address)

    return protocol === 'http:' || protocol === 'https:'
      ? hostname.replace(/\.$/, '')
      : null
  } catch {
    return null
  }
}

/**
 * Read the arrival off the browser's own record of this document's load.
 *
 * The record keeps the address the document was loaded from. The current
 * location does not: the navigator rewrites it to a bare path. A reload, a
 * return through history and a referrer on the document's own host are not
 * arrivals. The hosts are compared before the domain check: that check refuses
 * IP addresses, so an internal link on one would pass for an unknown source.
 *
 * @returns The arrival under a new key, or null when this load is not one or
 *   the browser cannot say.
 */
function readBrowserEntry(): BrowserEntry | null {
  try {
    const [navigation] = performance.getEntriesByType(
      'navigation',
    ) as PerformanceNavigationTiming[]
    if (navigation?.type !== 'navigate') {
      return null
    }
    const address = navigation.name
    const { searchParams } = new URL(address)
    const referrerHost = httpHost(document.referrer)
    if (referrerHost !== null && referrerHost === httpHost(address)) {
      return null
    }
    const label = (parameter: string): string | null => {
      const values = searchParams.getAll(parameter)

      return values.length === 1 ? normalizeCampaignLabel(values[0]) : null
    }

    return {
      entryKey: mintEntryKey(),
      referrerDomain: normalizeReferrerDomain(referrerHost),
      utmSource: label('utm_source'),
      utmMedium: label('utm_medium'),
      utmCampaign: label('utm_campaign'),
      utmTerm: label('utm_term'),
      utmContent: label('utm_content'),
    }
  } catch {
    // A browser without these APIs, or one that refuses them, reports nothing.
    // The error is dropped whole: its text may quote the address.
    return null
  }
}

/**
 * Send this document's arrival once on every connection that allows it.
 *
 * The first welcome decides for the document's whole life. Without analytics
 * enabled, or under protected mode, the source is never read, whatever later
 * welcomes say. With it, the source is read right then and only then, and every
 * later connection whose welcome enables analytics gets the same key and fields.
 * A repeated welcome on one socket sends nothing. Delivery is not confirmed, and
 * a failed send waits for the next connection rather than for a timer.
 *
 * @param connection The application's connection, before it is opened.
 */
export function bindBrowserEntry(connection: HilosConnection): void {
  // Undefined until the first welcome, null once this arrival is ruled out.
  let entry: BrowserEntry | null | undefined
  let welcomed = false

  connection.on('state', (state) => {
    if (state === 'connected') {
      welcomed = false
    }
  })
  connection.on('handshake', ({ analyticsEnabled }) => {
    if (welcomed) {
      return
    }
    welcomed = true
    if (entry === undefined) {
      entry =
        analyticsEnabled && !connection.protectedMode.active
          ? readBrowserEntry()
          : null
    }
    if (entry === null || !analyticsEnabled) {
      return
    }
    try {
      connection.sendAnalyticsEntry(entry)
    } catch {
      // A socket that throws must not stop the listeners after this one.
    }
  })
}
