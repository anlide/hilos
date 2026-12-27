// HilosSecurityOauthPage — the framework Hilos OAuth providers page
// (HilosPages.SECURITY_OAUTH, HIL-286): the providers table inside the admin shell,
// with the server-provided return address above it. One row per provider the project
// declares (built from its provider directory, not a hardcoded list): whether it can
// sign anyone in, where its client id comes from, whether a secret is in force, and
// links to Service keys and the provider's configuration page. The tables and row
// view-models are the core headless's (createHilosOAuthProvidersTable /
// createHilosOAuthRedirect); this view owns only the markup, so a project mounts it
// by passing its HilosSecurityOauthContext. The context arrives via input and carries
// core signals, so an effect binds both tables once it is bound and mirrors the
// return-address row into an Angular signal. The address is displayed read-only from
// the server row. Bootstrap classes only (styling-rules.md).
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  inject,
  input,
  signal,
} from '@angular/core'
import {
  HilosPages,
  hilosRoutedPages,
  resolveHilosPath,
  resolveMountedHilosPath,
} from '@hilos/core/base'
import {
  createHilosOAuthProvidersTable,
  createHilosOAuthRedirect,
  hilosOAuthProviderName,
} from '@hilos/core/admin/security'
import type {
  HilosOAuthProviderRow,
  HilosOAuthRedirectRow,
  HilosSecurityOauthContext,
  OAuthValueSource,
} from '@hilos/core/admin/security'
import type { TableViewportRow } from '@hilos/core/base'

import {
  HilosAdminPage,
  HilosHideable,
  HilosLink,
  HilosTableCell,
  HilosViewportTable,
  HILOS_ROUTER,
  hilosSignal,
  mirrorHilosSignal,
} from '@hilos/angular/base'

/** The source badge label: where a value comes from. */
const SOURCE_LABEL: Record<OAuthValueSource, string> = {
  db: 'Set in admin',
  env: 'From env',
  default: 'Default',
}

/** The framework OAuth providers page: the return address and the providers table. */
@Component({
  selector: 'hilos-security-oauth-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosAdminPage,
    HilosHideable,
    HilosLink,
    HilosTableCell,
    HilosViewportTable,
  ],
  template: `
    <hilos-admin-page [page]="page">
      <section class="card mb-4" aria-labelledby="hilos-oauth-redirect-heading">
        <div class="card-body">
          <h2 id="hilos-oauth-redirect-heading" class="h6 mb-1">
            Return address
          </h2>
          <p class="small text-body-secondary mb-2">
            Where every provider sends the browser back after sign-in. Register
            this address with each provider.
          </p>
          @if (redirectRow()?.setState) {
            <code data-id="hilos-oauth-redirect-value">
              <hilos-hideable [value]="redirectRow()!.value" />
            </code>
          } @else {
            <span
              class="text-body-secondary fst-italic"
              data-id="hilos-oauth-redirect-value"
            >
              Not set
            </span>
          }
          @if (redirectRow(); as row) {
            <span
              class="badge text-bg-secondary-subtle text-secondary-emphasis ms-2"
            >
              {{ sourceLabel(row.source) }}
            </span>
          }
        </div>
      </section>

      <hilos-viewport-table [controller]="providers().controller">
        <ng-template hilosTableCell="label" let-row>
          <div class="fw-semibold">{{ row.label }}</div>
          <code class="small text-body-secondary">{{ row.providerKey }}</code>
        </ng-template>
        <ng-template hilosTableCell="configured" let-row>
          @if (row.configured) {
            <span class="badge text-bg-success-subtle text-success-emphasis">
              Configured
            </span>
          } @else {
            <span
              class="badge text-bg-warning-subtle text-warning-emphasis"
              [attr.title]="row.missingFields + ' required field(s) not set'"
            >
              {{ row.missingFields }} missing
            </span>
          }
        </ng-template>
        <ng-template hilosTableCell="clientIdSource" let-row>
          <span class="badge text-bg-secondary-subtle text-secondary-emphasis">
            {{ sourceLabel(row.clientIdSource) }}
          </span>
        </ng-template>
        <ng-template hilosTableCell="secretSet" let-row>
          <span class="text-body-secondary fst-italic">
            {{ row.secretSet ? 'Set' : 'Not set' }}
          </span>
          @if (integrationsSecretsPath(); as path) {
            <div class="small">
              <a
                hilosLink
                [hilosLink]="path"
                class="text-decoration-none"
                [attr.data-id]="
                  'hilos-oauth-provider-integrations-' + row.providerKey
                "
              >
                in Integrations
              </a>
            </div>
          }
        </ng-template>
        <ng-template hilosTableCell="actions" let-row>
          <a
            hilosLink
            [hilosLink]="providerPath(row)"
            class="btn btn-sm btn-outline-primary"
            [attr.aria-label]="'Configure ' + row.label"
            [attr.data-id]="'hilos-oauth-provider-open-' + row.providerKey"
          >
            Configure
          </a>
        </ng-template>
      </hilos-viewport-table>
    </hilos-admin-page>
  `,
})
export class HilosSecurityOauthPage {
  /** The project context: connection, scope stores, and the action lifecycle. */
  readonly context = input.required<HilosSecurityOauthContext>()

  protected readonly page = HilosPages.SECURITY_OAUTH

  private readonly router = inject(HILOS_ROUTER, { optional: true })
  private readonly routedPages = hilosSignal(hilosRoutedPages)
  protected readonly integrationsSecretsPath = computed(() =>
    this.router
      ? resolveMountedHilosPath(
          this.router.resolvePath,
          this.routedPages(),
          HilosPages.INTEGRATIONS_SECRETS,
        )
      : undefined,
  )

  protected readonly providers = computed(() =>
    createHilosOAuthProvidersTable(this.context()),
  )
  private readonly redirect = computed(() =>
    createHilosOAuthRedirect(this.context()),
  )

  // The return-address table's rows, mirrored from its core controller: the handle
  // arrives through a computed, so hilosSignal cannot take it at field init.
  private readonly redirectRows = signal<
    readonly TableViewportRow<HilosOAuthRedirectRow>[]
  >([])
  /** The one return-address row, once its window has arrived. */
  protected readonly redirectRow = computed(
    () => this.redirectRows()[0]?.row ?? null,
  )

  constructor() {
    // Bind both server-windowed tables to the connection and request their first
    // windows once the context input is bound; unbind on destroy or context swap.
    effect((onCleanup) => {
      const providers = this.providers()
      const redirect = this.redirect()
      providers.start()
      redirect.start()
      const off = [
        mirrorHilosSignal(redirect.controller.rows, this.redirectRows),
      ]
      onCleanup(() => {
        for (const stop of off) stop()
        providers.dispose()
        redirect.dispose()
      })
    })
  }

  /**
   * The words for where a value comes from.
   *
   * @param source Where the value comes from.
   * @returns The source badge label.
   */
  protected sourceLabel(source: OAuthValueSource): string {
    return SOURCE_LABEL[source]
  }

  /** The provider's configuration page path (its {providerId} route param is the name). */
  protected providerPath(row: HilosOAuthProviderRow): string {
    return resolveHilosPath(HilosPages.SECURITY_OAUTH_PROVIDER, {
      providerId: hilosOAuthProviderName(row.providerKey),
    })
  }
}
