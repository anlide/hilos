<!-- HilosView — the routed outlet (the `<router-view>` of the SDK). It mirrors
the core navigator's current route and renders the component the project mapped
to that page key, swapping it in place as navigation changes the route. A page
subscription error (subscription_page_error) takes precedence over the mapped
component: the full-page ErrorPage shows instead. An unmapped page renders
nothing. The router must be provided at the app root (hilosRouterKey).

A page is held back until its code and subscription answer are ready: showing
it earlier means showing a page the server may be about to deny, and taking it
away again one round trip later. The core page-view state composes both waits.
The `hilos-page-state` marker names the outcome — loading, error or ready — so
the state is readable from the DOM rather than guessed from whichever element
happened to render first.

What stands in the page's place while it waits is a skeleton, not white (HIL-983):
the one the project declared for that page key in `pageSkeletons`, or the default
HilosSkeleton. It rises only once the wait has outlasted DEFAULT_SKELETON_DELAY_MS,
so a page that answers quickly never flashes gray bars, and the outlet announces
it once for the whole page — the bars inside are decorative. The frame takes the
page's full height, so a project skeleton can lay out the way its page does. Only
the FIRST answer is waited for: a resubscription after a reconnect keeps the page
on screen and raises no skeleton.

On navigation, the old page remains as an inert copy in the same place until
the new answer, error, or skeleton arrives (HIL-1146). The router announces
departure before the live view changes; the core binding owns that copy and
dims it with the Bootstrap classes it sets over the template's fade show.

It also hosts the auth gate (HIL-165): when the project registers an
`authSurface`, an anonymous 401 mounts that surface IN PLACE of ErrorPage, and
the `authGate`'s modal shows the same surface over the live page for a gated
action. Both dismiss and resume through the core gate — no navigation. Omit the
pair and behavior is unchanged: a 401 renders ErrorPage like any status.

A live session end (HIL-1572) takes precedence over every page outcome except
the public status page, which keeps its reader. The core latch supplies the
explanation and also prevents departure copies. Its permanent polite region
and the in-place auth surface share a focusable container.

A page shell may take over the refusal of its own deleted resource (HIL-1603):
the outlet provides its retainForResourceDeletion to what it mounts
(hilosPageErrorBoundaryKey), and while the core state holds the page on such a
refusal (retainedOnError) the outlet draws no ErrorPage of its own and leaves the
mounted page where it is — the same branch, so the same instance, and the
windows it keeps open with their drafts — for the shell to draw the error in
place of its content. Every other refusal still replaces the page here. -->
<script setup lang="ts">
import {
  computed,
  inject,
  nextTick,
  onMounted,
  onUnmounted,
  provide,
  ref,
  shallowRef,
  watch,
} from 'vue'
import type { Component } from 'vue'
import {
  ACCESS_LOSS_COPY,
  AUTH_SURFACE_HEADING_ID,
  authGateClosesOnPageTurn,
  bindPageDeparture,
  computedSignal,
  createDeferredFlagState,
  createPageViewState,
  createSignal,
  DEFAULT_SKELETON_DELAY_MS,
  focusInitial,
  hilosAccessLossReason,
  isEndedSessionReason,
  HilosPages,
} from '@hilos/core/base'
import type { AuthGate, PageView } from '@hilos/core/base'

import ErrorPage from './ErrorPage.vue'
import HilosModal from './HilosModal.vue'
import HilosSkeleton from './HilosSkeleton.vue'
import HilosUserCardLive from './HilosUserCardLive.vue'
import { hilosPageErrorBoundaryKey } from './hilosPageErrorBoundaryKey.js'
import { hilosRouterKey } from './hilosRouterKey.js'
import {
  hilosUserCardLiveKey,
  isHilosUserCardPage,
  type HilosUserCardLiveSource,
} from './hilosUserCardLiveKey.js'
import { useSignal } from './useSignal.js'

