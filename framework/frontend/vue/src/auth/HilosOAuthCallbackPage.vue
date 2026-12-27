<!-- Core hands the verified return to the originating window. Only sign-in can
continue locally. A link needs the original profile even in a shared session. -->
<script setup lang="ts">
import { inject, onMounted, onUnmounted, ref } from 'vue'
import {
  createOAuthLogin,
  HILOS_PAGE_ROUTES,
  HilosPages,
  OAUTH_RETURN_MESSAGE_TYPE,
  relayOAuthReturn,
  type HilosAuthContext,
} from '@hilos/core/base'
import { hilosRouterKey } from '../hilosRouterKey.js'

defineOptions({ name: 'HilosOAuthCallbackPage' })

const props = defineProps<{
  /** The project context the return page dispatches over. */
  context: HilosAuthContext
}>()

const oauth = createOAuthLogin(props.context)

const injectedRouter = inject(hilosRouterKey)
if (!injectedRouter) {
  throw new Error(
    'HilosOAuthCallbackPage requires a provided router: app.provide(hilosRouterKey, router).',
  )
}
// Hoist the guarded router into a non-optional local so its non-undefined type
// carries into the closures below.
const router = injectedRouter

const status = ref<'verifying' | 'error'>('verifying')
const message = ref('')
const linkIncomplete = ref(false)

const HOME_PATH = '/'
const PROFILE_PATH = HILOS_PAGE_ROUTES[HilosPages.PROFILE]

let unsubscribeOutcome: (() => void) | undefined
let stopRelay: (() => void) | undefined

onMounted(() => {
  const params = new URLSearchParams(window.location.search)
  const codes = params.getAll('code')
  const states = params.getAll('state')
  const errors = params.getAll('error')
  const singleResult = codes.length + errors.length === 1

  // Core reports incomplete returns synchronously.
  unsubscribeOutcome = oauth.subscribeOAuthOutcome((outcome) => {
    if (outcome.kind === 'error') {
      status.value = 'error'
      message.value = outcome.message
      linkIncomplete.value = outcome.intent === 'link'

      return
    }
    if (outcome.kind === 'signed_in' || outcome.kind === 'account_blocked') {
      router.navigate(HOME_PATH)

      return
    }
    // The protected profile opens the existing auth surface for a guest.
    router.navigate(PROFILE_PATH)
  })
  stopRelay = relayOAuthReturn(props.context, {
    type: OAUTH_RETURN_MESSAGE_TYPE,
    code: singleResult ? (codes[0] ?? '') : '',
    state: states.length === 1 ? states[0] : '',
    error: singleResult ? (errors[0] ?? '') : '',
  })
})

onUnmounted(() => {
  unsubscribeOutcome?.()
  stopRelay?.()
})

function goToSignIn(): void {
  router.navigate(PROFILE_PATH)
}
</script>

<template>
  <section
    data-id="auth-oauth-callback"
    class="mx-auto text-center"
    style="max-width: 24rem"
  >
    <div
      v-if="status === 'verifying'"
      role="status"
      data-id="auth-oauth-verifying"
    >
      <span class="spinner-border" role="status" aria-hidden="true"></span>
      <p class="mt-3">Signing you in…</p>
    </div>

    <template v-else>
      <div
        class="alert alert-danger"
        role="alert"
        data-id="auth-oauth-callback-error"
      >
        {{ message }}
      </div>
      <button
        v-if="!linkIncomplete"
        type="button"
        class="btn btn-link p-0"
        data-id="auth-oauth-to-login"
        @click="goToSignIn"
      >
        Back to sign in
      </button>
    </template>
  </section>
</template>
