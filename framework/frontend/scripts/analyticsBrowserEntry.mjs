// The analytics section agent's count of loaded browser entries, asked over the
// daemon command channel. The Playwright runner has no PHP and no database, so a
// spec that watched a tab send its arrival asks here whether the journal's writer
// has loaded it. The caller binds the stand's address and rotates the journal
// first; this module owns the request, its limits and the reading of the reply.
//
// No message built here quotes the request or the reply: a failure lands in the
// run's log, and neither the keys nor the source fields belong there.

const BROWSER_ENTRY_COMMAND = 'test:analytics:browser-entry'

// The command's own limits, counted before it drops repeats
// (docs/agents/cli/commands.md, "Analytics browser entry count").
const MAX_ENTRY_KEYS = 16
const ENTRY_KEY = /^[0-9a-f]{32}$/

/**
 * Where one arrival came from, as its frame and its journal row carry it. Every
 * field is required, and null says the arrival has no such value.
 *
 * @typedef {object} AnalyticsBrowserEntrySource
 * @property {string | null} referrerDomain
 * @property {string | null} utmSource
 * @property {string | null} utmMedium
 * @property {string | null} utmCampaign
 * @property {string | null} utmTerm
 * @property {string | null} utmContent
 */

/**
 * Count the loaded browser entries that carry one of the keys and exactly this source.
 *
 * Zero means only that the agent looked and found nothing. A refusal rejects with
 * the server's words, and a reply that is not a possible count rejects too, so
 * neither can pass for an entry that has not been loaded yet.
 *
 * @param {(command: string, payload: Record<string, unknown>) => Promise<Record<string, unknown>>} sendCommand
 *   The stand's command-channel request function.
 * @param {readonly string[]} entryKeys The key of every frame observed, repeats included, 1–16 in all.
 * @param {AnalyticsBrowserEntrySource} source The source each counted entry must carry.
 * @returns {Promise<number>} How many entries match, at most one for each distinct key.
 * @throws {Error} When the keys do not fit one request, the command is refused or
 *   the reply is not a count.
 */
export async function countAnalyticsBrowserEntries(
  sendCommand,
  entryKeys,
  { referrerDomain, utmSource, utmMedium, utmCampaign, utmTerm, utmContent },
) {
  if (entryKeys.length < 1 || entryKeys.length > MAX_ENTRY_KEYS) {
    throw new Error(
      `Analytics browser-entry probe takes 1–${MAX_ENTRY_KEYS} keys, not ${entryKeys.length}`,
    )
  }
  if (!entryKeys.every((entryKey) => ENTRY_KEY.test(entryKey))) {
    throw new Error('Analytics browser-entry probe got a malformed key')
  }

  const { count, ...rest } = await sendCommand(BROWSER_ENTRY_COMMAND, {
    entryKeys,
    referrerDomain,
    utmSource,
    utmMedium,
    utmCampaign,
    utmTerm,
    utmContent,
  })
  if (
    typeof count !== 'number' ||
    !Number.isInteger(count) ||
    count < 0 ||
    count > new Set(entryKeys).size ||
    Object.keys(rest).length > 0
  ) {
    throw new Error('Invalid analytics browser-entry probe reply')
  }

  return count
}
