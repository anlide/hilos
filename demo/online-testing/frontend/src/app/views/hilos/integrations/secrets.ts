import { ChangeDetectionStrategy, Component } from '@angular/core'
import { HilosIntegrationsSecretsPage } from '@hilos/angular/admin/integrations'

import { hilosIntegrationsSecretsContext } from './hilosIntegrationsSecretsContext.js'

@Component({
  selector: 'app-integrations-secrets',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosIntegrationsSecretsPage],
  template: `<hilos-integrations-secrets-page [context]="context" />`,
})
export class IntegrationsSecrets {
  protected readonly context = hilosIntegrationsSecretsContext
}