const props = defineProps<{
  pages: Record<string, PageView<Component>>
  /** Page key -> the skeleton that page shows while it waits; HilosSkeleton otherwise. */
  pageSkeletons?: Record<string, Component>
  authSurface?: Component
  authGate?: AuthGate
}>()

const router = inject(hilosRouterKey)
if (!router) {
  throw new Error(
    'HilosView requires a provided router: app.provide(hilosRouterKey, router).',
  )
}

/** A stable closed signal for the modal state when no auth gate is registered. */
const modalClosed = createSignal(false)

const route = useSignal(router.currentRoute)
const pageViewState = createPageViewState<Component>(router)
watch(
  () => [
    props.pages,
    route.value.page === null ? undefined : props.pages[route.value.page],
  ],
  () => pageViewState.setPages(props.pages),
  { immediate: true },
)
onUnmounted(pageViewState.dispose)
provide(hilosPageErrorBoundaryKey, pageViewState.retainForResourceDeletion)
const pageError = useSignal(pageViewState.error)
const pageLoading = useSignal(pageViewState.loading)
const view = useSignal(pageViewState.view)
const retainedOnError = useSignal(pageViewState.retainedOnError)
const modalOpen = useSignal(props.authGate?.modalOpen ?? modalClosed)

const accessLossReason = useSignal(hilosAccessLossReason)
const accessLost = computedSignal(() => hilosAccessLossReason.get() !== null)
const sessionEnded = computed(
  () =>
    route.value.page !== HilosPages.PUBLIC_STATUS &&
    isEndedSessionReason(accessLossReason.value),
)
const sessionEndedCopy = computed(() => {
  const reason = accessLossReason.value
  if (reason === null || !isEndedSessionReason(reason)) return ''
  return ACCESS_LOSS_COPY[reason]
})

const skeletonFlag = createDeferredFlagState(DEFAULT_SKELETON_DELAY_MS)
const showSkeleton = useSignal(skeletonFlag.shown)
watch(pageLoading, (loading) => skeletonFlag.set(loading), { immediate: true })
onUnmounted(skeletonFlag.dispose)
const pageSlot = ref<HTMLElement | null>(null)
const pageDeparture = ref<HTMLElement | null>(null)
const accessLossSurface = ref<HTMLElement | null>(null)
// Let the removed dialog release its trap first. Preserve a deliberate focus
// choice elsewhere; otherwise use the same marked-field placement as the modal.
watch(sessionEnded, async (ended) => {
  if (!ended) return
  await nextTick()
  const root = accessLossSurface.value
  if (
    sessionEnded.value &&
    root?.isConnected &&
    root.ownerDocument.activeElement === root.ownerDocument.body
  ) {
    focusInitial(root)
  }
})
let unbindPageDeparture: (() => void) | null = null
onMounted(() => {
  if (pageSlot.value && pageDeparture.value) {
    unbindPageDeparture = bindPageDeparture({
      router,
      slot: pageSlot.value,
      departure: pageDeparture.value,
      skeletonShown: skeletonFlag.shown,
      loading: pageViewState.loading,
      error: pageViewState.error,
      accessLost,
    })
  }
})
onUnmounted(() => unbindPageDeparture?.())
const skeleton = computed(() => {
  const page = route.value.page
  if (page === null) {
    return HilosSkeleton
  }

  return props.pageSkeletons?.[page] ?? HilosSkeleton
})

// The one place the three outcomes of a navigation are named. The marker element
// carries it so a test waits for the page to be settled instead of polling for
// an element that renders before the answer and disappears when it lands.
const pageState = computed(() =>
  pageError.value ? 'error' : pageLoading.value ? 'loading' : 'ready',
)
const showAuthInPlace = computed(
  () =>
    sessionEnded.value ||
    (!!pageError.value &&
      pageError.value.httpCode === 401 &&
      !!props.authSurface),
)

