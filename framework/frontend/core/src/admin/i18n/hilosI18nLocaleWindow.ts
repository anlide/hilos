import { z } from 'zod'
import { type ActionHandle } from '../../connection/actionLifecycle.js'
import { READER_WEEKDAY_NAMES } from '../../format/readerWords.js'
import { localeFormatsShape } from '../../language/localeFormats.js'
import {
  type RowEditNoticeKind,
  type RowEditState,
} from '../../conflict/rowEdit.js'
import {
  createHilosRowEdit,
  hilosTableRowEditSource,
  type HilosActionRun,
  type HilosTrackedRowEdit,
} from '../../conflict/rowEditSession.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
  type Unsubscribe,
} from '../../state/signal.js'
import { type TableViewportController } from '../../table/TableViewportController.js'
import {
  type HilosI18nLanguageCard,
  type HilosI18nLanguageContext,
} from './hilosI18nLanguage.js'
import {
  hilosI18nLocaleFormatsSchema,
  type HilosI18nLocaleFormats,
  type HilosI18nLocaleRow,
} from './hilosI18nLocales.js'

/** Tracked page actions of the locale window. */
export const HILOS_I18N_LOCALE_ADD_ACTION = 'hilos_i18n_locale_add'
export const HILOS_I18N_LOCALE_UPDATE_ACTION = 'hilos_i18n_locale_update'
export const HILOS_I18N_LOCALE_SWITCH_ON_ACTION = 'hilos_i18n_locale_switch_on'
export const HILOS_I18N_LOCALE_SWITCH_OFF_ACTION =
  'hilos_i18n_locale_switch_off'

/** Page-data key carrying the server's closed format lists. */
export const LOCALE_TEMPLATES_DATA = 'localeTemplates'

export const localeTemplatesSchema = z.strictObject({
  date: z.array(z.string()),
  time: z.array(z.string()),
  number: z.array(z.string()),
  phone: z.array(z.string()),
  address: z.array(z.string()),
  measurement: z.array(localeFormatsShape.measurement),
  collation: z.array(z.string()),
  firstWeekday: z.array(localeFormatsShape.firstWeekday),
})

/** Locale form fields in their display order. */
export const HILOS_I18N_LOCALE_FIELDS = Object.freeze(
  localeTemplatesSchema.keyof().options,
)

export type HilosI18nLocaleTemplates = z.infer<typeof localeTemplatesSchema>

/** Read the closed lists from the first page response. */
export function createHilosI18nLocaleTemplates(
  context: HilosI18nLanguageContext,
): ReadonlySignal<HilosI18nLocaleTemplates | null> {
  const source = context.scopes.pageDataSignal(LOCALE_TEMPLATES_DATA)
  return computedSignal(() => {
    const parsed = localeTemplatesSchema.safeParse(source.get())
    return parsed.success ? parsed.data : null
  })
}

/** The pair's shared suffix in the form and confirmation headings. */
function localeTitleSuffix(nativeName: string, country: string | null): string {
  return `${nativeName}${country === null ? ' without a country' : ` in ${country}`}`
}

