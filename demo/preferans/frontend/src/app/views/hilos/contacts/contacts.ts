import { ChangeDetectionStrategy, Component } from '@angular/core'
import { HilosContactsPage } from '@hilos/angular/admin/contacts'

import { hilosContactsContext } from './hilosContactsContext.js'

@Component({
  selector: 'app-hilos-contacts',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosContactsPage],
  template: `<hilos-contacts-page [context]="context" />`,
})
export class Contacts {
  protected readonly context = hilosContactsContext
}
