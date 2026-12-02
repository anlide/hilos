import { useMemo } from 'react'
import {
  createHilosIntegrationsOverview,
  hilosServiceKeysTile,
  type HilosIntegrationsOverviewContext,
} from '@hilos/core/admin/integrations'
import { HilosPages, hilosReaderDisplay } from '@hilos/core/base'

import { HilosAdminPage } from '../../HilosAdminPage.js'
import { HilosSkeleton } from '../../HilosSkeleton.js'
import { useSignal } from '../../useSignal.js'

/** Props for {@link HilosIntegrationsPage}. */
export interface HilosIntegrationsPageProps {
  /** The project's current page scopes. */
  context: HilosIntegrationsOverviewContext
}

/** Draw the Service keys overview from the page's complete answer. */
export function HilosIntegrationsPage({ context }: HilosIntegrationsPageProps) {
  const source = useMemo(
    () => createHilosIntegrationsOverview(context),
    [context],
  )
  const overview = useSignal(source)
  useSignal(hilosReaderDisplay)
  const tile =
    overview === undefined ? undefined : hilosServiceKeysTile(overview)

  return (
    <HilosAdminPage
      page={HilosPages.INTEGRATIONS}
      headKind="section"
      tabsLabel="Integrations pages"
    >
      <div data-id="integrations-overview">
        {tile ? (
          <div className="row row-cols-1 row-cols-sm-2 row-cols-lg-3 g-3">
            <div className="col">
              <section
                className="border rounded-3 p-3 h-100"
                data-id="integrations-overview-service-keys"
              >
                <h2 className="small text-body-secondary fw-normal d-flex align-items-center gap-2">
                  <i className="bi bi-safe" aria-hidden="true" />
                  {tile.label}
                </h2>
                <div className="fs-4 fw-semibold lh-sm my-1">{tile.value}</div>
                <div className="small text-body-secondary">{tile.note}</div>
              </section>
            </div>
          </div>
        ) : (
          <HilosSkeleton />
        )}
      </div>
    </HilosAdminPage>
  )
}
