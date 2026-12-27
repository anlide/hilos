// The page an OAuth provider returns its window to, the Angular peer of
// framework/frontend/react/src/auth/HilosOAuthCallbackPage.tsx and
// framework/frontend/vue/src/auth/HilosOAuthCallbackPage.vue. Core hands the
// return to the tab that started the attempt, and that tab closes this window.
// Only a sign-in can continue here once that tab is gone; a link needs its
// original profile, even in a shared session.
// Bootstrap classes only, no CSS of its own (styling-rules.md).
import {
  ChangeDetectionStrategy,
  Component,
  effect,
  inject,
  input,
  signal,
} from '@angular/core'
import {
  createOAuthLogin,
  HILOS_PAGE_ROUTES,
  HilosPages,
  OAUTH_RETURN_MESSAGE_TYPE,
  relayOAuthReturn,
} from '@hilos/core/base'
import type { HilosAuthContext } from '@hilos/core/base'

import { HILOS_ROUTER } from '../hilosRouterToken.js'

const HOME_PATH = '/'

// The protected profile opens the sign-in surface for a guest.
const PROFILE_PATH = HILOS_PAGE_ROUTES[HilosPages.PROFILE]

/**
 * The route an OAuth provider brings a window back to: hand the return to the
 * tab that started it, or show how the attempt ended when it ends here.
 */
@Component({
  selector: 'hilos-oauth-callback-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <section
      data-id="auth-oauth-callback"
      class="mx-auto text-center"
      style="max-width: 24rem"
    >
      @if (status() === 'verifying') {
        <div role="status" data-id="auth-oauth-verifying">
          <span class="spinner-border" role="status" aria-hidden="true"></span>
          <p class="mt-3">Signing you in…</p>
        </div>
      } @else {
        <div
          class="alert alert-danger"
          role="alert"
          data-id="auth-oauth-callback-error"
        >
          {{ message() }}
        </div>
        @if (!linkIncomplete()) {
          <button
            type="button"
            class="btn btn-link p-0"
            data-id="auth-oauth-to-login"
            (click)="backToSignIn()"
          >
            Back to sign in
          </button>
        }
      }
    </section>
  `,
})
export class HilosOAuthCallbackPage {
  /** The project context the return page dispatches over. */
  readonly context = input.required<HilosAuthContext>()

  private readonly router = inject(HILOS_ROUTER)

  protected readonly status = signal<'verifying' | 'error'>('verifying')
  protected readonly message = signal('')
  // Signing in again would not finish a link, so its refusal offers no way there.
  protected readonly linkIncomplete = signal(false)

  constructor() {
    effect((onCleanup) => {
      const context = this.context()
      const params = new URLSearchParams(window.location.search)
      const codes = params.getAll('code')
      const states = params.getAll('state')
      const errors = params.getAll('error')
      const singleResult = codes.length + errors.length === 1

      // Subscribed first: core refuses an incomplete return synchronously.
      const unsubscribeOutcome = createOAuthLogin(
        context,
      ).subscribeOAuthOutcome((outcome) => {
        if (outcome.kind === 'error') {
          this.status.set('error')
          this.message.set(outcome.message)
          this.linkIncomplete.set(outcome.intent === 'link')

          return
        }
        this.router.navigate(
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

      onCleanup(() => {
        unsubscribeOutcome()
        stopRelay()
      })
    })
  }

  protected backToSignIn(): void {
    this.router.navigate(PROFILE_PATH)
  }
}
