<!-- The public Privacy page (HilosPages.PRIVACY). A framework-declared public
page; this project supplies the introduction. The frame, heading,
policy text, reader and erase block are the framework's (HilosPrivacyPage), and
this demo declares no browser value of its own, so it hands in no `values`.
See views/About/About.vue. -->
<script setup lang="ts">
import { HilosPrivacyPage } from '@hilos/vue/base'

import { actions, connection } from '../../bootstrap/connection.js'
import { scopes } from '../../bootstrap/session.js'
import { HilosPages, hilosPublicLegalNavigation } from '@hilos/core/base'
import { router } from '../../pages/routes.js'

const navigation = hilosPublicLegalNavigation(
  HilosPages.PRIVACY,
  (page, params) => router.path(page, params),
)

defineOptions({ name: 'PrivacyPage' })
</script>

<template>
  <HilosPrivacyPage
    :context="{ connection, scopes, actions }"
    :navigation="navigation"
  >
    <p>
      To show its real-time features, this demo stores your chosen display name,
      the messages you send, and any files you attach.
    </p>
    <p>
      This demo records analytics about connections, page visits, action and
      signal names, and HTTP requests, including requests without a session.
      Analytics omits action contents and API request bodies. It may expand to
      cover referral sources, further details of requests without a session, and
      saved setting changes. The separate account access log is disabled.
    </p>
    <p class="mb-0">
      After account deletion, your numeric account number, analytics events, and
      network addresses remain. There is currently no automatic deletion period
      for raw analytics. This demo uses no third-party trackers, and demo data
      may be reset at any time.
    </p>
  </HilosPrivacyPage>
</template>
