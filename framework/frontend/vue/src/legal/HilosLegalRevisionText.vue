<script setup lang="ts">
import { computed } from 'vue'
import { formatHilosLegalClause, type HilosLegalClause } from '@hilos/core/base'
const props = defineProps<{ clauses: HilosLegalClause[] }>()
const formattedClauses = computed(() =>
  props.clauses.map((clause) => ({
    clause,
    formatted: formatHilosLegalClause(clause),
  })),
)
</script>

<template>
  <ol class="ps-4 mb-0 text-break" data-id="legal-revision-text">
    <li
      v-for="{ clause, formatted } in formattedClauses"
      :key="clause.clauseKey"
      class="mb-3"
      data-id="legal-revision-clause"
    >
      <strong>{{ formatted.heading }}</strong>
      <p
        v-for="(paragraph, index) in formatted.paragraphs"
        :key="index"
        class="mb-2"
      >
        {{ paragraph }}
      </p>
      <div
        v-if="clause.source === 'deviation'"
        class="small text-body-secondary"
        data-id="legal-revision-clause-deviation"
      >
        Project deviation from: {{ clause.standardStatement }} ·
        {{ clause.direction }}
      </div>
    </li>
  </ol>
</template>
