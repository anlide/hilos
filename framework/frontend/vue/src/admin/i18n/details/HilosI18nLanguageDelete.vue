<!-- The language delete confirmation, a thin view over the core window
(createHilosI18nLanguageDeleteWindow) its opener creates over the languages
table or the language card. -->
<script setup lang="ts">
import {
  HILOS_I18N_LANGUAGE_DELETE_ACTION,
  HILOS_I18N_LANGUAGE_ROW_DELETE_ACTION,
  HILOS_I18N_LANGUAGE_DELETE_COPY,
  createHilosI18nLanguageDelete,
  type HilosI18nLanguageContext,
  type HilosI18nLanguageDeleteTarget,
} from '@hilos/core/admin/i18n'
import { type HilosRowDelete } from '@hilos/core/base'
import { computed, shallowRef, watch } from 'vue'

import HilosActionError from '../../../HilosActionError.vue'
import HilosEditNotice from '../../../HilosEditNotice.vue'
import HilosModal from '../../../HilosModal.vue'
import LoadingButton from '../../../LoadingButton.vue'
import { useLookOnly } from '../../../hilosAdminViewMode.js'
import { useSignal } from '../../../useSignal.js'
import { useTrackedAction } from '../../../useTrackedAction.js'

const props = defineProps<{
  remove: HilosRowDelete<HilosI18nLanguageDeleteTarget>
  context: HilosI18nLanguageContext
  actionName:
    | typeof HILOS_I18N_LANGUAGE_DELETE_ACTION
    | typeof HILOS_I18N_LANGUAGE_ROW_DELETE_ACTION
}>()

const copy = HILOS_I18N_LANGUAGE_DELETE_COPY
const target = useSignal(props.remove.target)
const saving = useSignal(props.remove.saving)
const submitAvailable = useSignal(props.remove.submitAvailable)
const notice = useSignal(props.remove.notice)
const openState = useSignal(props.remove.openState)
const { locked } = useLookOnly()
const open = computed({
  get: () => openState.value,
  set: (next: boolean) => {
    if (!next) props.remove.close()
  },
})

const action = shallowRef(useTrackedAction())
// A replacement confirmation must not inherit an old runner or its late refusal.
watch(target, () => (action.value = useTrackedAction()), { flush: 'sync' })

async function confirm(): Promise<void> {
  if (locked.value || !props.remove.canSubmit.get()) return
  // The opening hint may have changed. Let the server explain its live verdict.
  const { deleteLanguage } = createHilosI18nLanguageDelete(
    props.context,
    props.actionName,
  )
  const attempt = action.value
  await props.remove.submit(
    (opened) => deleteLanguage(opened.languageId),
    (handle) => attempt.run(handle),
  )
}
</script>

<template>
  <HilosModal
    v-model="open"
    :title="copy.title(target?.nativeName ?? '')"
    :busy="saving"
    initial-focus="dialog"
  >
    <div data-id="i18n-language-delete-window">
      <div data-id="i18n-language-delete-error">
        <HilosActionError :action="action" :details-title="copy.refusalTitle" />
      </div>
      <p>{{ copy.body }}</p>
      <div class="alert alert-secondary small py-2 mb-0">{{ copy.note }}</div>
      <HilosEditNotice
        :kind="notice?.kind ?? null"
        :text="notice?.text ?? ''"
        data-id="i18n-language-delete-notice"
      />
    </div>
    <template #actions="{ requestClose }">
      <button
        type="button"
        class="btn btn-secondary"
        :disabled="saving"
        data-id="i18n-language-delete-cancel"
        @click="requestClose"
      >
        {{ copy.cancel }}
      </button>
      <LoadingButton
        class="btn-danger"
        :loading="saving"
        :disabled="!submitAvailable"
        data-id="i18n-language-delete-confirm"
        @click="confirm"
      >
        {{ copy.confirm }}
      </LoadingButton>
    </template>
  </HilosModal>
</template>