/** The one locale window's words across its add, edit and view cases. */
export const HILOS_I18N_LOCALE_COPY = {
  open: {
    add: 'Add locale',
    edit: 'Edit locale',
    view: 'View locale: nothing to edit',
  },
  title: (
    mode: HilosI18nLocaleWindowMode,
    nativeName: string,
    country: string | null,
  ) =>
    `${mode === 'add' ? 'Add locale' : mode === 'edit' ? 'Edit locale' : 'Locale'} · ${localeTitleSuffix(nativeName, country)}`,
  switchOn: {
    open: 'Switch on',
    title: (nativeName: string, country: string | null) =>
      `Switch on locale · ${localeTitleSuffix(nativeName, country)}`,
    body: 'Switching a locale on freezes its formats for everyone: to edit them again, switch it off first.',
    catalogNote:
      'Once it is on, a framework update leaves these formats alone.',
    unsaved:
      'Your changes are not saved, and switching on freezes what is saved: go back and save them first.',
    back: 'Back',
    confirm: 'Switch on',
    refusalTitle: "Couldn't switch on the locale",
  },
  switchOff: {
    open: 'Switch off',
    title: (nativeName: string, country: string | null) =>
      `Switch off locale · ${localeTitleSuffix(nativeName, country)}`,
    body: 'Switching a locale off unlocks its formats for editing. Its formats and names stay in place.',
    catalogNote:
      'While it is off, the next framework reflow can replace these formats with the built-in ones.',
    defaultReason:
      'The default language needs its locale without a country: it cannot be switched off.',
    languageWarning:
      'This language is switched on. While its locale without a country is off, formats fall back to the default language.',
    countryWarning:
      "This is the country's default locale. While it is off, the country uses the language's formats; its chosen locale stays in place.",
    back: 'Back',
    confirm: 'Switch off',
    refusalTitle: "Couldn't switch off the locale",
  },
  countryLabel: 'Country:',
  noCountry: '— no country',
  codeLabel: 'Code:',
  lead: 'The table row chose the pair, and the pair makes the code — neither changes here. The formats do.',
  labels: {
    date: 'Date',
    time: 'Time',
    number: 'Number',
    phone: 'Phone',
    address: 'Address',
    measurement: 'Units',
    collation: 'Sorting',
    firstWeekday: 'First day of week',
  },
  measurement: { metric: 'Metric', imperial: 'Imperial' },
  /** The days of the week by their value: Sunday is 0, through Saturday as 6. */
  weekdays: READER_WEEKDAY_NAMES,
  choose: 'Choose…',
  plate: {
    addKnown:
      'Filled from the built-in catalog. The locale is added switched off.',
    addOwn:
      'The built-in catalog does not know this pair: choose all formats. The locale is added switched off.',
    editKnown:
      "This locale is switched off — edit freely. While it stays off, a framework update brings back the built-in catalog's formats.",
    editOwn: 'This locale is switched off — edit freely.',
    view: 'This locale is switched on, so there is nothing to edit. Switch it off, edit it, switch it on.',
  },
  cancel: 'Cancel',
  add: 'Add',
  save: 'Save',
  close: 'Close',
  refusalTitle: {
    add: "Couldn't add the locale",
    edit: "Couldn't save the locale",
  },
  elsewhere: {
    switchedOn: 'Switched on elsewhere just now.',
    switchedOff: 'Switched off elsewhere just now.',
    deleted: 'Deleted elsewhere — your text stays to copy.',
  },
} as const

/** One display value of a locale; a creation form also holds '' for a choice not made. */
type LocaleChoice = HilosI18nLocaleFormats[keyof HilosI18nLocaleFormats] | ''

/**
 * Read the text a native select hands over as the value a form holds: the first
 * weekday by its number, every other format as the chosen text, '' as itself.
 *
 * @param field The format the select chooses.
 * @param value The select's value.
 */
function localeChoice(
  field: keyof HilosI18nLocaleFormats,
  value: string,
): LocaleChoice {
  return field === 'firstWeekday' && value !== ''
    ? hilosI18nLocaleFormatsSchema.shape.firstWeekday.parse(Number(value))
    : (value as LocaleChoice)
}

/**
 * Display a locale choice using the form's words for weekdays and units.
 *
 * @param field The format the value belongs to.
 * @param value The chosen value, or an empty string when unset.
 */
export function hilosI18nLocaleChoiceLabel(
  field: keyof HilosI18nLocaleFormats,
  value: LocaleChoice,
): string {
  if (field === 'firstWeekday' && typeof value === 'number') {
    return HILOS_I18N_LOCALE_COPY.weekdays[value]
  }
  if (field === 'measurement' && (value === 'metric' || value === 'imperial')) {
    return HILOS_I18N_LOCALE_COPY.measurement[value]
  }
  return String(value)
}

/**
 * The notice about one field another tab changed.
 *
 * @param field The changed format.
 * @param incoming The value the other tab gave it.
 */
