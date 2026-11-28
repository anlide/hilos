<!-- The tab's language window (HIL-114): every language the installation offers,
first the ones the browser asks for. The shell mounts it once, beside the OAuth
waiting modal, so no project wires it and it stands over whatever page is open;
the header menu's "All languages…" opens it, and maintenance closes it.

It stands in one of two views of the same dialog: the simple one lists the
languages, and "Language and region…" moves it to the full one, where each
language carries the regions it is offered in; "Simpler" moves it back, and the
next opening starts simple again. A press on a suggestion, on a language of the
simple view or on a region of the full one chooses it (HIL-2304): one tracked
write, a guest's to this browser's session and a signed-in person's to the
account, with nothing applied here — the mark moves only by the server's next
handshake. While the write is out the body is locked and nothing closes the
window, and the pressed row carries the deferred spinner. On success the simple
view closes and gives focus back to whoever opened it; the full one stays, so
the next region can be pressed. A refusal keeps the window open with the
server's words in it and the action's toast. The answer belongs to the opening
that sent it: a window closed under a write — by a sign-in, a sign-out or
impersonation, which close it because the choice was addressed to someone else,
or by maintenance — and opened again is not closed by the late success. A
hidden data-state marker tells tests whether the window has anything to draw
yet. Bootstrap classes only, no CSS of its own (styling-rules.md). -->
<script setup lang="ts">
import {
  closeLanguageWindow,
  focusInitial,
  hilosImpersonation,
  hilosLanguageWindowContent,
  hilosLanguageWindowView,
  hilosSignedIn,
  LANGUAGE_WINDOW_COPY as COPY,
  sendHilosLanguageChoice,
  showLanguageWindowView,
  type HilosLanguageChoice,
} from '@hilos/core/base'
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue'

import HilosActionError from './HilosActionError.vue'
import HilosModal from './HilosModal.vue'
import HilosSkeleton from './HilosSkeleton.vue'
import { useSignal } from './useSignal.js'
import { useTrackedAction } from './useTrackedAction.js'

defineOptions({ name: 'HilosLanguageWindow' })

const view = useSignal(hilosLanguageWindowView)
const content = useSignal(hilosLanguageWindowContent)
const signedIn = useSignal(hilosSignedIn)
const impersonation = useSignal(hilosImpersonation)
const action = useTrackedAction()
const busy = computed(() => action.busy.value)
const loading = computed(() => action.loading.value)
/** The data-id of the row whose write is out, the one its spinner stands on. */
const submitted = ref<string | null>(null)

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

// An answer belongs to the opening that sent it. Closing and reopening while
// the write is pending must not let its success close the new opening.
let opening = 0
watch(
  view,
  (next, previous) => {
    if ((next === null) === (previous === null)) {
      return
    }
    opening++
    if (next !== null) {
      action.clearError()
    }
  },
  { flush: 'sync' },
)
onBeforeUnmount(() => opening++)

/**
 * Whether the row's own write is out: the row is aria-busy.
 *
 * @param key The row's data-id.
 */
function pending(key: string): boolean {
  return busy.value && submitted.value === key
}

/**
 * Whether the row's own write has outlasted the deferred-loading delay: the
 * row's spinner stands in place of its mark.
 *
 * @param key The row's data-id.
 */
function spinning(key: string): boolean {
  return loading.value && submitted.value === key
}

/**
 * A press on a row chooses it. The simple view closes on success; the full one
 * stays and waits for the server's handshake to move the mark.
 *
 * @param choice The language and region the row stands for.
 * @param key The row's data-id.
 */
