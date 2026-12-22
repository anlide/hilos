import { setImmediate } from 'node:timers/promises'

import { TestBed } from '@angular/core/testing'
import { HilosIntegrationsSecretsPage } from '@hilos/angular/admin/integrations'
import { HILOS_ROUTER } from '@hilos/angular/base'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { registerIntegrationsServiceKeysCases } from '../../test-support/integrationsServiceKeysCases.js'

registerIntegrationsServiceKeysCases(
  'Angular',
  { afterEach, describe, expect, it, vi },
  async ({ context, router }) => {
    TestBed.configureTestingModule({
      providers: [{ provide: HILOS_ROUTER, useValue: router }],
    })
    const fixture = TestBed.createComponent(HilosIntegrationsSecretsPage)
    fixture.componentRef.setInput('context', context)
    const root = fixture.nativeElement as HTMLElement
    document.body.append(root)
    fixture.detectChanges()

    return {
      root,
      async run(operation) {
        operation()
        fixture.detectChanges()
        // The core action settles outside Angular's pending render tasks.
        await setImmediate()
        await fixture.whenStable()
        fixture.detectChanges()
      },
      unmount() {
        fixture.destroy()
        root.remove()
      },
    }
  },
  { describesResetWarning: true },
)
