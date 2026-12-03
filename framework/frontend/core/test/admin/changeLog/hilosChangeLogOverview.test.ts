import { applyServerTime } from '../../../src/session/serverClock.js'
import { HIDDEN_VALUE } from '../../../src/state/hiddenValue.js'
import { hilosTimeZone } from '../../../src/timeZone/timeZoneState.js'
import { describe, expect, it, vi } from 'vitest'

import {
  CHANGE_LOG_OPEN_TABLES_LABEL,
  CHANGE_LOG_OVERVIEW_SECTION,
  CHANGE_LOG_RETENTION_COPY,
  CHANGE_LOG_RETENTION_OPTIONS,
  CHANGE_LOG_SECTION_NOTE,
  CHANGE_LOG_TILE_JOURNAL_LABEL,
  CHANGE_LOG_TILE_TRACKED_LABEL,
  CHANGE_LOG_TILE_TRACKED_NOTE,
  changeLogFeedEmpty,
  changeLogJournalNote,
  changeLogRetentionNotice,
  formatChangeLogArchive,
  formatChangeLogCoverage,
  formatChangeLogEntries,
  formatChangeLogRetention,
  readHilosChangeLogOverview,
  type HilosChangeLogOverview,
  type HilosChangeLogRetentionPreview,
} from '../../../src/admin/changeLog/hilosChangeLogOverview.js'

const overview: HilosChangeLogOverview = {
  journalEntries: 1234,
  journalBytes: 2048,
  oldestAt: '2026-01-15T12:00:00.000Z',
  journaledTables: ['bot', 'hilos_user'],
  liveTables: 10,
}
const archive = {
  batchCount: 1234,
  databaseBytes: 2048,
  fileBytes: 1024,
  oldestMonth: '2025-09',
}
const preview: HilosChangeLogRetentionPreview = [
  { months: 3, batches: 1234, newestMonth: '2026-08' },
  { months: 6, batches: 1, newestMonth: '2026-05' },
  { months: 12, batches: 0, newestMonth: null },
  { months: 24, batches: 0, newestMonth: null },
  { months: 60, batches: 0, newestMonth: null },
]

