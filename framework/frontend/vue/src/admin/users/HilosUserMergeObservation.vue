<!-- The recorded details shown by both user-card merge windows. -->
<script setup lang="ts">
import { computed } from 'vue'
import {
  HILOS_ACCOUNT_MERGE_PASSWORD_COPY,
  HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY,
  HILOS_ACCOUNT_MERGE_WINDOW_COPY as mergeWindowCopy,
  HILOS_USER_MERGE_COPY as mergeCopy,
  hilosSecondFactorFateChoices,
  type HilosAccountMergeWindowView,
} from '@hilos/core/admin/users'

import HilosFormError from '../../HilosFormError.vue'
import HilosHiddenMark from '../../HilosHiddenMark.vue'

const props = defineProps<{
  /** The window's current progress and recorded choices, if available. */
  observation: Extract<HilosAccountMergeWindowView, { kind: 'progress' }> | null
}>()

defineSlots<{
  /** A refusal from a separate action in the observing window. */
  default?(): unknown
}>()

const observedProtectionChoices = computed(() => {
  const choice = props.observation?.progress.choice
  if (
    typeof choice?.expectedSurvivorHasSecondFactor !== 'boolean' ||
    typeof choice.expectedLoserHasSecondFactor !== 'boolean'
  )
    return []
  return hilosSecondFactorFateChoices(
    { hasSecondFactor: choice.expectedSurvivorHasSecondFactor },
    { hasSecondFactor: choice.expectedLoserHasSecondFactor },
  ).filter((entry) => entry.value === choice.secondFactorFate)
})
</script>

<template>
  <HilosFormError
    :key="observation?.reason ?? ''"
    :message="observation?.reason ?? null"
    data-id="hilos-user-merge-operation-refusal"
    :details-title="mergeCopy.refusalDetails"
  />
  <slot />
  <template v-if="observation">
    <dl>
      <dt>{{ mergeWindowCopy.survivor }}</dt>
      <dd>
        <template v-if="observation.progress.survivorUserId !== null"
          >#{{ observation.progress.survivorUserId }}</template
        >
        <HilosHiddenMark v-else />
      </dd>
      <dt>{{ mergeWindowCopy.loser }}</dt>
      <dd>
        <template v-if="observation.progress.loserUserId !== null"
          >#{{ observation.progress.loserUserId }}</template
        >
        <HilosHiddenMark v-else />
      </dd>
    </dl>
    <p
      v-if="
        observation.progress.choice?.passwordFate !== null &&
        observation.progress.choice?.passwordFate !== undefined
      "
    >
      {{
        HILOS_ACCOUNT_MERGE_PASSWORD_COPY[
          observation.progress.choice.passwordFate
        ]
      }}
    </p>
    <section>
      <h3 class="h6">
        {{ HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY.legend }}
      </h3>
      <p>
        {{ HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY.survivor }}
        <template
          v-if="
            typeof observation.progress.choice
              ?.expectedSurvivorHasSecondFactor === 'boolean'
          "
          >{{
            observation.progress.choice.expectedSurvivorHasSecondFactor
              ? 'Yes'
              : 'No'
          }}</template
        >
        <HilosHiddenMark v-else />.
        {{ HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY.loser }}
        <template
          v-if="
            typeof observation.progress.choice?.expectedLoserHasSecondFactor ===
            'boolean'
          "
          >{{
            observation.progress.choice.expectedLoserHasSecondFactor
              ? 'Yes'
              : 'No'
          }}</template
        >
        <HilosHiddenMark v-else />.
      </p>
      <div v-for="choice in observedProtectionChoices" :key="choice.value">
        <p class="mb-1">{{ choice.label }}</p>
        <p>{{ choice.consequence }}</p>
      </div>
    </section>
    <section v-if="observation.pendingParts.length > 0">
      <h3 class="h6">{{ mergeCopy.parts }}</h3>
      <ul>
        <li
          v-for="part in observation.pendingParts"
          :key="part.key"
          data-id="hilos-user-merge-part"
        >
          {{ part.participant
          }}<template v-if="part.account !== null">
            · #{{ part.account }}</template
          >
        </li>
      </ul>
    </section>
    <section v-if="observation.waits.length > 0">
      <h3 class="h6">{{ mergeCopy.waits }}</h3>
      <ul>
        <li
          v-for="wait in observation.waits"
          :key="wait.key"
          data-id="hilos-user-merge-wait"
        >
          {{ wait.participant
          }}<template v-if="wait.account !== null">
            · #{{ wait.account }}</template
          >
        </li>
      </ul>
    </section>
  </template>
</template>
