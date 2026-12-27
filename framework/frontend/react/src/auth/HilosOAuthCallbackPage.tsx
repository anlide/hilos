// The page an OAuth provider returns a window to, the React peer of
// framework/frontend/vue/src/auth/HilosOAuthCallbackPage.vue. Core finds the tab
// that started the attempt and hands the return to it; that tab closes this
// window. Only a sign-in whose tab is gone can continue here, in the same session.
// A link always needs its original profile tab.
// Bootstrap classes only, no CSS of its own (styling-rules.md).
import { useContext, useEffect, useMemo, useState } from 'react'
import {
  createOAuthLogin,
  HILOS_PAGE_ROUTES,
  HilosPages,
  OAUTH_RETURN_MESSAGE_TYPE,
  relayOAuthReturn,
  type HilosAuthContext,
} from '@hilos/core/base'

import { HilosRouterContext } from '../hilosRouterContext.js'

// Where a finished sign-in lands, and a closed account with its card over the shell.
const HOME_PATH = '/'

// The protected profile opens the sign-in form for a guest, on whatever step the
// attempt left behind.
const PROFILE_PATH = HILOS_PAGE_ROUTES[HilosPages.PROFILE]

/** The column the relay stands in, the width the mockup gives it. */
const MAX_WIDTH = { maxWidth: '24rem' }

/** Props for {@link HilosOAuthCallbackPage}. */
export interface HilosOAuthCallbackPageProps {
  /** The project context the return page dispatches over. */
  context: HilosAuthContext
}

/**
 * The route an OAuth provider brings a window back to: relay the return through
 * core, then follow the outcome or show why the attempt did not finish.
 *
 * @param props The project's auth context.
 */
export function HilosOAuthCallbackPage({
  context,
}: HilosOAuthCallbackPageProps) {
  const oauth = useMemo(() => createOAuthLogin(context), [context])

  const router = useContext(HilosRouterContext)
  if (!router) {
    throw new Error(
      'HilosOAuthCallbackPage requires a HilosRouterContext provider.',
    )
  }

  const [status, setStatus] = useState<'verifying' | 'error'>('verifying')
  const [message, setMessage] = useState('')
  const [linkIncomplete, setLinkIncomplete] = useState(false)

  // StrictMode's second mount starts a relay of its own. The first is stopped in
  // the same tick, before core's asynchronous wait for the session lets it send.
  useEffect(() => {
    const params = new URLSearchParams(window.location.search)
    const codes = params.getAll('code')
    const states = params.getAll('state')
    const errors = params.getAll('error')
    const singleResult = codes.length + errors.length === 1

    // Core reports incomplete returns synchronously, so listen first.
    const unsubscribeOutcome = oauth.subscribeOAuthOutcome((outcome) => {
      if (outcome.kind === 'error') {
        setStatus('error')
        setMessage(outcome.message)
        setLinkIncomplete(outcome.intent === 'link')

        return
      }
      router.navigate(
        outcome.kind === 'signed_in' || outcome.kind === 'account_blocked'
          ? HOME_PATH
          : PROFILE_PATH,
      )
    })
    const stopRelay = relayOAuthReturn(context, {
      type: OAUTH_RETURN_MESSAGE_TYPE,
      code: singleResult ? (codes[0] ?? '') : '',
      state: states.length === 1 ? states[0] : '',
      error: singleResult ? (errors[0] ?? '') : '',
    })

    return () => {
      unsubscribeOutcome()
      stopRelay()
    }
  }, [context, oauth, router])

  return (
    <section
      data-id="auth-oauth-callback"
      className="mx-auto text-center"
      style={MAX_WIDTH}
    >
      {status === 'verifying' ? (
        <div role="status" data-id="auth-oauth-verifying">
          <span className="spinner-border" role="status" aria-hidden="true" />
          <p className="mt-3">Signing you in…</p>
        </div>
      ) : (
        <>
          <div
            className="alert alert-danger"
            role="alert"
            data-id="auth-oauth-callback-error"
          >
            {message}
          </div>
          {!linkIncomplete && (
            <button
              type="button"
              className="btn btn-link p-0"
              data-id="auth-oauth-to-login"
              onClick={() => router.navigate(PROFILE_PATH)}
            >
              Back to sign in
            </button>
          )}
        </>
      )}
    </section>
  )
}
