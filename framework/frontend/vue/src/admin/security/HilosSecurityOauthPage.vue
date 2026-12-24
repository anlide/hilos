<!-- HilosSecurityOauthPage — the framework Hilos OAuth providers page
(HilosPages.SECURITY_OAUTH, HIL-286): the providers table inside the admin shell,
with the one return address every provider redirects back to above it. One row per
provider the project declares (built from its provider directory, not a hardcoded
list): whether it can sign anyone in, where its client id comes from, whether a
secret is in force, and a link to its configuration page. The core tables
(createHilosOAuthProvidersTable / createHilosOAuthRedirect) provide the rows.
The Return address card shows the effective URL and its source read-only.
A project mounts the page by passing its HilosSecurityOauthContext.
Bootstrap classes only (styling-rules.md). -->
<script setup lang="ts">
import {
  createHilosOAuthProvidersTable,
  createHilosOAuthRedirect,
  hilosOAuthProviderName,
  type HilosOAuthProviderRow,
  type HilosSecurityOauthContext,
} from '@hilos/core/admin/security'
import {
  HilosPages,
  hilosRoutedPages,
  resolveHilosPath,
  resolveMountedHilosPath,
} from '@hilos/core/base'
import {
  computed,
  effectScope,
  inject,
  onMounted,
  onScopeDispose,
  proxyRefs,
  shallowRef,
  watch,
} from 'vue'

import HilosHideable from '../../HilosHideable.vue'
import HilosLink from '../../HilosLink.vue'
import HilosViewportTable from '../../HilosViewportTable.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import { useSignal } from '../../useSignal.js'

import HilosSecurityPageShell from './HilosSecurityPageShell.vue'

const props = defineProps<{
  /** The project context: connection, scope stores, and the action lifecycle. */
  context: HilosSecurityOauthContext
}>()

const router = inject(hilosRouterKey)
if (!router) {
  throw new Error(
    'HilosSecurityOauthPage requires a provided router: app.provide(hilosRouterKey, router).',
  )
}
const mountedPages = useSignal(hilosRoutedPages)
const integrationsSecretsPath = computed(() =>
  resolveMountedHilosPath(
    router.resolvePath,
    mountedPages.value,
    HilosPages.INTEGRATIONS_SECRETS,
  ),
)

/** Bind the tables to one project context. */
function bindContext(context: HilosSecurityOauthContext) {
  const providers = createHilosOAuthProvidersTable(context)
  const redirect = createHilosOAuthRedirect(context)

  onScopeDispose(() => {
    providers.dispose()
    redirect.dispose()
  })
  return proxyRefs({
    providers,
    redirectRows: useSignal(redirect.controller.rows),
    start() {
      providers.start()
      redirect.start()
    },
  })
}

let contextScope = effectScope()
const page = shallowRef(contextScope.run(() => bindContext(props.context))!)
onMounted(() => {
  page.value.start()
  watch(
    () => props.context,
    (context) => {
      contextScope.stop()
      contextScope = effectScope()
      page.value = contextScope.run(() => bindContext(context))!
      page.value.start()
    },
    { flush: 'sync' },
  )
})
onScopeDispose(() => contextScope.stop())

/** The one return-address row, once its window has arrived. */
const redirectRow = computed(() => page.value.redirectRows[0]?.row ?? null)

/** The source badge label: where a value comes from. */
const SOURCE_LABEL: Record<string, string> = {
  db: 'Set in admin',
  env: 'From env',
  default: 'Default',
}

/** The provider's configuration page path (its {providerId} route param is the name). */
function providerPath(row: HilosOAuthProviderRow): string {
  return resolveHilosPath(HilosPages.SECURITY_OAUTH_PROVIDER, {
    providerId: hilosOAuthProviderName(row.providerKey),
  })
}
</script>

<template>
  <HilosSecurityPageShell :page="HilosPages.SECURITY_OAUTH">
    <section class="card mb-4" aria-labelledby="hilos-oauth-redirect-heading">
      <div class="card-body">
        <h2 id="hilos-oauth-redirect-heading" class="h6 mb-1">
          Return address
        </h2>
        <p class="small text-body-secondary mb-2">
          Where every provider sends the browser back after sign-in. Register
          this address with each provider.
        </p>
        <code v-if="redirectRow?.setState" data-id="hilos-oauth-redirect-value">
          <HilosHideable :value="redirectRow.value" />
        </code>
        <span
          v-else
          class="text-body-secondary fst-italic"
          data-id="hilos-oauth-redirect-value"
        >
          Not set
        </span>
        <span
          v-if="redirectRow"
          class="badge text-bg-secondary-subtle text-secondary-emphasis ms-2"
        >
          {{ SOURCE_LABEL[redirectRow.source] ?? redirectRow.source }}
        </span>
      </div>
    </section>

    <HilosViewportTable :controller="page.providers.controller">
      <template #cell-label="{ row }">
        <div class="fw-semibold">{{ row.label }}</div>
        <code class="small text-body-secondary">{{ row.providerKey }}</code>
      </template>
      <template #cell-configured="{ row }">
        <span
          v-if="row.configured"
          class="badge text-bg-success-subtle text-success-emphasis"
        >
          Configured
        </span>
        <span
          v-else
          class="badge text-bg-warning-subtle text-warning-emphasis"
          :title="`${row.missingFields} required field(s) not set`"
        >
          {{ row.missingFields }} missing
        </span>
      </template>
      <template #cell-clientIdSource="{ row }">
        <span class="badge text-bg-secondary-subtle text-secondary-emphasis">
          {{ SOURCE_LABEL[row.clientIdSource] ?? row.clientIdSource }}
        </span>
      </template>
      <template #cell-secretSet="{ row }">
        <span class="text-body-secondary fst-italic">
          {{ row.secretSet ? 'Set' : 'Not set' }}
        </span>
        <div v-if="integrationsSecretsPath" class="small">
          <HilosLink
            :to="integrationsSecretsPath"
            class="text-decoration-none"
            :data-id="`hilos-oauth-provider-integrations-${row.providerKey}`"
          >
            in Integrations
          </HilosLink>
        </div>
      </template>
      <template #cell-actions="{ row }">
        <HilosLink
          :to="providerPath(row)"
          class="btn btn-sm btn-outline-primary"
          :aria-label="`Configure ${row.label}`"
          :data-id="`hilos-oauth-provider-open-${row.providerKey}`"
        >
          Configure
        </HilosLink>
      </template>
    </HilosViewportTable>
  </HilosSecurityPageShell>
</template>
