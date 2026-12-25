// The routes an auth flow comes BACK on (HIL-409): a magic link opened from a mail
// client, a provider's redirect after an OAuth consent screen, and the "it was not
// me" link of a second-factor removal (HIL-494). These paths bring the browser
// back from a notification or a provider, so the frontend and backend agree
// on where each flow resumes.
//
// These routes bypass page subscriptions. Each dispatches the action and reports
// the result or navigates onward. Magic sign-in and second-factor cancel links
// open on the primary installation origin, the first entry of HILOS_ORIGINS.
// Deployments with a custom OAuth callback path configure the backend redirect
// and register the matching frontend route.

/**
 * Where a magic-link email lands: this path on the installation's primary
 * address, the first entry of `HILOS_ORIGINS`. The backend holds the same path
 * as `MagicLinkUrl::PATH`.
 */
export const AUTH_MAGIC_LINK_PATH = '/auth/magic'

/**
 * Where an OAuth provider redirects back to (the path a project's
 * `OAUTH_REDIRECT_URI` ends in; the demos default to `/auth/callback`).
 */
export const AUTH_OAUTH_CALLBACK_PATH = '/auth/callback'

/**
 * The path of the "it was not me" link on the primary installation origin,
 * the first entry of `HILOS_ORIGINS`. Guests can cancel a second-factor removal
 * with the `token` query parameter.
 */
export const AUTH_SECOND_FACTOR_CANCEL_PATH = '/auth/second-factor/cancel'

/** The three return paths. A miss that is not one of these stays a plain miss. */
const AUTH_RETURN_PATHS: ReadonlySet<string> = new Set([
  AUTH_MAGIC_LINK_PATH,
  AUTH_OAUTH_CALLBACK_PATH,
  AUTH_SECOND_FACTOR_CANCEL_PATH,
])

/**
 * Whether `pathname` is an auth return: a magic link, a provider callback, or a
 * second-factor cancel link.
 *
 * These are paths and not pages. The address stays a route miss, nothing is
 * subscribed, and the shell draws the relay from the path. The page-ready gate
 * opens for them when the session answers, because no page answer is coming and
 * the confirm routes without a page subscription.
 *
 * @param pathname The location pathname, without a query.
 */
export function isAuthReturnPath(pathname: string): boolean {
  return AUTH_RETURN_PATHS.has(pathname)
}
