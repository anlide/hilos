import type { BrowserContext, Page } from '@playwright/test'

/**
 * Session cookie prefix derived by the framework when HILOS_SESSION_COOKIE_NAME is unset.
 * The auxiliary rotation cookie shares this prefix and ends with '_rotate'.
 */
export const SESSION_COOKIE_PREFIX = 'hilos_session_token_'
export const ROTATE_COOKIE_SUFFIX = '_rotate'

export function isSessionCookie(name: string): boolean {
  return (
    name.startsWith(SESSION_COOKIE_PREFIX) &&
    !name.endsWith(ROTATE_COOKIE_SUFFIX)
  )
}

export function isRotateCookie(name: string): boolean {
  return (
    name.startsWith(SESSION_COOKIE_PREFIX) &&
    name.endsWith(ROTATE_COOKIE_SUFFIX)
  )
}

/**
 * Read the session cookie of a browser context, excluding its rotation cookie.
 * Every host keeps a session cookie of its own, under the same name and with no
 * domain, until the installation names a shared session cookie domain: under it
 * one cookie covers every address. A context that opened the app on more than
 * one host names the address whose session it wants. Playwright hands an address
 * the cookies of its parent hosts too, so the session is the cookie set by
 * exactly that host, or the one shared-domain cookie when that host set none.
 *
 * @param page Playwright page whose context has already opened the app.
 * @param url The address whose session to read; every cookie of the context when omitted.
 * @returns The session token this browser presents on its handshake.
 */
export async function sessionToken(page: Page, url?: string): Promise<string> {
  const token = await findSessionToken(page.context(), url)
  if (token === undefined) {
    throw new Error(`no ${SESSION_COOKIE_PREFIX}* cookie on this context`)
  }

  return token
}

/**
 * The read behind {@link sessionToken}, for a caller to whom an address without
 * a session is an answer rather than a failure.
 *
 * @param context Browser context whose cookies to read.
 * @param url The address whose session to read; every cookie of the context when omitted.
 * @returns The session token, or undefined when the context holds none for that address.
 */
export async function findSessionToken(
  context: BrowserContext,
  url?: string,
): Promise<string | undefined> {
  const host = url === undefined ? undefined : new URL(url).hostname
  const cookies = await context.cookies(url)
  const sessions = cookies.filter((cookie) => isSessionCookie(cookie.name))
  const chosen =
    host === undefined
      ? sessions[0]
      : (sessions.find((cookie) => cookie.domain === host) ??
        sessions.find((cookie) => sharedDomainCoversHost(cookie.domain, host)))

  return chosen?.value
}

/**
 * A shared session cookie domain arrives with a leading dot and covers that
 * domain plus every host under it. A host-only cookie has no leading dot.
 */
function sharedDomainCoversHost(domain: string, host: string): boolean {
  if (!domain.startsWith('.')) {
    return false
  }
  const parent = domain.slice(1)
  return host === parent || host.endsWith(`.${parent}`)
}
