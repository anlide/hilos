<script setup lang="ts">
import {
  createHilosProfileSessionEndWindows,
  createSignal,
  type HilosProfileSession,
  type HilosProfileSessionActions,
} from '@hilos/core/base'
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'

import HilosEditNotice from '../HilosEditNotice.vue'
import HilosFormError from '../HilosFormError.vue'
import HilosModal from '../HilosModal.vue'
import LoadingButton from '../LoadingButton.vue'
import { useLookOnly } from '../hilosAdminViewMode.js'
import { useSignal } from '../useSignal.js'
import { useTrackedAction, type TrackedAction } from '../useTrackedAction.js'
import HilosSessionRow from './HilosSessionRow.vue'

const props = defineProps<{
  /** Durable sessions and their current live tabs. */
  sessions: readonly HilosProfileSession[]
  /** Tracked commands that end one session or every other session. */
  actions: HilosProfileSessionActions
}>()

const expanded = ref<ReadonlySet<number>>(new Set())
const { locked } = useLookOnly()
const sessionsSource = createSignal(props.sessions)
watch(
  () => props.sessions,
  (sessions) => sessionsSource.set(sessions),
  { flush: 'sync' },
)
const { endSession, endOtherSessions, endableCount } =
  createHilosProfileSessionEndWindows(
    {
      endSession: (id) => props.actions.endSession(id),
      endOtherSessions: () => props.actions.endOtherSessions(),
    },
    { sessions: sessionsSource },
  )

const endOpen = useSignal(endSession.openState)
const endingSessionId = useSignal(endSession.target)
const endNotice = useSignal(endSession.notice)
const endBusy = useSignal(endSession.saving)
const endAvailable = useSignal(endSession.submitAvailable)
const endAction = shallowRef<TrackedAction | null>(null)

const endOthersOpen = useSignal(endOtherSessions.openState)
const endOthersNotice = useSignal(endOtherSessions.notice)
const endOthersBusy = useSignal(endOtherSessions.saving)
const endOthersAvailable = useSignal(endOtherSessions.submitAvailable)
const endOthersAction = shallowRef<TrackedAction | null>(null)
const otherSessionCount = useSignal(endableCount)

onMounted(() => {
  endSession.start()
  endOtherSessions.start()
})
onBeforeUnmount(() => {
  endSession.dispose()
  endOtherSessions.dispose()
})

function toggleTabs(sessionId: number): void {
  const next = new Set(expanded.value)
  if (next.has(sessionId)) {
    next.delete(sessionId)
  } else {
    next.add(sessionId)
  }
  expanded.value = next
}

function openEnd(sessionId: number): void {
  if (!endSession.open(sessionId)) return
  const action = useTrackedAction({
    isCurrent: () => endAction.value === action && endSession.openState.get(),
  })
  endAction.value = action
}

function confirmEnd(): void {
  const action = endAction.value
  if (action === null || locked.value || !endSession.canSubmit.get()) return
  void endSession.submit(action.run)
}

function openEndOthers(): void {
  if (!endOtherSessions.open()) return
  const action = useTrackedAction({
    isCurrent: () =>
      endOthersAction.value === action && endOtherSessions.openState.get(),
  })
  endOthersAction.value = action
}

function confirmEndOthers(): void {
  const action = endOthersAction.value
  if (action === null || locked.value || !endOtherSessions.canSubmit.get())
    return
  void endOtherSessions.submit(action.run)
}
</script>

<template>
  <section aria-label="Sessions" data-id="profile-sessions">
    <p class="small text-body-secondary">
      A session is a browser that signed in. Its open tabs are listed inside it.
      Ending a session takes effect at once.
    </p>

    <div v-if="sessions.length === 0" class="text-body-secondary">
      No sessions.
    </div>
    <div v-else>
      <HilosSessionRow
        v-for="session in sessions"
        :key="session.id"
        :session="session"
        :expanded="expanded.has(session.id)"
        id-prefix="profile-session"
        @toggle="toggleTabs(session.id)"
      >
        <template #badge>
          <span
            v-if="session.current"
            class="badge text-bg-success ms-1"
            data-id="profile-session-this"
            >this one</span
          >
          <span
            v-if="session.impersonated"
            class="badge bg-warning-subtle text-warning-emphasis ms-1"
            data-id="profile-session-impersonated"
            >an administrator is working as you</span
          >
        </template>
        <template #actions>
          <button
            v-if="!session.current && !session.impersonated"
            type="button"
            class="btn btn-outline-danger btn-sm"
            data-id="profile-session-revoke"
            @click="openEnd(session.id)"
          >
            Revoke
          </button>
        </template>
      </HilosSessionRow>
    </div>

    <button
      type="button"
      class="btn btn-outline-danger btn-sm mt-3"
      :disabled="otherSessionCount === 0"
      data-id="profile-sessions-end-others"
      @click="openEndOthers"
    >
      Sign out everywhere else
    </button>

    <HilosModal
      :model-value="endOpen"
      :title="`End session #${endingSessionId ?? ''}`"
      :busy="endBusy"
      initial-focus="dialog"
      @update:model-value="$event || endSession.close()"
    >
      <p>
        Tabs of this session lose the account at once: where an account is
        needed, the sign-in form takes the place of the content.
      </p>
      <p>Your other sessions are not touched.</p>
      <HilosFormError
        :message="endAction?.error.value ?? null"
        data-id="profile-session-end-error"
        announce
      />
      <HilosEditNotice
        :kind="endNotice?.kind ?? null"
        :text="endNotice?.text ?? ''"
        data-id="profile-session-end-notice"
      />
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="endBusy"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-danger"
          :loading="endBusy"
          :disabled="!endAvailable"
          data-id="profile-session-end-confirm"
          @click="confirmEnd"
        >
          End
        </LoadingButton>
      </template>
    </HilosModal>

    <HilosModal
      :model-value="endOthersOpen"
      title="Sign out everywhere else"
      :busy="endOthersBusy"
      initial-focus="dialog"
      @update:model-value="$event || endOtherSessions.close()"
    >
      <p>
        Other sessions that will end:
        <strong data-id="profile-sessions-end-others-count">{{
          otherSessionCount
        }}</strong
        >.
      </p>
      <p>
        Their tabs lose the account at once: where an account is needed, the
        sign-in form takes the place of the content.
      </p>
      <p>This session stays signed in.</p>
      <HilosFormError
        :message="endOthersAction?.error.value ?? null"
        data-id="profile-sessions-end-others-error"
        announce
      />
      <HilosEditNotice
        :kind="endOthersNotice?.kind ?? null"
        :text="endOthersNotice?.text ?? ''"
        data-id="profile-sessions-end-others-notice"
      />
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="endOthersBusy"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-danger"
          :loading="endOthersBusy"
          :disabled="!endOthersAvailable"
          data-id="profile-sessions-end-others-confirm"
          @click="confirmEndOthers"
        >
          Sign out
        </LoadingButton>
      </template>
    </HilosModal>
  </section>
</template>
