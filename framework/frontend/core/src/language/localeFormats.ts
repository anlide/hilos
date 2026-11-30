import { z } from 'zod'

/** The locale format fields used in the handshake and the admin rows. */
export const localeFormatsShape = {
  date: z.string(),
  time: z.string(),
  number: z.string(),
  phone: z.string(),
  address: z.string(),
  measurement: z.enum(['metric', 'imperial']),
  collation: z.string(),
  /** Sunday is 0, through Saturday as 6. */
  firstWeekday: z.literal([0, 1, 2, 3, 4, 5, 6]),
}

/** The seven formats and first weekday of a locale, as the server writes them. */
export type HilosLocaleFormats = Readonly<
  z.infer<z.ZodObject<typeof localeFormatsShape>>
>