function localeConflictLine(
  field: keyof HilosI18nLocaleFormats,
  incoming: LocaleChoice,
): string {
  const value = hilosI18nLocaleChoiceLabel(field, incoming)
  return `${HILOS_I18N_LOCALE_COPY.labels[field]} changed elsewhere to "${value}"; your choice stays selected.`
}

/** The tracked switch-on operation for a captured locale and parent pair. */
export function createHilosI18nLocaleSwitchOn(
  context: HilosI18nLanguageContext,
): {
  switchOn(
    languageId: number,
    countryId: number | null,
    localeId: number,
  ): ActionHandle
} {
  return {
    switchOn: (languageId, countryId, localeId) =>
      context.actions.dispatch(HILOS_I18N_LOCALE_SWITCH_ON_ACTION, {
        languageId,
        countryId,
        localeId,
      }),
  }
}

/** The tracked switch-off operation bound to the project action lifecycle. */
export function createHilosI18nLocaleSwitchOff(
  context: HilosI18nLanguageContext,
): {
  switchOff(
    languageId: number,
    countryId: number | null,
    localeId: number,
  ): ActionHandle
} {
  return {
    switchOff: (languageId, countryId, localeId) =>
      context.actions.dispatch(HILOS_I18N_LOCALE_SWITCH_OFF_ACTION, {
        languageId,
        countryId,
        localeId,
      }),
  }
}

/**
 * Read the live protection and fallback warning of one locale.
 *
 * @param card The live language card, or null when it disappeared.
 * @param row The focused pair, or no row when the pair disappeared.
 */
export function hilosI18nLocaleSwitchOff(
  card: HilosI18nLanguageCard | null,
  row: HilosI18nLocaleRow | null | undefined,
): { disabled: boolean; reason: string | null; warning: string | null } {
  if (
    card === null ||
    !row ||
    row.localeCode === null ||
    row.formats === null ||
    row.enabled !== true
  ) {
    return { disabled: true, reason: null, warning: null }
  }
  const copy = HILOS_I18N_LOCALE_COPY.switchOff
  if (row.countryCode === null && card.summary.isDefault) {
    return { disabled: true, reason: copy.defaultReason, warning: null }
  }
  return {
    disabled: false,
    reason: null,
    warning:
      row.countryCode === null && card.enabled
        ? copy.languageWarning
        : row.isCountryDefault
          ? copy.countryWarning
          : null,
  }
}

export type HilosI18nLocaleWindowMode = 'add' | 'edit' | 'view'

/** Select the mode once, at opening, from the row's current locale. */
export function hilosI18nLocaleWindowMode(
  row: HilosI18nLocaleRow,
): HilosI18nLocaleWindowMode {
  return row.localeCode === null
    ? 'add'
    : row.enabled === true
      ? 'view'
      : 'edit'
}

/** The country as written in this language, falling back to the capitalized code. */
export function hilosI18nLocaleCountryLabel(
  row: HilosI18nLocaleRow,
): string | null {
  return row.countryCode === null
    ? null
    : (row.countryName ?? row.countryCode.toUpperCase())
}

/** The edit session of a locale, choosing each format from its select's text. */
export interface HilosI18nLocaleEdit extends HilosTrackedRowEdit<
  HilosI18nLocaleRow,
  HilosI18nLocaleFormats
> {
  /** Choose one format from the text its native select hands over. */
  setField(field: keyof HilosI18nLocaleFormats, value: string): void
}

