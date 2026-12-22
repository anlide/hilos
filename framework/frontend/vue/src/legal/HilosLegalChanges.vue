<script setup lang="ts">
import { computed } from 'vue'
import {
  formatHilosLegalClause,
  type HilosLegalChange,
  type HilosLegalSide,
} from '@hilos/core/base'
const props = defineProps<{
  changes: HilosLegalChange[]
  fromLabel: string
  toLabel: string
}>()
const formatSide = (side: HilosLegalSide | null) =>
  side ? { side, formatted: formatHilosLegalClause(side) } : null
const formattedChanges = computed(() =>
  props.changes.map((change) => ({
    change,
    sides: [formatSide(change.before), formatSide(change.after)],
  })),
)
</script>

<template>
  <div data-id="legal-changes" class="text-break">
    <p
      v-if="changes.length === 0"
      class="text-body-secondary mb-0"
      data-id="legal-changes-empty"
    >
      No clause changed
    </p>
    <template v-else>
      <div
        class="d-none d-md-block border rounded"
        data-id="legal-changes-wide"
      >
        <div class="row g-0 border-bottom small fw-semibold bg-body-tertiary">
          <div class="col-6 px-3 py-2 border-end">
            Before — revision {{ fromLabel }}
          </div>
          <div class="col-6 px-3 py-2">After — revision {{ toLabel }}</div>
        </div>
        <div
          v-for="{ change, sides } in formattedChanges"
          :key="change.clauseKey"
          class="row g-0 border-bottom"
          data-id="legal-change-row"
        >
          <div class="col-12 px-3 pt-2 small fw-semibold">
            {{ change.title }}
            <span
              class="badge bg-body-tertiary text-body-emphasis border ms-1 text-capitalize"
              data-id="legal-change-kind"
              >{{ change.kind }}</span
            >
            <span class="text-body-secondary fw-normal ms-1">{{
              change.clauseKey
            }}</span>
          </div>
          <div
            v-for="(entry, index) in sides"
            :key="index"
            class="col-6 px-3 py-2"
            :class="{ 'border-end': index === 0 }"
          >
            <template v-if="entry">
              <div class="small text-body-secondary">
                {{
                  entry.side.source === 'standard'
                    ? 'Hilos standard text'
                    : 'Project deviation'
                }}
              </div>
              <strong>{{ entry.formatted.heading }}</strong>
              <p
                v-for="(paragraph, part) in entry.formatted.paragraphs"
                :key="part"
                class="mb-2"
              >
                {{ paragraph }}
              </p>
              <span
                v-if="entry.side.direction"
                class="small text-body-secondary"
                >{{ entry.side.direction }}</span
              >
            </template>
            <span v-else class="text-body-secondary">Not present</span>
          </div>
        </div>
      </div>
      <div class="d-md-none" data-id="legal-changes-narrow">
        <div
          v-for="{ change, sides } in formattedChanges"
          :key="change.clauseKey"
          class="border rounded mb-2"
          data-id="legal-change-row"
        >
          <div
            class="px-3 py-2 border-bottom small fw-semibold bg-body-tertiary"
          >
            {{ change.title }}
            <span
              class="badge bg-body-tertiary text-body-emphasis border ms-1 text-capitalize"
              data-id="legal-change-kind"
              >{{ change.kind }}</span
            >
            <span class="text-body-secondary fw-normal ms-1">{{
              change.clauseKey
            }}</span>
          </div>
          <div
            v-for="(entry, index) in sides"
            :key="index"
            class="px-3 py-2"
            :class="{ 'border-bottom': index === 0 }"
          >
            <div class="small fw-semibold">
              {{ index === 0 ? 'Before' : 'After' }} — revision
              {{ index === 0 ? fromLabel : toLabel }}
            </div>
            <template v-if="entry">
              <div class="small text-body-secondary">
                {{
                  entry.side.source === 'standard'
                    ? 'Hilos standard text'
                    : 'Project deviation'
                }}
              </div>
              <strong>{{ entry.formatted.heading }}</strong>
              <p
                v-for="(paragraph, part) in entry.formatted.paragraphs"
                :key="part"
                class="mb-2"
              >
                {{ paragraph }}
              </p>
              <span
                v-if="entry.side.direction"
                class="small text-body-secondary"
                >{{ entry.side.direction }}</span
              >
            </template>
            <span v-else class="text-body-secondary">Not present</span>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>
