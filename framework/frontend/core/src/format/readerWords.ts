// The words a written date carries: month and weekday names, the three named
// days and the two halves of a twelve-hour clock. The region's templates are
// numeric only, so every word inside a date is an interface string — English,
// like the rest of the interface, until the interface is translated (HIL-2280).
// This module is the one place they change; the formatter and the date picker
// read the same names.
/** Calendar month labels, January first. */
export const READER_MONTH_LABELS = Object.freeze([
  Object.freeze({ short: 'Jan', full: 'January' }),
  Object.freeze({ short: 'Feb', full: 'February' }),
  Object.freeze({ short: 'Mar', full: 'March' }),
  Object.freeze({ short: 'Apr', full: 'April' }),
  Object.freeze({ short: 'May', full: 'May' }),
  Object.freeze({ short: 'Jun', full: 'June' }),
  Object.freeze({ short: 'Jul', full: 'July' }),
  Object.freeze({ short: 'Aug', full: 'August' }),
  Object.freeze({ short: 'Sep', full: 'September' }),
  Object.freeze({ short: 'Oct', full: 'October' }),
  Object.freeze({ short: 'Nov', full: 'November' }),
  Object.freeze({ short: 'Dec', full: 'December' }),
])

/** Calendar weekday labels, Sunday first. */
export const READER_WEEKDAY_LABELS = Object.freeze([
  Object.freeze({ short: 'Sun', full: 'Sunday' }),
  Object.freeze({ short: 'Mon', full: 'Monday' }),
  Object.freeze({ short: 'Tue', full: 'Tuesday' }),
  Object.freeze({ short: 'Wed', full: 'Wednesday' }),
  Object.freeze({ short: 'Thu', full: 'Thursday' }),
  Object.freeze({ short: 'Fri', full: 'Friday' }),
  Object.freeze({ short: 'Sat', full: 'Saturday' }),
])

/** Full month names, January first: index is the month minus one. */
export const READER_MONTH_NAMES: readonly string[] = Object.freeze(
  READER_MONTH_LABELS.map((name) => name.full),
)

/** Full weekday names, Sunday first: index 0 is Sunday. */
export const READER_WEEKDAY_NAMES: readonly string[] = Object.freeze(
  READER_WEEKDAY_LABELS.map((name) => name.full),
)

/** The morning half of a twelve-hour clock. */
export const READER_AM = 'AM'

/** The afternoon half of a twelve-hour clock. */
export const READER_PM = 'PM'

/** The local day before the reference day. */
export const READER_YESTERDAY = 'yesterday'

/** The reference day itself. */
export const READER_TODAY = 'today'

/** The local day after the reference day. */
export const READER_TOMORROW = 'tomorrow'

const YEAR_DIGITS = 4

/**
 * A year as YYYY: four digits at least, a minus before years before 1 BC.
 *
 * @param year The astronomical year.
 */
export function writeYear(year: number): string {
  const digits = String(Math.abs(year)).padStart(YEAR_DIGITS, '0')

  return year < 0 ? `-${digits}` : digits
}

/**
 * The month and year in a calendar heading or written date.
 *
 * @param monthName The full month name.
 * @param year The astronomical year.
 */
export function writeMonthYear(monthName: string, year: number): string {
  return `${monthName} ${writeYear(year)}`
}
