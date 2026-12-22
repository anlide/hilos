// The public Privacy page (HilosPages.PRIVACY). A framework-declared public
// page; this project supplies the introduction. The frame, the
// heading, policy text, reader and erase block are the framework's
// (HilosPrivacyPage), and this demo declares no browser value of its own, so it
// hands in no `values`. See views/about/about.ts.
import { ChangeDetectionStrategy, Component } from '@angular/core'
import { HilosPrivacyPage } from '@hilos/angular/base'

import { actions, connection } from '../../bootstrap/connection.js'
import { scopes } from '../../bootstrap/session.js'
import { HilosPages, hilosPublicLegalNavigation } from '@hilos/core/base'
import { router } from '../../pages/routes.js'

@Component({
  selector: 'app-privacy',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosPrivacyPage],
  template: `<hilos-privacy-page [context]="context" [navigation]="navigation">
    <p>
      This demo stores your chosen display name and the votes you cast to show
      its real-time features.
    </p>
    <p>
      This demo records analytics about connections, pages, actions, and HTTP
      requests, including requests without a session. Analytics may expand to
      cover referral sources, more details about requests without a session, and
      saved setting changes.
    </p>
    <p class="mb-0">
      After account deletion, your numeric account number, analytics events, and
      network addresses remain. There is currently no automatic deletion period
      for raw analytics. This demo uses no third-party trackers, and demo data
      may be reset at any time.
    </p>
  </hilos-privacy-page>`,
})
export class Privacy {
  protected readonly context = { connection, scopes, actions }
  protected readonly navigation = hilosPublicLegalNavigation(
    HilosPages.PRIVACY,
    (page, params) => router.path(page, params),
  )
}