/** A live row-edit session over the stored formats of one switched-off locale. */
export function createHilosI18nLocaleEdit(
  controller: TableViewportController<HilosI18nLocaleRow>,
  context: HilosI18nLanguageContext,
): HilosI18nLocaleEdit {
  const tableSource = hilosTableRowEditSource(controller, (row) => row.rowKey)
  const heldLocaleId = createSignal<number | null>(null)
  const source = {
    open(key?: string) {
      const row = tableSource.open(key)
      if (row?.formats === null || row?.localeId === null) {
        tableSource.close()
        return null
      }
      heldLocaleId.set(row?.localeId ?? null)
      return row
    },
    live: computedSignal(() => {
      const row = tableSource.live.get()
      return row?.formats === null || row?.localeId !== heldLocaleId.get()
        ? undefined
        : row
    }),
    close: () => tableSource.close(),
  }
  const edit = createHilosRowEdit<HilosI18nLocaleRow, HilosI18nLocaleFormats>(
    source,
    {
      initial: {
        date: '',
        time: '',
        number: '',
        phone: '',
        address: '',
        measurement: 'metric',
        collation: '',
        firstWeekday: 1,
      },
      fields: (row) => row.formats!,
      valid: () => source.live.get()?.enabled === false,
      notice: {
        conflict: (state) =>
          (state.notice?.fields ?? [])
            .map((field) =>
              localeConflictLine(field, state.fields[field].incoming),
            )
            .join(' '),
      },
    },
  )

  return {
    ...edit,
    setField: (field, value) =>
      edit.patchForm({
        [field]: localeChoice(field, value),
      } as Partial<HilosI18nLocaleFormats>),
    save: (run) =>
      edit.save((draft, row) =>
        run(
          context.actions.dispatch(HILOS_I18N_LOCALE_UPDATE_ACTION, {
            languageId: row.languageId,
            countryId: row.countryId,
            localeId: row.localeId,
            formats: draft,
          }),
        ),
      ),
  }
}

/** The creation form holds '' for every choice not made yet, and the value once it is. */
export type HilosI18nLocaleAddForm = {
  [Field in keyof HilosI18nLocaleFormats]: HilosI18nLocaleFormats[Field] | ''
}

/** A known-place creation session that becomes an edit when the pair gains a locale. */
export interface HilosI18nLocaleAdd {
  readonly opened: ReadonlySignal<boolean>
  /** The pair as it stood on open; retained for the opening title. */
  readonly row: ReadonlySignal<HilosI18nLocaleRow | null>
  /** The held pair, or undefined after it or its first accepted locale is gone. */
  readonly live: ReadonlySignal<HilosI18nLocaleRow | undefined>
  readonly form: ReadonlySignal<HilosI18nLocaleAddForm>
  readonly state: ReadonlySignal<RowEditState<HilosI18nLocaleAddForm>>
  readonly saving: ReadonlySignal<boolean>
  readonly gone: ReadonlySignal<boolean>
  readonly noticeKind: ReadonlySignal<RowEditNoticeKind | null>
  readonly noticeText: ReadonlySignal<string>
  /** Deleted, Add at an empty place, or Save at the first accepted locale. */
  readonly saveLabel: ReadonlySignal<string>
  /** The accepted locale is switched on; the draft stays visible to copy. */
  readonly lockedOn: ReadonlySignal<boolean>
  /** The form is fit to add or update, independently of its own request in flight. */
  readonly addAvailable: ReadonlySignal<boolean>
  /** The form is fit to save and no request is in flight: the submit guard. */
  readonly canAdd: ReadonlySignal<boolean>
  open(rowKey: string): boolean
  setField(field: keyof HilosI18nLocaleFormats, value: string): void
  /** Dispatch add or update from the live place, closing only on tracked success. */
  add(run: HilosActionRun): Promise<void>
  keepMine(): void
  takeTheirs(): void
  close(): void
  start(): void
  dispose(): void
}

