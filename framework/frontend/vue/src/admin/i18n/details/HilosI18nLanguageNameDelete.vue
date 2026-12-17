<!-- The language name delete confirmation, a thin view over the core window
(createHilosI18nLanguageNameDeleteWindow) the names page creates over its table
and the language card. -->
<script setup lang="ts">
import {
  HILOS_I18N_LANGUAGE_NAME_DELETE_COPY,
  createHilosI18nLanguageNameDelete,
  type HilosI18nLanguageContext,
  type HilosI18nLanguageNameDeleteTarget,
  type HilosI18nNameDeleteWindow,
} from '@hilos/core/admin/i18n'
import { computed, shallowRef, watch } from 'vue'

import HilosActionError from '../../../HilosActionError.vue'
import HilosEditNotice from '../../../HilosEditNotice.vue'
import HilosModal from '../../../HilosModal.vue'
import LoadingButton from '../../../LoadingButton.vue'
import { useLookOnly } from '../../../hilosAdminViewMode.js'
import { useSignal } from '../../../useSignal.js'
import { useTrackedAction } from '../../../useTrackedAction.js'

const props = defineProps<{
  remove: HilosI18nNameDeleteWindow<HilosI18nLanguageNameDeleteTarget>
  context: HilosI18nLanguageContext
}>()
const copy = HILOS_I18N_LANGUAGE_NAME_DELETE_COPY
const opened = useSignal(props.remove.target)
const live = useSignal(props.remove.live)
const saving = useSignal(props.remove.saving)
const submitAvailable = useSignal(props.remove.submitAvailable)
const notice = useSignal(props.remove.notice)
const openState = useSignal(props.remove.openState)
const { locked } = useLookOnly()
const modalOpen = computed({
  get: () => openState.value,
  set: (next: boolean) => {
    if (!next) props.remove.close()
  },
})

const action = shallowRef(useTrackedAction())
// A replacement confirmation must not inherit an old runner or its late refusal.
watch(opened, () => (action.value = useTrackedAction()), { flush: 'sync' })

async function confirm(): Promise<void> {
  if (locked.value || !props.remove.canSubmit.get()) return
  const { deleteName } = createHilosI18nLanguageNameDelete(props.context)
  const attempt = action.value
  await props.remove.submit(deleteName, (handle) => attempt.run(handle))
}
</script>

<template>
  <HilosModal
    v-model="modalOpen"
    :title="opened ? copy.title(opened) : ''"
    :busy="saving"
    initial-focus="dialog"
  >
    <div v-if="opened" data-id="i18n-language-name-delete-window">
      <div data-id="i18n-language-name-delete-error">
        <HilosActionError :action="action" :details-title="copy.refusalTitle" />
      </div>
      <p>
        <span
          >{{ opened.inLanguageNativeName }} ({{ opened.inLanguageCode }})</span
        >
        <span v-if="opened.kind === 'override'">
          · {{ opened.localeCode }}</span
        >
      </p>
      <p>{{ opened.kind === 'base' ? copy.baseBody : copy.overrideBody }}</p>
      <div class="py-2 border-top border-bottom my-2 small text-break">
        <div>
          <span class="text-body-secondary me-1">{{ copy.current }}</span>
          <span v-if="opened.expectedName === ''" class="fw-semibold"
            >{{ copy.empty
            }}<span class="visually-hidden"
              >. {{ copy.emptyDescription }}</span
            ></span
          >
          <span v-else class="fw-semibold">{{ opened.expectedName }}</span>
        </div>
        <div v-if="opened.kind === 'base'">
          <span class="text-body-secondary me-1">{{ copy.fallback }}</span>
          <span class="fw-semibold">{{ opened.languageNativeName }}</span>
        </div>
        <div v-else>
          <span class="text-body-secondary me-1">{{ copy.inherited }}</span>
          <span v-if="live?.name === ''" class="fw-semibold"
            >{{ copy.empty
            }}<span class="visually-hidden"
              >. {{ copy.emptyDescription }}</span
            ></span
          >
          <span v-else class="fw-semibold">{{
            live?.name ?? copy.missing
          }}</span>
        </div>
      </div>
      <div
        class="alert small py-2 mb-0"
        :class="opened.kind === 'base' ? 'alert-warning' : 'alert-secondary'"
      >
        {{ opened.kind === 'base' ? copy.cascade : copy.overrideNote }}
      </div>
      <HilosEditNotice
        :kind="notice?.kind ?? null"
        :text="notice?.text ?? ''"
        data-id="i18n-language-name-delete-notice"
      />
    </div>
    <template #actions="{ requestClose }">
      <button
        type="button"
        class="btn btn-secondary"
        :disabled="saving"
        data-id="i18n-language-name-delete-cancel"
        @click="requestClose"
      >
        {{ copy.cancel }}
      </button>
      <LoadingButton
        class="btn-danger"
        :loading="saving"
        :disabled="!submitAvailable"
        data-id="i18n-language-name-delete-confirm"
        @click="confirm"
      >
        {{ opened?.kind === 'base' ? copy.delete : copy.remove }}
      </LoadingButton>
    </template>
  </HilosModal>
</template>
