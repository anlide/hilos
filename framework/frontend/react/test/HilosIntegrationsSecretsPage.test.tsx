import { act, render } from '@testing-library/react'
import { StrictMode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { registerIntegrationsServiceKeysCases } from '../../test-support/integrationsServiceKeysCases.js'
import { HilosIntegrationsSecretsPage } from '../src/admin/integrations/HilosIntegrationsSecretsPage.js'
import { HilosRouterContext } from '../src/hilosRouterContext.js'

registerIntegrationsServiceKeysCases(
  'React',
  { afterEach, describe, expect, it, vi },
  async ({ context, router }) => {
    const view = render(
      <StrictMode>
        <HilosRouterContext.Provider value={router}>
          <HilosIntegrationsSecretsPage context={context} />
        </HilosRouterContext.Provider>
      </StrictMode>,
    )

    return {
      root: view.container,
      async run(operation) {
        await act(async () => {
          operation()
        })
      },
      unmount() {
        view.unmount()
        view.container.remove()
      },
    }
  },
)
