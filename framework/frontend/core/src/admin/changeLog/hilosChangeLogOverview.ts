import { z } from 'zod'

import { formatBytes } from '../../format/bytes.js'
import { formatCalendarMonth, formatMoment } from '../../format/moment.js'
import { formatNumber } from '../../format/number.js'
import { isHiddenValue, type Hideable } from '../../state/hiddenValue.js'
import { hideable } from '../../state/hideableSchema.js'

/** Page-data section containing the change-log snapshot. */
export const CHANGE_LOG_OVERVIEW_SECTION = 'changeLogOverview'

const calendarMonthSchema = z.string().regex(/^\d{4}-(?:0[1-9]|1[0-2])$/u)
const changeLogArchiveSummarySchema = z.object({
  batchCount: z.number().int().nonnegative(),
  databaseBytes: z.number().int().nonnegative(),
  fileBytes: z.number().int().nonnegative().nullable(),
  oldestMonth: calendarMonthSchema.nullable(),
})
const retentionMonthsSchema = z.literal([0, 3, 6, 12, 24, 60])
const changeLogRetentionPreviewSchema = z.array(
  z.object({
    months: z.literal([3, 6, 12, 24, 60]),
    batches: z.number().int().nonnegative(),
    newestMonth: calendarMonthSchema.nullable(),
  }),
)

/** Journal snapshot with the additional fields carried only by the Overview. */
export const changeLogOverviewSchema = z.looseObject({
  journalEntries: z.number().int(),
  journalBytes: z.number().int(),
  oldestAt: z.string().nullable(),
  journaledTables: z.array(z.string()),
  liveTables: z.number().int(),
  archive: changeLogArchiveSummarySchema.optional(),
  retentionMonths: hideable(retentionMonthsSchema).optional(),
  retentionPreview: changeLogRetentionPreviewSchema.optional(),
})

/** Validated change-log snapshot. */
export type HilosChangeLogOverview = z.infer<typeof changeLogOverviewSchema>

/** A database retention term in months; zero keeps the journal forever. */
export type HilosChangeLogRetentionMonths = z.infer<
  typeof retentionMonthsSchema
>

/** What each finite term would send to the archive tonight, by ascending term. */
export type HilosChangeLogRetentionPreview = z.infer<
  typeof changeLogRetentionPreviewSchema
>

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

/** The terms the retention window offers, in the order it lists them. */
export const CHANGE_LOG_RETENTION_OPTIONS: readonly {
  readonly months: HilosChangeLogRetentionMonths
  readonly label: string
}[] = [
  { months: 0, label: 'Forever — the default' },
  { months: 3, label: '3 months' },
  { months: 6, label: '6 months' },
  { months: 12, label: '1 year' },
  { months: 24, label: '2 years' },
  { months: 60, label: '5 years' },
]

/** The words of the retention window and of the button that opens it. */
export const CHANGE_LOG_RETENTION_COPY = {
  edit: 'Change',
  title: 'How long to keep the journal in the database',
  intro:
    'Journal entries older than this term leave the database for the archive at night, one batch per month. Nothing is deleted: the archive is kept forever, and any batch can be brought back.',
  /**
   * Name the term in force.
   *
   * @param months The configured term, zero for forever.
   */
  current(months: HilosChangeLogRetentionMonths): string {
    return months === 0
      ? 'Currently: forever'
      : `Currently: ${changeLogRetentionLabel(months)}`
  },
  save: 'Save',
} as const

/**
 * Name a term the way the retention window lists it.
 *
 * @param months The term.
 */
export function changeLogRetentionLabel(
  months: HilosChangeLogRetentionMonths,
): string {
  return (
    CHANGE_LOG_RETENTION_OPTIONS.find((option) => option.months === months)
      ?.label ?? String(months)
  )
}

/**
 * Whether a value is one of the terms the retention window offers.
 *
 * @param value The value to check.
 */
export function isChangeLogRetentionMonths(
  value: unknown,
): value is HilosChangeLogRetentionMonths {
  return CHANGE_LOG_RETENTION_OPTIONS.some((option) => option.months === value)
}

/** The strip under the retention choice: what the chosen term does tonight. */
export interface HilosChangeLogRetentionNotice {
  readonly kind: 'transfer' | 'nothing' | 'forever'
  readonly text: string
}

/**
 * Say what the chosen term does tonight, or null when there is nothing to say.
 *
 * @param selected The term chosen in the window, or the hidden mark.
 * @param current The term in force, the hidden mark, or undefined while unknown.
 * @param preview What each finite term would send to the archive tonight.
 */
export function changeLogRetentionNotice(
  selected: Hideable<HilosChangeLogRetentionMonths>,
  current: Hideable<HilosChangeLogRetentionMonths> | undefined,
  preview: HilosChangeLogRetentionPreview | undefined,
): HilosChangeLogRetentionNotice | null {
  if (isHiddenValue(selected)) return null
  if (selected === 0) {
    return typeof current === 'number' && current !== 0
      ? {
          kind: 'forever',
          text: 'Back to forever, the batches in the archive stay there: they do not return on their own, and you bring back the one you need from its row.',
        }
      : null
  }

  const entry = preview?.find((term) => term.months === selected)
  if (entry === undefined) return null
  if (entry.batches === 0) {
    return {
      kind: 'nothing',
      text: 'Nothing leaves for the archive tonight: no month is older than this term.',
    }
  }

  const month =
    entry.newestMonth === null ? null : formatCalendarMonth(entry.newestMonth)
  if (month === null) return null

  return {
    kind: 'transfer',
    text:
      entry.batches === 1
        ? `Tonight 1 batch will leave for the archive: ${month}. It will not be in the feed or table history until you bring it back.`
        : `Tonight ${formatNumber(entry.batches)} batches will leave for the archive: ${month} and older. They will not be in the feed or table history until you bring the one you need back.`,
  }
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
