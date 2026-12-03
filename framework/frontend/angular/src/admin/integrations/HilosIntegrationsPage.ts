import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  input,
  signal,
} from '@angular/core'
import {
  createHilosIntegrationsOverview,
  hilosServiceKeysTile,
  type HilosIntegrationsOverview,
  type HilosIntegrationsOverviewContext,
} from '@hilos/core/admin/integrations'
import { HilosPages, hilosReaderDisplay } from '@hilos/core/base'
import {
  HilosAdminPage,
  HilosSkeleton,
  hilosSignal,
  mirrorHilosSignal,
} from '@hilos/angular/base'

/** Integrations summary, drawn from the active page's server snapshot. */
@Component({
  selector: 'hilos-integrations-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosAdminPage, HilosSkeleton],
  template: `
    <hilos-admin-page
      [page]="page"
      headKind="section"
      tabsLabel="Integrations pages"
    >
      <div data-id="integrations-overview">
        @if (tile(); as summary) {
          <div class="row row-cols-1 row-cols-sm-2 row-cols-lg-3 g-3">
            <div class="col">
              <section
                class="border rounded-3 p-3 h-100"
                data-id="integrations-overview-service-keys"
              >
                <h2
                  class="small text-body-secondary fw-normal d-flex align-items-center gap-2"
                >
                  <i class="bi bi-safe" aria-hidden="true"></i>
                  {{ summary.label }}
                </h2>
                <div class="fs-4 fw-semibold lh-sm my-1">
                  {{ summary.value }}
                </div>
                <div class="small text-body-secondary">{{ summary.note }}</div>
              </section>
            </div>
          </div>
        } @else {
          <hilos-skeleton label="Loading service key counts" />
        }
      </div>
    </hilos-admin-page>
  `,
})
export class HilosIntegrationsPage {
  /** The project's current page scopes. */
  readonly context = input.required<HilosIntegrationsOverviewContext>()

  protected readonly page = HilosPages.INTEGRATIONS
  private readonly overview = signal<HilosIntegrationsOverview | undefined>(
    undefined,
  )
  private readonly readerDisplay = hilosSignal(hilosReaderDisplay)
  protected readonly tile = computed(() => {
    this.readerDisplay()
    const overview = this.overview()

    return overview === undefined ? undefined : hilosServiceKeysTile(overview)
  })

  constructor() {
    effect((onCleanup) => {
      onCleanup(
        mirrorHilosSignal(
          createHilosIntegrationsOverview(this.context()),
          this.overview,
        ),
      )
    })
  }
}
