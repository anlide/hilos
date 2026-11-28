<!-- The tab's language window (HIL-114): every language the installation offers,
first the ones the browser asks for. The shell mounts it once, beside the OAuth
waiting modal, so no project wires it and it stands over whatever page is open;
the header menu's "All languages…" opens it, and maintenance closes it.

It stands in one of two views of the same dialog: the simple one lists the
languages, and "Language and region…" moves it to the full one, where each
language carries the regions it is offered in; "Simpler" moves it back, and the
next opening starts simple again. The window marks the tab's language but does
not pick one yet: a press in the simple view only closes it, a press in the full
view does nothing, and nothing reaches the server or the browser's storage —
picking connects in HIL-2304. Bootstrap classes only, no CSS of its own
(styling-rules.md). -->
<script setup lang="ts">
import {
  closeLanguageWindow,
  focusInitial,
  hilosLanguageWindowContent,
  hilosLanguageWindowView,
  LANGUAGE_WINDOW_COPY as COPY,
  showLanguageWindowView,
} from '@hilos/core/base'
import { nextTick, ref, useId, watch } from 'vue'

import HilosModal from './HilosModal.vue'
import HilosSkeleton from './HilosSkeleton.vue'
import { useSignal } from './useSignal.js'

defineOptions({ name: 'HilosLanguageWindow' })

const view = useSignal(hilosLanguageWindowView)
const content = useSignal(hilosLanguageWindowContent)

const root = ref<HTMLElement>()
const namePrefix = useId()

/**
 * The id of a language's native name, which names the group of its regions.
 *
 * @param languageCode The language whose name it is.
 */
function nameId(languageCode: string): string {
  return `${namePrefix}-language-${languageCode}`
}

/** The dialog the window's body stands in, while it is open. */
function dialog(): HTMLElement | null {
  return root.value?.closest<HTMLElement>('[role="dialog"]') ?? null
}

/** Put focus on the dialog itself, so a screen reader says its name again. */
function focusDialog(): void {
  const target = dialog()
  if (target !== null) {
    focusInitial(target, 'dialog')
  }
}

/** A press on a row: the simple view closes, the full one waits for HIL-2304. */
function pressRow(): void {
  if (view.value === 'simple') {
    closeLanguageWindow()
  }
}

// The footer button that switched the view is gone with the view it named, and
// the title changed under it: focus goes to the dialog, which says the new name.
watch(view, async (next, previous) => {
  if (next === null || previous === null || next === previous) {
    return
  }
  await nextTick()
  focusDialog()
})

// A live redraw can take away the row that held focus — a language or a region
// switched off, the browser asking for others; focus stays in the window.
watch(content, async () => {
  if (view.value === null) {
    return
  }
  const wasInside = dialog()?.contains(document.activeElement) ?? false
  await nextTick()
  const current = dialog()
  if (
    wasInside &&
    view.value !== null &&
    current !== null &&
    !current.contains(document.activeElement)
  ) {
    focusDialog()
  }
})
</script>

