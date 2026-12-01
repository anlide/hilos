<!-- The shared user entity head and its account-standing and merge strips.
The server identity supplies the owner, breadcrumb and eligible tabs. Each tab
supplies its content and dialogs. Overview also owns its merge window. -->
<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, onUnmounted } from 'vue'
import {
  bindPageInstanceName,
  computedSignal,
  hiddenAsWord,
  hilosAccessLossReason,
  HilosPages,
  isHiddenValue,
  type HilosPageHeadAction,
} from '@hilos/core/base'
import { ANALYTICS_PERSON_ROUTE_PARAM } from '@hilos/core/admin/analytics'
import {
  createHilosAccountMergeWindow,
  createHilosUserDetail,
  createHilosUserPhoto,
  createHilosUserStanding,
  HILOS_ACCOUNT_MERGE_WINDOW_COPY,
  HILOS_PRESENCE_WIDEST_LABEL,
  HILOS_USER_ANALYTICS_LINK_LABEL,
  HILOS_USER_MERGE_COPY,
  HILOS_USER_MERGED_COPY,
  hilosPresenceBadge,
  hilosStandingBadge,
  hilosUserAnalyticsEnabled,
  hilosUserAnalyticsPath,
  hilosUserErasingNotice,
  hilosUserMergeSection,
  hilosUserMergedNotice,
  type HilosUsersContext,
} from '@hilos/core/admin/users'

import HilosAdminPage from '../../HilosAdminPage.vue'
import HilosAvatar from '../../HilosAvatar.vue'
import HilosHideable from '../../HilosHideable.vue'
import HilosLink from '../../HilosLink.vue'
import HilosModal from '../../HilosModal.vue'
import HilosUserCardLive from '../../HilosUserCardLive.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import {
  hilosUserCardLiveKey,
  isHilosUserCardPage,
  type HilosUserCardLiveStatus,
} from '../../hilosUserCardLiveKey.js'
import { useSignal } from '../../useSignal.js'
import HilosUserMergeObservation from './HilosUserMergeObservation.vue'
import HilosUserMergeSection from './HilosUserMergeSection.vue'

const props = defineProps<{
  /** The existing page scopes, connection and typed user collection. */
  context: HilosUsersContext
  /** The subscribing user page key, whose tab is current. */
  page: string
  /** The tab's own merge observation controls, when it owns the window. */
  tabMergeWindow?: { open: () => void; opened: boolean }
}>()

defineSlots<{
  /** The tab's content, below the shared head and strips. */
  default?(): unknown
  /** The tab's dialogs, under the admin shell's providers. */
  modals?(): unknown
}>()

const router = inject(hilosRouterKey)
if (!router) {
  throw new Error('HilosUserPageShell requires a provided Hilos router.')
}

const userDetail = createHilosUserDetail(props.context)
const currentDetail = computedSignal(() =>
  isHilosUserCardPage(props.context.scopes.page()?.key)
    ? userDetail.get()
    : undefined,
)
const unbindName = bindPageInstanceName(
  props.context.scopes,
  HilosPages.USER,
  computedSignal(() => {
    const detail = currentDetail.get()
    return detail === undefined ? undefined : hiddenAsWord(detail.name)
  }),
)
onUnmounted(unbindName)

const detail = useSignal(currentDetail)
const photo = useSignal(createHilosUserPhoto(props.context))
const userStanding = createHilosUserStanding(props.context)
const standing = useSignal(userStanding.standing)
const merge = useSignal(userStanding.merge)
onMounted(userStanding.start)
onUnmounted(userStanding.dispose)

const pageLoading = useSignal(router.pageLoading)
const pageError = useSignal(router.pageError)
const accessLossReason = useSignal(hilosAccessLossReason)
const noticeDetail = computed(() =>
  pageLoading.value ||
  pageError.value !== null ||
  accessLossReason.value !== null
    ? undefined
    : detail.value,
)
const presenceBadge = computed(() =>
  hilosPresenceBadge(detail.value?.presence ?? 'offline'),
)
const standingBadge = computed(() =>
  standing.value === null ? null : hilosStandingBadge(standing.value.shown),
)
const mergedNotice = computed(() =>
  noticeDetail.value === undefined
    ? null
    : hilosUserMergedNotice(standing.value),
)
const mergedCopy = HILOS_USER_MERGED_COPY
const erasingNotice = computed(() =>
  noticeDetail.value === undefined
    ? null
    : hilosUserErasingNotice(standing.value),
)
const standingStatus = computed(() => {
  const notice = mergedNotice.value
  if (notice === null) return erasingNotice.value
  if (notice.userId === null) return mergedCopy.gone
  const name = hiddenAsWord(notice.name)
  return `${mergedCopy.into}${name === null ? '' : ` ${name}`} (#${notice.userId}).`
})
const mergeStatus = computed(
  () =>
    hilosUserMergeSection(merge.value, noticeDetail.value?.id)?.status ?? null,
)
const standingRowClass =
  'alert alert-secondary mb-0 d-flex align-items-center gap-2'
const standingActionClass = 'btn btn-sm btn-secondary flex-shrink-0 text-nowrap'

const mergeWindow = createHilosAccountMergeWindow(
  userStanding.merge,
  computedSignal(() => currentDetail.get()?.id),
)
const mergeOpened = useSignal(mergeWindow.opened)
const mergeView = useSignal(mergeWindow.view)

const outletCardLive = inject(hilosUserCardLiveKey, null)
const cardLiveSource =
  isHilosUserCardPage(props.page) &&
  router.currentRoute.get().page === props.page
    ? outletCardLive
    : null
