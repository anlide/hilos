// The public Contacts page (HilosPages.PUBLIC_CONTACTS). The framework owns the
// route, the live list of shown blocks and contacts, and the intro line; this
// project only hands over its page scopes.
import { ChangeDetectionStrategy, Component } from '@angular/core'
import { HilosContactsPage } from '@hilos/angular/base'

import { scopes } from '../../bootstrap/session.js'

@Component({
  selector: 'app-contacts',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosContactsPage],
  template: `<hilos-public-contacts-page [scopes]="scopes" />`,
})
export class Contacts {
  protected readonly scopes = scopes
}