<template>
  <HilosModal
    :model-value="view !== null"
    :title="view === 'full' ? COPY.fullTitle : COPY.simpleTitle"
    initial-focus="dialog"
    @update:model-value="
      (value) => {
        if (!value) closeLanguageWindow()
      }
    "
  >
    <div ref="root" data-id="language-window">
      <HilosSkeleton v-if="content === null" :label="COPY.loading" />
      <template v-else>
        <template v-if="content.suggestions.length > 0">
          <h6 class="small text-uppercase fw-semibold text-body-secondary mb-1">
            {{ COPY.suggested }}
          </h6>
          <div class="list-group">
            <button
              v-for="row in content.suggestions"
              :key="row.languageId"
              type="button"
              class="list-group-item list-group-item-action d-flex align-items-center gap-2"
              :aria-current="row.marked ? 'true' : undefined"
              :data-id="`language-window-suggestion-${row.languageCode}`"
              @click="pressRow"
            >
              <span aria-hidden="true" :class="{ invisible: !row.flag }">{{
                row.flag || '🏳'
              }}</span>
              <span class="fw-medium" :lang="row.languageCode">{{
                row.name
              }}</span>
              <span class="flex-grow-1 text-body-secondary">{{
                row.countryName ?? ''
              }}</span>
              <i v-if="row.marked" class="bi bi-check2" aria-hidden="true"></i>
            </button>
          </div>
        </template>
        <h6
          class="small text-uppercase fw-semibold text-body-secondary mb-1"
          :class="{ 'mt-3': content.suggestions.length > 0 }"
        >
          {{ COPY.allLanguages }}
        </h6>
        <div v-if="view === 'full'" class="list-group list-group-flush">
          <div
            v-for="lang in content.languages"
            :key="lang.languageId"
            class="list-group-item px-0"
            :data-id="`language-window-row-${lang.languageCode}`"
          >
            <div class="row g-2 align-items-start">
              <div class="col-12 col-sm-3 fw-semibold">
                <span
                  :id="nameId(lang.languageCode)"
                  :lang="lang.languageCode"
                  >{{ lang.name }}</span
                ><template v-if="lang.markedWithoutRegion"
                  ><i class="bi bi-check2 ms-1" aria-hidden="true"></i
                  ><span class="visually-hidden"
                    >, {{ COPY.defaultRegion }}</span
                  ></template
                >
              </div>
              <div
                v-if="lang.variants.length > 0"
                class="col-12 col-sm-9 d-flex flex-wrap gap-2"
                role="group"
                :aria-labelledby="nameId(lang.languageCode)"
              >
                <button
                  v-for="variant in lang.variants"
                  :key="variant.localeId"
                  type="button"
                  class="btn btn-sm d-inline-flex align-items-center gap-1"
                  :class="
                    variant.pressed ? 'btn-primary' : 'btn-outline-secondary'
                  "
                  :aria-pressed="variant.pressed ? 'true' : 'false'"
                  :title="`${variant.countryName ?? COPY.noRegion} · ${variant.localeCode}`"
                  :data-id="`language-window-variant-${variant.localeCode}`"
                >
                  <i
                    v-if="variant.countryName === null"
                    class="bi bi-globe"
                    aria-hidden="true"
                  ></i>
                  <span v-else aria-hidden="true">{{ variant.flag }}</span>
                  <span>{{ variant.countryName ?? COPY.noRegion }}</span>
                </button>
              </div>
              <div
                v-else
                class="col-12 col-sm-9 small text-body-secondary"
                :data-id="`language-window-no-regions-${lang.languageCode}`"
              >
                {{ COPY.noRegions }}
              </div>
            </div>
          </div>
        </div>
        <div v-else class="list-group">
          <button
            v-for="lang in content.languages"
            :key="lang.languageId"
            type="button"
            class="list-group-item list-group-item-action d-flex align-items-center gap-2"
            :class="{ active: lang.marked }"
            :aria-current="lang.marked ? 'true' : undefined"
            :data-id="`language-window-language-${lang.languageCode}`"
            @click="pressRow"
          >
            <span class="fw-medium" :lang="lang.languageCode">{{
              lang.name
            }}</span>
            <span class="flex-grow-1 small">{{
              lang.markedCountryName ?? ''
            }}</span>
            <i v-if="lang.marked" class="bi bi-check2" aria-hidden="true"></i>
          </button>
        </div>
      </template>
    </div>

    <template #actions="{ requestClose }">
      <button
        v-if="view === 'full'"
        type="button"
        class="btn btn-outline-secondary me-auto"
        data-id="language-window-simple"
        @click="showLanguageWindowView('simple')"
      >
        <i class="bi bi-arrow-left me-1" aria-hidden="true"></i
        >{{ COPY.toSimple }}
      </button>
      <button
        v-else
        type="button"
        class="btn btn-outline-secondary me-auto"
        data-id="language-window-full"
        @click="showLanguageWindowView('full')"
      >
        <i class="bi bi-sliders me-1" aria-hidden="true"></i>{{ COPY.toFull }}
      </button>
      <button
        type="button"
        class="btn btn-outline-secondary"
        data-id="language-window-close"
        @click="requestClose"
      >
        {{ COPY.close }}
      </button>
    </template>
  </HilosModal>
</template>