/** Creation merges the shown choices while retaining the first locale's identity. */
export function createHilosI18nLocaleAdd(
  controller: TableViewportController<HilosI18nLocaleRow>,
  context: HilosI18nLanguageContext,
): HilosI18nLocaleAdd {
  const empty: HilosI18nLocaleAddForm = {
    date: '',
    time: '',
    number: '',
    phone: '',
    address: '',
    measurement: '',
    collation: '',
    firstWeekday: '',
  }
  const tableSource = hilosTableRowEditSource(controller, (row) => row.rowKey)
  const shown = createSignal<HilosI18nLocaleAddForm>(empty)
  const heldLocaleId = createSignal<number | null>(null)
  let stop: Unsubscribe | null = null
  const source = {
    open(key?: string) {
      tableSource.close()
      heldLocaleId.set(null)
      const fresh = tableSource.open(key)
      if (fresh === null || fresh.localeId !== null || fresh.formats !== null) {
        tableSource.close()
        return null
      }
      shown.set({ ...(fresh.catalogFormats ?? empty) })
      return fresh
    },
    live: computedSignal(() => {
      const live = tableSource.live.get()
      const held = heldLocaleId.get()
      return held !== null && (live?.localeId !== held || live.formats === null)
        ? undefined
        : live
    }),
    close: () => tableSource.close(),
  }
  const edit = createHilosRowEdit<HilosI18nLocaleRow, HilosI18nLocaleAddForm>(
    source,
    {
      initial: empty,
      fields: (live) => live.formats ?? shown.get(),
      creating: (live) => live.localeId === null,
      valid: (form) =>
        source.live.get()?.enabled !== true &&
        Object.values(form).every((value) => value !== '') &&
        hilosI18nLocaleFormatsSchema.safeParse(form).success,
      notice: {
        conflict: (state) =>
          (state.notice?.fields ?? [])
            .map((field) =>
              localeConflictLine(field, state.fields[field].incoming),
            )
            .join(' '),
      },
    },
  )
  const gone = computedSignal(() => edit.state.get().gone)
  const lockedOn = computedSignal(() => source.live.get()?.enabled === true)
  const noticeKind = computedSignal(() =>
    gone.get()
      ? 'deleted'
      : edit.saving.get()
        ? null
        : lockedOn.get()
          ? 'updated'
          : (edit.state.get().notice?.kind ?? null),
  )
  const noticeText = computedSignal(() =>
    gone.get()
      ? edit.noticeText.get()
      : edit.saving.get()
        ? ''
        : lockedOn.get()
          ? HILOS_I18N_LOCALE_COPY.elsewhere.switchedOn
          : edit.noticeText.get(),
  )
  const saveLabel = computedSignal(() =>
    gone.get()
      ? 'Deleted'
      : source.live.get()?.localeId === null
        ? HILOS_I18N_LOCALE_COPY.add
        : HILOS_I18N_LOCALE_COPY.save,
  )

  return {
    opened: edit.opened,
    row: edit.row,
    live: source.live,
    form: edit.form,
    state: edit.state,
    saving: edit.saving,
    gone,
    lockedOn,
    noticeKind,
    noticeText,
    saveLabel,
    addAvailable: edit.saveAvailable,
    canAdd: edit.canSave,
    open: (rowKey) => edit.open(rowKey),
    setField: (field, value) =>
      edit.patchForm({ [field]: localeChoice(field, value) }),
    add: (run) =>
      edit.save((draft) => {
        const live = source.live.get()
        if (
          live === undefined ||
          (live.localeId !== null && live.localeId !== heldLocaleId.get())
        )
          return Promise.resolve(false)
        const formats = hilosI18nLocaleFormatsSchema.parse(draft)
        return run(
          context.actions.dispatch(
            live.localeId === null
              ? HILOS_I18N_LOCALE_ADD_ACTION
              : HILOS_I18N_LOCALE_UPDATE_ACTION,
            {
              languageId: live.languageId,
              countryId: live.countryId,
              ...(live.localeId === null
                ? {}
                : { localeId: heldLocaleId.get() }),
              formats,
            },
          ),
        )
      }),
    keepMine: edit.keepMine,
    takeTheirs: edit.takeTheirs,
    close: edit.close,
    start() {
      stop?.()
      stop = subscribeSignal(tableSource.live, (live) => {
        if (
          heldLocaleId.get() === null &&
          live?.localeId != null &&
          live.formats !== null
        ) {
          heldLocaleId.set(live.localeId)
        }
      })
      edit.start()
    },
    dispose() {
      stop?.()
      stop = null
      edit.dispose()
    },
  }
}
