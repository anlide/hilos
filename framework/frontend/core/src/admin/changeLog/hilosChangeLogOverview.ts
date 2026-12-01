import { z } from 'zod'

import { formatBytes } from '../../format/bytes.js'
import { formatCalendarMonth, formatMoment } from '../../format/moment.js'
import { formatNumber } from '../../format/number.js'
import { hideable } from '../../state/hideableSchema.js'

/** Page-data section containing the change-log snapshot. */
export const CHANGE_LOG_OVERVIEW_SECTION = 'changeLogOverview'

const changeLogArchiveSummarySchema = z.object({
  batchCount: z.number().int().nonnegative(),
  databaseBytes: z.number().int().nonnegative(),
  fileBytes: z.number().int().nonnegative().nullable(),
  oldestMonth: z
    .string()
    .regex(/^\d{4}-(?:0[1-9]|1[0-2])$/u)
    .nullable(),
})
const retentionMonthsSchema = z.literal([0, 3, 6, 12, 24, 60])

/** Journal snapshot with the additional fields carried only by the Overview. */
export const changeLogOverviewSchema = z.looseObject({
  journalEntries: z.number().int(),
  journalBytes: z.number().int(),
  oldestAt: z.string().nullable(),
  journaledTables: z.array(z.string()),
  liveTables: z.number().int(),
  archive: changeLogArchiveSummarySchema.optional(),
  retentionMonths: hideable(retentionMonthsSchema).optional(),
})

/** Validated change-log snapshot. */
export type HilosChangeLogOverview = z.infer<typeof changeLogOverviewSchema>

/** Explains where the journal comes from and what this section can do. */
export const CHANGE_LOG_SECTION_NOTE =
  "Database triggers write the journal, and the code decides what goes in: the entity's journal label and its column exceptions. The journal lives in its own database beside the main one. This section reads it — there is nothing to switch on or off here."

/** Label of the journal-database tile. */
export const CHANGE_LOG_TILE_JOURNAL_LABEL = 'In the journal database'
/** Label of the archive tile and its link. */
export const CHANGE_LOG_TILE_ARCHIVE_LABEL = 'In archive'
/** Label of the tracked-table tile. */
export const CHANGE_LOG_TILE_TRACKED_LABEL = 'Tracked'
/** Note below the tracked-table figure. */
export const CHANGE_LOG_TILE_TRACKED_NOTE = 'tables with the journal label'
/** Link text for the tracked-tables page when no table is tracked. */
export const CHANGE_LOG_OPEN_TABLES_LABEL = 'Open tables'
/** Heading of the database retention section. */
export const CHANGE_LOG_RETENTION_HEADING = 'Database retention'

/**
 * Validate the page-data section before a view reads its figures.
 *
 * @param raw Untrusted page data.
 */
export function readHilosChangeLogOverview(
  raw: unknown,
): HilosChangeLogOverview | null {
  const parsed = changeLogOverviewSchema.safeParse(raw)
  return parsed.success ? parsed.data : null
}

/**
 * Format the exact journal-entry count compactly in the separators of the
 * tab's region.
 *
 * @param entries Number of journal rows.
 */
export function formatChangeLogEntries(entries: number): string {
  return formatNumber(entries, { compact: true })
}

/**
 * Describe journal size and its first entry.
 *
 * @param overview Journal snapshot.
 */
export function changeLogJournalNote(overview: HilosChangeLogOverview): string {
  if (overview.oldestAt === null) return 'nothing recorded yet'
  const since =
    formatMoment(overview.oldestAt, { kind: 'monthYear' }) ?? 'Invalid Date'
  return `${formatBytes(overview.journalBytes)} · since ${since}`
}

/**
 * Write the archive tile's count and the two measures shown when it has batches.
 *
 * @param archive Archive summary, if the response carries one.
 */
export function formatChangeLogArchive(
  archive: HilosChangeLogOverview['archive'],
): { count: string; databaseNote?: string; fileNote?: string } {
  if (archive === undefined) return { count: '—' }
  if (archive.batchCount === 0) return { count: 'Empty' }

  const batchLabel = archive.batchCount === 1 ? 'batch' : 'batches'
  const weight = formatBytes(archive.databaseBytes)
  const since = archive.oldestMonth
    ? formatCalendarMonth(archive.oldestMonth)
    : null
  const files =
    archive.fileBytes === null ? '—' : formatBytes(archive.fileBytes)

  return {
    count: `${formatNumber(archive.batchCount)} ${batchLabel}`,
    databaseNote: `Database weight: ${weight}${since === null ? '' : ` · since ${since}`}`,
    fileNote: `Files: ${files}`,
  }
}

/**
 * Describe the effective rule for retaining journal batches in the database.
 *
 * @param months The configured duration, zero for forever, or undefined while waiting.
 */
export function formatChangeLogRetention(
  months: z.infer<typeof retentionMonthsSchema> | undefined,
): string {
  if (months === undefined) return '—'
  if (months === 0) return 'Keep forever'

  const duration = months < 12 ? months : months / 12
  const unit = months < 12 ? 'months' : duration === 1 ? 'year' : 'years'
  return `Keep in the database for ${formatNumber(duration)} ${unit}; older batches go to the archive`
}

/**
 * Show how many live database tables carry the journal label.
 *
 * @param overview Journal snapshot.
 */
export function formatChangeLogCoverage(
  overview: HilosChangeLogOverview,
): string {
  return `${overview.journaledTables.length} of ${overview.liveTables}`
}

/**
 * Distinguish an installation with no journaled tables from an empty journal.
 *
 * @param overview Journal snapshot, or null before page data arrives.
 */
export function changeLogFeedEmpty(overview: HilosChangeLogOverview | null): {
  kind: 'untracked' | 'empty'
  title: string
  hint: string
} {
  return overview !== null && overview.journaledTables.length === 0
    ? {
        kind: 'untracked',
        title: 'No table is tracked',
        hint: 'No entity carries the journal label, so no journal triggers exist and nothing is written.',
      }
    : {
        kind: 'empty',
        title: 'Nothing recorded yet',
        hint: 'The tracked tables have not changed since the journal started.',
      }
}