const localCardLive = cardLiveSource === null
const cardLiveStatus = computed<HilosUserCardLiveStatus | null>(() =>
  noticeDetail.value === undefined
    ? null
    : {
        userId: noticeDetail.value.id,
        standing: standingStatus.value,
        merge: mergeStatus.value,
        mergeOpened: props.tabMergeWindow?.opened ?? mergeOpened.value,
      },
)
if (cardLiveSource !== null) {
  const source = { page: props.page, status: cardLiveStatus }
  onMounted(() => {
    cardLiveSource.value = source
  })
  onBeforeUnmount(() => {
    if (cardLiveSource.value === source) cardLiveSource.value = null
  })
}

const mergeObservation = computed(() =>
  mergeView.value?.kind === 'progress' ? mergeView.value : null,
)
const mergeObservationStatus = computed(() => {
  const view = mergeView.value
  if (view === null) return ''
  return 'status' in view ? view.status : view.message
})
onUnmounted(mergeWindow.dispose)

/** Open observation with the controller that owns the current tab's window. */
function viewMerge(): void {
  const controller = props.tabMergeWindow ?? mergeWindow
  controller.open()
}

const analyticsEnabled = useSignal(
  hilosUserAnalyticsEnabled(props.context.scopes),
)
const headAction = computed<HilosPageHeadAction | undefined>(() =>
  hilosUserAnalyticsPath(
    analyticsEnabled.value,
    detail.value?.id,
    router.resolvePath,
  ) === null
    ? undefined
    : {
        page: HilosPages.ANALYTICS_PERSON,
        label: HILOS_USER_ANALYTICS_LINK_LABEL,
        params: {
          [ANALYTICS_PERSON_ROUTE_PARAM]: String(detail.value?.id),
        },
      },
)
</script>

<template>
  <HilosAdminPage
    :page="page"
    head-kind="entity"
    tabs-label="User pages"
    :head-action="headAction"
  >
    <template v-if="detail" #head-visual>
      <HilosAvatar
        :name="isHiddenValue(detail.name) ? '' : detail.name"
        :photo="photo"
        size="md"
      />
    </template>
    <template v-if="detail" #head-badges>
      <span class="hilos-stack d-inline-grid">
        <span class="badge invisible" aria-hidden="true">{{
          HILOS_PRESENCE_WIDEST_LABEL
        }}</span>
        <span class="badge" :class="`text-bg-${presenceBadge.tone}`">{{
          presenceBadge.label
        }}</span>
      </span>
      <span
        v-if="standingBadge !== null"
        class="badge"
        :class="`text-bg-${standingBadge.tone}`"
        data-id="user-standing-badge"
      >
        <i class="bi me-1" :class="standingBadge.icon" aria-hidden="true"></i
        >{{ standingBadge.label }}
      </span>
    </template>
    <template v-if="detail" #head-description>
      <p class="text-body-secondary mb-0">
        #{{ detail.id
        }}<template v-if="detail.lastActivity">
          · Last seen {{ detail.lastActivity }}</template
        >
      </p>
    </template>

    <HilosUserCardLive v-if="localCardLive" :status="cardLiveStatus" />
    <div
      class="hilos-stack mb-2"
      :class="{ 'bg-body-tertiary rounded': standingStatus === null }"
    >
      <div :class="[standingRowClass, 'invisible']" aria-hidden="true" inert>
        <span class="flex-grow-1 text-truncate">{{ mergedCopy.gone }}</span>
        <span :class="standingActionClass">{{ mergedCopy.open }}</span>
      </div>
      <div
        v-if="mergedNotice !== null"
        :class="standingRowClass"
        data-id="hilos-user-merged"
      >
        <span class="flex-grow-1 text-truncate">
          <template v-if="mergedNotice.userId !== null">
            {{ mergedCopy.into }}
            <HilosHideable :value="mergedNotice.name" /> (#{{
              mergedNotice.userId
            }}).
          </template>
          <template v-else>{{ mergedCopy.gone }}</template>
        </span>
        <HilosLink
          v-if="mergedNotice.path !== null"
          :class="standingActionClass"
          data-id="hilos-user-merged-link"
          :to="mergedNotice.path"
          >{{ mergedCopy.open }}</HilosLink
        >
      </div>
      <div
        v-else-if="erasingNotice !== null"
        :class="standingRowClass"
        data-id="hilos-user-erasing"
      >
        <span class="flex-grow-1 text-truncate">{{ erasingNotice }}</span>
      </div>
    </div>
    <HilosUserMergeSection
      class="mb-4"
      :status="mergeStatus"
      @view="viewMerge"
    />
    <slot />
    <template #modals>
      <slot name="modals" />
      <HilosModal
        v-if="!tabMergeWindow"
        :model-value="mergeOpened"
        :title="HILOS_USER_MERGE_COPY.title"
        initial-focus="inner"
        size="wide"
        @cancel="mergeWindow.close"
      >
        <div class="visually-hidden" role="alert" aria-live="assertive">
          {{ mergeObservation?.reason }}
        </div>
        <div class="visually-hidden" role="status" aria-live="polite">
          {{ mergeObservationStatus }}
        </div>
        <p class="text-truncate" :title="mergeObservationStatus">
          {{ mergeObservationStatus }}
        </p>
        <HilosUserMergeObservation :observation="mergeObservation" />
        <template #actions="{ requestClose }">
          <button
            type="button"
            class="btn btn-secondary"
            data-id="hilos-user-merge-close"
            @click="requestClose"
          >
            {{ HILOS_ACCOUNT_MERGE_WINDOW_COPY.close }}
          </button>
        </template>
      </HilosModal>
    </template>
  </HilosAdminPage>
</template>