async function choose(choice: HilosLanguageChoice, key: string): Promise<void> {
  if (
    hilosLanguageWindowView.get() === null ||
    action.busy.value ||
    hilosImpersonation.get() !== null
  ) {
    return
  }
  const sentFrom = opening
  submitted.value = key
  const success = await action.run(sendHilosLanguageChoice(choice))
  if (
    success &&
    opening === sentFrom &&
    hilosLanguageWindowView.get() === 'simple'
  ) {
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

// A sign-in, a sign-out or impersonation closes the open window: a guest's
// choice and an account's are kept in different places, and a choice begun is
// no longer addressed to the person in the tab.
watch([signedIn, impersonation], () => closeLanguageWindow())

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
    :busy="busy"
    @update:model-value="
      (value) => {
        if (!value) closeLanguageWindow()
      }
    "
  >
    <div ref="root" data-id="language-window">
      <HilosActionError
        :action="action"
        details-title="Couldn't change language"
      />
      <div
        data-id="hilos-language-window-state"
        :data-state="content === null ? 'loading' : 'ready'"
        hidden
      />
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
              class="list-group-item list-group-item-action d-flex align-items-center gap-2 position-relative"
              :aria-current="row.marked ? 'true' : undefined"
              :aria-busy="
                pending(`language-window-suggestion-${row.languageCode}`) ||
                undefined
              "
              :data-id="`language-window-suggestion-${row.languageCode}`"
              @click="
                choose(
                  row.choice,
                  `language-window-suggestion-${row.languageCode}`,
                )
              "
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
              <i
                v-if="row.marked"
                class="bi bi-check2"
                :class="{
                  invisible: spinning(
                    `language-window-suggestion-${row.languageCode}`,
                  ),
                }"
                aria-hidden="true"
              ></i>
              <span
                v-if="
                  spinning(`language-window-suggestion-${row.languageCode}`)
                "
                class="position-absolute top-50 end-0 translate-middle-y me-3 spinner-border spinner-border-sm"
                role="status"
                data-id="language-window-loading"
                ><span class="visually-hidden">Loading…</span></span
              >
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
                  class="btn btn-sm d-inline-flex align-items-center gap-1 position-relative"
                  :class="
                    variant.pressed ? 'btn-primary' : 'btn-outline-secondary'
                  "
                  :aria-pressed="variant.pressed ? 'true' : 'false'"
                  :aria-busy="
                    pending(`language-window-variant-${variant.localeCode}`) ||
                    undefined
                  "
                  :title="`${variant.countryName ?? COPY.noRegion} · ${variant.localeCode}`"
                  :data-id="`language-window-variant-${variant.localeCode}`"
                  @click="
                    choose(
                      variant.choice,
                      `language-window-variant-${variant.localeCode}`,
                    )
                  "
                >
                  <i
                    v-if="variant.countryName === null"
                    class="bi bi-globe"
                    :class="{
                      invisible: spinning(
                        `language-window-variant-${variant.localeCode}`,
                      ),
                    }"
                    aria-hidden="true"
                  ></i>
                  <span
                    v-else
                    aria-hidden="true"
                    :class="{
                      invisible: spinning(
                        `language-window-variant-${variant.localeCode}`,
                      ),
                    }"
                    >{{ variant.flag }}</span
                  >
                  <span>{{ variant.countryName ?? COPY.noRegion }}</span>
                  <span
                    v-if="
                      spinning(`language-window-variant-${variant.localeCode}`)
                    "
                    class="position-absolute top-50 start-0 translate-middle-y ms-2 spinner-border spinner-border-sm"
                    role="status"
                    data-id="language-window-loading"
                    ><span class="visually-hidden">Loading…</span></span
                  >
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
            class="list-group-item list-group-item-action d-flex align-items-center gap-2 position-relative"
            :class="{ active: lang.marked }"
            :aria-current="lang.marked ? 'true' : undefined"
            :aria-busy="
              pending(`language-window-language-${lang.languageCode}`) ||
              undefined
            "
            :data-id="`language-window-language-${lang.languageCode}`"
            @click="
              choose(
                lang.choice,
                `language-window-language-${lang.languageCode}`,
              )
            "
          >
            <span class="fw-medium" :lang="lang.languageCode">{{
              lang.name
            }}</span>
            <span class="flex-grow-1 small">{{
              lang.markedCountryName ?? ''
            }}</span>
            <i
              v-if="lang.marked"
              class="bi bi-check2"
              :class="{
                invisible: spinning(
                  `language-window-language-${lang.languageCode}`,
                ),
              }"
              aria-hidden="true"
            ></i>
            <span
              v-if="spinning(`language-window-language-${lang.languageCode}`)"
              class="position-absolute top-50 end-0 translate-middle-y me-3 spinner-border spinner-border-sm"
              role="status"
              data-id="language-window-loading"
              ><span class="visually-hidden">Loading…</span></span
            >
          </button>
        </div>
      </template>
    </div>

    <template #actions="{ requestClose }">
      <button
        v-if="view === 'full'"
        type="button"
        class="btn btn-outline-secondary me-auto"
        :disabled="busy"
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
        :disabled="busy"
        data-id="language-window-full"
        @click="showLanguageWindowView('full')"
      >
        <i class="bi bi-sliders me-1" aria-hidden="true"></i>{{ COPY.toFull }}
      </button>
      <button
        type="button"
        class="btn btn-outline-secondary"
        :disabled="busy"
        data-id="language-window-close"
        @click="requestClose"
      >
        {{ COPY.close }}
      </button>
    </template>
  </HilosModal>
</template>
