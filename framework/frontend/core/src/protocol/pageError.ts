// The page-subscription error signal (`subscription_page_error`): the framework
// reply when AbstractPage::onSubscribe throws a PageSubscriptionException (the
// resource is missing, or access is denied). The subscription stays active so a
// parent update can still flow; the frontend shows an error surface for the page
// without tearing the connection down. Framework-owned like page_response, it
// rides the project-signal seam (registered in PAGE_SIGNAL_SCHEMAS) rather than a
// parse-boundary kind, because it is routed into the page scope the same way.
import { z } from 'zod'

/** No page class registered by the project serves the requested key. */
export const PAGE_ERROR_NOT_SERVED = 'not_served'

/** The requested resource does not exist. */
export const PAGE_ERROR_NOT_FOUND = 'not_found'

/** Fewest links a refusal trail carries: one ancestor and the requested page. */
const PAGE_BREADCRUMB_MIN_LINKS = 2

/**
 * One link of a refusal trail, the same shape as a page_response breadcrumb
 * link: the page key the URL is built from and its non-empty caption.
 */
const pageErrorCrumbSchema = z.object({
  page: z.string().min(1),
  label: z.string().min(1),
})

/**
 * The page-subscription error payload (PHP `PageSubscriptionErrorSignalData`):
 * the page the error is for — so a late one for a page already left is dropped,
 * mirroring page_response — plus the HTTP status, a machine-readable code, and
 * ready-to-display title and message. Both text fields are required and non-empty.
 * `transitionMessage`, when the server sends it, is a non-empty ready phrase.
 * Ordinary refusals omit the key; the client does not invent one from the status.
 * `pageBreadcrumb`, present only on a server 404 the catalog places, is the static
 * trail root first: at least two links, the last one the requested page itself,
 * shown as text. Without a trail the key is omitted, never null or empty.
 */
export const pageSubscriptionErrorSchema = z.looseObject({
  page: z.string().min(1),
  translationRevision: z.int().positive().optional(),
  translationOpening: z.int().positive().optional(),
  httpCode: z.number().int(),
  errorCode: z.string(),
  title: z.string().min(1),
  message: z.string().min(1),
  transitionMessage: z.string().min(1).optional(),
  pageBreadcrumb: z
    .array(pageErrorCrumbSchema)
    .min(PAGE_BREADCRUMB_MIN_LINKS)
    .optional(),
})

export type PageSubscriptionError = z.infer<typeof pageSubscriptionErrorSchema>
