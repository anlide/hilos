import { z } from 'zod'

/** Page-data section containing the opening noisy-column snapshot. */
export const CHANGE_LOG_NOISY_COLUMNS_SECTION = 'changeLogNoisyColumns'

/** Live tracked columns omitted from the journal, with their declared reasons. */
export const changeLogNoisyColumnsSchema = z.array(
  z.object({
    table: z.string().min(1),
    column: z.string().min(1),
    reason: z.string().min(1),
  }),
)

/** Validated noisy-column declaration from the live schema. */
export type HilosChangeLogNoisyColumn = z.infer<
  typeof changeLogNoisyColumnsSchema
>[number]

/** Explains who declares journal coverage and what the screen can do. */
export const CHANGE_LOG_TABLES_NOTE =
  'The entity declares whether its table is journaled with a journal label and exceptions for individual columns. This screen shows those declarations; there is nothing to change here.'

/** Explains which triggers the table counts and when an untracked table opens. */
export const CHANGE_LOG_TABLES_CUSTOM_TRIGGERS_NOTE =
  "Custom triggers are the project's own logic and have nothing to do with the journal: “on” — the trigger fires on writes to this table, “into” — a trigger on another table writes into this one. The journal's service triggers are not counted here: every table with the journal label has three. A table without the journal label opens only when a custom trigger hangs on it."

/** Heading of the live noisy-column declarations. */
export const CHANGE_LOG_NOISY_COLUMNS_TITLE = 'Noisy columns'
/** Explains why automatic changes are omitted from the journal. */
export const CHANGE_LOG_NOISY_COLUMNS_NOTE =
  'A noisy column changes automatically during operation rather than by a decision. Its history can drown out real changes. An update touching only noisy columns is not journaled at all. A table made entirely of noisy columns may have no journal label.'
/** Empty state for a valid snapshot with no noisy columns. */
export const CHANGE_LOG_NOISY_COLUMNS_EMPTY =
  'No noisy columns are declared on tracked tables'
/** Label of a noisy column, qualified by its table. */
export const CHANGE_LOG_NOISY_COLUMNS_COLUMN_LABEL = 'Column'
/** Label of the reason declared by the entity. */
export const CHANGE_LOG_NOISY_COLUMNS_REASON_LABEL = 'Why noisy'
/** Link text for opening a table's detail page. */
export const CHANGE_LOG_TABLES_OPEN_LABEL = 'Open'

/** Heading of the column-mode reference. */
export const CHANGE_LOG_COLUMN_MODES_TITLE = 'How a column enters the journal'

/** Journal modes of a column, in reference-card order. */
const CHANGE_LOG_COLUMN_MODE_KEYS = [
  'value',
  'personal',
  'secret',
  'noise',
  'binary',
  'trig',
  'record_key',
] as const

/** Journal mode declared for one column. */
export const changeLogColumnModeSchema = z.enum(CHANGE_LOG_COLUMN_MODE_KEYS)

/** Validated journal mode of one column. */
export type HilosChangeLogColumnMode = z.infer<typeof changeLogColumnModeSchema>

/** Reference card of one journal mode. */
interface ChangeLogColumnModeCard<Mode> {
  readonly key: Mode
  readonly label: string
  readonly icon: string
  readonly tone: string
  readonly description: string
}

/** One reference card per journal mode, in the order of the modes. */
type ChangeLogColumnModeCards<
  Modes extends readonly HilosChangeLogColumnMode[],
> = { readonly [Index in keyof Modes]: ChangeLogColumnModeCard<Modes[Index]> }

/** Reference card of a column written by a custom trigger, the look of every custom-trigger mark. */
export const CHANGE_LOG_TRIG_MODE_CARD = {
  key: 'trig',
  label: 'Written by a custom trigger',
  icon: 'bi-lightning-charge',
  tone: 'bg-info-subtle text-info-emphasis border border-info-subtle',
  description:
    "The project's custom trigger writes this column. The code only reads it, and it cannot be excluded from the journal, even when it is noisy by nature.",
} as const

/** Journal modes and their ready-to-render reference cards. */
export const CHANGE_LOG_COLUMN_MODES = [
  {
    key: 'value',
    label: 'With value',
    icon: 'bi-check2',
    tone: 'text-bg-success-subtle text-success-emphasis border border-success-subtle',
    description:
      'An update records the old and new values. Numbers, short strings, and dates stay inline in the journal row; long text and JSON go into a neighboring journal table.',
  },
  {
    key: 'personal',
    label: 'Personal — only a fact',
    icon: 'bi-incognito',
    tone: 'text-bg-warning-subtle text-warning-emphasis border border-warning-subtle',
    description:
      'A personal column records only the fact that it changed, never its value.',
  },
  {
    key: 'secret',
    label: 'Secret — not written',
    icon: 'bi-shield-lock',
    tone: 'text-bg-danger-subtle text-danger-emphasis border border-danger-subtle',
    description:
      'Hashes, keys, and codes are not written to the journal: neither their values nor the fact that they changed.',
  },
  {
    key: 'noise',
    label: 'Noisy — not written',
    icon: 'bi-volume-mute',
    tone: 'text-bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle',
    description:
      'Automatic changes such as last activity, sign-in time, counters, and an updated-at stamp are not written. An update touching only noisy columns produces no journal row.',
  },
  {
    key: 'binary',
    label: 'Binary — only a fact',
    icon: 'bi-file-binary',
    tone: 'text-bg-warning-subtle text-warning-emphasis border border-warning-subtle',
    description:
      'A binary column records only the fact that it changed, never its binary value.',
  },
  CHANGE_LOG_TRIG_MODE_CARD,
  {
    key: 'record_key',
    label: 'Record key',
    icon: 'bi-key',
    tone: 'text-bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle',
    description:
      'The primary key identifies the record in each journal row; it is not recorded as a separate field change.',
  },
] as const satisfies ChangeLogColumnModeCards<
  typeof CHANGE_LOG_COLUMN_MODE_KEYS
>

/**
 * Validate the opening section without changing declared names or reasons.
 *
 * @param raw Untrusted page-data section.
 */
export function readHilosChangeLogNoisyColumns(
  raw: unknown,
): readonly HilosChangeLogNoisyColumn[] | null {
  const parsed = changeLogNoisyColumnsSchema.safeParse(raw)
  return parsed.success ? parsed.data : null
}
