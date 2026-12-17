<!-- The country name delete confirmation, a thin view over the core window
(createHilosI18nCountryNameDeleteWindow) the names page creates over its table
and the country card. -->
<script setup lang="ts">
import {
  HILOS_I18N_COUNTRY_NAME_DELETE_COPY,
  createHilosI18nCountryNameDelete,
  type HilosI18nCountryContext,
  type HilosI18nCountryNameDeleteTarget,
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
  remove: HilosI18nNameDeleteWindow<HilosI18nCountryNameDeleteTarget>
  context: HilosI18nCountryContext
}>()
const copy = HILOS_I18N_COUNTRY_NAME_DELETE_COPY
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
  const { deleteName } = createHilosI18nCountryNameDelete(props.context)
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
    <div v-if="opened" data-id="i18n-country-name-delete-window">
      <div data-id="i18n-country-name-delete-error">
        <HilosActionError :action="action" :details-title="copy.refusalTitle" />
      </div>
      <p>
        <span
          >{{ opened.countryName }} ({{ opened.countryCode.toUpperCase() }}) ·
        </span>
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
        <div v-if="opened.kind === 'override'">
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
        <template v-if="opened.kind === 'base'">
          <p>{{ copy.cascade }}</p>
          <p class="mb-0">{{ copy.catalog }}</p>
        </template>
        <template v-else>{{ copy.overrideNote }}</template>
      </div>
      <HilosEditNotice
        :kind="notice?.kind ?? null"
        :text="notice?.text ?? ''"
        data-id="i18n-country-name-delete-notice"
      />
    </div>
    <template #actions="{ requestClose }">
      <button
        type="button"
        class="btn btn-secondary"
        :disabled="saving"
        data-id="i18n-country-name-delete-cancel"
        @click="requestClose"
      >
        {{ copy.cancel }}
      </button>
      <LoadingButton
        class="btn-danger"
        :loading="saving"
        :disabled="!submitAvailable"
        data-id="i18n-country-name-delete-confirm"
        @click="confirm"
      >
        {{ opened?.kind === 'base' ? copy.delete : copy.remove }}
      </LoadingButton>
    </template>
  </HilosModal>
</template>
