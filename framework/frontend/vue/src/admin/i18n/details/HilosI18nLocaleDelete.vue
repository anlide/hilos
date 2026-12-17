<!-- The locale delete confirmation, a thin view over the core window
(createHilosI18nLocaleDeleteWindow) the locales page creates over its table and
the language card. -->
<script setup lang="ts">
import {
  HILOS_I18N_LOCALE_DELETE_COPY,
  type HilosI18nLocaleDeleteTarget,
} from '@hilos/core/admin/i18n'
import { type ActionHandle, type HilosRowDelete } from '@hilos/core/base'
import { computed, shallowRef, watch } from 'vue'

import HilosActionError from '../../../HilosActionError.vue'
import HilosEditNotice from '../../../HilosEditNotice.vue'
import HilosModal from '../../../HilosModal.vue'
import LoadingButton from '../../../LoadingButton.vue'
import { useLookOnly } from '../../../hilosAdminViewMode.js'
import { useSignal } from '../../../useSignal.js'
import { useTrackedAction } from '../../../useTrackedAction.js'

const props = defineProps<{
  remove: HilosRowDelete<HilosI18nLocaleDeleteTarget>
  deleteLocale: (
    languageId: number,
    countryId: number | null,
    localeId: number,
  ) => ActionHandle
}>()

const copy = HILOS_I18N_LOCALE_DELETE_COPY
const target = useSignal(props.remove.target)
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
watch(target, () => (action.value = useTrackedAction()), { flush: 'sync' })

async function confirm(): Promise<void> {
  if (locked.value || !props.remove.canSubmit.get()) return
  const attempt = action.value
  await props.remove.submit(
    (opened) =>
      props.deleteLocale(opened.languageId, opened.countryId, opened.localeId),
    (handle) => attempt.run(handle),
  )
}
</script>

<template>
  <HilosModal
    v-model="modalOpen"
    :title="copy.title(target?.nativeName ?? '', target?.countryLabel ?? null)"
    :busy="saving"
    initial-focus="dialog"
  >
    <div data-id="i18n-locale-delete-window">
      <div data-id="i18n-locale-delete-error">
        <HilosActionError :action="action" :details-title="copy.refusalTitle" />
      </div>
      <p>
        {{ copy.body(target?.languageCode ?? '', target?.countryCode ?? null) }}
      </p>
      <div class="alert alert-warning small py-2 mb-0">{{ copy.note }}</div>
      <HilosEditNotice
        :kind="notice?.kind ?? null"
        :text="notice?.text ?? ''"
        data-id="i18n-locale-delete-notice"
      />
    </div>
    <template #actions="{ requestClose }">
      <button
        type="button"
        class="btn btn-secondary"
        :disabled="saving"
        data-id="i18n-locale-delete-cancel"
        @click="requestClose"
      >
        {{ copy.cancel }}
      </button>
      <LoadingButton
        class="btn-danger"
        :loading="saving"
        :disabled="!submitAvailable"
        data-id="i18n-locale-delete-confirm"
        @click="confirm"
      >
        {{ copy.confirm }}
      </LoadingButton>
    </template>
  </HilosModal>
</template>
