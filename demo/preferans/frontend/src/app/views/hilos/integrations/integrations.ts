import { ChangeDetectionStrategy, Component } from '@angular/core'
import { HilosIntegrationsPage } from '@hilos/angular/admin/integrations'

import { hilosIntegrationsContext } from './hilosIntegrationsContext.js'

@Component({
  selector: 'app-integrations',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosIntegrationsPage],
  template: `<hilos-integrations-page [context]="context" />`,
})
export class Integrations {
  protected readonly context = hilosIntegrationsContext
}