const cardLiveSource = shallowRef<HilosUserCardLiveSource | null>(null)
provide(hilosUserCardLiveKey, cardLiveSource)
const cardLiveStatus = computed(() => {
  const source = cardLiveSource.value
  if (
    source === null ||
    source.page !== route.value.page ||
    pageLoading.value ||
    pageError.value !== null ||
    accessLossReason.value !== null ||
    !view.value
  ) {
    return null
  }
  const status = source.status.value
  return status?.userId === Number(route.value.params.userId) ? status : null
})

// The modal only ever closes from within (Esc/backdrop/close button); route that
// back through the gate so its state stays the single source of truth.
function onModalToggle(open: boolean): void {
  if (!open) {
    props.authGate?.dismiss()
  }
}
</script>

<template>
  <div data-id="hilos-page-state" :data-state="pageState" hidden />
  <HilosUserCardLive
    v-if="isHilosUserCardPage(route.page)"
    :status="cardLiveStatus"
  />
  <div ref="pageSlot" class="hilos-shell-slot" data-id="hilos-page-slot">
    <div ref="accessLossSurface" tabindex="-1">
      <div role="status" aria-live="polite">
        <p
          v-if="sessionEnded"
          class="alert alert-warning"
          data-id="access-loss-notice"
        >
          {{ sessionEndedCopy }}
        </p>
      </div>
      <component
        :is="props.authSurface"
        v-if="showAuthInPlace && props.authSurface"
      />
    </div>
    <!-- A held page skips this branch and stays in the next one: the branch is
    what keeps the instance, so no wrapper may move the page out of it. -->
    <ErrorPage
      v-if="!showAuthInPlace && pageError && !retainedOnError"
      :error="pageError"
    />
    <component
      :is="view"
      v-else-if="!showAuthInPlace && view && !pageLoading"
    />
    <div
      v-else-if="!showAuthInPlace && pageLoading && showSkeleton"
      class="h-100"
      data-id="hilos-page-skeleton"
    >
      <span class="visually-hidden" role="status">Loading…</span>
      <component :is="skeleton" />
    </div>
  </div>
  <div
    ref="pageDeparture"
    class="fade show position-absolute top-0 start-0 w-100 h-100 z-0 pe-none d-none"
    data-id="hilos-page-departure"
    aria-hidden="true"
    inert
  />
  <!-- No title of its own: the sign-in surface is identifier-first (HIL-423), so
  what the screen is called changes with the step the person is on, and only the
  surface knows that. It renders its own heading in the body. The dialog is still
  NAMED — the mandated rule (docs/agents/frontend/accessibility.md) has every
  modal expose role=dialog + aria-modal + an accessible name — and it takes that
  name from the very heading the surface draws (HIL-832), so the name a screen
  reader announces is the text a sighted person reads, on every step. The fixed
  aria-label stays behind it as the fallback: authSurface is a public extension
  point, and a project surface that carries no such heading has to degrade to a
  dialog named "Sign in", not to a dialog named nothing.

  Never while the same surface is already shown IN PLACE: the gate opens the modal
  for an ack as well as for a gated action (HIL-422), and on a 401'd page that
  would draw a second copy of the surface over the first — two machines, two
  subscriptions, and every control on screen twice. The gate's resume closes both
  states in one move, so nothing is left holding a modal nobody can see.

  Leaving the page closes it as a dismiss; a sign-in, a sign-out and a new
  session leave it to the gate (authGateClosesOnPageTurn). -->
  <HilosModal
    v-if="props.authSurface && props.authGate && !showAuthInPlace"
    :model-value="modalOpen"
    aria-label="Sign in"
    :aria-labelledby="AUTH_SURFACE_HEADING_ID"
    initial-focus="inner"
    :close-on-page-turn="authGateClosesOnPageTurn"
    @update:model-value="onModalToggle"
  >
    <component :is="props.authSurface" />
  </HilosModal>
</template>