describe('change-log overview', () => {
  it('reads a valid page-data section and rejects malformed or missing data', () => {
    expect(readHilosChangeLogOverview(overview)).toEqual(overview)
    expect(
      readHilosChangeLogOverview({ ...overview, journalBytes: '2048' }),
    ).toBeNull()
    expect(
      readHilosChangeLogOverview({ ...overview, journaledTables: 2 }),
    ).toBeNull()
    expect(readHilosChangeLogOverview(null)).toBeNull()
  })

  it('reads the new overview fields and rejects invalid archive and retention values', () => {
    const extended = { ...overview, archive, retentionMonths: 0 }
    expect(readHilosChangeLogOverview(extended)).toEqual(extended)
    const empty = {
      batchCount: 0,
      databaseBytes: 0,
      fileBytes: null,
      oldestMonth: null,
    }
    expect(
      readHilosChangeLogOverview({ ...extended, archive: empty })?.archive,
    ).toEqual(empty)
    for (const invalid of [
      { batchCount: 0.5 },
      { databaseBytes: -1 },
      { fileBytes: '1024' },
      { fileBytes: -1 },
      { oldestMonth: '2025-9' },
      { oldestMonth: '2025-13' },
    ]) {
      expect(
        readHilosChangeLogOverview({
          ...extended,
          archive: { ...archive, ...invalid },
        }),
      ).toBeNull()
    }
    expect(
      readHilosChangeLogOverview({ ...extended, retentionMonths: 18 }),
    ).toBeNull()
    expect(
      readHilosChangeLogOverview({ ...extended, retentionMonths: '12' }),
    ).toBeNull()
  })

  it('reads the retention preview and rejects an unknown term, a negative count or a malformed month', () => {
    const extended = {
      ...overview,
      retentionMonths: 6,
      retentionPreview: preview,
    }
    expect(readHilosChangeLogOverview(extended)).toEqual(extended)
    expect(
      readHilosChangeLogOverview({ ...extended, retentionPreview: [] })
        ?.retentionPreview,
    ).toEqual([])
    for (const invalid of [
      { months: 0 },
      { months: 18 },
      { batches: -1 },
      { batches: 0.5 },
      { newestMonth: '2026-8' },
      { newestMonth: '2026-13' },
    ]) {
      expect(
        readHilosChangeLogOverview({
          ...extended,
          retentionPreview: [{ ...preview[0], ...invalid }],
        }),
      ).toBeNull()
    }
  })

  it('preserves the public snapshot when the retention setting is hidden', () => {
    const snapshot = { ...overview, archive, retentionMonths: HIDDEN_VALUE }
    const parsed = readHilosChangeLogOverview({
      ...snapshot,
      retentionMonths: { ...HIDDEN_VALUE },
    })
    expect(parsed).toEqual(snapshot)
    expect(parsed?.retentionMonths).toBe(HIDDEN_VALUE)
  })

  it('formats both archive sizes and keeps the calendar month in the reader zone', () => {
    const zone = vi
      .spyOn(hilosTimeZone, 'get')
      .mockReturnValue('America/Los_Angeles')
    try {
      expect(formatChangeLogArchive(archive)).toEqual({
        count: '1,234 batches',
        databaseNote: 'Database weight: 2.0 KB · since September 2025',
        fileNote: 'Files: 1.0 KB',
      })
      expect(
        formatChangeLogArchive({
          ...archive,
          batchCount: 1,
          fileBytes: 0,
          oldestMonth: null,
        }),
      ).toEqual({
        count: '1 batch',
        databaseNote: 'Database weight: 2.0 KB',
        fileNote: 'Files: 0 B',
      })
      expect(formatChangeLogArchive(undefined)).toEqual({ count: '—' })
    } finally {
      zone.mockRestore()
    }
  })

  it('distinguishes unknown and unlimited retention from every finite duration', () => {
    expect(formatChangeLogRetention(undefined)).toBe('—')
    expect(formatChangeLogRetention(0)).toBe('Keep forever')
    for (const [months, duration] of [
      [3, '3 months'],
      [6, '6 months'],
      [12, '1 year'],
      [24, '2 years'],
      [60, '5 years'],
    ] as const) {
      expect(formatChangeLogRetention(months)).toBe(
        `Keep in the database for ${duration}; older batches go to the archive`,
      )
    }
  })

  it('lists the retention terms and names the one in force', () => {
    expect(CHANGE_LOG_RETENTION_OPTIONS).toEqual([
      { months: 0, label: 'Forever — the default' },
      { months: 3, label: '3 months' },
      { months: 6, label: '6 months' },
      { months: 12, label: '1 year' },
      { months: 24, label: '2 years' },
      { months: 60, label: '5 years' },
    ])
    expect(CHANGE_LOG_RETENTION_COPY.edit).toBe('Change')
    expect(CHANGE_LOG_RETENTION_COPY.title).toBe(
      'How long to keep the journal in the database',
    )
    expect(CHANGE_LOG_RETENTION_COPY.intro).toBe(
      'Journal entries older than this term leave the database for the archive at night, one batch per month. Nothing is deleted: the archive is kept forever, and any batch can be brought back.',
    )
    expect(CHANGE_LOG_RETENTION_COPY.save).toBe('Save')
    expect(CHANGE_LOG_RETENTION_COPY.current(0)).toBe('Currently: forever')
    expect(CHANGE_LOG_RETENTION_COPY.current(3)).toBe('Currently: 3 months')
    expect(CHANGE_LOG_RETENTION_COPY.current(12)).toBe('Currently: 1 year')
    expect(CHANGE_LOG_RETENTION_COPY.current(60)).toBe('Currently: 5 years')
  })

  it('says what the chosen term sends to the archive tonight, in the reader zone', () => {
    const zone = vi
      .spyOn(hilosTimeZone, 'get')
      .mockReturnValue('America/Los_Angeles')
    try {
      expect(changeLogRetentionNotice(3, 0, preview)).toEqual({
        kind: 'transfer',
        text: 'Tonight 1,234 batches will leave for the archive: August 2026 and older. They will not be in the feed or table history until you bring the one you need back.',
      })
      expect(changeLogRetentionNotice(6, 0, preview)).toEqual({
        kind: 'transfer',
        text: 'Tonight 1 batch will leave for the archive: May 2026. It will not be in the feed or table history until you bring it back.',
      })
      expect(changeLogRetentionNotice(12, 6, preview)).toEqual({
        kind: 'nothing',
        text: 'Nothing leaves for the archive tonight: no month is older than this term.',
      })
    } finally {
      zone.mockRestore()
    }
  })

  it('warns that forever keeps the archive only when a finite term is in force', () => {
    expect(changeLogRetentionNotice(0, 6, preview)).toEqual({
      kind: 'forever',
      text: 'Back to forever, the batches in the archive stay there: they do not return on their own, and you bring back the one you need from its row.',
    })
    expect(changeLogRetentionNotice(0, 0, preview)).toBeNull()
    expect(changeLogRetentionNotice(0, HIDDEN_VALUE, preview)).toBeNull()
    expect(changeLogRetentionNotice(0, undefined, preview)).toBeNull()
  })

  it('says nothing without a preview or for a hidden term', () => {
    expect(changeLogRetentionNotice(3, 0, undefined)).toBeNull()
    expect(changeLogRetentionNotice(3, 0, [])).toBeNull()
    expect(changeLogRetentionNotice(HIDDEN_VALUE, 0, preview)).toBeNull()
    expect(
      changeLogRetentionNotice(HIDDEN_VALUE, HIDDEN_VALUE, preview),
    ).toBeNull()
  })

  it('formats both tiles and keeps the section wording in the core', () => {
    expect(CHANGE_LOG_OVERVIEW_SECTION).toBe('changeLogOverview')
    expect(CHANGE_LOG_TILE_JOURNAL_LABEL).toBe('In the journal database')
    expect(CHANGE_LOG_TILE_TRACKED_LABEL).toBe('Tracked')
    expect(CHANGE_LOG_TILE_TRACKED_NOTE).toBe('tables with the journal label')
    expect(CHANGE_LOG_OPEN_TABLES_LABEL).toBe('Open tables')
    expect(CHANGE_LOG_SECTION_NOTE).toContain(
      'there is nothing to switch on or off here.',
    )
    expect(formatChangeLogEntries(overview.journalEntries)).toBe('1.2K')
    expect(changeLogJournalNote(overview)).toBe('2.0 KB · since January 2026')
    expect(formatChangeLogCoverage(overview)).toBe('2 of 10')
  })

  it('shows the empty-journal note and the two unfiltered feed states', () => {
    const empty = { ...overview, oldestAt: null, journalEntries: 0 }
    expect(changeLogJournalNote(empty)).toBe('nothing recorded yet')
    expect(changeLogFeedEmpty({ ...empty, journaledTables: [] })).toEqual({
      kind: 'untracked',
      title: 'No table is tracked',
      hint: 'No entity carries the journal label, so no journal triggers exist and nothing is written.',
    })
    const recorded = {
      kind: 'empty',
      title: 'Nothing recorded yet',
      hint: 'The tracked tables have not changed since the journal started.',
    }
    expect(changeLogFeedEmpty(empty)).toEqual(recorded)
    expect(changeLogFeedEmpty(null)).toEqual(recorded)
  })
})

it.each([-300_000, 300_000])(
  'displays absolute moments in the reader zone with clock drift %i',
  (drift) => {
    const zone = vi
      .spyOn(hilosTimeZone, 'get')
      .mockReturnValue('America/Los_Angeles')
    applyServerTime(Date.now() + drift)
    try {
      expect(
        changeLogJournalNote({ ...overview, oldestAt: '2026-01-01T00:30:05Z' }),
      ).toBe('2.0 KB · since December 2025')
      expect(changeLogJournalNote({ ...overview, oldestAt: 'invalid' })).toBe(
        '2.0 KB · since Invalid Date',
      )
      expect(formatChangeLogEntries(1234)).toBe('1.2K')
    } finally {
      zone.mockRestore()
      applyServerTime(Date.now())
    }
  },
)
