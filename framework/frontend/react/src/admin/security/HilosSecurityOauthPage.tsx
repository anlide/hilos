// HilosSecurityOauthPage — the framework Hilos OAuth providers page
// (HilosPages.SECURITY_OAUTH, HIL-286): the providers table inside the admin shell,
// with the one return address every provider redirects back to above it. One row per
// provider the project declares (built from its provider directory, not a hardcoded
// list): whether it can sign anyone in, where its client id comes from, whether a
// secret is in force, and a link to its configuration page. The core tables
// (createHilosOAuthProvidersTable / createHilosOAuthRedirect) provide the rows.
// The Return address card shows the effective URL and its source read-only.
// A project mounts the page by passing its HilosSecurityOauthContext.
// Bootstrap classes only (styling-rules.md).
import { useContext, useEffect, useMemo } from 'react'
import {
  HILOS_TABLE_ACTIONS_KEY,
  HilosPages,
  hilosRoutedPages,
  resolveMountedHilosPath,
  resolveHilosPath,
} from '@hilos/core/base'
import {
  HilosOAuthProviderRowKey,
  createHilosOAuthProvidersTable,
  createHilosOAuthRedirect,
  hilosOAuthProviderName,
} from '@hilos/core/admin/security'
import type {
  HilosOAuthProviderRow,
  HilosSecurityOauthContext,
} from '@hilos/core/admin/security'

import { HilosAdminPage } from '../../HilosAdminPage.js'
import { HilosHideable } from '../../HilosHideable.js'
import { HilosLink } from '../../HilosLink.js'
import { HilosViewportTable } from '../../HilosViewportTable.js'
import { HilosRouterContext } from '../../hilosRouterContext.js'
import { useSignal } from '../../useSignal.js'

/** Props for {@link HilosSecurityOauthPage}. */
export interface HilosSecurityOauthPageProps {
  /** The project context: connection, scope stores, and the action lifecycle. */
  context: HilosSecurityOauthContext
}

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

/**
 * The framework OAuth providers page: the shared return address, read-only, above
 * the providers table with a link to each provider's page.
 *
 * @param props The project context (connection, scope stores, action lifecycle).
 */
export function HilosSecurityOauthPage({
  context,
}: HilosSecurityOauthPageProps) {
  const router = useContext(HilosRouterContext)
  const routedPages = useSignal(hilosRoutedPages)
  if (!router) {
    throw new Error(
      'HilosSecurityOauthPage requires a HilosRouterContext provider.',
    )
  }
  const integrationsSecretsPath = resolveMountedHilosPath(
    router.resolvePath,
    routedPages,
    HilosPages.INTEGRATIONS_SECRETS,
  )

  const providers = useMemo(
    () => createHilosOAuthProvidersTable(context),
    [context],
  )
  const redirect = useMemo(() => createHilosOAuthRedirect(context), [context])

  // Bind both server-windowed tables to the connection on mount, request their
  // first windows, and unbind on unmount or when the context is replaced.
  useEffect(() => {
    providers.start()
    redirect.start()

    return () => {
      providers.dispose()
      redirect.dispose()
    }
  }, [providers, redirect])

  const redirectRows = useSignal(redirect.controller.rows)
  // The one return-address row, once its window has arrived.
  const redirectRow = redirectRows[0]?.row ?? null

  return (
    <HilosAdminPage page={HilosPages.SECURITY_OAUTH}>
      <section
        className="card mb-4"
        aria-labelledby="hilos-oauth-redirect-heading"
      >
        <div className="card-body">
          <h2 id="hilos-oauth-redirect-heading" className="h6 mb-1">
            Return address
          </h2>
          <p className="small text-body-secondary mb-2">
            Where every provider sends the browser back after sign-in. Register
            this address with each provider.
          </p>
          {redirectRow?.setState ? (
            <code data-id="hilos-oauth-redirect-value">
              <HilosHideable value={redirectRow.value} />
            </code>
          ) : (
            <span
              className="text-body-secondary fst-italic"
              data-id="hilos-oauth-redirect-value"
            >
              Not set
            </span>
          )}
          {redirectRow ? (
            <span className="badge text-bg-secondary-subtle text-secondary-emphasis ms-2">
              {SOURCE_LABEL[redirectRow.source] ?? redirectRow.source}
            </span>
          ) : null}
        </div>
      </section>

      <HilosViewportTable
        controller={providers.controller}
        cells={{
          [HilosOAuthProviderRowKey.label]: (row) => (
            <>
              <div className="fw-semibold">{row.label}</div>
              <code className="small text-body-secondary">
                {row.providerKey}
              </code>
            </>
          ),
          [HilosOAuthProviderRowKey.configured]: (row) =>
            row.configured ? (
              <span className="badge text-bg-success-subtle text-success-emphasis">
                Configured
              </span>
            ) : (
              <span
                className="badge text-bg-warning-subtle text-warning-emphasis"
                title={`${row.missingFields} required field(s) not set`}
              >
                {row.missingFields} missing
              </span>
            ),
          [HilosOAuthProviderRowKey.clientIdSource]: (row) => (
            <span className="badge text-bg-secondary-subtle text-secondary-emphasis">
              {SOURCE_LABEL[row.clientIdSource] ?? row.clientIdSource}
            </span>
          ),
          [HilosOAuthProviderRowKey.secretSet]: (row) => (
            <>
              <span className="text-body-secondary fst-italic">
                {row.secretSet ? 'Set' : 'Not set'}
              </span>
              {integrationsSecretsPath ? (
                <div className="small">
                  <HilosLink
                    to={integrationsSecretsPath}
                    className="text-decoration-none"
                    data-id={`hilos-oauth-provider-integrations-${row.providerKey}`}
                  >
                    in Integrations
                  </HilosLink>
                </div>
              ) : null}
            </>
          ),
          [HILOS_TABLE_ACTIONS_KEY]: (row) => (
            <HilosLink
              to={providerPath(row)}
              className="btn btn-sm btn-outline-primary"
              aria-label={`Configure ${row.label}`}
              data-id={`hilos-oauth-provider-open-${row.providerKey}`}
            >
              Configure
            </HilosLink>
          ),
        }}
      />
    </HilosAdminPage>
  )
}
