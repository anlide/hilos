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
      This demo stores what an account and its sign-in need: your email address,
      your password in hashed form, the display name taken from the address, the
      terms you accepted, your browser sessions, and — for a while — the network
      address of repeated failed attempts.
    </p>
    <p>
      This demo records analytics about event times, each connection's available
      network address, browser and language details, visited pages and route
      parameters, and the names of actions and internal signals. It omits action
      and signal contents, arbitrary request parameters and API request bodies.
      It also records HTTP requests handled by Hilos, including requests without
      a session, with method, path, time, duration and status when available.
    </p>
    <p class="mb-0">
      Analytics may later retain IP, browser and language details for requests
      without a session, record referral sources, and record saved setting
      changes without their values. Raw analytics has no automatic deletion
      period. After account deletion, your numeric account number, analytics
      events and recorded network addresses remain and may allow someone to
      recognize you again. The separate account access log keeps sign-ins and
      new addresses for 12 months under its own rules. This demo uses no
      third-party trackers, and demo data may be reset at any time.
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
